<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\cache\TenantAdminAuthCache;
use app\common\logic\BaseLogic;
use app\ecom_design\service\TenantDefaultDataService;
use think\helper\Str;

abstract class BaseEdCrudLogic extends BaseLogic
{
    protected static $modelClass = '';
    protected static $fields = [];
    protected static $optionFields = 'id,code,name';

    protected static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }

    protected static function pickData(array $params): array
    {
        $data = [];
        foreach (static::$fields as $field => $default) {
            // 状态必须走独立的 status 权限；add/edit 不得成为越权旁路。
            // 未显式传入状态时交给数据库默认值，避免编辑时意外复位。
            if ($field === 'status') {
                if (!array_key_exists($field, $params) || !static::canWriteStatus()) {
                    continue;
                }
            }
            $data[$field] = $params[$field] ?? $default;
        }
        return $data;
    }

    protected static function canWriteStatus(): bool
    {
        $request = request();
        $adminInfo = (array)($request->adminInfo ?? []);
        if (intval($adminInfo['root'] ?? 0) === 1) {
            return true;
        }

        $adminId = intval($adminInfo['admin_id'] ?? 0);
        if ($adminId <= 0) {
            return false;
        }

        // 与 AuthMiddleware 使用完全相同的路由归一化规则进行显式鉴权。
        $requiredUri = strtolower((string)$request->controller() . '/status');
        $adminUris = (new TenantAdminAuthCache($adminId))->getAdminUri() ?? [];
        foreach ((array)$adminUris as $uri) {
            if (strtolower(Str::camel((string)$uri)) === $requiredUri) {
                return true;
            }
        }
        return false;
    }

    public static function add(array $params): bool
    {
        try {
            $model = static::$modelClass;
            $data = static::pickData($params);
            // 只有 add 权限但没有独立 status 权限的角色只能创建停用草稿，
            // 不能借数据库 status=1 默认值绕过启用审批。
            if (array_key_exists('status', static::$fields) && !static::canWriteStatus()) {
                $data['status'] = 0;
            }
            $data['tenant_id'] = static::currentTenantId();
            $model::create($data);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function edit(array $params): bool
    {
        try {
            $model = static::$modelClass;
            $data = static::pickData($params);
            $where = ['id' => intval($params['id']), 'tenant_id' => static::currentTenantId()];
            $current = $model::where($where)->where('delete_time', 0)->findOrEmpty()->toArray();
            if (empty($current)) {
                self::setError('要编辑的数据不存在');
                return false;
            }
            if (array_key_exists('code', $data) && array_key_exists('code', $params)) {
                $oldCode = trim((string)($current['code'] ?? ''));
                $newCode = trim((string)($params['code'] ?? ''));
                if ($oldCode !== '' && $newCode !== $oldCode) {
                    self::setError('编码创建后不可修改，如需替换请新增配置并停用旧配置');
                    return false;
                }
                $data['code'] = $oldCode;
            }
            $model::update($data, $where);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function delete(array $params): bool
    {
        try {
            $ids = array_filter((array)($params['id'] ?? []));
            if (empty($ids)) {
                self::setError('请选择要删除的数据');
                return false;
            }
            $model = static::$modelClass;
            $model::where('tenant_id', static::currentTenantId())
                ->where('delete_time', 0)
                ->whereIn('id', $ids)
                ->delete();
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function detail(array $params): array
    {
        $model = static::$modelClass;
        return $model::where('tenant_id', static::currentTenantId())
            ->where('delete_time', 0)
            ->where('id', intval($params['id'] ?? 0))
            ->findOrEmpty()
            ->toArray();
    }

    public static function status(array $params): bool
    {
        try {
            $ids = array_filter((array)($params['id'] ?? []));
            if (empty($ids)) {
                self::setError('请选择要操作的数据');
                return false;
            }
            $model = static::$modelClass;
            $model::where('tenant_id', static::currentTenantId())
                ->where('delete_time', 0)
                ->whereIn('id', $ids)
                ->update(['status' => intval($params['status'])]);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function options(array $params = []): array
    {
        TenantDefaultDataService::ensure(static::currentTenantId());
        $model = static::$modelClass;
        $fields = static::$optionFields;
        if (array_key_exists('status', $params) && $params['status'] !== '' && !preg_match('/(^|,)\s*status\s*(,|$)/i', $fields)) {
            $fields .= ',status';
        }
        $rows = (new $model())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, static::currentTenantId()])
            ->where('delete_time', 0)
            ->field($fields)
            ->order(['tenant_id' => 'asc', 'sort' => 'desc', 'id' => 'desc']);
        $result = [];
        foreach ($rows->select()->toArray() as $row) {
            $key = (string)($row['code'] ?? $row['id'] ?? '');
            if ($key === '') {
                $key = (string)($row['id'] ?? count($result));
            }
            $result[$key] = $row;
        }
        if (array_key_exists('status', $params) && $params['status'] !== '') {
            $status = intval($params['status']);
            $result = array_filter($result, static function ($row) use ($status) {
                return intval($row['status'] ?? 0) === $status;
            });
        }
        return array_values($result);
    }
}
