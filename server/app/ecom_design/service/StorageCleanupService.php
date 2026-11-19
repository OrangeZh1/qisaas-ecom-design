<?php
namespace app\ecom_design\service;

use app\common\enum\AdminTerminalEnum;
use app\common\service\StorageConfigService;
use app\common\service\storage\Driver as StorageDriver;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;
use Throwable;

/**
 * Durable, tenant-aware cleanup for generated result objects.
 *
 * Queue rows are committed together with the task deletion. A worker may safely
 * retry after a crash because storage deletes are idempotent and every attempt
 * re-checks live generation-result references before touching the object.
 */
class StorageCleanupService
{
    private const MAX_RETRIES = 6;
    private const CLAIM_SECONDS = 300;
    private const RETRY_DELAYS = [60, 300, 1800, 7200, 21600, 86400];

    /**
     * Enqueue file and cover URIs while the caller still owns the deletion
     * transaction. Invalid or legacy absolute URIs are retained for manual
     * review and are never passed to a storage driver.
     */
    public static function enqueueGenerationResults(int $tenantId, array $rows): int
    {
        if ($tenantId <= 0 || !$rows) {
            return 0;
        }

        $tenant = self::tenantInfo($tenantId);
        $tenantSn = (string)($tenant['sn'] ?? '');
        $items = [];
        foreach ($rows as $row) {
            foreach (['file_url' => 'result', 'thumb_url' => 'video_cover'] as $field => $kind) {
                $rawUri = trim((string)($row[$field] ?? ''));
                if ($rawUri === '') {
                    continue;
                }
                $controlled = $tenant ? self::normalizeControlledUri($rawUri, $tenantSn) : '';
                $hash = hash('sha256', $rawUri);
                // Invalid legacy URLs may contain signed query credentials.
                // Retain only a one-way audit marker after the source row is
                // deleted; never duplicate an untrusted URL into the queue.
                $storedUri = $controlled !== '' ? $controlled : 'unsafe:' . $hash;
                $items[$hash] = [
                    'uri' => $storedUri,
                    'uri_hash' => $hash,
                    'kind' => $kind,
                    'controlled' => $controlled !== '',
                    'error' => $tenant
                        ? '存储 URI 不在受控生成结果目录，已禁止自动删除'
                        : '租户不存在，无法安全确定存储配置，已禁止自动删除',
                ];
            }
        }

        $queued = 0;
        foreach ($items as $item) {
            self::upsertQueueItem($tenantId, $item);
            $queued++;
        }
        return $queued;
    }

    /**
     * Serialize generation-result persistence with destructive object cleanup.
     * The database reference check and object delete must form one critical
     * section; otherwise a cover may be reused after the check but before the
     * delete, leaving a newly inserted result pointing at a missing object.
     */
    public static function withTenantResultMutationLock(int $tenantId, callable $callback, int $timeout = 5)
    {
        if ($tenantId <= 0) {
            throw new RuntimeException('存储清理缺少有效租户');
        }
        $lockName = 'ecom_result_' . substr(hash('sha256', (string)$tenantId), 0, 52);
        $rows = Db::query('SELECT GET_LOCK(?, ?) AS `acquired`', [$lockName, max(0, min(10, $timeout))]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('生成结果正在写入或清理，请稍后重试');
        }
        try {
            return $callback();
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (Throwable $e) {
                Log::warning('ecom_design result mutation lock release failed: ' . self::safeError($e->getMessage()));
            }
        }
    }

    /**
     * Claim and process due queue rows. Optionally restrict the immediate
     * post-commit attempt to the tenant whose task was just deleted.
     */
    public static function processPending(int $limit = 20, int $tenantId = 0): array
    {
        $limit = max(1, min(100, $limit));
        $now = time();
        $query = Db::name('ed_storage_cleanup_queue')
            ->whereIn('status', ['pending', 'processing'])
            ->where('next_retry_time', '<=', $now)
            ->where('locked_until', '<', $now);
        if ($tenantId > 0) {
            $query->where('tenant_id', $tenantId);
        }
        $ids = $query->order('next_retry_time', 'asc')->order('id', 'asc')->limit($limit)->column('id');

        $processed = $deleted = $shared = $retried = $manualReview = 0;
        foreach ($ids as $id) {
            $token = bin2hex(random_bytes(16));
            $claimTime = time();
            $claimed = Db::name('ed_storage_cleanup_queue')
                ->where('id', intval($id))
                ->whereIn('status', ['pending', 'processing'])
                ->where('next_retry_time', '<=', $claimTime)
                ->where('locked_until', '<', $claimTime)
                ->update([
                    'status' => 'processing',
                    'lock_token' => $token,
                    'locked_until' => $claimTime + self::CLAIM_SECONDS,
                    'update_time' => $claimTime,
                ]);
            if (!$claimed) {
                continue;
            }

            $row = Db::name('ed_storage_cleanup_queue')
                ->where('id', intval($id))
                ->where('lock_token', $token)
                ->find();
            if (!$row) {
                continue;
            }

            $processed++;
            try {
                $outcome = self::processClaim($row, $token);
                if (in_array($outcome, ['deleted', 'already_absent'], true)) {
                    $deleted++;
                } elseif ($outcome === 'shared_reference') {
                    $shared++;
                } elseif ($outcome === 'manual_review') {
                    $manualReview++;
                }
            } catch (Throwable $e) {
                $status = self::recordFailure($row, $token, $e);
                if ($status === 'manual_review') {
                    $manualReview++;
                } else {
                    $retried++;
                }
            }
        }

        return [
            'selected' => count($ids),
            'processed' => $processed,
            'deleted' => $deleted,
            'shared_references' => $shared,
            'retried' => $retried,
            'manual_review' => $manualReview,
        ];
    }

    private static function processClaim(array $row, string $token): string
    {
        $tenantId = intval($row['tenant_id'] ?? 0);
        $tenant = self::tenantInfo($tenantId);
        if (!$tenant) {
            self::markManualReview(intval($row['id']), $token, '租户不存在，无法安全确定存储配置');
            return 'manual_review';
        }

        return self::withTenantResultMutationLock(
            $tenantId,
            static fn(): string => self::processClaimUnderLock($row, $token, $tenantId, $tenant),
            5
        );
    }

    private static function processClaimUnderLock(array $row, string $token, int $tenantId, array $tenant): string
    {
        $uri = self::normalizeControlledUri((string)($row['uri'] ?? ''), (string)$tenant['sn']);
        if ($uri === '') {
            self::markManualReview(intval($row['id']), $token, '存储 URI 不在受控生成结果目录，禁止自动删除');
            return 'manual_review';
        }

        if (self::hasLiveReference($tenantId, $uri)) {
            self::markSucceeded(intval($row['id']), $token, 'shared_reference');
            return 'shared_reference';
        }

        $request = request();
        $previousTenantId = $request->tenantId ?? null;
        $previousTenantSn = $request->tenantSn ?? null;
        $previousSource = $request->source ?? null;
        $outcome = 'deleted';
        try {
            // Tenant-prefixed objects may live in tenant-owned storage. Legacy
            // non-prefixed objects were written to the shared system storage.
            // Pin the terminal as well as the tenant ID so a daemon's previous
            // request context can never select another storage namespace.
            self::bindStorageContext($tenant, str_starts_with($uri, 'uploads/tenant/'));
            $driver = new StorageDriver(StorageConfigService::getUploadConfig());
            if (!$driver->delete($uri)) {
                $error = trim((string)$driver->getError());
                if (!self::isAlreadyAbsentError($error)) {
                    throw new RuntimeException($error !== '' ? $error : '存储驱动删除失败');
                }
                $outcome = 'already_absent';
            }
        } catch (Throwable $e) {
            if (!self::isAlreadyAbsentError($e->getMessage())) {
                throw $e;
            }
            $outcome = 'already_absent';
        } finally {
            // Worker requests are reused across tenant jobs; never leak the
            // storage tenant into the next queue item or AI attempt.
            $request->tenantId = $previousTenantId;
            $request->tenantSn = $previousTenantSn;
            $request->source = $previousSource;
        }

        self::markSucceeded(intval($row['id']), $token, $outcome);
        return $outcome;
    }

    private static function hasLiveReference(int $tenantId, string $uri): bool
    {
        $aliases = [$uri, '/' . $uri];
        $query = Db::name('ed_generation_result')
            ->where(function ($query) use ($aliases): void {
                $query->whereIn('file_url', $aliases)->whereOr('thumb_url', 'in', $aliases);
            });

        // Tenant-prefixed paths cannot be shared across tenants after the SN
        // check. Legacy system-storage paths are globally scoped, so protect
        // references from every tenant before deleting them.
        if (str_starts_with($uri, 'uploads/tenant/')) {
            $query->where('tenant_id', $tenantId);
        }
        return $query->count() > 0;
    }

    private static function normalizeControlledUri(string $uri, string $tenantSn): string
    {
        if ($uri === '' || $uri !== trim($uri) || str_contains($uri, "\\") || str_starts_with($uri, '/')) {
            return '';
        }
        if (preg_match('#^https?://#i', $uri) || str_contains($uri, '..') || str_contains($uri, '%')) {
            return '';
        }
        if (!preg_match('#^uploads/(?:tenant/([A-Za-z0-9_-]+)/)?ecom_design/[0-9]{6}/(?:results|video-covers)/[A-Za-z0-9][A-Za-z0-9._-]{0,249}\.([A-Za-z0-9]{2,5})$#D', $uri, $matches)) {
            return '';
        }
        $pathTenantSn = (string)($matches[1] ?? '');
        if ($pathTenantSn !== '' && !hash_equals($tenantSn, $pathTenantSn)) {
            return '';
        }
        $extension = strtolower((string)($matches[2] ?? ''));
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4'], true)) {
            return '';
        }
        return $uri;
    }

    private static function upsertQueueItem(int $tenantId, array $item): void
    {
        $now = time();
        $controlled = (bool)$item['controlled'];
        $values = [
            'uri' => (string)$item['uri'],
            'kind' => (string)$item['kind'],
            'status' => $controlled ? 'pending' : 'manual_review',
            'retry_count' => 0,
            'next_retry_time' => $controlled ? $now : 0,
            'lock_token' => '',
            'locked_until' => 0,
            'last_error' => $controlled ? '' : (string)$item['error'],
            'outcome' => '',
            'update_time' => $now,
            'finish_time' => $controlled ? 0 : $now,
        ];
        $existing = Db::name('ed_storage_cleanup_queue')
            ->where('tenant_id', $tenantId)
            ->where('uri_hash', (string)$item['uri_hash'])
            ->lock(true)
            ->find();
        if ($existing) {
            Db::name('ed_storage_cleanup_queue')
                ->where('id', intval($existing['id']))
                ->update($values);
            return;
        }

        try {
            Db::name('ed_storage_cleanup_queue')->insert(array_merge($values, [
                'tenant_id' => $tenantId,
                'uri_hash' => (string)$item['uri_hash'],
                'create_time' => $now,
            ]));
        } catch (Throwable $e) {
            // Concurrent task deletions may enqueue one shared object. Only
            // absorb a real duplicate; any other insert failure remains fatal
            // so the surrounding task deletion transaction rolls back safely.
            $existing = Db::name('ed_storage_cleanup_queue')
                ->where('tenant_id', $tenantId)
                ->where('uri_hash', (string)$item['uri_hash'])
                ->lock(true)
                ->find();
            if (!$existing) {
                throw $e;
            }
            Db::name('ed_storage_cleanup_queue')
                ->where('id', intval($existing['id']))
                ->update($values);
        }
    }

    private static function recordFailure(array $row, string $token, Throwable $e): string
    {
        $retryCount = intval($row['retry_count'] ?? 0) + 1;
        $message = self::safeError($e->getMessage());
        $manual = $retryCount >= self::MAX_RETRIES;
        $delay = self::RETRY_DELAYS[min($retryCount - 1, count(self::RETRY_DELAYS) - 1)];
        Db::name('ed_storage_cleanup_queue')
            ->where('id', intval($row['id']))
            ->where('lock_token', $token)
            ->update([
                'status' => $manual ? 'manual_review' : 'pending',
                'retry_count' => $retryCount,
                'next_retry_time' => $manual ? 0 : time() + $delay,
                'lock_token' => '',
                'locked_until' => 0,
                'last_error' => $message,
                'outcome' => '',
                'update_time' => time(),
                'finish_time' => $manual ? time() : 0,
            ]);
        Log::error('ecom_design storage cleanup id=' . intval($row['id']) . ' error=' . $message);
        return $manual ? 'manual_review' : 'pending';
    }

    private static function markSucceeded(int $id, string $token, string $outcome): void
    {
        Db::name('ed_storage_cleanup_queue')
            ->where('id', $id)
            ->where('lock_token', $token)
            ->update([
                'status' => 'succeeded',
                'lock_token' => '',
                'locked_until' => 0,
                'last_error' => '',
                'outcome' => $outcome,
                'update_time' => time(),
                'finish_time' => time(),
            ]);
    }

    private static function markManualReview(int $id, string $token, string $message): void
    {
        Db::name('ed_storage_cleanup_queue')
            ->where('id', $id)
            ->where('lock_token', $token)
            ->update([
                'status' => 'manual_review',
                'lock_token' => '',
                'locked_until' => 0,
                'last_error' => self::safeError($message),
                'outcome' => '',
                'update_time' => time(),
                'finish_time' => time(),
            ]);
    }

    private static function tenantInfo(int $tenantId): array
    {
        if ($tenantId <= 0) {
            return [];
        }
        $tenant = Db::name('tenant')->where('id', $tenantId)->field('id,sn')->find();
        if (!$tenant) {
            return [];
        }
        $tenantSn = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($tenant['sn'] ?? ''));
        if ($tenantSn === '') {
            return [];
        }
        return ['id' => $tenantId, 'sn' => $tenantSn];
    }

    private static function bindStorageContext(array $tenant, bool $tenantScoped): void
    {
        if ($tenantScoped) {
            request()->tenantId = intval($tenant['id']);
            request()->tenantSn = (string)$tenant['sn'];
            request()->source = AdminTerminalEnum::TENANT;
            return;
        }

        request()->tenantId = 0;
        request()->tenantSn = '';
        request()->source = AdminTerminalEnum::PLATFORM;
    }

    private static function safeError(string $message): string
    {
        $message = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($message)) ?: '存储清理失败';
        return mb_substr($message, 0, 512);
    }

    private static function isAlreadyAbsentError(string $message): bool
    {
        $message = strtolower(trim($message));
        if ($message === '') {
            return false;
        }
        return preg_match('/\b(?:no such file(?: or directory)?|no such key|nosuchkey|objectnotexist)\b/i', $message) === 1
            || str_contains($message, '文件不存在')
            || str_contains($message, '对象不存在');
    }
}
