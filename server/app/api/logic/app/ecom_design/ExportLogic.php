<?php
namespace app\api\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\common\service\FileService;
use app\ecom_design\model\EdExportRecord;
use app\ecom_design\service\ExportPackageService;
use app\ecom_design\service\NotificationService;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use Throwable;

class ExportLogic extends BaseLogic
{
    private const CREATE_WINDOW_SECONDS = 600;
    private const USER_CREATE_LIMIT = 10;
    private const TENANT_CREATE_LIMIT = 200;
    private const USER_ACTIVE_LIMIT = 3;
    private const TENANT_ACTIVE_LIMIT = 50;
    private const USER_DAILY_ITEM_BUDGET = 500;
    private const TENANT_DAILY_ITEM_BUDGET = 10000;

    public static function create(array $params, int $userId = 0)
    {
        try {
            $tenantId = self::currentTenantId();
            self::assertIdentity($tenantId, $userId);
            self::rejectExternalFileInput($params);
            $resultIds = self::normalizeInputResultIds($params['result_ids'] ?? null);
            $results = self::ownedResults($tenantId, $userId, $resultIds);
            $resultSnapshot = self::encodeResultIds($resultIds);
            $createLock = self::acquireCreateLock($tenantId);
            try {
                self::consumeCreateRate($tenantId, $userId);
                $reusable = self::findReusableRecord($tenantId, $userId, $resultSnapshot);
                if ($reusable) {
                    return self::formatRecord($reusable);
                }

                self::assertActiveCapacity($tenantId, $userId);
                $budget = self::reserveDailyBudget($tenantId, $userId, count($resultIds));
                try {
                    $now = time();
                    $record = EdExportRecord::create([
                        'tenant_id' => $tenantId,
                        'user_id' => $userId,
                        'export_no' => self::makeExportNo(),
                        'name' => self::recordName((string)($params['name'] ?? ''), $results),
                        'result_ids' => $resultSnapshot,
                        'item_count' => count($resultIds),
                        'file_path' => '',
                        'file_name' => '',
                        'file_size' => 0,
                        'status' => 'queued',
                        'progress' => 0,
                        'error' => '',
                        'expire_time' => 0,
                        'attempt_count' => 0,
                        'lock_token' => '',
                        'locked_until' => 0,
                        'create_time' => $now,
                        'update_time' => $now,
                        'finish_time' => 0,
                        'delete_time' => 0,
                    ]);
                } catch (Throwable $e) {
                    self::rollbackDailyBudget($budget);
                    throw $e;
                }
                return self::formatRecord($record->toArray());
            } finally {
                self::releaseCreateLock($createLock);
            }
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function lists(array $params, int $userId = 0): array
    {
        $tenantId = self::currentTenantId();
        if ($tenantId <= 0 || $userId <= 0) {
            return ['lists' => [], 'count' => 0, 'page_no' => 1, 'page_size' => 20, 'stats' => self::emptyStats()];
        }
        self::normalizeExpired($tenantId, $userId);
        $pageNo = max(1, intval($params['page_no'] ?? $params['page'] ?? 1));
        $pageSize = max(1, min(100, intval($params['page_size'] ?? $params['limit'] ?? 20)));
        $status = self::normalizeFilter((string)($params['status'] ?? 'all'));

        $countQuery = self::ownedQuery($tenantId, $userId);
        self::applyStatusFilter($countQuery, $status);
        $count = intval($countQuery->count());

        $listQuery = self::ownedQuery($tenantId, $userId);
        self::applyStatusFilter($listQuery, $status);
        $rows = $listQuery
            ->order('id', 'desc')
            ->limit(($pageNo - 1) * $pageSize, $pageSize)
            ->select()
            ->toArray();

        return [
            'lists' => array_map(fn($row) => self::formatRecord($row), $rows),
            'count' => $count,
            'page_no' => $pageNo,
            'page_size' => $pageSize,
            'more' => $pageNo * $pageSize < $count,
            'stats' => self::statsData($tenantId, $userId),
        ];
    }

    public static function stats(int $userId = 0): array
    {
        $tenantId = self::currentTenantId();
        if ($tenantId <= 0 || $userId <= 0) {
            return self::emptyStats();
        }
        self::normalizeExpired($tenantId, $userId);
        return self::statsData($tenantId, $userId);
    }

    public static function detail(array $params, int $userId = 0): array
    {
        $tenantId = self::currentTenantId();
        if ($tenantId <= 0 || $userId <= 0) {
            return [];
        }
        self::normalizeExpired($tenantId, $userId);
        $record = self::ownedRecord($tenantId, $userId, intval($params['id'] ?? 0));
        return $record ? self::formatRecord($record) : [];
    }

    public static function repack(array $params, int $userId = 0)
    {
        try {
            $tenantId = self::currentTenantId();
            self::assertIdentity($tenantId, $userId);
            self::normalizeExpired($tenantId, $userId);
            $id = self::positiveId($params['id'] ?? 0, '导出记录ID无效');
            $record = self::ownedRecord($tenantId, $userId, $id);
            if (!$record) {
                throw new RuntimeException('导出记录不存在');
            }
            if (!in_array((string)$record['status'], ['failed', 'expired'], true)) {
                throw new RuntimeException('只能对打包失败或已过期的记录重新打包');
            }
            $resultIds = self::decodeStoredResultIds($record['result_ids'] ?? '');
            self::ownedResults($tenantId, $userId, $resultIds);
            $resultSnapshot = self::encodeResultIds($resultIds);
            $createLock = self::acquireCreateLock($tenantId);
            try {
                $current = self::ownedRecord($tenantId, $userId, $id);
                if (!$current) {
                    throw new RuntimeException('导出记录不存在');
                }
                if (!in_array((string)$current['status'], ['failed', 'expired'], true)) {
                    throw new RuntimeException('导出记录状态已变更，请刷新后重试');
                }
                self::consumeCreateRate($tenantId, $userId);
                $reusable = self::findReusableRecord($tenantId, $userId, $resultSnapshot, $id);
                if ($reusable) {
                    return self::formatRecord($reusable);
                }

                self::assertActiveCapacity($tenantId, $userId);
                $budget = self::reserveDailyBudget($tenantId, $userId, count($resultIds));
                try {
                    $updated = Db::name('ed_export_record')
                        ->where('id', $id)
                        ->where('tenant_id', $tenantId)
                        ->where('user_id', $userId)
                        ->where('delete_time', 0)
                        ->where('status', (string)$current['status'])
                        ->update([
                            'status' => 'queued',
                            'progress' => 0,
                            'error' => '',
                            'expire_time' => 0,
                            'attempt_count' => 0,
                            'lock_token' => '',
                            'locked_until' => 0,
                            'finish_time' => 0,
                            'update_time' => time(),
                        ]);
                    if (!$updated) {
                        throw new RuntimeException('导出记录状态已变更，请刷新后重试');
                    }
                } catch (Throwable $e) {
                    self::rollbackDailyBudget($budget);
                    throw $e;
                }
                return self::formatRecord(self::ownedRecord($tenantId, $userId, $id));
            } finally {
                self::releaseCreateLock($createLock);
            }
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function delete(array $params, int $userId = 0): bool
    {
        try {
            $tenantId = self::currentTenantId();
            self::assertIdentity($tenantId, $userId);
            $id = self::positiveId($params['id'] ?? 0, '导出记录ID无效');
            $deleted = self::deleteOwnedRecord($tenantId, $userId, $id);
            if ($deleted === false) {
                throw new RuntimeException('导出包文件删除失败，请稍后重试');
            }
            return true;
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function clearExpired(int $userId = 0)
    {
        try {
            $tenantId = self::currentTenantId();
            self::assertIdentity($tenantId, $userId);
            self::normalizeExpired($tenantId, $userId);
            $ids = self::ownedQuery($tenantId, $userId)
                ->where('status', 'expired')
                ->order('id', 'asc')
                ->column('id');
            $cleared = 0;
            $failed = 0;
            foreach ($ids as $id) {
                $deleted = self::deleteOwnedRecord($tenantId, $userId, intval($id));
                $deleted === false ? $failed++ : $cleared++;
            }
            return ['count' => $cleared, 'failed' => $failed];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function downloadInfo(array $params, int $userId = 0)
    {
        try {
            $tenantId = self::currentTenantId();
            self::assertIdentity($tenantId, $userId);
            self::normalizeExpired($tenantId, $userId);
            $id = self::positiveId($params['id'] ?? 0, '导出记录ID无效');
            $record = self::ownedRecord($tenantId, $userId, $id);
            if (!$record) {
                throw new RuntimeException('导出记录不存在');
            }
            if ((string)$record['status'] !== 'ready' || intval($record['expire_time'] ?? 0) <= time()) {
                throw new RuntimeException('导出包尚未可下载或已过期');
            }
            $path = ExportPackageService::resolvePackagePath((string)$record['file_path']);
            if ($path === '') {
                $storagePath = ExportPackageService::storagePackagePath((string)$record['file_path']);
                if ($storagePath !== '') {
                    $fileName = preg_replace('~[\x00-\x1F\x7F/\\\\\r\n]+~u', '-', (string)$record['file_name']) ?: 'ecom-design-export.zip';
                    return ['url' => FileService::getFileUrl($storagePath), 'name' => $fileName];
                }
                $failed = Db::name('ed_export_record')
                    ->where('id', $id)
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $userId)
                    ->where('status', 'ready')
                    ->update(['status' => 'failed', 'error' => '导出包文件不存在', 'update_time' => time()]);
                if ($failed) {
                    NotificationService::notifyExport($record, 'failed');
                }
                throw new RuntimeException('导出包文件不存在，请重新打包');
            }
            $fileName = preg_replace('~[\x00-\x1F\x7F/\\\\\r\n]+~u', '-', (string)$record['file_name']) ?: 'ecom-design-export.zip';
            return ['path' => $path, 'name' => $fileName];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function ownedResults(int $tenantId, int $userId, array $resultIds): array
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
            ->field('r.id,r.task_id,r.result_type,r.file_url,t.task_no,t.request_payload')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[intval($row['id'])] = $row;
        }
        $ordered = [];
        foreach ($resultIds as $resultId) {
            if (!isset($map[$resultId])) {
                throw new RuntimeException('只能导出当前租户下本人已成功且文件有效的生成结果');
            }
            $ordered[] = $map[$resultId];
        }
        return $ordered;
    }

    private static function normalizeInputResultIds($value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('result_ids 必须是生成结果 ID 数组，不接受 URL');
        }
        if (count($value) > ExportPackageService::MAX_ITEMS) {
            throw new RuntimeException('每个导出包最多选择 100 个结果');
        }
        $ids = [];
        foreach ($value as $id) {
            if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || intval($id) <= 0) {
                throw new RuntimeException('result_ids 只能包含正整数 ID，不接受 URL');
            }
            $ids[intval($id)] = intval($id);
        }
        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);
        if (count($ids) < ExportPackageService::MIN_ITEMS || count($ids) > ExportPackageService::MAX_ITEMS) {
            throw new RuntimeException('请选择 2 到 100 个不同的生成结果');
        }
        return $ids;
    }

    private static function decodeStoredResultIds($value): array
    {
        $decoded = json_decode((string)$value, true);
        return self::normalizeInputResultIds($decoded);
    }

    private static function rejectExternalFileInput(array $params): void
    {
        foreach (['url', 'urls', 'file_url', 'file_urls', 'files'] as $key) {
            if (array_key_exists($key, $params) && !empty($params[$key])) {
                throw new RuntimeException('导出接口仅接受 result_ids，不接受 URL 或客户端文件路径');
            }
        }
    }

    private static function deleteOwnedRecord(int $tenantId, int $userId, int $id): ?bool
    {
        $record = Db::transaction(function () use ($tenantId, $userId, $id) {
            $row = Db::name('ed_export_record')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->where('user_id', $userId)
                ->where('delete_time', 0)
                ->lock(true)
                ->find();
            if (!$row) {
                return [];
            }
            $deleteTime = time();
            Db::name('ed_export_record')->where('id', $id)->update([
                'status' => 'cancelled',
                'lock_token' => '',
                'locked_until' => 0,
                'delete_time' => $deleteTime,
                'update_time' => $deleteTime,
            ]);
            $row['_previous_status'] = (string)$row['status'];
            $row['delete_time'] = $deleteTime;
            return $row;
        });
        if (!$record) {
            // 删除保持幂等：不区分记录不存在、已删除或不属于当前用户。
            return null;
        }
        if (!ExportPackageService::deletePackageFile((string)($record['file_path'] ?? ''))) {
            $restoreStatus = in_array($record['_previous_status'], ['queued', 'packing'], true)
                ? 'queued'
                : $record['_previous_status'];
            Db::name('ed_export_record')->where('id', $id)->where('delete_time', intval($record['delete_time']))->update([
                'status' => $restoreStatus,
                'error' => '删除导出包文件失败',
                'delete_time' => 0,
                'update_time' => time(),
            ]);
            return false;
        }
        Db::name('ed_export_record')
            ->where('id', $id)
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'cancelled')
            ->where('delete_time', intval($record['delete_time']))
            ->delete();
        return true;
    }

    private static function encodeResultIds(array $resultIds): string
    {
        return json_encode(
            $resultIds,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    private static function findReusableRecord(
        int $tenantId,
        int $userId,
        string $resultSnapshot,
        int $excludeId = 0
    ): array
    {
        $base = Db::name('ed_export_record')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('delete_time', 0)
            ->where('result_ids', $resultSnapshot);
        if ($excludeId > 0) {
            $base->where('id', '<>', $excludeId);
        }

        $readyQuery = clone $base;
        $readyRecords = $readyQuery
            ->where('status', 'ready')
            ->where('expire_time', '>', time())
            ->where('file_path', '<>', '')
            ->where('file_size', '>', 0)
            ->order('id', 'desc')
            ->limit(50)
            ->select()
            ->toArray();
        foreach ($readyRecords as $ready) {
            $filePath = (string)($ready['file_path'] ?? '');
            if (ExportPackageService::resolvePackagePath($filePath) !== ''
                || ExportPackageService::storagePackagePath($filePath) !== '') {
                return $ready;
            }
        }

        $activeQuery = clone $base;
        $active = $activeQuery
            ->whereIn('status', ['queued', 'packing'])
            ->order('id', 'desc')
            ->find();
        return $active ?: [];
    }

    private static function assertActiveCapacity(int $tenantId, int $userId): void
    {
        $userActive = intval(Db::name('ed_export_record')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('delete_time', 0)
            ->whereIn('status', ['queued', 'packing'])
            ->count());
        if ($userActive >= self::USER_ACTIVE_LIMIT) {
            throw new RuntimeException('当前账号同时打包的导出任务已达上限，请等待已有任务完成');
        }

        $tenantActive = intval(Db::name('ed_export_record')
            ->where('tenant_id', $tenantId)
            ->where('delete_time', 0)
            ->whereIn('status', ['queued', 'packing'])
            ->count());
        if ($tenantActive >= self::TENANT_ACTIVE_LIMIT) {
            throw new RuntimeException('当前租户同时打包的导出任务已达上限，请稍后再试');
        }
    }

    private static function acquireCreateLock(int $tenantId): string
    {
        $lockName = 'ed_export_create_' . substr(hash('sha256', (string)$tenantId), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('导出请求正在结算，请稍后再试');
        }
        return $lockName;
    }

    private static function releaseCreateLock(string $lockName): void
    {
        try {
            Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
        } catch (Throwable) {
            // 当前连接关闭时 MySQL 会自动释放命名锁。
        }
    }

    private static function consumeCreateRate(int $tenantId, int $userId): void
    {
        $now = time();
        $windowStart = $now - self::CREATE_WINDOW_SECONDS;
        $scopes = [
            [
                'key' => 'ecom_design:export:create:user:' . $tenantId . ':' . $userId,
                'limit' => self::USER_CREATE_LIMIT,
                'baseline' => self::recentCreatedCount($tenantId, $userId, $windowStart),
                'message' => '当前账号导出请求过于频繁，请稍后再试',
            ],
            [
                'key' => 'ecom_design:export:create:tenant:' . $tenantId,
                'limit' => self::TENANT_CREATE_LIMIT,
                'baseline' => self::recentCreatedCount($tenantId, 0, $windowStart),
                'message' => '当前租户导出请求过于频繁，请稍后再试',
            ],
        ];
        $pending = [];
        foreach ($scopes as $scope) {
            try {
                $cached = Cache::get($scope['key'], null);
            } catch (Throwable $e) {
                throw new RuntimeException('导出频率状态暂不可用，请稍后再试', 0, $e);
            }
            if (!is_array($cached) || intval($cached['expires_at'] ?? 0) <= $now) {
                $count = intval($scope['baseline']);
                $expiresAt = $now + self::CREATE_WINDOW_SECONDS;
            } else {
                $count = max(intval($scope['baseline']), intval($cached['count'] ?? 0));
                $expiresAt = intval($cached['expires_at']);
            }
            if ($count >= intval($scope['limit'])) {
                throw new RuntimeException((string)$scope['message']);
            }
            $pending[] = [
                'key' => (string)$scope['key'],
                'value' => ['count' => $count + 1, 'expires_at' => $expiresAt],
                'ttl' => max(1, $expiresAt - $now),
            ];
        }

        foreach ($pending as $state) {
            try {
                $saved = Cache::set($state['key'], $state['value'], $state['ttl']);
            } catch (Throwable $e) {
                throw new RuntimeException('导出频率状态暂不可用，请稍后再试', 0, $e);
            }
            if ($saved === false) {
                throw new RuntimeException('导出频率状态暂不可用，请稍后再试');
            }
        }
    }

    private static function recentCreatedCount(
        int $tenantId,
        int $userId,
        int $windowStart
    ): int
    {
        $query = Db::name('ed_export_record')
            ->where('tenant_id', $tenantId)
            ->where('create_time', '>=', $windowStart);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        return intval($query->count());
    }

    private static function reserveDailyBudget(int $tenantId, int $userId, int $items): array
    {
        if ($items <= 0) {
            throw new RuntimeException('导出结果数量无效');
        }
        $date = date('Ymd');
        $userKey = 'ecom_design:export:items:user:' . $tenantId . ':' . $userId . ':' . $date;
        $tenantKey = 'ecom_design:export:items:tenant:' . $tenantId . ':' . $date;
        try {
            $userPrevious = Cache::get($userKey, null);
            $tenantPrevious = Cache::get($tenantKey, null);
        } catch (Throwable $e) {
            throw new RuntimeException('导出预算状态暂不可用，请稍后再试', 0, $e);
        }
        $userCurrent = max(
            intval($userPrevious ?? 0),
            self::dailyRecordedItems($tenantId, $userId)
        );
        $tenantCurrent = max(
            intval($tenantPrevious ?? 0),
            self::dailyRecordedItems($tenantId, 0)
        );
        if ($userCurrent + $items > self::USER_DAILY_ITEM_BUDGET) {
            throw new RuntimeException('当前账号今日导出结果数量已达上限');
        }
        if ($tenantCurrent + $items > self::TENANT_DAILY_ITEM_BUDGET) {
            throw new RuntimeException('当前租户今日导出结果数量已达上限');
        }

        $ttl = max(3600, intval(strtotime('tomorrow')) - time() + 3600);
        try {
            if (Cache::set($userKey, $userCurrent + $items, $ttl) === false) {
                throw new RuntimeException('无法保存账号导出预算');
            }
            if (Cache::set($tenantKey, $tenantCurrent + $items, $ttl) === false) {
                throw new RuntimeException('无法保存租户导出预算');
            }
        } catch (Throwable $e) {
            self::restoreCacheValue($tenantKey, $tenantPrevious, $ttl);
            self::restoreCacheValue($userKey, $userPrevious, $ttl);
            throw new RuntimeException('导出预算状态暂不可用，请稍后再试', 0, $e);
        }

        return [
            'user_key' => $userKey,
            'tenant_key' => $tenantKey,
            'user_previous' => $userPrevious,
            'tenant_previous' => $tenantPrevious,
            'ttl' => $ttl,
        ];
    }

    private static function rollbackDailyBudget(array $reservation): void
    {
        $ttl = max(1, intval($reservation['ttl'] ?? 1));
        self::restoreCacheValue(
            (string)($reservation['tenant_key'] ?? ''),
            $reservation['tenant_previous'] ?? null,
            $ttl
        );
        self::restoreCacheValue(
            (string)($reservation['user_key'] ?? ''),
            $reservation['user_previous'] ?? null,
            $ttl
        );
    }

    private static function restoreCacheValue(string $key, $previous, int $ttl): void
    {
        if ($key === '') {
            return;
        }
        try {
            if ($previous === null) {
                Cache::delete($key);
            } else {
                Cache::set($key, $previous, max(1, $ttl));
            }
        } catch (Throwable) {
            // 预算回滚为尽力操作；数据库写入仍会因原异常中止。
        }
    }

    private static function dailyRecordedItems(int $tenantId, int $userId): int
    {
        $dayStart = strtotime('today');
        $dayEnd = strtotime('tomorrow');
        $query = Db::name('ed_export_record')
            ->where('tenant_id', $tenantId)
            ->where('create_time', '>=', $dayStart)
            ->where('create_time', '<', $dayEnd);
        if ($userId > 0) {
            $query->where('user_id', $userId);
        }
        return intval($query->sum('item_count'));
    }

    private static function normalizeExpired(int $tenantId, int $userId): void
    {
        Db::name('ed_export_record')
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('delete_time', 0)
            ->where('status', 'ready')
            ->where('expire_time', '>', 0)
            ->where('expire_time', '<=', time())
            ->update(['status' => 'expired', 'update_time' => time()]);
    }

    private static function ownedQuery(int $tenantId, int $userId)
    {
        return (new EdExportRecord())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('delete_time', 0)
            ->where('status', '<>', 'cancelled');
    }

    private static function ownedRecord(int $tenantId, int $userId, int $id): array
    {
        if ($id <= 0) {
            return [];
        }
        $record = self::ownedQuery($tenantId, $userId)->where('id', $id)->find();
        return $record ? $record->toArray() : [];
    }

    private static function applyStatusFilter($query, string $status): void
    {
        if ($status === 'packing') {
            $query->whereIn('status', ['queued', 'packing']);
        } elseif ($status !== 'all') {
            $query->where('status', $status);
        }
    }

    private static function statsData(int $tenantId, int $userId): array
    {
        $rows = self::ownedQuery($tenantId, $userId)
            ->field('status,COUNT(*) AS aggregate_count')
            ->group('status')
            ->select()
            ->toArray();
        $stats = self::emptyStats();
        foreach ($rows as $row) {
            $count = intval($row['aggregate_count'] ?? 0);
            $stats['total'] += $count;
            $status = (string)($row['status'] ?? '');
            if (in_array($status, ['queued', 'packing'], true)) {
                $stats['packing'] += $count;
            } elseif (array_key_exists($status, $stats)) {
                $stats[$status] += $count;
            }
        }
        return $stats;
    }

    private static function emptyStats(): array
    {
        return ['total' => 0, 'ready' => 0, 'packing' => 0, 'expired' => 0, 'failed' => 0];
    }

    private static function formatRecord(array $record): array
    {
        $status = (string)($record['status'] ?? 'failed');
        if (in_array($status, ['queued', 'packing'], true)) {
            $status = 'packing';
        } elseif ($status === 'ready' && intval($record['expire_time'] ?? 0) > 0 && intval($record['expire_time']) <= time()) {
            $status = 'expired';
        }
        $fileSize = intval($record['file_size'] ?? 0);
        $createdAt = self::formatTime($record['create_time'] ?? 0);
        $expireAt = self::formatTime($record['expire_time'] ?? 0);
        return [
            'id' => intval($record['id'] ?? 0),
            'export_no' => (string)($record['export_no'] ?? ''),
            'name' => (string)($record['name'] ?? ''),
            'format' => 'zip',
            'items' => intval($record['item_count'] ?? 0),
            'item_count' => intval($record['item_count'] ?? 0),
            'file_size' => $fileSize,
            'size' => self::formatBytes($fileSize),
            'status' => $status,
            'progress' => intval($record['progress'] ?? 0),
            'error' => (string)($record['error'] ?? ''),
            'error_message' => (string)($record['error'] ?? ''),
            'created_at' => $createdAt,
            'createdAt' => $createdAt,
            'expire_at' => $expireAt,
            'expireAt' => $expireAt,
            'expires_at' => $expireAt,
            'expire_time' => intval($record['expire_time'] ?? 0),
            'can_download' => $status === 'ready',
            'can_repack' => in_array($status, ['expired', 'failed'], true),
            'poll_after' => $status === 'packing' ? 2 : 0,
        ];
    }

    private static function recordName(string $requested, array $results): string
    {
        $name = trim($requested);
        if ($name === '' && $results) {
            $payload = json_decode((string)($results[0]['request_payload'] ?? ''), true);
            $productName = is_array($payload) ? trim((string)($payload['product_name'] ?? '')) : '';
            $name = $productName !== '' ? $productName : 'AI电商设计-' . (string)($results[0]['task_no'] ?? '');
        }
        $name = preg_replace('~[\x00-\x1F\x7F/\\\\\r\n]+~u', '-', $name) ?: 'AI电商设计导出';
        return function_exists('mb_substr') ? mb_substr($name, 0, 100) : substr($name, 0, 100);
    }

    private static function normalizeFilter(string $status): string
    {
        $status = strtolower(trim($status));
        return in_array($status, ['all', 'ready', 'packing', 'expired', 'failed'], true) ? $status : 'all';
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $index = min(intval(floor(log($bytes, 1024))), count($units) - 1);
        $value = number_format($bytes / (1024 ** $index), $index === 0 ? 0 : 1, '.', '');
        if ($index > 0) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        return $value . ' ' . $units[$index];
    }

    private static function formatTime($value): string
    {
        if ($value instanceof \DateTimeInterface) {
            $timestamp = $value->getTimestamp();
        } elseif (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $timestamp = intval($value);
        } else {
            $timestamp = strtotime(trim((string)$value)) ?: 0;
        }
        return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '';
    }

    private static function makeExportNo(): string
    {
        return 'EDEX' . date('YmdHis') . strtoupper(bin2hex(random_bytes(6)));
    }

    private static function positiveId($value, string $message): int
    {
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || intval($value) <= 0) {
            throw new RuntimeException($message);
        }
        return intval($value);
    }

    private static function assertIdentity(int $tenantId, int $userId): void
    {
        if ($tenantId <= 0) {
            throw new RuntimeException('租户不存在');
        }
        if ($userId <= 0) {
            throw new RuntimeException('请先登录后再操作');
        }
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }
}
