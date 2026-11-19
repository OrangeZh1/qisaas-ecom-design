<?php
namespace app\ecom_design\service;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use app\common\service\StorageConfigService;
use app\common\service\storage\Driver as StorageDriver;
use RuntimeException;
use think\facade\Db;

/** Copies an owned successful generation result into the controlled source library. */
class GenerationResultAssetService
{
    private const MAX_SOURCE_BYTES = 10 * 1024 * 1024;
    private const MAX_IMAGE_DIMENSION = 8192;
    private const MAX_IMAGE_PIXELS = 16_000_000;
    private const IMAGE_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    public static function copyOwnedImage(int $tenantId, int $userId, int $resultId): array
    {
        if ($tenantId <= 0 || $userId <= 0 || $resultId <= 0) throw new RuntimeException('请选择要复用的作品');
        $row = Db::name('ed_generation_result')->alias('results')
            ->join('ed_generation_task tasks', 'tasks.id = results.task_id AND tasks.tenant_id = results.tenant_id')
            ->where('results.tenant_id', $tenantId)
            ->where('results.id', $resultId)
            ->where('results.delete_time', 0)
            ->where('results.status', 'succeeded')
            ->where('tasks.user_id', $userId)
            ->where('tasks.delete_time', 0)
            ->whereIn('tasks.status', ['success', 'succeeded', 'completed'])
            ->where('results.result_type', 'image')
            ->field('results.id,results.file_url,results.width,results.height,tasks.task_no')
            ->find() ?: [];
        if (!$row) throw new RuntimeException('作品不存在、尚未完成或无权复用');

        $saveDir = StorageConfigService::formatTenantUploadDir('uploads/ecom_design/sources') . '/reused';
        $fileStem = 'result-' . substr(hash('sha256', $tenantId . '|' . $userId . '|' . $resultId), 0, 40);
        $existing = self::existingAsset($tenantId, $userId, $resultId, $saveDir, $fileStem, $row);
        if ($existing) return $existing;

        $sourceUri = trim((string)($row['file_url'] ?? ''));
        $path = (string)(parse_url($sourceUri, PHP_URL_PATH) ?: $sourceUri);
        $storage = StorageConfigService::getUploadConfig();
        $driver = new StorageDriver($storage);
        $temporaryPath = '';
        $destinationUri = '';
        $stored = false;
        $uploadGuard = '';
        try {
            if (strtolower((string)($storage['default'] ?? 'local')) === 'local') {
                $publicRoot = realpath((string)public_path());
                if ($publicRoot === false) throw new RuntimeException('本地素材目录不可用');
                $sourcePath = realpath($publicRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/')));
                $rootPrefix = rtrim($publicRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                if ($sourcePath === false || !str_starts_with($sourcePath, $rootPrefix) || !is_file($sourcePath)) {
                    throw new RuntimeException('作品原文件不存在，无法复用');
                }
            } else {
                $sourceUrl = FileService::getFileUrl($sourceUri);
                $temporaryPath = self::downloadOwnedImage($sourceUrl);
                $sourcePath = $temporaryPath;
            }

            // 历史供应商图片可能以统一 .jpg 临时名上传，但真实内容是 PNG/WebP/GIF。
            // 以实际字节决定新素材后缀，既避免误判，也不因放宽后缀而接受伪造文件。
            $image = self::inspectImageFile($sourcePath);
            $extension = (string)$image['extension'];
            $uploadGuard = SourceAssetGuard::acquireDirectUploadGuard($tenantId, $userId, intval($image['bytes']));
            $existing = self::existingAsset($tenantId, $userId, $resultId, $saveDir, $fileStem, $row);
            if ($existing) return $existing;
            $fileName = $fileStem . '.' . $extension;
            $destinationUri = trim($saveDir, '/') . '/' . $fileName;
            $driver->setUploadFileByReal($sourcePath, $fileName);
            if (!$driver->upload($saveDir)) {
                throw new RuntimeException($driver->getError() ?: '作品复制到素材库失败');
            }
            $stored = true;

            $displayName = 'AI作品-' . trim((string)($row['task_no'] ?? $resultId)) . '.' . $extension;
            $fileId = Db::name('tenant_file')->insertGetId([
                'tenant_id' => $tenantId,
                'cid' => 0,
                'source_id' => $userId,
                'source' => FileEnum::SOURCE_USER,
                'type' => FileEnum::IMAGE_TYPE,
                'name' => mb_substr($displayName, 0, 128),
                'uri' => $destinationUri,
                'create_time' => time(),
                'update_time' => time(),
                'delete_time' => null,
            ]);
            if (intval($fileId) <= 0) throw new RuntimeException('复用素材记录保存失败');
            return [
                'id' => intval($fileId),
                'result_id' => $resultId,
                'cid' => 0,
                'type' => FileEnum::IMAGE_TYPE,
                'name' => mb_substr($displayName, 0, 128),
                'uri' => FileService::getFileUrl($destinationUri),
                'url' => $destinationUri,
                'width' => intval($image['width']),
                'height' => intval($image['height']),
            ];
        } catch (\Throwable $e) {
            if ($stored && $destinationUri !== '') $driver->delete($destinationUri);
            throw $e;
        } finally {
            SourceAssetGuard::releaseDirectUploadGuard($uploadGuard);
            if ($temporaryPath !== '') @unlink($temporaryPath);
        }
    }

    /** @return array{extension:string,width:int,height:int,bytes:int} */
    private static function inspectImageFile(string $path): array
    {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;
        if ($size === false || $size <= 0 || $size > self::MAX_SOURCE_BYTES) {
            throw new RuntimeException('作品图片文件无效或超过 10MB，无法复用');
        }
        $info = @getimagesize($path);
        $mime = strtolower(trim((string)($info['mime'] ?? '')));
        if (!$info || !isset(self::IMAGE_EXTENSIONS[$mime])) {
            throw new RuntimeException('作品不是可复用的 JPEG、PNG、WebP 或 GIF 图片');
        }
        $width = intval($info[0] ?? 0);
        $height = intval($info[1] ?? 0);
        if ($width < 1
            || $height < 1
            || $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || $width > intdiv(self::MAX_IMAGE_PIXELS, $height)) {
            throw new RuntimeException('作品图片尺寸超过素材安全上限，无法复用');
        }
        return [
            'extension' => self::IMAGE_EXTENSIONS[$mime],
            'width' => $width,
            'height' => $height,
            'bytes' => intval($size),
        ];
    }

    private static function existingAsset(
        int $tenantId,
        int $userId,
        int $resultId,
        string $saveDir,
        string $fileStem,
        array $result
    ): array {
        $uris = array_map(
            static fn(string $extension): string => trim($saveDir, '/') . '/' . $fileStem . '.' . $extension,
            array_values(array_unique(self::IMAGE_EXTENSIONS))
        );
        $file = Db::name('tenant_file')
            ->where([
                'tenant_id' => $tenantId,
                'source_id' => $userId,
                'source' => FileEnum::SOURCE_USER,
                'type' => FileEnum::IMAGE_TYPE,
            ])
            ->whereIn('uri', $uris)
            ->where(static function ($query): void {
                $query->whereNull('delete_time')->whereOr('delete_time', 0);
            })
            ->order('id', 'desc')
            ->find();
        if (!$file) return [];
        $uri = (string)($file['uri'] ?? '');
        return [
            'id' => intval($file['id'] ?? 0),
            'result_id' => $resultId,
            'cid' => intval($file['cid'] ?? 0),
            'type' => FileEnum::IMAGE_TYPE,
            'name' => (string)($file['name'] ?? ''),
            'uri' => FileService::getFileUrl($uri),
            'url' => $uri,
            'width' => intval($result['width'] ?? 0),
            'height' => intval($result['height'] ?? 0),
            'idempotent' => true,
        ];
    }

    private static function downloadOwnedImage(string $url): string
    {
        if (!preg_match('#^https?://#i', $url)) {
            throw new RuntimeException('作品存储地址无法安全读取');
        }
        $target = OutboundUrlGuard::inspect($url, '作品存储', true);
        $path = tempnam(sys_get_temp_dir(), 'ecom_reuse_');
        if ($path === false) throw new RuntimeException('无法创建作品复用临时文件');
        $fp = fopen($path, 'wb');
        if ($fp === false) {
            @unlink($path);
            throw new RuntimeException('无法写入作品复用临时文件');
        }
        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fp);
            @unlink($path);
            throw new RuntimeException('无法读取作品原文件');
        }
        $written = 0;
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$target['resolve']],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($fp, &$written): int {
                $written += strlen($chunk);
                if ($written > self::MAX_SOURCE_BYTES) return 0;
                $saved = fwrite($fp, $chunk);
                return $saved === false ? 0 : $saved;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = defined('CURLPROTO_HTTP') ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = defined('CURLPROTO_HTTP') ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS;
        }
        try {
            curl_setopt_array($ch, $options);
            $ok = curl_exec($ch);
            $status = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            $error = curl_error($ch);
        } finally {
            curl_close($ch);
            fclose($fp);
        }
        if (!$ok || $status < 200 || $status >= 300 || $written <= 0 || $written > self::MAX_SOURCE_BYTES) {
            @unlink($path);
            throw new RuntimeException('作品原文件读取失败：' . ($error ?: 'HTTP ' . $status));
        }
        return $path;
    }
}
