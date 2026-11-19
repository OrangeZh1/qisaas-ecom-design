<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdSkill;
use app\ecom_design\model\EdSkillType;

class SkillTypeLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdSkillType::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'icon' => '',
        'task_kind' => 'analysis',
        'business' => '电商设计',
        'source_types' => '',
        'risk_policy' => '',
        'sort' => 0,
        'status' => 1,
    ];

    public static function delete(array $params): bool
    {
        $ids = array_filter(array_map('intval', (array)($params['id'] ?? [])));
        $codes = EdSkillType::where('tenant_id', static::currentTenantId())->whereIn('id', $ids)->column('code');
        if (!empty($codes) && EdSkill::where('tenant_id', static::currentTenantId())->whereIn('skill_type_code', $codes)->count()) {
            self::setError('该类型下仍有 Skill，请先调整或删除关联 Skill；也可以直接停用该类型');
            return false;
        }
        return parent::delete($params);
    }
}
