<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdPackage;
use app\ecom_design\model\EdCardCode;
use app\ecom_design\model\EdPackageOrder;
use app\ecom_design\model\EdUserPackage;
use think\facade\Db;

class PackageLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdPackage::class;
    protected static $optionFields = 'id,code,name,product_type,icon,tag,tag_color,price,credit_amount,billing_cycle,duration_days,generation_quota,analysis_quota,video_quota,concurrent_limit';
    protected static $fields = [
        'code' => '',
        'name' => '',
        'product_type' => 'package',
        'icon' => '',
        'tag' => '',
        'tag_color' => '#6654ff',
        'price' => 0,
        'credit_amount' => 0,
        'billing_cycle' => 'monthly',
        'duration_days' => 30,
        'generation_quota' => 0,
        'analysis_quota' => 0,
        'video_quota' => 0,
        'concurrent_limit' => 1,
        'features' => '',
        'desc' => '',
        'sort' => 0,
        'status' => 1,
    ];

    public static function options(array $params = []): array
    {
        $rows = parent::options($params);
        $type = trim((string)($params['product_type'] ?? ''));
        if (!in_array($type, ['package', 'credit'], true)) {
            return $rows;
        }
        return array_values(array_filter($rows, static function (array $row) use ($type): bool {
            // product_type 上线前的历史套餐（如 pro）按额度套餐处理。
            $rowType = trim((string)($row['product_type'] ?? ''));
            return ($rowType !== '' ? $rowType : 'package') === $type;
        }));
    }

    public static function add(array $params): bool
    {
        $params = self::normalizeProduct($params);
        $params['features'] = self::normalizeFeatures($params['features'] ?? '');
        if (self::hasError()) {
            return false;
        }
        return parent::add($params);
    }

    public static function edit(array $params): bool
    {
        $params = self::normalizeProduct($params);
        $params['features'] = self::normalizeFeatures($params['features'] ?? '');
        if (self::hasError()) {
            return false;
        }
        $tenantId = static::currentTenantId();
        $package = EdPackage::where(['tenant_id' => $tenantId, 'id' => intval($params['id'] ?? 0)])
            ->findOrEmpty()
            ->toArray();
        if (!$package) {
            self::setError('套餐不存在');
            return false;
        }
        $oldCode = trim((string)($package['code'] ?? ''));
        $newCode = trim((string)($params['code'] ?? ''));
        if (($package['product_type'] ?? 'package') !== ($params['product_type'] ?? 'package')) {
            self::setError('方案类型创建后不可修改');
            return false;
        }
        if ($oldCode !== $newCode && self::isReferenced($tenantId, $oldCode)) {
            self::setError('套餐已被用户、订单或卡密使用，不能修改套餐编码');
            return false;
        }
        return parent::edit($params);
    }

    public static function delete(array $params): bool
    {
        try {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($params['id'] ?? [])))));
            if (!$ids) {
                throw new \RuntimeException('请选择要删除的套餐');
            }
            $tenantId = static::currentTenantId();
            Db::transaction(function () use ($ids, $tenantId): void {
                $packages = (new EdPackage())->withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->lock(true)
                    ->select()
                    ->toArray();
                if (count($packages) !== count($ids)) {
                    throw new \RuntimeException('部分套餐不存在或不属于当前租户');
                }
                foreach ($packages as $package) {
                    $code = trim((string)($package['code'] ?? ''));
                    if (self::isReferenced($tenantId, $code, true)) {
                        throw new \RuntimeException('套餐“' . ($package['name'] ?? $code) . '”已有用户、订单或卡密关联，请改为禁用');
                    }
                }
                $deleted = (new EdPackage())->withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->delete();
                if (intval($deleted) !== count($ids)) {
                    throw new \RuntimeException('套餐删除失败，本次操作已回滚');
                }
            });
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function isReferenced(int $tenantId, string $packageCode, bool $lock = false): bool
    {
        if ($packageCode === '') {
            return false;
        }
        $userPackageQuery = (new EdUserPackage())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'package_code' => $packageCode]);
        if ($lock) {
            $userPackageQuery->lock(true);
        }
        $userPackage = $userPackageQuery->findOrEmpty();
        if (!$userPackage->isEmpty()) {
            return true;
        }
        $packageOrderQuery = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'package_code' => $packageCode]);
        if ($lock) {
            $packageOrderQuery->lock(true);
        }
        $packageOrder = $packageOrderQuery->findOrEmpty();
        if (!$packageOrder->isEmpty()) {
            return true;
        }
        $cardCodeQuery = (new EdCardCode())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'package_code' => $packageCode]);
        if ($lock) {
            $cardCodeQuery->lock(true);
        }
        return !$cardCodeQuery->findOrEmpty()->isEmpty();
    }

    private static function normalizeFeatures($value): string
    {
        if (is_array($value)) {
            $items = $value;
        } else {
            $text = trim((string)$value);
            if ($text === '') {
                return '';
            }
            $decoded = json_decode($text, true);
            $items = is_array($decoded) ? $decoded : (preg_split('/\R|[；;]/u', $text) ?: []);
        }

        $normalized = [];
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                self::setError('套餐权益只支持逐条填写文本');
                return '';
            }
            $item = trim((string)$item);
            if ($item === '') {
                continue;
            }
            if (mb_strlen($item) > 100) {
                self::setError('单条套餐权益不能超过100个字符');
                return '';
            }
            if (!in_array($item, $normalized, true)) {
                $normalized[] = $item;
            }
        }
        if (count($normalized) > 30) {
            self::setError('套餐权益最多填写30条');
            return '';
        }
        return implode("\n", $normalized);
    }

    private static function normalizeProduct(array $params): array
    {
        $type = (string)($params['product_type'] ?? 'package');
        $params['product_type'] = $type === 'credit' ? 'credit' : 'package';
        $color = trim((string)($params['tag_color'] ?? ''));
        $params['tag_color'] = preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? strtoupper($color) : '#6654FF';
        if ($params['product_type'] === 'credit') {
            $params['billing_cycle'] = 'one_time';
            $params['duration_days'] = 0;
            $params['generation_quota'] = 0;
            $params['analysis_quota'] = 0;
            $params['video_quota'] = 0;
            $params['concurrent_limit'] = 1;
            $params['credit_amount'] = max(0, intval($params['credit_amount'] ?? 0));
        } else {
            $params['credit_amount'] = 0;
        }
        return $params;
    }
}
