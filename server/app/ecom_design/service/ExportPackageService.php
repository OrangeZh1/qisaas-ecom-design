<?php
namespace app\ecom_design\service;

use app\common\service\FileService;
use app\common\service\StorageConfigService;
use app\common\service\storage\Driver as StorageDriver;
use RuntimeException;
use think\facade\Db;
use Throwable;
use ZipArchive;

class ExportPackageService
{
    public const MIN_ITEMS = 2;
    public const MAX_ITEMS = 100;
    public const EXPIRE_SECONDS = 604800;

    private const LOCK_SECONDS = 1200;
    private const MAX_ATTEMPTS = 3;
    private const MAX_ITEM_BYTES = 536870912;
    private const MAX_TOTAL_BYTES = 2147483648;
    private const ROOT_DIR = 'ecom_design/export-packages/';

    public static function runOnce(): array
    {
        $now = time();
        $interrupted = Db::name('ed_export_record')
            ->where('delete_time', 0)
            ->where('status', 'packing')
            ->where('locked_until', '<=', $now)
            ->where('attempt_count', '>=', self::MAX_ATTEMPTS)
            ->field('id,tenant_id,user_id,name')
            ->select()
            ->toArray();
        Db::name('ed_export_record')
            ->where('delete_time', 0)
            ->where('status', 'packing')
            ->where('locked_until', '<=', $now)
            ->where('attempt_count', '>=', self::MAX_ATTEMPTS)
            ->update([
                'status' => 'failed',
                'error' => '打包 Worker 多次中断，请重新打包',
                'lock_token' => '',
                'locked_until' => 0,
                'finish_time' => $now,
                'update_time' => $now,
            ]);
        foreach ($interrupted as $record) {
            $failed = Db::name('ed_export_record')
                ->where('id', intval($record['id']))
                ->where('status', 'failed')
                ->where('finish_time', $now)
                ->count();
            if ($failed) {
                NotificationService::notifyExport($record, 'failed');
            }
        }

        $candidate = Db::name('ed_export_record')
            ->where('delete_time', 0)
            ->whereIn('status', ['queued', 'packing'])
            ->where('locked_until', '<=', $now)
            ->where('attempt_count', '<', self::MAX_ATTEMPTS)
            ->field('id,attempt_count')
            ->order('create_time', 'asc')
            ->order('id', 'asc')
            ->find();

        if (!$candidate) {
            return ['selected' => 0, 'claimed' => 0, 'processed' => 0, 'failed' => 0];
        }

        $token = bin2hex(random_bytes(16));
        $claimed = Db::name('ed_export_record')
            ->where('id', intval($candidate['id']))
            ->where('delete_time', 0)
            ->whereIn('status', ['queued', 'packing'])
            ->where('locked_until', '<=', $now)
            ->where('attempt_count', intval($candidate['attempt_count']))
            ->update([
                'status' => 'packing',
                'progress' => 5,
                'error' => '',
                'attempt_count' => intval($candidate['attempt_count']) + 1,
                'lock_token' => $token,
                'locked_until' => $now + self::LOCK_SECONDS,
                'update_time' => $now,
            ]);

        if (!$claimed) {
            return ['selected' => 1, 'claimed' => 0, 'processed' => 0, 'failed' => 0];
        }

        $record = Db::name('ed_export_record')
            ->where('id', intval($candidate['id']))
            ->where('lock_token', $token)
            ->find();
        if (!$record) {
            return ['selected' => 1, 'claimed' => 1, 'processed' => 0, 'failed' => 0];
        }

        try {
            self::buildPackage($record, $token);
            return [
                'selected' => 1,
                'claimed' => 1,
                'processed' => 1,
                'failed' => 0,
                'record_id' => intval($record['id']),
            ];
        } catch (Throwable $e) {
            $failed = Db::name('ed_export_record')
                ->where('id', intval($record['id']))
                ->where('delete_time', 0)
                ->where('status', 'packing')
                ->where('lock_token', $token)
                ->update([
                    'status' => 'failed',
                    'error' => substr($e->getMessage(), 0, 512),
                    'lock_token' => '',
                    'locked_until' => 0,
                    'finish_time' => time(),
                    'update_time' => time(),
                ]);
            if ($failed) {
                NotificationService::notifyExport($record, 'failed');
            }
            return [
                'selected' => 1,
                'claimed' => 1,
                'processed' => 0,
                'failed' => 1,
                'record_id' => intval($record['id']),
                'error' => substr($e->getMessage(), 0, 512),
            ];
        }
    }

    public static function resolvePackagePath(string $relativePath): string
    {
        $relativePath = self::normalizeRelativePath($relativePath);
        if ($relativePath === '') {
            return '';
        }
        $publicPath = self::localPublicPath($relativePath);
        if ($publicPath !== '') {
            return $publicPath;
        }
        $root = self::ensureRoot();
        $path = $root . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (!is_file($path)) {
            return '';
        }
        $realRoot = realpath($root);
        $realPath = realpath($path);
        if ($realRoot === false || $realPath === false || !self::pathWithin($realPath, $realRoot)) {
            return '';
        }
        return $realPath;
    }

    public static function deletePackageFile(string $relativePath): bool
    {
        if (trim($relativePath) === '') {
            return true;
        }
        $path = self::resolvePackagePath($relativePath);
        if ($path !== '') {
            return @unlink($path);
        }
        $relativePath = self::storagePackagePath($relativePath);
        if ($relativePath === '') {
            return true;
        }
        try {
            $driver = new StorageDriver(StorageConfigService::getUploadConfig());
            return (bool)$driver->delete($relativePath);
        } catch (Throwable) {
            return false;
        }
    }

    private static function buildPackage(array $record, string $token): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('服务器未启用 ZipArchive，无法生成导出包');
        }

        $resultIds = self::decodeResultIds($record['result_ids'] ?? '');
        if (count($resultIds) < self::MIN_ITEMS || count($resultIds) > self::MAX_ITEMS) {
            throw new RuntimeException('导出结果数量必须在 2 到 100 个之间');
        }

        $tenantId = intval($record['tenant_id']);
        $userId = intval($record['user_id']);
        $results = self::loadOwnedResults($tenantId, $userId, $resultIds);
        self::bindTenant($tenantId);

        $root = self::ensureRoot();
        $safeExportNo = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$record['export_no']) ?: 'export';
        $relativePath = $tenantId . '/' . $userId . '/' . date('Ym') . '/'
            . $safeExportNo . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.zip';
        $absolutePath = self::newPackagePath($relativePath);
        $partialPath = $absolutePath . '.part-' . substr($token, 0, 12);
        $tempDir = $root . '_tmp' . DIRECTORY_SEPARATOR . intval($record['id']) . '-' . substr($token, 0, 12) . DIRECTORY_SEPARATOR;
        if (!is_dir($tempDir) && !mkdir($tempDir, 0755, true) && !is_dir($tempDir)) {
            throw new RuntimeException('创建导出临时目录失败');
        }

        $zip = new ZipArchive();
        $opened = false;
        $temporarySources = [];
        try {
            $openResult = $zip->open($partialPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($openResult !== true) {
                throw new RuntimeException('创建 ZIP 文件失败，错误码：' . intval($openResult));
            }
            $opened = true;
            $totalBytes = 0;
            $count = count($results);
            foreach ($results as $index => $result) {
                self::heartbeat(intval($record['id']), $token, max(5, min(90, 10 + intval(($index / $count) * 80))));
                $source = self::materializeResult($result, $tempDir);
                if ($source['temporary']) {
                    $temporarySources[] = $source['path'];
                }
                $totalBytes += intval($source['size']);
                if ($totalBytes > self::MAX_TOTAL_BYTES) {
                    throw new RuntimeException('导出源文件总量超过 2GB 限制');
                }
                $entryName = sprintf('%03d-result-%d.%s', $index + 1, intval($result['id']), $source['extension']);
                if (!$zip->addFile($source['path'], $entryName)) {
                    throw new RuntimeException('写入 ZIP 失败：' . $entryName);
                }
            }
            if (!$zip->close()) {
                throw new RuntimeException('完成 ZIP 写入失败');
            }
            $opened = false;

            $archiveSize = is_file($partialPath) ? intval(filesize($partialPath)) : 0;
            if ($archiveSize <= 0 || $archiveSize > self::MAX_TOTAL_BYTES) {
                throw new RuntimeException('ZIP 文件大小无效或超过 2GB 限制');
            }
            if (!@rename($partialPath, $absolutePath)) {
                throw new RuntimeException('导出包从临时文件转为可下载文件失败');
            }

            $storedPath = self::uploadPackage($absolutePath, $userId, basename($relativePath));
            @unlink($absolutePath);

            $downloadName = self::downloadName((string)($record['name'] ?? ''));
            $updated = Db::name('ed_export_record')
                ->where('id', intval($record['id']))
                ->where('delete_time', 0)
                ->where('status', 'packing')
                ->where('lock_token', $token)
                ->update([
                    'file_path' => $storedPath,
                    'file_name' => $downloadName,
                    'file_size' => $archiveSize,
                    'status' => 'ready',
                    'progress' => 100,
                    'error' => '',
                    'expire_time' => time() + self::EXPIRE_SECONDS,
                    'lock_token' => '',
                    'locked_until' => 0,
                    'finish_time' => time(),
                    'update_time' => time(),
                ]);
            if (!$updated) {
                self::deletePackageFile($storedPath);
                throw new RuntimeException('导出任务已取消或被删除');
            }
            NotificationService::notifyExport($record, 'succeeded');

            $oldPath = trim((string)($record['file_path'] ?? ''));
            if ($oldPath !== '' && $oldPath !== $storedPath) {
                self::deletePackageFile($oldPath);
            }
        } finally {
            if ($opened) {
                $zip->close();
            }
            if (is_file($partialPath)) {
                @unlink($partialPath);
            }
            if (is_file($absolutePath)) {
                @unlink($absolutePath);
            }
            foreach ($temporarySources as $temporarySource) {
                if (is_file($temporarySource)) {
                    @unlink($temporarySource);
                }
            }
            self::removeTempDir($tempDir);
        }
    }

    private static function loadOwnedResults(int $tenantId, int $userId, array $resultIds): array
    {
        $rows = Db::name('ed_generation_result')->alias('r')
            ->join('ed_generation_task t', 't.id = r.task_id AND t.tenant_id = r.tenant_id')
            ->where('r.tenant_id', $tenantId)
            ->where('t.user_id', $userId)
            ->where('r.delete_time', 0)
            ->where('t.delete_time', 0)
            ->whereIn('r.id', $resultIds)
            ->whereIn('r.result_type', ['image', 'video'])
            ->whereIn('r.status', ['success', 'succeeded'])
            ->whereIn('t.status', ['success', 'succeeded'])
            ->where('r.file_url', '<>', '')
            ->field('r.id,r.task_id,r.result_type,r.file_url')
            ->select()
            ->toArray();

        $map = [];
        foreach ($rows as $row) {
            $map[intval($row['id'])] = $row;
        }
        $ordered = [];
        foreach ($resultIds as $resultId) {
            if (!isset($map[$resultId])) {
                throw new RuntimeException('导出源结果已删除、未成功或不属于当前用户');
            }
            $ordered[] = $map[$resultId];
        }
        return $ordered;
    }

    private static function materializeResult(array $result, string $tempDir): array
    {
        $rawPath = trim((string)($result['file_url'] ?? ''));
        if ($rawPath === '') {
            throw new RuntimeException('生成结果文件路径为空');
        }
        $extension = self::resultExtension((string)$result['result_type'], $rawPath);
        $localPath = self::localPublicPath($rawPath);
        if ($localPath !== '') {
            $size = intval(filesize($localPath));
            self::assertItemSize($size);
            return ['path' => $localPath, 'temporary' => false, 'size' => $size, 'extension' => $extension];
        }

        $url = preg_match('#^https?://#i', $rawPath) ? $rawPath : FileService::getFileUrl($rawPath);
        $target = $tempDir . 'result-' . intval($result['id']) . '.' . $extension;
        $size = self::downloadRemote($url, $target);
        self::assertItemSize($size);
        return ['path' => $target, 'temporary' => true, 'size' => $size, 'extension' => $extension];
    }

    private static function downloadRemote(string $url, string $target): int
    {
        $resolvedTarget = OutboundUrlGuard::inspect($url, '导出源文件', true);
        $handle = fopen($target, 'wb');
        if ($handle === false) {
            throw new RuntimeException('创建远程结果临时文件失败');
        }
        $written = 0;
        $tooLarge = false;
        $curl = curl_init($url);
        if ($curl === false) {
            fclose($handle);
            throw new RuntimeException('初始化远程结果下载失败');
        }
        $curlOptions = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$resolvedTarget['resolve']],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_WRITEFUNCTION => function ($curlHandle, string $chunk) use ($handle, &$written, &$tooLarge) {
                $written += strlen($chunk);
                if ($written > self::MAX_ITEM_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                return fwrite($handle, $chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_PROTOCOLS] = defined('CURLPROTO_HTTP') ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = defined('CURLPROTO_HTTP') ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS;
        }
        curl_setopt_array($curl, $curlOptions);
        $ok = curl_exec($curl);
        $httpCode = intval(curl_getinfo($curl, CURLINFO_HTTP_CODE));
        $error = curl_error($curl);
        curl_close($curl);
        fclose($handle);

        if ($tooLarge) {
            @unlink($target);
            throw new RuntimeException('单个导出源文件超过 512MB 限制');
        }
        if (!$ok || $httpCode < 200 || $httpCode >= 300 || !is_file($target)) {
            @unlink($target);
            throw new RuntimeException('下载导出源文件失败：' . ($error ?: 'HTTP ' . $httpCode));
        }
        return intval(filesize($target));
    }

    private static function heartbeat(int $recordId, string $token, int $progress): void
    {
        $updated = Db::name('ed_export_record')
            ->where('id', $recordId)
            ->where('delete_time', 0)
            ->where('status', 'packing')
            ->where('lock_token', $token)
            ->update([
                'progress' => $progress,
                'locked_until' => time() + self::LOCK_SECONDS,
                'update_time' => time(),
            ]);
        if (!$updated && !Db::name('ed_export_record')
            ->where('id', $recordId)
            ->where('delete_time', 0)
            ->where('status', 'packing')
            ->where('lock_token', $token)
            ->count()) {
            throw new RuntimeException('导出任务已取消或锁已失效');
        }
    }

    private static function bindTenant(int $tenantId): void
    {
        $tenant = Db::name('tenant')->where('id', $tenantId)->field('sn')->find() ?: [];
        request()->tenantId = $tenantId;
        request()->tenantSn = (string)($tenant['sn'] ?? $tenantId);
    }

    private static function uploadPackage(string $path, int $userId, string $fileName): string
    {
        $saveDir = StorageConfigService::formatTenantUploadDir(
            'uploads/ecom_design/export-packages/' . $userId . '/' . date('Ym')
        );
        $driver = new StorageDriver(StorageConfigService::getUploadConfig());
        $driver->setUploadFileByReal($path, $fileName);
        if (!$driver->upload($saveDir)) {
            throw new RuntimeException('导出包上传到当前站点存储失败：' . $driver->getError());
        }
        $storedName = trim(str_replace('\\', '/', (string)$driver->getFileName()), '/');
        if ($storedName === '') {
            throw new RuntimeException('导出包上传成功但未返回文件名');
        }
        return trim($saveDir, '/') . '/' . $storedName;
    }

    private static function decodeResultIds($value): array
    {
        $decoded = is_array($value) ? $value : json_decode((string)$value, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('导出结果 ID 快照无效');
        }
        $ids = [];
        foreach ($decoded as $id) {
            if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || intval($id) <= 0) {
                throw new RuntimeException('导出结果 ID 快照无效');
            }
            $ids[intval($id)] = intval($id);
        }
        return array_values($ids);
    }

    private static function localPublicPath(string $uri): string
    {
        $uri = trim($uri);
        if ($uri === '' || preg_match('#^https?://#i', $uri) || str_contains($uri, "\0")) {
            return '';
        }

        $sourcePath = str_replace('\\', '/', $uri);
        if (str_starts_with($sourcePath, '//') || preg_match('/^[a-zA-Z]:/', $sourcePath)
            || preg_match('#(^|/)\.\.(/|$)#', rawurldecode($sourcePath))) {
            return '';
        }
        $path = parse_url($sourcePath, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return '';
        }
        $normalized = rawurldecode(str_replace('\\', '/', $path));
        if (str_starts_with($normalized, '//') || preg_match('/^[a-zA-Z]:/', $normalized)
            || preg_match('#(^|/)\.\.(/|$)#', $normalized)) {
            return '';
        }
        // 生成结果统一存 Web 路径，既可能是 resource/...，也可能带一个站点根斜杠。
        $normalized = ltrim($normalized, '/');
        if ($normalized === '' || str_contains($normalized, "\0")) {
            return '';
        }
        $root = realpath(public_path());
        if ($root === false) {
            return '';
        }
        $candidate = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $normalized));
        if ($candidate === false || !is_file($candidate) || !self::pathWithin($candidate, $root)) {
            return '';
        }
        return $candidate;
    }

    private static function resultExtension(string $resultType, string $path): string
    {
        $urlPath = (string)(parse_url($path, PHP_URL_PATH) ?: $path);
        $extension = strtolower(pathinfo($urlPath, PATHINFO_EXTENSION));
        $allowed = $resultType === 'video' ? ['mp4', 'webm', 'mov'] : ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        if (!in_array($extension, $allowed, true)) {
            return $resultType === 'video' ? 'mp4' : 'jpg';
        }
        return $extension === 'jpeg' ? 'jpg' : $extension;
    }

    private static function assertItemSize(int $size): void
    {
        if ($size <= 0) {
            throw new RuntimeException('导出源文件为空');
        }
        if ($size > self::MAX_ITEM_BYTES) {
            throw new RuntimeException('单个导出源文件超过 512MB 限制');
        }
    }

    private static function downloadName(string $name): string
    {
        $name = preg_replace('~[\x00-\x1F\x7F/\\\\\r\n]+~u', '-', trim($name)) ?: '';
        if ($name === '') {
            $name = 'AI电商设计导出';
        }
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 100) : substr($name, 0, 100);
        return rtrim($name, '. ') . '-' . date('YmdHis') . '.zip';
    }

    private static function ensureRoot(): string
    {
        // 多应用模式下 runtime_path() 会随 HTTP api / CLI command 入口变化；
        // 导出包必须固定在项目级 runtime，确保 Worker 生成后 API 能读取同一文件。
        $root = rtrim((string)root_path('runtime/' . self::ROOT_DIR), '/\\') . DIRECTORY_SEPARATOR;
        if (!is_dir($root) && !mkdir($root, 0755, true) && !is_dir($root)) {
            throw new RuntimeException('创建导出包 runtime 目录失败');
        }
        return $root;
    }

    private static function newPackagePath(string $relativePath): string
    {
        $relativePath = self::normalizeRelativePath($relativePath);
        if ($relativePath === '') {
            throw new RuntimeException('导出包相对路径无效');
        }
        $root = self::ensureRoot();
        $path = $root . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $parent = dirname($path);
        if (!is_dir($parent) && !mkdir($parent, 0755, true) && !is_dir($parent)) {
            throw new RuntimeException('创建导出包目录失败');
        }
        $realRoot = realpath($root);
        $realParent = realpath($parent);
        if ($realRoot === false || $realParent === false || !self::pathWithin($realParent, $realRoot)) {
            throw new RuntimeException('导出包路径越界');
        }
        return $path;
    }

    private static function normalizeRelativePath(string $path): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            return '';
        }
        $path = str_replace('\\', '/', trim($path));
        if (str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/^[a-zA-Z]:/', $path)
            || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return '';
        }
        $segments = array_values(array_filter(explode('/', $path), fn($segment) => $segment !== ''));
        if (!$segments || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            return '';
        }
        return implode('/', $segments);
    }

    public static function storagePackagePath(string $path): string
    {
        $path = self::normalizeRelativePath(rawurldecode(
            ltrim(str_replace('\\', '/', trim($path)), '/')
        ));
        if ($path === ''
            || !preg_match('#^uploads/(?:tenant/[A-Za-z0-9_-]+/)?ecom_design/export-packages/[A-Za-z0-9_./-]+\.zip$#i', $path)) {
            return '';
        }
        return $path;
    }

    private static function pathWithin(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = strtolower($path);
            $root = strtolower($root);
        }
        return $path === $root || str_starts_with($path . '/', $root . '/');
    }

    private static function removeTempDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
