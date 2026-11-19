<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdIndustry;
use app\ecom_design\model\EdPcCategory;

class PcCategoryLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdPcCategory::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'parent_code' => '',
        'industry_code' => '',
        'description' => '',
        'icon' => '',
        'cover' => '',
        'sort' => 0,
        'status' => 1,
    ];
    protected static $optionFields = 'id,code,name,parent_code,industry_code,description,icon,cover,sort,status';

    public static function add(array $params): bool
    {
        $code = trim((string)($params['code'] ?? ''));
        if (EdPcCategory::where('tenant_id', static::currentTenantId())->where('code', $code)->count()) {
            self::setError('PC 类目编码已存在');
            return false;
        }
        return self::validateReferences($params) && parent::add($params);
    }

    public static function edit(array $params): bool
    {
        return self::validateReferences($params) && parent::edit($params);
    }

    public static function delete(array $params): bool
    {
        $tenantId = static::currentTenantId();
        $ids = array_filter(array_map('intval', (array)($params['id'] ?? [])));
        $codes = EdPcCategory::where('tenant_id', $tenantId)->whereIn('id', $ids)->column('code');
        if (!empty($codes) && EdPcCategory::where('tenant_id', $tenantId)->whereIn('parent_code', $codes)->count()) {
            self::setError('该大类下仍有子类目，请先移动或删除子类目');
            return false;
        }
        return parent::delete($params);
    }

    private static function validateReferences(array $params): bool
    {
        $tenantId = static::currentTenantId();
        $code = trim((string)($params['code'] ?? ''));
        $parentCode = trim((string)($params['parent_code'] ?? ''));
        if ($parentCode === $code && $code !== '') {
            self::setError('类目不能把自己设为上级');
            return false;
        }
        if ($parentCode !== '') {
            $parent = EdPcCategory::where('tenant_id', $tenantId)->where('code', $parentCode)->findOrEmpty()->toArray();
            if (empty($parent) || trim((string)($parent['parent_code'] ?? '')) !== '' || intval($parent['status'] ?? 0) !== 1) {
                self::setError('上级大类不存在、已停用，或所选上级本身不是大类');
                return false;
            }
        }
        $industryCode = trim((string)($params['industry_code'] ?? ''));
        if ($industryCode !== '') {
            $industry = (new EdIndustry())->withoutGlobalScope(['tenantId'])
                ->whereIn('tenant_id', [0, $tenantId])
                ->where('code', $industryCode)
                ->order(['tenant_id' => 'desc', 'id' => 'desc'])
                ->findOrEmpty()
                ->toArray();
            if (empty($industry) || intval($industry['status'] ?? 0) !== 1) {
                self::setError('映射行业不存在或已停用，请重新选择');
                return false;
            }
        }
        if ($parentCode === '' && $industryCode !== '') {
            self::setError('大类只负责 PC 导航分组，不需要映射行业');
            return false;
        }
        return true;
    }
}
