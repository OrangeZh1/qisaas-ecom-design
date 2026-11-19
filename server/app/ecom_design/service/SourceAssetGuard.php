<?php
namespace app\ecom_design\service;

use app\common\enum\FileEnum;
use app\common\service\StorageConfigService;
use app\common\service\storage\Driver as StorageDriver;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;

/** 将用户素材收敛为当前租户、当前账号拥有的受控图片或视频。 */
class SourceAssetGuard
{
    /** 当前受控上传入口必须覆盖所有已开放参考视频模型的最严格时长上限。 */
    public const MAX_VIDEO_SOURCE_DURATION_SECONDS = 15.0;
    private const MAX_SOURCE_BYTES = 10 * 1024 * 1024;
    private const MAX_VIDEO_SOURCE_BYTES = 100 * 1024 * 1024;
    private const MAX_IMAGE_DIMENSION = 8192;
    private const MAX_IMAGE_PIXELS = 16_000_000;
    private const MAX_SOURCES = 10;
    private const MAX_VIDEO_SOURCES = 4;
    private const MAX_REMOTE_SOURCES = 2;
    private const REMOTE_IMPORT_WINDOW_SECONDS = 600;
    private const REMOTE_IMPORT_LIMIT = 6;
    private const DIRECT_UPLOAD_WINDOW_SECONDS = 600;
    private const DIRECT_VIDEO_UPLOAD_LIMIT = 10;
    private const MAX_AVATAR_UPLOAD_BYTES = 5 * 1024 * 1024;
    private const AVATAR_UPLOAD_WINDOW_SECONDS = 600;
    private const AVATAR_UPLOAD_LIMIT = 20;
    private const REMOTE_WALL_SECONDS = 30;
    private const USER_DAILY_VIDEO_BYTES = 500 * 1024 * 1024;
    private const TENANT_DAILY_VIDEO_BYTES = 10 * 1024 * 1024 * 1024;
    private const USER_DAILY_AVATAR_BYTES = 50 * 1024 * 1024;
    private const TENANT_DAILY_AVATAR_BYTES = 1024 * 1024 * 1024;

    public static function normalizeParams(array $params, int $tenantId, int $userId): array
    {
        unset($params['_source_assets_verified']);
        self::assertRawReferenceBounds($params);
        $sources = self::decodeSources($params['sources'] ?? []);
        $hasReferences = (bool)$sources
            || trim((string)($params['file_url'] ?? '')) !== ''
            || trim((string)($params['source_url'] ?? '')) !== ''
            || trim((string)($params['source_image'] ?? '')) !== ''
            || array_filter((array)($params['source_images'] ?? []), static fn($value) => trim((string)$value) !== '')
            || array_filter((array)($params['images'] ?? []), static fn($value) => trim((string)$value) !== '')
            || trim((string)($params['source_video'] ?? '')) !== ''
            || array_filter((array)($params['source_videos'] ?? []), static fn($value) => trim((string)$value) !== '');
        if (!$hasReferences) return $params;
        if ($tenantId <= 0 || $userId <= 0) {
            throw new RuntimeException('素材归属校验缺少有效租户或用户');
        }
        $inventory = self::referenceInventory($params, $sources);
        if (count($inventory) > self::MAX_SOURCES) {
            throw new RuntimeException('单次任务最多允许 10 张素材图片');
        }
        $remoteCount = count(array_filter($inventory, static fn(array $item): bool => $item['type'] === 'public_url'));
        if ($remoteCount > self::MAX_REMOTE_SOURCES) {
            throw new RuntimeException('单次任务最多允许导入 2 张公开图片，请先上传更多素材');
        }

        $remoteGuard = '';
        $remoteDeadline = microtime(true) + self::REMOTE_WALL_SECONDS;
        if ($remoteCount > 0) {
            $remoteGuard = self::acquireRemoteImportGuard($tenantId, $userId);
        }
        $cache = [];
        try {
          if ($sources || isset($params['file_url']) || isset($params['source_url'])) {
            if (!$sources) {
                $sources = [[
                    'source_type' => $params['source_type'] ?? 'image_upload',
                    'source_url' => $params['source_url'] ?? '',
                    'file_url' => $params['file_url'] ?? '',
                    'file_name' => $params['file_name'] ?? '',
                ]];
            }
            if (count($sources) > self::MAX_SOURCES) {
                throw new RuntimeException('单次任务最多允许 10 张素材图片');
            }
            $normalized = [];
            foreach ($sources as $source) {
                if (!is_array($source)) throw new RuntimeException('素材参数格式无效');
                $type = trim((string)($source['source_type'] ?? $params['source_type'] ?? 'image_upload'));
                $candidate = trim((string)($type === 'public_url'
                    ? ($source['source_url'] ?? $source['file_url'] ?? '')
                    : ($source['file_url'] ?? $source['source_url'] ?? '')));
                $uri = self::normalizeReference($candidate, $type, $tenantId, $userId, $cache, $remoteDeadline);
                $normalized[] = [
                    'source_type' => 'image_upload',
                    'source_url' => '',
                    'file_url' => $uri,
                    'file_name' => self::safeName((string)($source['file_name'] ?? ''), $uri),
                ];
            }
            $params['sources'] = $normalized;
            $params['source_type'] = 'image_upload';
            $params['source_url'] = '';
            $params['file_url'] = (string)$normalized[0]['file_url'];
            $params['file_name'] = (string)$normalized[0]['file_name'];
          }

          foreach (['source_images', 'images'] as $key) {
            if (!array_key_exists($key, $params)) continue;
            $values = is_array($params[$key]) ? $params[$key] : [$params[$key]];
            $params[$key] = array_values(array_map(
                fn($value) => self::normalizeReference((string)$value, self::referenceType((string)$value), $tenantId, $userId, $cache, $remoteDeadline),
                $values
            ));
          }
          foreach (['source_image'] as $key) {
            if (!array_key_exists($key, $params) || trim((string)$params[$key]) === '') continue;
            $params[$key] = self::normalizeReference((string)$params[$key], self::referenceType((string)$params[$key]), $tenantId, $userId, $cache, $remoteDeadline);
          }

          $sourceVideos = self::sourceVideoValues($params);
          if (count($sourceVideos) > self::MAX_VIDEO_SOURCES) {
              throw new RuntimeException('单次任务最多允许 4 个参考视频');
          }
          if ($sourceVideos) {
              $params['source_videos'] = array_values(array_map(
                  fn($value) => self::ownedVideoUri((string)$value, $tenantId, $userId),
                  $sourceVideos
              ));
          } else {
              unset($params['source_videos']);
          }
          unset($params['source_video']);
          return $params;
        } finally {
            if ($remoteGuard !== '') self::releaseNamedLock($remoteGuard);
        }
    }

    public static function providerParams(array $params, int $tenantId, int $userId): array
    {
        $params = self::normalizeParams($params, $tenantId, $userId);
        $toPublic = static function (string $uri) use ($tenantId, $userId): string {
            $owned = self::ownedUri($uri, $tenantId, $userId);
            $url = self::providerPublicUrl($owned);
            if ($url === '' || str_starts_with($url, '//')) {
                throw new RuntimeException('素材存储地址无法安全访问');
            }
            $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?: ''));
            if ($scheme !== '' && !in_array($scheme, ['http', 'https'], true)) {
                throw new RuntimeException('素材存储地址协议不安全');
            }
            return $url;
        };
        $toPublicVideo = static function (string $uri) use ($tenantId, $userId): string {
            $owned = self::ownedVideoUri($uri, $tenantId, $userId);
            $url = self::providerPublicUrl($owned);
            if ($url === '' || str_starts_with($url, '//')) {
                throw new RuntimeException('参考视频存储地址无法安全访问');
            }
            $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?: ''));
            if ($scheme !== '' && !in_array($scheme, ['http', 'https'], true)) {
                throw new RuntimeException('参考视频存储地址协议不安全');
            }
            return $url;
        };

        if (is_array($params['sources'] ?? null)) {
            foreach ($params['sources'] as &$source) {
                if (!is_array($source)) continue;
                $source['source_type'] = 'image_upload';
                $source['source_url'] = '';
                $source['file_url'] = $toPublic((string)($source['file_url'] ?? ''));
            }
            unset($source);
            if ($params['sources']) $params['file_url'] = (string)$params['sources'][0]['file_url'];
        } elseif (trim((string)($params['file_url'] ?? '')) !== '') {
            $params['file_url'] = $toPublic((string)$params['file_url']);
        }
        foreach (['source_images', 'images'] as $key) {
            if (!is_array($params[$key] ?? null)) continue;
            $params[$key] = array_values(array_map(fn($uri) => $toPublic((string)$uri), $params[$key]));
        }
        if (trim((string)($params['source_image'] ?? '')) !== '') {
            $params['source_image'] = $toPublic((string)$params['source_image']);
        }
        if (is_array($params['source_videos'] ?? null)) {
            $params['source_videos'] = array_values(array_map(
                fn($uri) => $toPublicVideo((string)$uri),
                $params['source_videos']
            ));
        }
        unset($params['source_video']);
        $params['_source_assets_verified'] = true;
        return $params;
    }

    /**
     * 云存储对象在创建阶段无法可靠回读 FFprobe 元数据，因此必须在对象进入
     * 受控 video-sources 目录前完成不可绕过的时长验证。当前只开放 Seedance
     * 2.0 参考视频，平台上传包络与其已核验的 15 秒上限取严格交集。
     */
    public static function assertReferenceVideoProbe(array $probe): void
    {
        if (empty($probe['success'])) {
            throw new RuntimeException('参考视频内容校验失败：' . (string)($probe['message'] ?? 'FFprobe 无法解析视频'));
        }
        $duration = floatval($probe['duration'] ?? 0);
        if ($duration <= 0 || $duration > self::MAX_VIDEO_SOURCE_DURATION_SECONDS + 0.001) {
            throw new RuntimeException('参考视频时长不能超过 ' . intval(self::MAX_VIDEO_SOURCE_DURATION_SECONDS) . ' 秒');
        }
    }

    /**
     * Worker 运行在 CLI 时 request()->domain() 会退化为 localhost。供应商的 image
     * 字段按官方协议接收图片 URL，因此本地存储必须改用框架配置的公网 HTTPS 域名，
     * 不能把 localhost 交给供应商抓取，也不能假定未公开支持的 Data URL/Base64。
     */
    private static function providerPublicUrl(string $owned): string
    {
        $url = PublicAssetUrlService::normalize($owned);
        if ($url === '') {
            throw new RuntimeException('本地素材缺少可供 AI 服务商访问的公网域名，请配置 project.http_host');
        }
        return $url;
    }

    /**
     * Koukoutu accepts JPEG/PNG/WebP, while the shared source pipeline also
     * permits GIF for other tools. Re-check the owned URI under the narrower
     * provider contract before a task is queued.
     */
    public static function assertBackgroundRemovalInput(array $params, int $tenantId, int $userId): array
    {
        $sourceImage = trim((string)($params['source_image'] ?? ''));
        if ($sourceImage === '') {
            throw new RuntimeException('背景移除必须上传一张图片');
        }
        $uri = self::ownedUri($sourceImage, $tenantId, $userId);
        $localPath = self::localPublicPath($uri);
        if ($localPath !== '') {
            $info = @getimagesize($localPath);
            $mime = strtolower(trim((string)($info['mime'] ?? '')));
            if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                throw new RuntimeException('背景移除仅支持真实的 JPEG、JPG、PNG 或 WebP 图片');
            }
            self::assertStoredSourceImage($localPath);
        } else {
            $extension = strtolower(pathinfo((string)(parse_url($uri, PHP_URL_PATH) ?: $uri), PATHINFO_EXTENSION));
            if (!in_array($extension, ['jpeg', 'jpg', 'png', 'webp'], true)) {
                throw new RuntimeException('背景移除仅支持 JPEG、JPG、PNG 或 WebP 图片');
            }
        }
        $params['source_image'] = $uri;
        return $params;
    }

    /** Hold a per-user lock while a validated direct upload is persisted. */
    public static function acquireDirectUploadGuard(int $tenantId, int $userId, int $bytes): string
    {
        if ($tenantId <= 0 || $userId <= 0 || $bytes <= 0 || $bytes > self::MAX_SOURCE_BYTES) {
            throw new RuntimeException('素材上传参数无效');
        }
        if (!self::hasRemoteImportEntitlement($tenantId, $userId)) {
            throw new RuntimeException('当前账号没有可用套餐额度或积分，请先购买额度');
        }
        $activeLock = 'ed_source_upload_' . substr(hash('sha256', $tenantId . '|' . $userId), 0, 40);
        if (!self::acquireNamedLock($activeLock, 0)) {
            throw new RuntimeException('当前账号已有素材正在上传，请稍后再试');
        }
        return $activeLock;
    }

    public static function releaseDirectUploadGuard(string $lockName): void
    {
        if ($lockName !== '') self::releaseNamedLock($lockName);
    }

    /** Hold a per-user lock while a validated reference video upload is persisted. */
    public static function acquireDirectVideoUploadGuard(int $tenantId, int $userId, int $bytes): string
    {
        if ($tenantId <= 0 || $userId <= 0 || $bytes <= 0 || $bytes > self::MAX_VIDEO_SOURCE_BYTES) {
            throw new RuntimeException('参考视频上传参数无效');
        }
        if (!self::hasRemoteImportEntitlement($tenantId, $userId)) {
            throw new RuntimeException('当前账号没有可用套餐额度或积分，请先购买额度');
        }
        $activeLock = 'ed_video_upload_' . substr(hash('sha256', $tenantId . '|' . $userId), 0, 40);
        if (!self::acquireNamedLock($activeLock, 0)) {
            throw new RuntimeException('当前账号已有参考视频正在上传，请稍后再试');
        }
        try {
            $rateKey = 'ecom_design:video_upload:' . $tenantId . ':' . $userId;
            $rateLock = 'ed_video_upload_rate_' . substr(hash('sha256', $rateKey), 0, 35);
            if (!self::acquireNamedLock($rateLock, 1)) throw new RuntimeException('参考视频上传过于频繁，请稍后再试');
            try {
                if (!Cache::has($rateKey)) Cache::set($rateKey, 0, self::DIRECT_UPLOAD_WINDOW_SECONDS);
                $count = Cache::inc($rateKey);
                if ($count === false) {
                    $count = intval(Cache::get($rateKey, 0)) + 1;
                    Cache::set($rateKey, $count, self::DIRECT_UPLOAD_WINDOW_SECONDS);
                }
            } finally {
                self::releaseNamedLock($rateLock);
            }
            if (intval($count) > self::DIRECT_VIDEO_UPLOAD_LIMIT) {
                throw new RuntimeException('参考视频上传过于频繁，请10分钟后再试');
            }
            self::reserveDailyStorageBudget(
                $tenantId,
                $userId,
                $bytes,
                '参考视频上传',
                '参考视频',
                'video_source_bytes',
                'ed_video_budget_',
                self::USER_DAILY_VIDEO_BYTES,
                self::TENANT_DAILY_VIDEO_BYTES
            );
            return $activeLock;
        } catch (\Throwable $e) {
            self::releaseNamedLock($activeLock);
            throw $e;
        }
    }

    public static function releaseDirectVideoUploadGuard(string $lockName): void
    {
        if ($lockName !== '') self::releaseNamedLock($lockName);
    }

    public static function rollbackDirectVideoUploadBudget(int $tenantId, int $userId, int $bytes): void
    {
        self::rollbackStorageBudget($tenantId, $userId, $bytes, 'video_source_bytes', 'ed_video_budget_');
    }

    /** Hold a per-user lock while a validated avatar upload is persisted. */
    public static function acquireAvatarUploadGuard(int $tenantId, int $userId, int $bytes): string
    {
        if ($tenantId <= 0 || $userId <= 0 || $bytes <= 0 || $bytes > self::MAX_AVATAR_UPLOAD_BYTES) {
            throw new RuntimeException('头像上传参数无效');
        }
        $activeLock = 'ed_avatar_upload_' . substr(hash('sha256', $tenantId . '|' . $userId), 0, 40);
        if (!self::acquireNamedLock($activeLock, 0)) {
            throw new RuntimeException('当前账号已有头像正在上传，请稍后再试');
        }
        try {
            $rateKey = 'ecom_design:avatar_upload:' . $tenantId . ':' . $userId;
            $rateLock = 'ed_avatar_upload_rate_' . substr(hash('sha256', $rateKey), 0, 35);
            if (!self::acquireNamedLock($rateLock, 1)) throw new RuntimeException('头像上传过于频繁，请稍后再试');
            try {
                if (!Cache::has($rateKey)) Cache::set($rateKey, 0, self::AVATAR_UPLOAD_WINDOW_SECONDS);
                $count = Cache::inc($rateKey);
                if ($count === false) {
                    $count = intval(Cache::get($rateKey, 0)) + 1;
                    Cache::set($rateKey, $count, self::AVATAR_UPLOAD_WINDOW_SECONDS);
                }
            } finally {
                self::releaseNamedLock($rateLock);
            }
            if (intval($count) > self::AVATAR_UPLOAD_LIMIT) {
                throw new RuntimeException('头像上传过于频繁，请10分钟后再试');
            }
            self::reserveDailyStorageBudget(
                $tenantId,
                $userId,
                $bytes,
                '头像上传',
                '头像',
                'avatar_bytes',
                'ed_avatar_budget_',
                self::USER_DAILY_AVATAR_BYTES,
                self::TENANT_DAILY_AVATAR_BYTES
            );
            return $activeLock;
        } catch (\Throwable $e) {
            self::releaseNamedLock($activeLock);
            throw $e;
        }
    }

    public static function releaseAvatarUploadGuard(string $lockName): void
    {
        if ($lockName !== '') self::releaseNamedLock($lockName);
    }

    public static function rollbackAvatarUploadBudget(int $tenantId, int $userId, int $bytes): void
    {
        self::rollbackStorageBudget($tenantId, $userId, $bytes, 'avatar_bytes', 'ed_avatar_budget_');
    }

    private static function normalizeReference(
        string $value,
        string $type,
        int $tenantId,
        int $userId,
        array &$cache,
        float $remoteDeadline
    ): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 2048 || str_contains($value, "\0")) {
            throw new RuntimeException('素材图片地址无效');
        }
        $cacheKey = $type . '|' . $value;
        if (isset($cache[$cacheKey])) return $cache[$cacheKey];
        $cache[$cacheKey] = $type === 'public_url'
            ? self::importRemote($value, $tenantId, $userId, $remoteDeadline)
            : self::ownedUri($value, $tenantId, $userId);
        return $cache[$cacheKey];
    }

    private static function referenceType(string $value): string
    {
        return preg_match('#^https?://#i', trim($value)) ? 'public_url' : 'image_upload';
    }

    private static function ownedUri(string $value, int $tenantId, int $userId): string
    {
        $value = trim($value);
        $path = preg_match('#^https?://#i', $value) ? (string)(parse_url($value, PHP_URL_PATH) ?: '') : $value;
        $uri = ltrim(rawurldecode(str_replace('\\', '/', $path)), '/');
        if ($uri === '' || str_contains($uri, "\0") || str_contains($uri, '?') || str_contains($uri, '#')
            || preg_match('#(^|/)\.\.(/|$)#', $uri) || str_starts_with($uri, '//')) {
            throw new RuntimeException('上传素材路径无效，请重新上传');
        }
        $row = Db::name('tenant_file')
            ->where([
                'tenant_id' => $tenantId,
                'source_id' => $userId,
                'source' => FileEnum::SOURCE_USER,
                'type' => FileEnum::IMAGE_TYPE,
                'uri' => $uri,
            ])
            ->where(static function ($query) {
                $query->whereNull('delete_time')->whereOr('delete_time', 0);
            })
            ->find();
        if (!$row) throw new RuntimeException('素材文件不属于当前账号，请重新上传');
        $owned = (string)$row['uri'];
        $localPath = self::localPublicPath($owned);
        if ($localPath !== '') {
            self::assertStoredSourceImage($localPath);
        } elseif (!self::isControlledSourceUri($owned)) {
            // 历史通用上传在云存储场景无法重新验证真实内容；要求重新走受控入口。
            throw new RuntimeException('旧素材缺少安全校验，请重新上传');
        }
        return $owned;
    }

    private static function ownedVideoUri(string $value, int $tenantId, int $userId): string
    {
        $value = trim($value);
        $path = preg_match('#^https?://#i', $value) ? (string)(parse_url($value, PHP_URL_PATH) ?: '') : $value;
        $uri = ltrim(rawurldecode(str_replace('\\', '/', $path)), '/');
        if ($uri === '' || str_contains($uri, "\0") || str_contains($uri, '?') || str_contains($uri, '#')
            || preg_match('#(^|/)\.\.(/|$)#', $uri) || str_starts_with($uri, '//')) {
            throw new RuntimeException('上传参考视频路径无效，请重新上传');
        }
        $row = Db::name('tenant_file')
            ->where([
                'tenant_id' => $tenantId,
                'source_id' => $userId,
                'source' => FileEnum::SOURCE_USER,
                'type' => FileEnum::VIDEO_TYPE,
                'uri' => $uri,
            ])
            ->where(static function ($query) {
                $query->whereNull('delete_time')->whereOr('delete_time', 0);
            })
            ->find();
        if (!$row) throw new RuntimeException('参考视频不属于当前账号，请重新上传');
        $owned = (string)$row['uri'];
        $localPath = self::localPublicPath($owned);
        if ($localPath !== '') {
            self::assertStoredSourceVideo($localPath);
        } elseif (!self::isControlledVideoSourceUri($owned)) {
            throw new RuntimeException('旧参考视频缺少安全校验，请重新上传');
        }
        return $owned;
    }

    private static function isControlledSourceUri(string $uri): bool
    {
        $uri = '/' . ltrim(str_replace('\\', '/', $uri), '/');
        return preg_match('#/ecom_design/(?:\d{6}/)?sources/#', $uri) === 1;
    }

    private static function isControlledVideoSourceUri(string $uri): bool
    {
        $uri = '/' . ltrim(str_replace('\\', '/', $uri), '/');
        return preg_match('#/ecom_design/(?:\d{6}/)?video-sources/#', $uri) === 1;
    }

    private static function localPublicPath(string $uri): string
    {
        if (!function_exists('public_path')) return '';
        $root = realpath((string)public_path());
        if ($root === false) return '';
        $candidate = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($uri, '/')));
        if ($candidate === false) return '';
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return str_starts_with($candidate, $prefix) ? $candidate : '';
    }

    private static function assertStoredSourceImage(string $path): void
    {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;
        if ($size === false || $size <= 0 || $size > self::MAX_SOURCE_BYTES) {
            throw new RuntimeException('上传素材文件大小超过安全上限，请重新上传');
        }
        $info = @getimagesize($path);
        $mime = strtolower((string)($info['mime'] ?? ''));
        if (!$info || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new RuntimeException('上传素材不是真实的JPG、PNG、WebP或GIF图片，请重新上传');
        }
        self::assertSafeImageDimensions($info, '上传素材图片尺寸超过安全上限，请重新上传');
    }

    private static function assertStoredSourceVideo(string $path): void
    {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;
        if ($size === false || $size <= 0 || $size > self::MAX_VIDEO_SOURCE_BYTES) {
            throw new RuntimeException('参考视频文件大小超过安全上限，请重新上传');
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $allowed = [
            'mp4' => ['video/mp4'],
            'mov' => ['video/quicktime'],
            'webm' => ['video/webm'],
        ];
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $finfo ? strtolower(trim((string)finfo_file($finfo, $path))) : '';
        if ($finfo) finfo_close($finfo);
        if (!isset($allowed[$extension]) || $mime === '' || !in_array($mime, $allowed[$extension], true)) {
            throw new RuntimeException('参考视频不是真实的 MP4、MOV 或 WebM 文件，请重新上传');
        }
        $probe = FfmpegCoverService::inspect($path);
        self::assertReferenceVideoProbe($probe);
    }

    private static function importRemote(string $url, int $tenantId, int $userId, float $deadline): string
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) throw new RuntimeException('公开素材导入总时限已到，请减少图片后重试');
        // AI 接口、公开素材、生成结果和导出下载均兼容 HTTP/HTTPS；
        // 协议兼容不放宽 SSRF 与 DNS 固定边界。
        $target = OutboundUrlGuard::inspect($url, '公开素材', true);
        $base = tempnam(sys_get_temp_dir(), 'ecom_source_');
        if ($base === false) throw new RuntimeException('无法创建素材临时文件');
        $handle = fopen($base, 'wb');
        if ($handle === false) {
            @unlink($base);
            throw new RuntimeException('无法写入素材临时文件');
        }
        $written = 0;
        $curl = curl_init($url);
        if ($curl === false) {
            fclose($handle);
            @unlink($base);
            throw new RuntimeException('无法初始化公开素材下载');
        }
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => max(1, min(5, (int)ceil($remaining))),
            CURLOPT_TIMEOUT => max(1, min(15, (int)ceil($remaining))),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_RESOLVE => [$target['resolve']],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_WRITEFUNCTION => static function ($curlHandle, string $chunk) use ($handle, &$written) {
                $written += strlen($chunk);
                if ($written > self::MAX_SOURCE_BYTES) return 0;
                return fwrite($handle, $chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS') && defined('CURLPROTO_HTTP')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTPS') && defined('CURLPROTO_HTTP')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        curl_setopt_array($curl, $options);
        try {
            $ok = curl_exec($curl);
            $http = intval(curl_getinfo($curl, CURLINFO_HTTP_CODE));
            $error = curl_error($curl);
        } finally {
            curl_close($curl);
            fclose($handle);
        }
        try {
            if (!$ok || $http < 200 || $http >= 300 || $written <= 0 || $written > self::MAX_SOURCE_BYTES) {
                throw new RuntimeException('公开素材下载失败：' . ($error ?: 'HTTP ' . $http));
            }
            $info = @getimagesize($base);
            $mime = strtolower((string)($info['mime'] ?? ''));
            $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
            if (!$info || !isset($extensions[$mime])) {
                throw new RuntimeException('公开素材不是受支持的 JPG、PNG、WebP 或 GIF 图片');
            }
            self::assertSafeImageDimensions($info, '公开素材图片尺寸超过安全上限');
            $hash = hash_file('sha256', $base);
            if ($hash === false) throw new RuntimeException('公开素材校验失败');
            $saveDir = StorageConfigService::formatTenantUploadDir('uploads/ecom_design/' . date('Ym') . '/sources');
            $driver = new StorageDriver(StorageConfigService::getUploadConfig());
            $driver->setUploadFileByReal($base, $hash . '.' . $extensions[$mime]);
            if (!$driver->upload($saveDir)) throw new RuntimeException('公开素材导入失败：' . $driver->getError());
            $fileName = str_replace('\\', '/', (string)$driver->getFileName());
            if ($fileName === '') $fileName = $hash . '.' . $extensions[$mime];
            $uri = trim($saveDir, '/') . '/' . ltrim($fileName, '/');
            $existing = Db::name('tenant_file')->where([
                'tenant_id' => $tenantId,
                'source_id' => $userId,
                'source' => FileEnum::SOURCE_USER,
                'type' => FileEnum::IMAGE_TYPE,
                'uri' => $uri,
            ])->where(static function ($query) {
                $query->whereNull('delete_time')->whereOr('delete_time', 0);
            })->find();
            if (!$existing) {
                Db::name('tenant_file')->insert([
                    'tenant_id' => $tenantId,
                    'cid' => 0,
                    'source_id' => $userId,
                    'source' => FileEnum::SOURCE_USER,
                    'type' => FileEnum::IMAGE_TYPE,
                    'name' => self::safeName((string)(parse_url($url, PHP_URL_PATH) ?: ''), $uri),
                    'uri' => $uri,
                    'create_time' => time(),
                    'update_time' => time(),
                    'delete_time' => null,
                ]);
            }
            return $uri;
        } finally {
            @unlink($base);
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

    private static function decodeSources($sources): array
    {
        if (is_string($sources)) {
            $decoded = json_decode($sources, true);
            $sources = is_array($decoded) ? $decoded : [];
        }
        return is_array($sources) ? array_values($sources) : [];
    }

    /** 将兼容单值别名收敛成去重、顺序稳定的视频列表。 */
    private static function sourceVideoValues(array $params): array
    {
        $values = [];
        $items = $params['source_videos'] ?? [];
        if (!is_array($items)) $items = is_scalar($items) ? [$items] : [];
        foreach ($items as $item) {
            if (!is_scalar($item)) throw new RuntimeException('参考视频参数格式无效');
            $item = trim((string)$item);
            if ($item !== '') $values[$item] = true;
        }
        $single = $params['source_video'] ?? '';
        if ($single !== '' && $single !== null) {
            if (!is_scalar($single)) throw new RuntimeException('参考视频参数格式无效');
            $single = trim((string)$single);
            if ($single !== '') $values[$single] = true;
        }
        return array_keys($values);
    }

    /**
     * 去重是业务语义，不是资源上限；先按原始条目和序列化字节限制，避免重复 URI 放大内存与 request_payload。
     */
    private static function assertRawReferenceBounds(array $params): void
    {
        $fields = array_intersect_key($params, array_flip([
            'sources', 'source_images', 'images', 'source_image', 'source_url', 'file_url',
            'source_videos', 'source_video',
        ]));
        $encoded = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded) > 65536) {
            throw new RuntimeException('素材参数总长度超过安全上限');
        }

        $total = 0;
        foreach (['sources', 'source_images', 'images'] as $key) {
            $value = $params[$key] ?? [];
            if ($key === 'sources' && is_string($value)) {
                if (strlen($value) > 32768) throw new RuntimeException('素材列表长度超过安全上限');
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($value)) $value = [$value];
            if (count($value) > self::MAX_SOURCES) {
                throw new RuntimeException('单个素材字段最多允许 10 个原始条目');
            }
            foreach ($value as $item) {
                if (is_array($item)) {
                    $candidate = (string)($item['file_url'] ?? $item['source_url'] ?? '');
                } else {
                    $candidate = (string)$item;
                }
                if (trim($candidate) === '') continue;
                if (strlen($candidate) > 2048) throw new RuntimeException('素材图片地址无效');
                $total++;
            }
        }
        foreach (['source_image', 'source_url', 'file_url'] as $key) {
            $candidate = trim((string)($params[$key] ?? ''));
            if ($candidate === '') continue;
            if (strlen($candidate) > 2048) throw new RuntimeException('素材图片地址无效');
            $total++;
        }
        if ($total > self::MAX_SOURCES) {
            throw new RuntimeException('单次任务最多允许 10 个原始素材条目');
        }

        $videoTotal = 0;
        $videoItems = $params['source_videos'] ?? [];
        if (!is_array($videoItems)) $videoItems = is_scalar($videoItems) ? [$videoItems] : [];
        if (count($videoItems) > self::MAX_VIDEO_SOURCES) {
            throw new RuntimeException('单个参考视频字段最多允许 4 个原始条目');
        }
        foreach ($videoItems as $item) {
            if (!is_scalar($item)) throw new RuntimeException('参考视频参数格式无效');
            $item = trim((string)$item);
            if ($item === '') continue;
            if (strlen($item) > 2048) throw new RuntimeException('参考视频地址无效');
            $videoTotal++;
        }
        $singleVideo = $params['source_video'] ?? '';
        if ($singleVideo !== '' && $singleVideo !== null) {
            if (!is_scalar($singleVideo)) throw new RuntimeException('参考视频参数格式无效');
            $singleVideo = trim((string)$singleVideo);
            if (strlen($singleVideo) > 2048) throw new RuntimeException('参考视频地址无效');
            if ($singleVideo !== '') $videoTotal++;
        }
        if ($videoTotal > self::MAX_VIDEO_SOURCES) {
            throw new RuntimeException('单次任务最多允许 4 个原始参考视频条目');
        }
    }

    private static function referenceInventory(array $params, array $sources): array
    {
        $items = [];
        $append = static function ($value, string $type) use (&$items): void {
            $value = trim((string)$value);
            if ($value === '') return;
            $type = $type === 'public_url' || self::referenceType($value) === 'public_url'
                ? 'public_url'
                : 'image_upload';
            $items[$type . '|' . $value] = ['type' => $type, 'value' => $value];
        };
        if ($sources) {
            foreach ($sources as $source) {
                if (!is_array($source)) continue;
                $type = trim((string)($source['source_type'] ?? $params['source_type'] ?? 'image_upload'));
                $append($type === 'public_url'
                    ? ($source['source_url'] ?? $source['file_url'] ?? '')
                    : ($source['file_url'] ?? $source['source_url'] ?? ''), $type);
            }
        } else {
            $type = trim((string)($params['source_type'] ?? 'image_upload'));
            $append($type === 'public_url'
                ? ($params['source_url'] ?? $params['file_url'] ?? '')
                : ($params['file_url'] ?? $params['source_url'] ?? ''), $type);
        }
        foreach (['source_images', 'images'] as $key) {
            foreach ((array)($params[$key] ?? []) as $value) $append($value, self::referenceType((string)$value));
        }
        $append($params['source_image'] ?? '', self::referenceType((string)($params['source_image'] ?? '')));
        return array_values($items);
    }

    private static function acquireRemoteImportGuard(int $tenantId, int $userId): string
    {
        if (!self::hasRemoteImportEntitlement($tenantId, $userId)) {
            throw new RuntimeException('当前账号没有可用套餐额度或积分，请先上传本地素材或购买额度');
        }
        $activeLock = 'ed_source_active_' . substr(hash('sha256', $tenantId . '|' . $userId), 0, 40);
        if (!self::acquireNamedLock($activeLock, 0)) {
            throw new RuntimeException('当前账号已有公开素材正在导入，请稍后再试');
        }
        try {
            $rateKey = 'ecom_design:source_import:' . $tenantId . ':' . $userId;
            $rateLock = 'ed_source_rate_' . substr(hash('sha256', $rateKey), 0, 40);
            if (!self::acquireNamedLock($rateLock, 1)) throw new RuntimeException('公开素材导入过于频繁，请稍后再试');
            try {
                if (!Cache::has($rateKey)) Cache::set($rateKey, 0, self::REMOTE_IMPORT_WINDOW_SECONDS);
                $count = Cache::inc($rateKey);
                if ($count === false) {
                    $count = intval(Cache::get($rateKey, 0)) + 1;
                    Cache::set($rateKey, $count, self::REMOTE_IMPORT_WINDOW_SECONDS);
                }
            } finally {
                self::releaseNamedLock($rateLock);
            }
            if (intval($count) > self::REMOTE_IMPORT_LIMIT) {
                throw new RuntimeException('公开素材导入过于频繁，请10分钟后再试');
            }
            return $activeLock;
        } catch (\Throwable $e) {
            self::releaseNamedLock($activeLock);
            throw $e;
        }
    }

    private static function hasRemoteImportEntitlement(int $tenantId, int $userId): bool
    {
        $balance = intval(Db::name('ed_credit_account')->where(['tenant_id' => $tenantId, 'user_id' => $userId])->value('balance'));
        if ($balance > 0) return true;
        $now = time();
        $package = Db::name('ed_user_package')
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'status' => 1, 'delete_time' => 0])
            ->where('start_time', '<=', $now)
            ->where(static function ($query) use ($now) {
                $query->where('end_time', 0)->whereOr('end_time', '>=', $now);
            })
            ->find();
        if (!$package) return false;
        return intval($package['generation_quota'] ?? 0) > intval($package['generation_used'] ?? 0)
            || intval($package['analysis_quota'] ?? 0) > intval($package['analysis_used'] ?? 0)
            || intval($package['video_quota'] ?? 0) > intval($package['video_used'] ?? 0);
    }

    private static function reserveDailyStorageBudget(
        int $tenantId,
        int $userId,
        int $bytes,
        string $label,
        string $scopeLabel,
        string $cacheNamespace,
        string $lockPrefix,
        int $userLimit,
        int $tenantLimit
    ): void {
        if ($tenantId <= 0 || $userId <= 0 || $bytes <= 0) throw new RuntimeException($label . '文件为空');
        $date = date('Ymd');
        $tenantKey = 'ecom_design:' . $cacheNamespace . ':tenant:' . $tenantId . ':' . $date;
        $userKey = 'ecom_design:' . $cacheNamespace . ':user:' . $tenantId . ':' . $userId . ':' . $date;
        $lockName = $lockPrefix . substr(hash('sha256', $tenantKey), 0, 40);
        if (!self::acquireNamedLock($lockName, 2)) throw new RuntimeException($label . '存储额度正在结算，请稍后再试');
        try {
            $tenantBytes = intval(Cache::get($tenantKey, 0));
            $userBytes = intval(Cache::get($userKey, 0));
            if ($tenantBytes + $bytes > $tenantLimit) {
                throw new RuntimeException('当前租户今日' . $scopeLabel . '存储量已达上限');
            }
            if ($userBytes + $bytes > $userLimit) {
                throw new RuntimeException('当前账号今日' . $scopeLabel . '存储量已达上限');
            }
            $ttl = max(3600, strtotime('tomorrow') - time() + 3600);
            Cache::set($tenantKey, $tenantBytes + $bytes, $ttl);
            Cache::set($userKey, $userBytes + $bytes, $ttl);
        } finally {
            self::releaseNamedLock($lockName);
        }
    }

    private static function rollbackStorageBudget(
        int $tenantId,
        int $userId,
        int $bytes,
        string $cacheNamespace,
        string $lockPrefix
    ): void {
        if ($tenantId <= 0 || $userId <= 0 || $bytes <= 0) return;
        $date = date('Ymd');
        $tenantKey = 'ecom_design:' . $cacheNamespace . ':tenant:' . $tenantId . ':' . $date;
        $userKey = 'ecom_design:' . $cacheNamespace . ':user:' . $tenantId . ':' . $userId . ':' . $date;
        $lockName = $lockPrefix . substr(hash('sha256', $tenantKey), 0, 40);
        if (!self::acquireNamedLock($lockName, 2)) return;
        try {
            $ttl = max(3600, strtotime('tomorrow') - time() + 3600);
            Cache::set($tenantKey, max(0, intval(Cache::get($tenantKey, 0)) - $bytes), $ttl);
            Cache::set($userKey, max(0, intval(Cache::get($userKey, 0)) - $bytes), $ttl);
        } finally {
            self::releaseNamedLock($lockName);
        }
    }

    private static function acquireNamedLock(string $name, int $timeout): bool
    {
        $rows = Db::query('SELECT GET_LOCK(?, ?) AS `acquired`', [substr($name, 0, 64), max(0, $timeout)]);
        return intval($rows[0]['acquired'] ?? 0) === 1;
    }

    private static function releaseNamedLock(string $name): void
    {
        try {
            Db::query('SELECT RELEASE_LOCK(?) AS `released`', [substr($name, 0, 64)]);
        } catch (\Throwable) {
            // 当前连接关闭时 MySQL 会自动释放命名锁。
        }
    }

    private static function safeName(string $name, string $fallback): string
    {
        $name = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', '', basename(str_replace('\\', '/', $name))));
        if ($name === '') $name = basename($fallback);
        return mb_substr($name !== '' ? $name : 'source-image', 0, 128);
    }
}
