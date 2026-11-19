<?php
namespace app\ecom_design\service;

use app\common\service\FileService;
use app\common\service\StorageConfigService;
use app\common\service\storage\Driver as StorageDriver;
use RuntimeException;
use think\facade\Db;

class ResultPersistenceService
{
    private const COVER_CLAIM_SECONDS = 900;
    private const MAX_IMAGE_DIMENSION = 8192;
    private const MAX_IMAGE_PIXELS = 16_000_000;

    public static function persist(string $taskKind, array $task, array $normalized, ?callable $heartbeat = null): array
    {
        self::assertHeartbeat($heartbeat);
        return $taskKind === 'analysis'
            ? self::persistAnalysis($task, $normalized)
            : self::persistGeneration($task, $normalized, $heartbeat);
    }

    /**
     * Return the image rows already materialized by one multi-image attempt.
     * Keeping the provider payload out of the execution snapshot prevents large
     * base64 responses from overflowing MEDIUMTEXT and makes a worker crash
     * recoverable without submitting the same image index again.
     */
    public static function persistedBatchImages(array $task, string $attemptPublicId): array
    {
        $attemptPublicId = trim($attemptPublicId);
        if ($attemptPublicId === '') return [];
        $billingIndexes = [];
        $billingRows = Db::name('ed_generation_unit_billing')
            ->where('task_id', intval($task['id'] ?? 0))
            ->whereNotNull('result_id')
            ->field('result_id,unit_index')
            ->select()
            ->toArray();
        foreach ($billingRows as $billingRow) {
            $resultId = intval($billingRow['result_id'] ?? 0);
            $unitIndex = intval($billingRow['unit_index'] ?? -1);
            if ($resultId > 0 && $unitIndex >= 0) {
                $billingIndexes[$resultId] = $unitIndex;
            }
        }
        $rows = Db::name('ed_generation_result')
            ->where('tenant_id', intval($task['tenant_id'] ?? 0))
            ->where('task_id', intval($task['id'] ?? 0))
            ->where('result_type', 'image')
            ->where('status', 'succeeded')
            ->where('delete_time', 0)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $saved = [];
        $legacyIndex = 0;
        foreach ($rows as $row) {
            $meta = self::decodeArray($row['placeholder_meta'] ?? '');
            if (!in_array($attemptPublicId, self::batchAttemptPublicIds($meta), true)) continue;
            $formatted = self::formatSavedGenerationResult($row);
            $resultId = intval($formatted['id'] ?? 0);
            $attemptIndexes = self::batchAttemptIndexes($meta);
            $batchIndex = $billingIndexes[$resultId] ?? ($attemptIndexes[$attemptPublicId] ?? null);
            if (!is_int($batchIndex) || $batchIndex < 0) {
                // Compatibility for an active task created before batch_index was
                // introduced. New rows always carry an explicit stable index.
                while (isset($saved[$legacyIndex])) $legacyIndex++;
                $batchIndex = $legacyIndex;
            }
            if (isset($saved[$batchIndex]) && intval($saved[$batchIndex]['id'] ?? 0) !== $resultId) {
                throw new RuntimeException('多图任务存在重复批次序号，已停止自动恢复');
            }
            $formatted['batch_index'] = $batchIndex;
            $saved[$batchIndex] = $formatted;
            $legacyIndex = max($legacyIndex, $batchIndex + 1);
        }
        ksort($saved, SORT_NUMERIC);
        return array_values($saved);
    }

    /** @return array<int,array> 已按从 0 开始的稳定分段序号排序。 */
    public static function persistedDetailSegments(array $task, string $attemptPublicId = ''): array
    {
        $segments = DetailPageImageService::assertSegments([
            'material_type' => 'detail_page',
            'detail_segments' => $task['detail_segments'] ?? [],
        ]);
        $rows = Db::name('ed_generation_result')
            ->where('tenant_id', intval($task['tenant_id'] ?? 0))
            ->where('task_id', intval($task['id'] ?? 0))
            ->where('result_type', 'image')
            ->where('status', 'succeeded')
            ->where('delete_time', 0)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $saved = [];
        foreach ($rows as $row) {
            $meta = self::decodeArray($row['placeholder_meta'] ?? '');
            if ((string)($meta['role'] ?? '') !== 'segment') continue;
            $owner = trim((string)($meta['detail_attempt_public_id'] ?? ''));
            if ($attemptPublicId !== '' && $owner !== '' && !hash_equals($attemptPublicId, $owner)) continue;
            $position = filter_var($meta['segment_index'] ?? null, FILTER_VALIDATE_INT);
            $index = $position === false ? -1 : intval($position) - 1;
            $code = trim((string)($meta['segment_code'] ?? ''));
            if ($index < 0 || $index >= count($segments) || $code !== (string)$segments[$index]) {
                throw new RuntimeException('详情分段结果序号或段落编码无效，已停止自动恢复');
            }
            if (isset($saved[$index]) && intval($saved[$index]['id'] ?? 0) !== intval($row['id'] ?? 0)) {
                throw new RuntimeException('同一详情分段存在多个持久化结果，已停止自动恢复');
            }
            $formatted = self::formatSavedGenerationResult($row);
            $formatted['output_key'] = (string)($row['output_key'] ?? '');
            $formatted['stored_file_url'] = (string)($row['file_url'] ?? '');
            $formatted['batch_index'] = $index;
            $saved[$index] = $formatted;
        }
        ksort($saved, SORT_NUMERIC);
        return $saved;
    }

    /**
     * 单个详情分段一旦成功就立即落库。稳定 output_key 防止 Worker 重入、回调
     * 重放或分段重试把同一序号保存为多张并造成重复扣费。
     */
    public static function persistDetailSegment(
        array $task,
        array $output,
        string $attemptPublicId,
        int $index,
        string $segmentCode,
        ?callable $heartbeat = null
    ): array {
        $segments = DetailPageImageService::assertSegments([
            'material_type' => 'detail_page',
            'detail_segments' => $task['detail_segments'] ?? [],
        ]);
        if ($index < 0 || $index >= count($segments) || (string)$segments[$index] !== $segmentCode) {
            throw new RuntimeException('详情分段持久化序号无效');
        }
        if ((string)($output['type'] ?? '') !== 'image') {
            throw new RuntimeException('详情分段没有返回可保存图片');
        }
        self::assertHeartbeat($heartbeat);
        $tenantId = intval($task['tenant_id'] ?? 0);
        $taskId = intval($task['id'] ?? 0);
        $tenant = self::tenantInfo($tenantId);
        self::bindTenantContext($tenant);
        $outputKey = hash('sha256', 'detail-segment-v2|' . $taskId . '|' . $index);
        $existing = self::findGenerationResult($tenantId, $taskId, $outputKey);
        if ($existing) return self::formatSavedGenerationResult($existing);

        $temp = self::materialize($output, 'image');
        $uploadedUri = '';
        $inserted = false;
        try {
            self::assertHeartbeat($heartbeat);
            $info = @getimagesize($temp);
            if (!$info) throw new RuntimeException('详情分段图无法通过 MIME 与尺寸校验');
            [$width, $height] = self::assertSafeImageDimensions($info, '详情分段图尺寸超过安全上限');
            $contentHash = hash_file('sha256', $temp);
            if (!is_string($contentHash) || $contentHash === '') {
                throw new RuntimeException('无法计算详情分段图内容指纹');
            }
            foreach (self::persistedDetailSegments($task) as $savedIndex => $saved) {
                if ($savedIndex !== $index && hash_equals((string)($saved['content_hash'] ?? ''), $contentHash)) {
                    throw new RuntimeException('详情分段与已成功分段内容重复，已阻止重复保存和结算');
                }
            }
            $extension = strtolower((string)pathinfo($temp, PATHINFO_EXTENSION));
            if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) $extension = 'jpg';
            $uploadedUri = self::uploadLocal($temp, self::resultDir($tenant), $extension, $outputKey . '.' . $extension);
            $row = self::insertImageResult(
                $tenantId,
                $taskId,
                $outputKey,
                $uploadedUri,
                $width,
                $height,
                [
                    'role' => 'segment',
                    'segment_code' => $segmentCode,
                    'segment_name' => DetailPageImageService::segmentName($segmentCode),
                    'segment_index' => $index + 1,
                    'segment_count' => count($segments),
                    'detail_attempt_public_id' => $attemptPublicId,
                    'batch_attempt_public_id' => $attemptPublicId,
                    'batch_index' => $index,
                    'content_hash' => $contentHash,
                ]
            );
            $inserted = true;
            return self::formatSavedGenerationResult($row);
        } catch (\Throwable $e) {
            $existing = self::findGenerationResult($tenantId, $taskId, $outputKey);
            if ($existing) return self::formatSavedGenerationResult($existing);
            if (!$inserted && $uploadedUri !== '') {
                self::enqueuePersistenceCompensation($tenantId, $uploadedUri, '', $e);
            }
            throw $e;
        } finally {
            @unlink($temp);
        }
    }

    public static function retryFailedCovers(int $limit = 5): int
    {
        $limit = max(1, min(100, $limit));
        $now = time();
        Db::name('ed_generation_result')
            ->where('result_type', 'video')
            ->where('cover_status', 'processing')
            ->where('update_time', '<', $now - self::COVER_CLAIM_SECONDS)
            ->where('cover_retry_count', '<', 3)
            ->update([
                'cover_status' => 'failed',
                'cover_error' => '封面重试处理超时，已重新排队',
                'update_time' => $now,
            ]);
        $candidates = Db::name('ed_generation_result')
            ->where('result_type', 'video')
            ->where('cover_status', 'failed')
            ->where('cover_retry_count', '<', 3)
            ->order('id', 'asc')
            ->limit($limit)
            ->field('id,tenant_id')
            ->select()
            ->toArray();
        $updated = 0;
        foreach ($candidates as $candidate) {
            $tenantId = intval($candidate['tenant_id']);
            try {
                $updated += StorageCleanupService::withTenantResultMutationLock(
                    $tenantId,
                    static fn(): int => self::retryFailedCoverCandidate($candidate),
                    1
                );
            } catch (\Throwable) {
                // Another result persistence or cleanup owns the tenant lock.
                // Keep the failed row untouched so a later worker round retries.
            }
        }
        return $updated;
    }

    private static function retryFailedCoverCandidate(array $candidate): int
    {
        $id = intval($candidate['id']);
        $tenantId = intval($candidate['tenant_id']);
        $claimTime = time();
        $claimed = Db::name('ed_generation_result')
            ->where('id', $id)
            ->where('tenant_id', $tenantId)
            ->where('result_type', 'video')
            ->where('cover_status', 'failed')
            ->where('cover_retry_count', '<', 3)
            ->update([
                'cover_status' => 'processing',
                'cover_error' => '',
                'update_time' => $claimTime,
            ]);
        if (!$claimed) return 0;

        $row = Db::name('ed_generation_result')
            ->where('id', $id)
            ->where('tenant_id', $tenantId)
            ->where('cover_status', 'processing')
            ->where('update_time', $claimTime)
            ->find();
        if (!$row) return 0;
        $tenant = self::tenantInfo(intval($row['tenant_id']));
        self::bindTenantContext($tenant);
        $source = '';
        $removeSource = false;
        $cover = '';
        try {
            $source = self::localPublicPath((string)$row['file_url']);
            if ($source === '' || !is_file($source)) {
                $source = self::materialize(['url' => FileService::getFileUrl((string)$row['file_url'])], 'video');
                $removeSource = true;
            }
            $coverBase = tempnam(sys_get_temp_dir(), 'ecom_cover_');
            if ($coverBase === false) throw new RuntimeException('无法创建封面临时文件');
            @unlink($coverBase);
            $cover = $coverBase . '.jpg';
            $made = FfmpegCoverService::make($source, $cover);
            if (empty($made['success'])) {
                throw new RuntimeException((string)($made['message'] ?? 'FFmpeg封面生成失败'));
            }
            $sourceHash = hash_file('sha256', $source);
            $uri = self::uploadLocal($cover, self::coverDir($tenant), 'jpg', ($sourceHash ?: hash('sha256', (string)$row['file_url'])) . '.jpg');
            $saved = Db::name('ed_generation_result')
                ->where('id', intval($row['id']))
                ->where('tenant_id', intval($row['tenant_id']))
                ->where('cover_status', 'processing')
                ->where('update_time', $claimTime)
                ->update([
                    'thumb_url' => $uri,
                    'cover_status' => 'succeeded',
                    'cover_error' => '',
                    'cover_retry_count' => intval($row['cover_retry_count'] ?? 0) + 1,
                    'update_time' => time(),
                ]);
            return $saved ? 1 : 0;
        } catch (\Throwable $e) {
            Db::name('ed_generation_result')
                ->where('id', intval($row['id']))
                ->where('tenant_id', intval($row['tenant_id']))
                ->where('cover_status', 'processing')
                ->where('update_time', $claimTime)
                ->update([
                    'cover_status' => 'failed',
                    'cover_error' => substr($e->getMessage(), 0, 512),
                    'cover_retry_count' => intval($row['cover_retry_count'] ?? 0) + 1,
                    'update_time' => time(),
                ]);
            return 0;
        } finally {
            if ($cover !== '') @unlink($cover);
            if ($removeSource && $source !== '') @unlink($source);
        }
    }

    private static function persistGeneration(array $task, array $normalized, ?callable $heartbeat): array
    {
        $tenantId = intval($task['tenant_id']);
        $tenant = self::tenantInfo($tenantId);
        self::bindTenantContext($tenant);
        Db::name('ed_generation_result')->where('tenant_id', $tenantId)->where('task_id', intval($task['id']))->where('result_type', 'placeholder')->delete();
        if (DetailPageImageService::isDetailTask($task)) {
            return self::persistDetailGeneration($task, $normalized, $tenant, $heartbeat);
        }
        $saved = [];
        $outputLimit = max(1, min(10, intval($task['generate_count'] ?? 1)));
        $expectedType = (string)($task['kind'] ?? '') === 'video' ? 'video' : 'image';
        $persistenceMeta = self::normalizedBatchAttemptMeta(
            is_array($normalized['persistence_meta'] ?? null) ? $normalized['persistence_meta'] : []
        );
        foreach (array_slice((array)($normalized['outputs'] ?? []), 0, $outputLimit) as $output) {
            self::assertHeartbeat($heartbeat);
            $type = (string)($output['type'] ?? '');
            if ($type !== $expectedType) continue;
            $outputKey = hash('sha256', json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $existing = Db::name('ed_generation_result')->where(['tenant_id' => $tenantId, 'task_id' => intval($task['id']), 'output_key' => $outputKey])->find();
            if ($existing) {
                $existing = self::mergeGenerationResultBatchAttempts($existing, $persistenceMeta);
                $saved[] = self::formatSavedGenerationResult($existing);
                continue;
            }
            $temp = self::materialize($output, $type);
            $coverTemp = '';
            $uploadedUri = '';
            $uploadedThumb = '';
            $inserted = false;
            try {
                self::assertHeartbeat($heartbeat);
                $contentHash = hash_file('sha256', $temp);
                if (!is_string($contentHash) || $contentHash === '') {
                    throw new RuntimeException('无法计算供应商结果内容指纹');
                }
                $contentDuplicate = self::findGenerationResultByContentHash(
                    $tenantId,
                    intval($task['id']),
                    $type,
                    $contentHash
                );
                if ($contentDuplicate) {
                    $contentDuplicate = self::mergeGenerationResultBatchAttempts($contentDuplicate, $persistenceMeta);
                    $saved[] = self::formatSavedGenerationResult($contentDuplicate);
                    continue;
                }
                $coverStatus = $coverError = $thumb = '';
                $imageExtension = '';
                $mediaWidth = $mediaHeight = $mediaDuration = 0;
                if ($type === 'image') {
                    $imageInfo = @getimagesize($temp);
                    if (!$imageInfo) {
                        throw new RuntimeException('供应商返回的图片文件无法通过 MIME 与尺寸校验');
                    }
                    $imageMime = strtolower(trim((string)($imageInfo['mime'] ?? '')));
                    $imageExtension = [
                        'image/jpeg' => 'jpg',
                        'image/png' => 'png',
                        'image/webp' => 'webp',
                        'image/gif' => 'gif',
                    ][$imageMime] ?? '';
                    if ($imageExtension === '') {
                        throw new RuntimeException('供应商返回的图片格式不受支持');
                    }
                    if ((string)($task['skill_code'] ?? '') === BackgroundRemovalService::SKILL_CODE) {
                        BackgroundRemovalService::assertResultMime($task['request_payload'] ?? '', $imageMime);
                    }
                    [$mediaWidth, $mediaHeight] = self::assertSafeImageDimensions(
                        $imageInfo,
                        '供应商返回的图片尺寸超过安全上限'
                    );
                }
                if ($type === 'video') {
                    $videoInfo = FfmpegCoverService::inspect($temp);
                    if (empty($videoInfo['success'])) {
                        throw new RuntimeException((string)($videoInfo['message'] ?? '供应商返回的视频内容校验失败'));
                    }
                    $mediaWidth = intval($videoInfo['width'] ?? 0);
                    $mediaHeight = intval($videoInfo['height'] ?? 0);
                    $mediaDuration = intval(round(floatval($videoInfo['duration'] ?? 0)));
                    $coverStatus = 'processing';
                    $coverName = $contentHash . '.jpg';
                    $knownCover = self::coverDir($tenant) . '/' . $coverName;
                    $reusable = Db::name('ed_generation_result')->where('tenant_id', $tenantId)->where('thumb_url', $knownCover)->where('cover_status', 'succeeded')->find();
                    if ($reusable || is_file(self::localPublicPath($knownCover))) {
                        $thumb = $knownCover;
                        $coverStatus = 'succeeded';
                        $mediaWidth = intval($reusable['width'] ?? 0);
                        $mediaHeight = intval($reusable['height'] ?? 0);
                        $mediaDuration = intval($reusable['duration'] ?? 0);
                    } else {
                        $coverBase = tempnam(sys_get_temp_dir(), 'ecom_cover_');
                        if ($coverBase !== false) {
                            @unlink($coverBase);
                            $coverTemp = $coverBase . '.jpg';
                            $made = FfmpegCoverService::make($temp, $coverTemp);
                            if (!empty($made['success'])) {
                                $thumb = self::uploadLocal($coverTemp, self::coverDir($tenant), 'jpg', $coverName);
                                $uploadedThumb = $thumb;
                                $coverStatus = 'succeeded';
                                $mediaWidth = intval($made['width'] ?? 0);
                                $mediaHeight = intval($made['height'] ?? 0);
                                $mediaDuration = intval(round(floatval($made['duration'] ?? 0)));
                            } else {
                                $coverStatus = 'failed';
                                $coverError = substr((string)($made['message'] ?? 'FFmpeg封面生成失败'), 0, 512);
                            }
                        } else {
                            $coverStatus = 'failed';
                            $coverError = '无法创建封面临时文件';
                        }
                    }
                }
                $fallbackExt = $type === 'video' ? 'mp4' : $imageExtension;
                if (!in_array($fallbackExt, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4'], true)) $fallbackExt = $type === 'video' ? 'mp4' : 'jpg';
                $uploadedUri = self::uploadLocal($temp, self::resultDir($tenant), $fallbackExt);
                $id = Db::name('ed_generation_result')->insertGetId([
                    'tenant_id' => $tenantId, 'task_id' => intval($task['id']), 'result_type' => $type, 'output_key' => $outputKey,
                    'file_url' => $uploadedUri, 'thumb_url' => $thumb, 'cover_status' => $coverStatus, 'cover_error' => $coverError, 'cover_retry_count' => $type === 'video' ? 1 : 0,
                    'width' => $mediaWidth, 'height' => $mediaHeight, 'duration' => $mediaDuration, 'status' => 'succeeded',
                    'placeholder_meta' => json_encode(array_merge($persistenceMeta, ['content_hash' => $contentHash]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'create_time' => time(), 'update_time' => time(), 'delete_time' => 0,
                ]);
                if (intval($id) <= 0) {
                    throw new RuntimeException('供应商结果数据库写入失败');
                }
                $inserted = true;
                $saved[] = [
                    'id' => $id,
                    'type' => $type,
                    'file_url' => FileService::getFileUrl($uploadedUri),
                    'thumb_url' => $thumb ? FileService::getFileUrl($thumb) : '',
                    'cover_status' => $coverStatus,
                    'cover_error' => $coverError,
                    'content_hash' => $contentHash,
                ];
            } catch (\Throwable $e) {
                if (!$inserted && ($uploadedUri !== '' || $uploadedThumb !== '')) {
                    self::enqueuePersistenceCompensation($tenantId, $uploadedUri, $uploadedThumb, $e);
                }
                throw $e;
            } finally {
                @unlink($temp);
                if ($coverTemp !== '') @unlink($coverTemp);
            }
        }
        if (!$saved) throw new RuntimeException('供应商成功响应中没有与任务类型匹配的可保存结果');
        return $saved;
    }

    private static function persistDetailGeneration(array $task, array $normalized, array $tenant, ?callable $heartbeat): array
    {
        $tenantId = intval($task['tenant_id']);
        $taskId = intval($task['id']);
        $params = self::decodeArray($task['request_payload'] ?? '');
        $segments = DetailPageImageService::assertSegments([
            'material_type' => 'detail_page',
            'detail_segments' => $task['detail_segments'] ?? $params['detail_segments'] ?? [],
        ]);
        $persistedSegments = self::persistedDetailSegments($task);
        if (count($persistedSegments) === count($segments)) {
            return self::finalizePersistedDetailGeneration($task, $segments, $persistedSegments, $tenant, $heartbeat);
        }
        $outputs = array_values(array_filter((array)($normalized['outputs'] ?? []), static function ($output) {
            return is_array($output) && (string)($output['type'] ?? '') === 'image';
        }));
        $expected = count($segments);
        if (count($outputs) < $expected) {
            throw new RuntimeException('详情长图需要 ' . $expected . ' 张分段图，但供应商仅返回 ' . count($outputs) . ' 张，未执行不完整拼接');
        }
        $outputs = array_slice($outputs, 0, $expected);

        $materials = [];
        $compositeTemp = '';
        try {
            foreach ($outputs as $index => $output) {
                self::assertHeartbeat($heartbeat);
                $temp = self::materialize($output, 'image');
                self::assertHeartbeat($heartbeat);
                $info = @getimagesize($temp);
                if (!$info) {
                    @unlink($temp);
                    throw new RuntimeException('第 ' . ($index + 1) . ' 张详情分段图无法通过 MIME 与尺寸校验');
                }
                try {
                    [$width, $height] = self::assertSafeImageDimensions(
                        $info,
                        '第 ' . ($index + 1) . ' 张详情分段图尺寸超过安全上限'
                    );
                } catch (RuntimeException $e) {
                    @unlink($temp);
                    throw $e;
                }
                $code = $segments[$index];
                $materials[] = [
                    'temp' => $temp,
                    'output_key' => hash('sha256', json_encode($output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                    'width' => $width,
                    'height' => $height,
                    'segment_code' => $code,
                    'segment_name' => DetailPageImageService::segmentName($code),
                    'segment_index' => $index + 1,
                ];
            }

            $compositeTemp = DetailPageImageService::stitch(
                array_column($materials, 'temp'),
                DetailPageImageService::targetWidth($params)
            );
            self::assertHeartbeat($heartbeat);
            $compositeInfo = @getimagesize($compositeTemp);
            if (!$compositeInfo) {
                throw new RuntimeException('拼接后的详情长图无法通过尺寸校验');
            }
            $compositeKey = hash('sha256', 'detail-composite|' . implode('|', array_column($materials, 'output_key')));
            $compositeMeta = [
                'role' => 'composite',
                'segment_count' => $expected,
                'segment_codes' => $segments,
            ];
            $composite = self::findGenerationResult($tenantId, $taskId, $compositeKey);
            if (!$composite) {
                $uri = self::uploadLocal(
                    $compositeTemp,
                    self::resultDir($tenant),
                    'jpg',
                    $compositeKey . '.jpg'
                );
                $composite = self::insertImageResult(
                    $tenantId,
                    $taskId,
                    $compositeKey,
                    $uri,
                    intval($compositeInfo[0] ?? 0),
                    intval($compositeInfo[1] ?? 0),
                    $compositeMeta
                );
            }

            $saved = [self::formatSavedGenerationResult($composite)];
            foreach ($materials as $material) {
                self::assertHeartbeat($heartbeat);
                $row = self::findGenerationResult($tenantId, $taskId, (string)$material['output_key']);
                if (!$row) {
                    $extension = strtolower((string)pathinfo((string)$material['temp'], PATHINFO_EXTENSION));
                    if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
                        $extension = 'jpg';
                    }
                    $uri = self::uploadLocal((string)$material['temp'], self::resultDir($tenant), $extension);
                    $row = self::insertImageResult(
                        $tenantId,
                        $taskId,
                        (string)$material['output_key'],
                        $uri,
                        intval($material['width']),
                        intval($material['height']),
                        [
                            'role' => 'segment',
                            'segment_code' => (string)$material['segment_code'],
                            'segment_name' => (string)$material['segment_name'],
                            'segment_index' => intval($material['segment_index']),
                            'segment_count' => $expected,
                        ]
                    );
                }
                $saved[] = self::formatSavedGenerationResult($row);
            }
            return $saved;
        } finally {
            foreach ($materials as $material) {
                @unlink((string)($material['temp'] ?? ''));
            }
            if ($compositeTemp !== '') {
                @unlink($compositeTemp);
            }
        }
    }

    private static function finalizePersistedDetailGeneration(
        array $task,
        array $segments,
        array $persistedSegments,
        array $tenant,
        ?callable $heartbeat
    ): array {
        $tenantId = intval($task['tenant_id'] ?? 0);
        $taskId = intval($task['id'] ?? 0);
        $params = self::decodeArray($task['request_payload'] ?? '');
        $temps = [];
        $temporaryTemps = [];
        $compositeTemp = '';
        try {
            $keys = [];
            foreach ($segments as $index => $code) {
                $saved = is_array($persistedSegments[$index] ?? null) ? $persistedSegments[$index] : [];
                if (intval($saved['id'] ?? 0) <= 0 || (string)($saved['segment_code'] ?? '') !== (string)$code) {
                    throw new RuntimeException('详情分段结果尚未完整，停止拼接');
                }
                self::assertHeartbeat($heartbeat);
                $storedFileUrl = trim((string)($saved['stored_file_url'] ?? ''));
                $localPath = self::localPublicPath($storedFileUrl);
                if ($localPath !== '' && is_file($localPath)) {
                    // Persisted local results are trusted, tenant-scoped files. Read
                    // them directly so a CLI worker never converts them to a
                    // localhost URL and sends them through the supplier SSRF guard.
                    $temps[] = $localPath;
                } else {
                    $url = trim((string)($saved['file_url'] ?? ''));
                    if ($url === '') throw new RuntimeException('详情分段文件引用缺失，停止拼接');
                    $temp = self::materialize(['url' => $url], 'image');
                    $temps[] = $temp;
                    $temporaryTemps[] = $temp;
                }
                $keys[] = (string)($saved['output_key'] ?? intval($saved['id']));
            }
            $compositeTemp = DetailPageImageService::stitch(
                $temps,
                DetailPageImageService::targetWidth($params)
            );
            self::assertHeartbeat($heartbeat);
            $info = @getimagesize($compositeTemp);
            if (!$info) throw new RuntimeException('拼接后的详情长图无法通过尺寸校验');
            $compositeKey = hash('sha256', 'detail-composite-v2|' . implode('|', $keys));
            $composite = self::findGenerationResult($tenantId, $taskId, $compositeKey);
            if (!$composite) {
                $uri = self::uploadLocal($compositeTemp, self::resultDir($tenant), 'jpg', $compositeKey . '.jpg');
                $composite = self::insertImageResult(
                    $tenantId,
                    $taskId,
                    $compositeKey,
                    $uri,
                    intval($info[0] ?? 0),
                    intval($info[1] ?? 0),
                    [
                        'role' => 'composite',
                        'segment_count' => count($segments),
                        'segment_codes' => $segments,
                    ]
                );
            }
            $saved = [self::formatSavedGenerationResult($composite)];
            foreach ($persistedSegments as $segment) {
                $saved[] = array_diff_key($segment, ['stored_file_url' => true, 'output_key' => true, 'batch_index' => true]);
            }
            return $saved;
        } finally {
            // Local persisted segment files are source-of-truth results and must
            // never be deleted after stitching. Only materialized remote copies
            // belong to this method and are safe to clean up.
            foreach ($temporaryTemps as $temp) @unlink((string)$temp);
            if ($compositeTemp !== '') @unlink($compositeTemp);
        }
    }

    private static function findGenerationResult(int $tenantId, int $taskId, string $outputKey): array
    {
        return Db::name('ed_generation_result')->where([
            'tenant_id' => $tenantId,
            'task_id' => $taskId,
            'output_key' => $outputKey,
        ])->find() ?: [];
    }

    private static function insertImageResult(
        int $tenantId,
        int $taskId,
        string $outputKey,
        string $uri,
        int $width,
        int $height,
        array $meta
    ): array {
        $values = [
            'tenant_id' => $tenantId,
            'task_id' => $taskId,
            'result_type' => 'image',
            'output_key' => $outputKey,
            'file_url' => $uri,
            'thumb_url' => '',
            'cover_status' => '',
            'cover_error' => '',
            'cover_retry_count' => 0,
            'width' => $width,
            'height' => $height,
            'duration' => 0,
            'status' => 'succeeded',
            'placeholder_meta' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'create_time' => time(),
            'update_time' => time(),
            'delete_time' => 0,
        ];
        $values['id'] = Db::name('ed_generation_result')->insertGetId($values);
        return $values;
    }

    private static function formatSavedGenerationResult(array $row): array
    {
        $meta = self::decodeArray($row['placeholder_meta'] ?? '');
        return [
            'id' => intval($row['id'] ?? 0),
            'type' => (string)($row['result_type'] ?? 'image'),
            'file_url' => FileService::getFileUrl((string)($row['file_url'] ?? '')),
            'thumb_url' => trim((string)($row['thumb_url'] ?? '')) !== '' ? FileService::getFileUrl((string)$row['thumb_url']) : '',
            'cover_status' => (string)($row['cover_status'] ?? ''),
            'cover_error' => (string)($row['cover_error'] ?? ''),
            'content_hash' => (string)($meta['content_hash'] ?? ''),
            'role' => (string)($meta['role'] ?? ''),
            'segment_code' => (string)($meta['segment_code'] ?? ''),
            'segment_name' => (string)($meta['segment_name'] ?? ''),
            'segment_index' => intval($meta['segment_index'] ?? 0),
            'segment_count' => intval($meta['segment_count'] ?? 0),
        ];
    }

    private static function mergeGenerationResultBatchAttempts(array $row, array $incomingMeta): array
    {
        if (!self::batchAttemptPublicIds($incomingMeta)) {
            return $row;
        }
        $currentMeta = self::decodeArray($row['placeholder_meta'] ?? '');
        $mergedMeta = self::mergeBatchAttemptMeta($currentMeta, $incomingMeta);
        if ($mergedMeta === $currentMeta) {
            return $row;
        }
        $encoded = json_encode($mergedMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new RuntimeException('无法合并多图任务持久化进度');
        }
        $updated = Db::name('ed_generation_result')
            ->where('id', intval($row['id'] ?? 0))
            ->where('tenant_id', intval($row['tenant_id'] ?? 0))
            ->where('task_id', intval($row['task_id'] ?? 0))
            ->update([
                'placeholder_meta' => $encoded,
                'update_time' => time(),
            ]);
        if (!$updated) {
            throw new RuntimeException('无法关联当前多图任务的已有结果');
        }
        $row['placeholder_meta'] = $encoded;
        $row['update_time'] = time();
        return $row;
    }

    private static function normalizedBatchAttemptMeta(array $meta): array
    {
        $ids = self::batchAttemptPublicIds($meta);
        if (!$ids) {
            return [];
        }
        $normalized = [
            'batch_attempt_public_id' => $ids[0],
            'batch_attempt_public_ids' => $ids,
        ];
        $index = filter_var($meta['batch_index'] ?? null, FILTER_VALIDATE_INT);
        if ($index !== false && intval($index) >= 0) {
            $normalized['batch_index'] = intval($index);
            $normalized['batch_attempt_indexes'] = [$ids[0] => intval($index)];
        }
        return $normalized;
    }

    private static function mergeBatchAttemptMeta(array $existingMeta, array $incomingMeta): array
    {
        $existingIds = self::batchAttemptPublicIds($existingMeta);
        $ids = array_values(array_unique(array_merge($existingIds, self::batchAttemptPublicIds($incomingMeta))));
        if (!$ids) {
            return $existingMeta;
        }
        // Keep the legacy scalar for old readers while the array records every
        // attempt that safely reused this content-identical result. All other
        // metadata (including detail-page roles and segment fields) is retained.
        $existingMeta['batch_attempt_public_id'] = $existingIds[0] ?? $ids[0];
        $existingMeta['batch_attempt_public_ids'] = $ids;
        $indexes = self::batchAttemptIndexes($existingMeta);
        foreach (self::batchAttemptIndexes($incomingMeta) as $attemptPublicId => $batchIndex) {
            if (isset($indexes[$attemptPublicId]) && $indexes[$attemptPublicId] !== $batchIndex) {
                throw new RuntimeException('同一多图执行结果不能绑定两个批次序号');
            }
            $indexes[$attemptPublicId] = $batchIndex;
        }
        if ($indexes) {
            $existingMeta['batch_attempt_indexes'] = $indexes;
            $primaryId = (string)$existingMeta['batch_attempt_public_id'];
            if (isset($indexes[$primaryId])) {
                $existingMeta['batch_index'] = $indexes[$primaryId];
            }
        }
        return $existingMeta;
    }

    /** @return array<string,int> */
    private static function batchAttemptIndexes(array $meta): array
    {
        $indexes = [];
        $multiple = $meta['batch_attempt_indexes'] ?? [];
        if (is_array($multiple)) {
            foreach ($multiple as $attemptPublicId => $batchIndex) {
                $attemptPublicId = trim((string)$attemptPublicId);
                $validated = filter_var($batchIndex, FILTER_VALIDATE_INT);
                if ($attemptPublicId !== '' && strlen($attemptPublicId) <= 128 && $validated !== false && intval($validated) >= 0) {
                    $indexes[$attemptPublicId] = intval($validated);
                }
            }
        }
        $legacyIndex = filter_var($meta['batch_index'] ?? null, FILTER_VALIDATE_INT);
        $legacyId = trim((string)($meta['batch_attempt_public_id'] ?? ''));
        if ($legacyId !== '' && $legacyIndex !== false && intval($legacyIndex) >= 0 && !isset($indexes[$legacyId])) {
            $indexes[$legacyId] = intval($legacyIndex);
        }
        return $indexes;
    }

    private static function batchAttemptPublicIds(array $meta): array
    {
        $values = [];
        $legacy = $meta['batch_attempt_public_id'] ?? '';
        if (is_string($legacy) || is_numeric($legacy)) {
            $values[] = (string)$legacy;
        }
        $multiple = $meta['batch_attempt_public_ids'] ?? [];
        if (is_array($multiple)) {
            foreach ($multiple as $value) {
                if (is_string($value) || is_numeric($value)) {
                    $values[] = (string)$value;
                }
            }
        }
        $ids = [];
        foreach ($values as $value) {
            $value = trim($value);
            if ($value !== '' && strlen($value) <= 128 && !in_array($value, $ids, true)) {
                $ids[] = $value;
            }
        }
        return $ids;
    }

    private static function enqueuePersistenceCompensation(
        int $tenantId,
        string $fileUri,
        string $thumbUri,
        \Throwable $persistenceError
    ): void {
        $objects = array_values(array_unique(array_filter([$fileUri, $thumbUri], static fn(string $uri): bool => $uri !== '')));
        if (!$objects) {
            return;
        }
        try {
            $queued = StorageCleanupService::enqueueGenerationResults($tenantId, [[
                'file_url' => $fileUri,
                'thumb_url' => $thumbUri,
            ]]);
            if ($queued < count($objects)) {
                throw new RuntimeException('存储清理队列未完整接收已上传对象');
            }
        } catch (\Throwable $cleanupError) {
            throw new RuntimeException(
                '结果落库失败，且已上传对象无法登记延迟清理补偿：' . $cleanupError->getMessage(),
                0,
                $persistenceError
            );
        }
    }

    private static function findGenerationResultByContentHash(
        int $tenantId,
        int $taskId,
        string $type,
        string $contentHash
    ): array {
        $rows = Db::name('ed_generation_result')
            ->where('tenant_id', $tenantId)
            ->where('task_id', $taskId)
            ->where('result_type', $type)
            ->where('status', 'succeeded')
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $meta = self::decodeArray($row['placeholder_meta'] ?? '');
            if (hash_equals((string)($meta['content_hash'] ?? ''), $contentHash)) return $row;
        }
        return [];
    }

    private static function persistAnalysis(array $task, array $normalized): array
    {
        $output = (array)($normalized['outputs'][0] ?? []);
        $data = is_array($output['data'] ?? null) ? $output['data'] : [];
        $text = trim((string)($output['text'] ?? ''));
        [$rule, $dimensions, $ruleMeta] = self::analysisRuleConfig($task);
        $report = AnalysisResultNormalizerService::normalize($data, $rule, $dimensions, $text);
        $report['score_meta'] = array_merge((array)($report['score_meta'] ?? []), $ruleMeta);
        $where = ['tenant_id' => intval($task['tenant_id']), 'task_id' => intval($task['id'])];
        $values = [
            'total_score' => floatval($report['total_score'] ?? 0),
            'dimension_scores' => self::analysisText($report['dimension_scores'] ?? []),
            'structure_summary' => self::analysisText($report['structure_summary'] ?? []),
            'optimization_advice' => self::analysisText($report['optimization_advice'] ?? []),
            'clone_prompt' => self::analysisText($report['clone_prompt'] ?? ''),
            'negative_prompt' => self::analysisText($report['negative_prompt'] ?? ''),
            'risk_summary' => self::analysisText($report['risk_summary'] ?? []),
            'raw_result' => json_encode([
                'output' => $data ?: $text,
                'normalization' => $report['score_meta'] ?? [],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'update_time' => time(),
        ];
        $exists = Db::name('ed_analysis_result')->where($where)->find();
        $exists ? Db::name('ed_analysis_result')->where('id', intval($exists['id']))->update($values) : Db::name('ed_analysis_result')->insert(array_merge($where, $values, ['create_time' => time(), 'delete_time' => 0]));
        return [$values];
    }

    private static function analysisRuleConfig(array $task): array
    {
        $snapshot = self::decodeArray($task['execution_snapshot'] ?? '');
        $snapshotConfig = is_array($snapshot['analysis_rule'] ?? null) ? $snapshot['analysis_rule'] : [];
        $snapshotRule = is_array($snapshotConfig['rule'] ?? null) ? $snapshotConfig['rule'] : [];
        $snapshotDimensions = is_array($snapshotConfig['dimensions'] ?? null)
            ? array_values(array_filter($snapshotConfig['dimensions'], 'is_array'))
            : [];
        if (trim((string)($snapshotRule['code'] ?? '')) !== '' && $snapshotDimensions) {
            return [$snapshotRule, $snapshotDimensions, [
                'rule_snapshot_source' => 'execution_snapshot',
                'rule_snapshot_hash' => trim((string)($snapshotConfig['hash'] ?? '')),
                'rule_resolved_at' => trim((string)($snapshotConfig['resolved_at'] ?? $snapshot['resolved_at'] ?? '')),
            ]];
        }

        $tenantId = intval($task['tenant_id'] ?? 0);
        $request = self::decodeArray($task['request_payload'] ?? '');
        $ruleCode = trim((string)($task['score_rule_code'] ?? $request['score_rule_code'] ?? 'default_ecommerce_page_score'));
        $rule = Db::name('ed_score_rule')
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->where('code', $ruleCode)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->find();
        if (!$rule) {
            throw new RuntimeException('评分规则不存在或已停用：' . $ruleCode);
        }

        $rows = Db::name('ed_score_dimension')
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->where('rule_code', $ruleCode)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'sort' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $dimensions = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '' && !isset($dimensions[$code])) {
                $dimensions[$code] = $row;
            }
        }
        if (!$dimensions) {
            throw new RuntimeException('评分规则尚未配置可用维度：' . $ruleCode);
        }
        return [$rule, array_values($dimensions), [
            'rule_snapshot_source' => 'current_config_fallback',
            'rule_snapshot_hash' => '',
            'rule_resolved_at' => '',
        ]];
    }

    private static function analysisText($value): string
    {
        if (is_array($value) || is_object($value)) {
            return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return trim((string)$value);
    }

    private static function decodeArray($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function materialize(array $output, string $type): string
    {
        if (!empty($output['base64'])) {
            if ($type !== 'image') {
                throw new RuntimeException('暂不接受 Base64 视频结果，请让供应商返回可校验的公网文件地址');
            }
            $raw = base64_decode(preg_replace('#^data:[^;]+;base64,#', '', (string)$output['base64']), true);
            if ($raw === false || strlen($raw) > 25 * 1024 * 1024) throw new RuntimeException('图片 Base64 无效或超过25MB');
            $imageInfo = @getimagesizefromstring($raw);
            $imageMime = strtolower((string)($imageInfo['mime'] ?? ''));
            $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
            if (!$imageInfo || !isset($extensions[$imageMime])) {
                throw new RuntimeException('图片 Base64 内容不是受支持的 JPEG、PNG、WebP 或 GIF 图片');
            }
            self::assertSafeImageDimensions($imageInfo, '图片 Base64 尺寸超过安全上限');
            $base = tempnam(sys_get_temp_dir(), 'ecom_result_');
            if ($base === false) throw new RuntimeException('无法创建结果临时文件');
            $path = $base . '.' . $extensions[$imageMime];
            if (!@rename($base, $path)) {
                @unlink($base);
                throw new RuntimeException('无法准备图片结果临时文件');
            }
            if (file_put_contents($path, $raw) !== strlen($raw)) {
                @unlink($path);
                throw new RuntimeException('图片 Base64 写入临时文件失败');
            }
            return $path;
        }
        $url = trim((string)($output['url'] ?? ''));
        if ($url === '') throw new RuntimeException('供应商结果地址为空');
        $target = OutboundUrlGuard::inspect($url, '供应商结果', true);
        $limit = $type === 'video' ? 500 * 1024 * 1024 : 25 * 1024 * 1024;
        $base = tempnam(sys_get_temp_dir(), 'ecom_result_');
        if ($base === false) throw new RuntimeException('无法创建结果临时文件');
        $path = $base . ($type === 'video' ? '.mp4' : '.jpg');
        if (!@rename($base, $path)) {
            @unlink($base);
            throw new RuntimeException('无法准备供应商结果临时文件');
        }
        $fp = fopen($path, 'wb');
        if ($fp === false) {
            @unlink($path);
            throw new RuntimeException('无法写入供应商结果临时文件');
        }
        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fp);
            @unlink($path);
            throw new RuntimeException('无法初始化供应商结果下载');
        }
        $written = 0;
        $curlOptions = [CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 300, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_RESOLVE => [$target['resolve']], CURLOPT_PROXY => '', CURLOPT_NOPROXY => '*', CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use ($fp, $limit, &$written) { $written += strlen($chunk); if ($written > $limit) return 0; return fwrite($fp, $chunk); }];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_PROTOCOLS] = defined('CURLPROTO_HTTP') ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = defined('CURLPROTO_HTTP') ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS;
        }
        try {
            curl_setopt_array($ch, $curlOptions);
            $ok = curl_exec($ch);
            $http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            $mime = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            $error = curl_error($ch);
            $curlError = curl_errno($ch);
        } finally {
            curl_close($ch);
            fclose($fp);
        }
        if ($ok === false && $curlError === 60 && ($target['scheme'] ?? '') === 'https'
            && stripos((string)(curl_version()['ssl_version'] ?? ''), 'NSS/') !== false
            && stripos($error, 'key usage') !== false) {
            try {
                [$http, $mime] = self::downloadNssResultWithOpenSsl($url, $target, $path, $limit);
                $ok = true;
                $error = '';
            } catch (\Throwable $e) {
                $ok = false;
                $error = $e->getMessage();
            }
        }
        $validMime = $type === 'video' ? str_starts_with($mime, 'video/') || $mime === 'application/octet-stream' : str_starts_with($mime, 'image/') || $mime === 'application/octet-stream';
        if (!$ok || $http < 200 || $http >= 300 || !$validMime || !is_file($path) || filesize($path) < 1024) { @unlink($path); throw new RuntimeException('下载供应商结果失败：' . ($error ?: 'HTTP ' . $http . ' / ' . $mime)); }
        if ($type === 'image') {
            $imageInfo = @getimagesize($path);
            $imageMime = strtolower((string)($imageInfo['mime'] ?? ''));
            if (!$imageInfo || !in_array($imageMime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
                @unlink($path);
                throw new RuntimeException('供应商结果内容不是受支持的图片格式');
            }
            try {
                self::assertSafeImageDimensions($imageInfo, '供应商结果图片尺寸超过安全上限');
            } catch (RuntimeException $e) {
                @unlink($path);
                throw $e;
            }
        }
        return $path;
    }

    /** NSS RSA key-usage compatibility; retain peer verification and DNS pinning. */
    private static function downloadNssResultWithOpenSsl(string $url, array $target, string $path, int $limit): array
    {
        if (!extension_loaded('openssl') || !filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new RuntimeException('OpenSSL 下载需要 openssl 扩展和 allow_url_fopen');
        }
        if (($target['scheme'] ?? '') !== 'https' || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw new RuntimeException('OpenSSL 结果下载地址无效');
        }
        $parts = parse_url($url);
        $suffix = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $host = (string)$target['host'];
        $port = intval($target['port']);
        $hostHeader = (str_contains($host, ':') ? '[' . $host . ']' : $host) . ($port === 443 ? '' : ':' . $port);
        $ssl = [
            'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
            'peer_name' => $host, 'SNI_enabled' => true, 'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
                | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') && OPENSSL_VERSION_NUMBER >= 0x10101000 ? constant('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') : 0),
        ];
        $ca = trim((string)(ini_get('openssl.cafile') ?: ini_get('curl.cainfo')));
        if ($ca !== '') $ssl['cafile'] = $ca;
        $capath = trim((string)ini_get('openssl.capath'));
        if ($capath !== '') $ssl['capath'] = $capath;
        $context = stream_context_create([
            'ssl' => $ssl,
            'http' => [
                'method' => 'GET', 'follow_location' => 0, 'max_redirects' => 0,
                'ignore_errors' => true, 'protocol_version' => 1.1, 'timeout' => 15,
                'header' => ['Host: ' . $hostHeader, 'Connection: close', 'Accept: */*'],
            ],
        ]);
        $stream = false;
        $destination = false;
        $deadline = microtime(true) + 300;
        try {
            foreach (array_slice((array)$target['addresses'], 0, 8) as $ip) {
                $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
                $stream = @fopen('https://' . $address . ':' . $port . $suffix, 'rb', false, $context);
                if (is_resource($stream)) break;
            }
            if (!is_resource($stream)) throw new RuntimeException('OpenSSL 结果连接或证书校验失败');
            $http = 0;
            $mime = '';
            $expectedLength = null;
            foreach ((array)(stream_get_meta_data($stream)['wrapper_data'] ?? []) as $header) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $header, $match)) {
                    $http = intval($match[1]);
                    $mime = '';
                    $expectedLength = null;
                } elseif (stripos($header, 'Content-Type:') === 0) {
                    $mime = strtolower(trim(explode(';', substr($header, 13), 2)[0]));
                } elseif (stripos($header, 'Content-Length:') === 0) {
                    $length = trim(substr($header, 15));
                    if (!ctype_digit($length) || (float)$length > $limit) throw new RuntimeException('供应商结果文件超过大小限制或长度无效');
                    if ($expectedLength !== null && $expectedLength !== (int)$length) throw new RuntimeException('供应商结果长度不一致');
                    $expectedLength = (int)$length;
                }
            }
            if ($http < 200 || $http >= 300) throw new RuntimeException('OpenSSL 下载返回 HTTP ' . $http);
            $destination = fopen($path, 'wb');
            if (!is_resource($destination)) throw new RuntimeException('OpenSSL 下载无法写入结果临时文件');
            $written = 0;
            while (!feof($stream)) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) throw new RuntimeException('OpenSSL 下载超时');
                stream_set_timeout($stream, max(1, (int)ceil(min(15, $remaining))));
                $chunk = fread($stream, min(65536, $limit - $written + 1));
                if ($chunk === false || stream_get_meta_data($stream)['timed_out']) throw new RuntimeException('OpenSSL 下载中断或超时');
                if ($chunk === '') continue;
                $written += strlen($chunk);
                if ($written > $limit) throw new RuntimeException('供应商结果文件超过大小限制');
                if (fwrite($destination, $chunk) !== strlen($chunk)) throw new RuntimeException('供应商结果文件写入不完整');
            }
            if ($expectedLength !== null && $written !== $expectedLength) throw new RuntimeException('供应商结果下载不完整');
            return [$http, $mime];
        } finally {
            if (is_resource($stream)) fclose($stream);
            if (is_resource($destination)) fclose($destination);
        }
    }

    /** @return array{0:int,1:int} */
    private static function assertSafeImageDimensions($info, string $message): array
    {
        $width = intval(is_array($info) ? ($info[0] ?? 0) : 0);
        $height = intval(is_array($info) ? ($info[1] ?? 0) : 0);
        if ($width < 1
            || $height < 1
            || $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || $width > intdiv(self::MAX_IMAGE_PIXELS, $height)) {
            throw new RuntimeException($message);
        }
        return [$width, $height];
    }

    private static function uploadLocal(string $path, string $saveDir, string $fallbackExt, string $desiredName = ''): string
    {
        $fallbackHash = is_file($path) ? hash_file('sha256', $path) : '';
        // 与框架上传服务保持同一目录规则；站点选择租户自有存储时，配置和目录都会自动切换。
        $saveDir = StorageConfigService::formatTenantUploadDir($saveDir);
        $driver = new StorageDriver(StorageConfigService::getUploadConfig());
        $driver->setUploadFileByReal($path, $desiredName);
        if (!$driver->upload($saveDir)) throw new RuntimeException('结果上传失败：' . $driver->getError());
        $name = str_replace('\\', '/', (string)$driver->getFileName());
        if ($name === '') $name = $fallbackHash . '.' . $fallbackExt;
        return trim($saveDir, '/') . '/' . $name;
    }

    private static function tenantInfo(int $tenantId): array
    {
        $tenant = Db::name('tenant')->where('id', $tenantId)->find() ?: [];
        return ['id' => $tenantId, 'sn' => preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($tenant['sn'] ?? $tenantId)) ?: (string)$tenantId];
    }

    private static function bindTenantContext(array $tenant): void
    {
        request()->tenantId = intval($tenant['id']);
        request()->tenantSn = (string)$tenant['sn'];
    }

    private static function resultDir(array $tenant): string { return StorageConfigService::formatTenantUploadDir('uploads/ecom_design/' . date('Ym') . '/results'); }
    private static function coverDir(array $tenant): string { return StorageConfigService::formatTenantUploadDir('uploads/ecom_design/' . date('Ym') . '/video-covers'); }

    private static function assertHeartbeat(?callable $heartbeat): void
    {
        if ($heartbeat !== null && $heartbeat() !== true) {
            throw new RuntimeException('结果持久化租约已失效，停止继续下载或上传');
        }
    }

    private static function localPublicPath(string $uri): string
    {
        if ($uri === '' || preg_match('#^https?://#i', $uri)) return '';
        $root = rtrim((string)public_path(), DIRECTORY_SEPARATOR);
        $path = $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($uri, '/\\'));
        return str_starts_with(realpath(dirname($path)) ?: '', realpath($root) ?: $root) ? $path : '';
    }
}
