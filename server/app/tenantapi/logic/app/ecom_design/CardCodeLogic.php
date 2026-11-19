<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\ecom_design\model\EdCardCode;
use app\ecom_design\model\EdPackage;
use think\facade\Db;

class CardCodeLogic extends BaseLogic
{
    private const EXPORT_LIMIT = 20000;

    public static function generate(array $params)
    {
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $packageCode = trim((string)($params['package_code'] ?? ''));
            $package = self::packageByCode($tenantId, $packageCode);
            if (!$package) {
                throw new \Exception('请选择有效套餐');
            }

            $quantity = intval($params['quantity'] ?? 0);
            if ($quantity < 1 || $quantity > 1000) {
                throw new \Exception('生成数量须在1-1000之间');
            }

            $prefix = strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', (string)($params['prefix'] ?? 'ED')));
            $prefix = substr($prefix ?: 'ED', 0, 8);
            $expireTime = 0;
            if (!empty($params['expire_time'])) {
                $expireTime = intval(strtotime((string)$params['expire_time']));
                if ($expireTime <= time()) {
                    throw new \Exception('有效期必须晚于当前时间');
                }
            }

            $batchNo = 'CARD' . date('YmdHis') . mt_rand(1000, 9999);
            $now = time();
            $data = [];
            for ($i = 0; $i < $quantity; $i++) {
                $data[] = [
                    'tenant_id' => $tenantId,
                    'batch_no' => $batchNo,
                    'code' => self::makeCode($tenantId, $prefix),
                    'package_code' => (string)$package['code'],
                    'package_name' => (string)$package['name'],
                    'status' => 0,
                    'max_use_count' => 1,
                    'use_count' => 0,
                    'expire_time' => $expireTime,
                    'use_user_id' => 0,
                    'use_order_id' => 0,
                    'use_time' => 0,
                    'remark' => trim((string)($params['remark'] ?? '')),
                    'create_time' => $now,
                    'update_time' => $now,
                ];
            }

            (new EdCardCode())->saveAll($data);
            Db::commit();
            return [
                'count' => $quantity,
                'batch_no' => $batchNo,
                'package_code' => (string)$package['code'],
                'package_name' => (string)$package['name'],
            ];
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function export(array $params)
    {
        try {
            $query = (new EdCardCode())->withoutGlobalScope(['tenantId'])
                ->where('tenant_id', self::currentTenantId());

            $code = trim((string)($params['code'] ?? ''));
            if ($code !== '') {
                $query->where('code', 'like', '%' . $code . '%');
            }
            $batchNo = trim((string)($params['batch_no'] ?? ''));
            if ($batchNo !== '') {
                $query->where('batch_no', 'like', '%' . $batchNo . '%');
            }
            $packageCode = trim((string)($params['package_code'] ?? ''));
            if ($packageCode !== '') {
                $query->where('package_code', $packageCode);
            }
            $status = $params['status'] ?? '';
            if ($status !== '' && $status !== null) {
                $query->where('status', intval($status));
            }

            $count = (clone $query)->count();
            $lists = $query->order('id', 'desc')->limit(self::EXPORT_LIMIT)->select()->toArray();
            return [
                'lists' => $lists,
                'count' => $count,
                'limit' => self::EXPORT_LIMIT,
                'truncated' => $count > self::EXPORT_LIMIT,
            ];
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function disable(array $params): bool
    {
        try {
            $ids = self::normalizeIds($params['ids'] ?? []);
            if (!$ids) {
                self::setError('请选择要作废的卡密');
                return false;
            }
            $count = EdCardCode::where('tenant_id', self::currentTenantId())
                ->whereIn('id', $ids)
                ->where('status', 0)
                ->update(['status' => 2, 'update_time' => time()]);
            if ($count <= 0) {
                self::setError('没有可作废的卡密');
                return false;
            }
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function delete(array $params): bool
    {
        try {
            $ids = self::normalizeIds($params['ids'] ?? []);
            if (!$ids) {
                self::setError('请选择要删除的卡密');
                return false;
            }
            $tenantId = self::currentTenantId();
            Db::transaction(function () use ($ids, $tenantId): void {
                $cards = (new EdCardCode())->withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->lock(true)
                    ->select()
                    ->toArray();
                if (count($cards) !== count($ids)) {
                    throw new \RuntimeException('部分卡密不存在或不属于当前租户');
                }
                foreach ($cards as $card) {
                    if (
                        intval($card['status'] ?? 0) === 1
                        || intval($card['use_count'] ?? 0) > 0
                        || intval($card['use_user_id'] ?? 0) > 0
                        || intval($card['use_order_id'] ?? 0) > 0
                        || intval($card['use_time'] ?? 0) > 0
                    ) {
                        throw new \RuntimeException('已使用的卡密不能删除');
                    }
                }
                $deleted = (new EdCardCode())->withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->delete();
                if (intval($deleted) !== count($ids)) {
                    throw new \RuntimeException('卡密删除失败，本次操作已回滚');
                }
            });
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function packageByCode(int $tenantId, string $code): array
    {
        if ($code === '') {
            return [];
        }
        $rows = (new EdPackage())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('code', $code)
            ->where('status', 1)
            ->order('tenant_id', 'asc')
            ->select()
            ->toArray();
        $package = [];
        foreach ($rows as $row) {
            $package = $row;
        }
        return $package;
    }

    private static function makeCode(int $tenantId, string $prefix): string
    {
        do {
            $code = $prefix . strtoupper(bin2hex(random_bytes(7)));
            $exists = (new EdCardCode())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'code' => $code])
                ->count();
        } while ($exists > 0);
        return $code;
    }

    private static function normalizeIds($ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array)$ids))));
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }
}
