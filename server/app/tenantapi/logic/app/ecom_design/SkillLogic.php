<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdAiSceneAssignment;
use app\ecom_design\model\EdSkill;

class SkillLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdSkill::class;
    protected static $fields = [
        'skill_type_code' => '',
        'code' => '',
        'name' => '',
        'desc' => '',
        'icon' => '',
        'task_type' => '',
        'default_platform' => '',
        'default_language' => '',
        'context_menu' => '',
        'prompt_template' => '',
        'negative_prompt' => '',
        'default_ratio' => '',
        'default_size' => '',
        'generate_count' => 1,
        'sort' => 0,
        'status' => 1,
    ];

    public static function add(array $params): bool
    {
        if (!self::validateActiveBusiness($params)) {
            return false;
        }
        return parent::add($params);
    }

    public static function edit(array $params): bool
    {
        if (!self::validateActiveBusiness($params, intval($params['id'] ?? 0))) {
            return false;
        }
        return parent::edit($params);
    }

    public static function status(array $params): bool
    {
        if (intval($params['status'] ?? 0) !== 1) {
            return parent::status($params);
        }

        $ids = array_values(array_filter(array_map('intval', (array)($params['id'] ?? []))));
        $rows = EdSkill::where('tenant_id', static::currentTenantId())
            ->whereIn('id', $ids)
            ->field('id,task_type,name')
            ->select()
            ->toArray();
        $selectedTasks = [];
        foreach ($rows as $row) {
            $taskType = trim((string)($row['task_type'] ?? ''));
            if ($taskType === '') {
                continue;
            }
            if (isset($selectedTasks[$taskType])) {
                self::setError('同一匹配业务不能同时启用多个 Skill，请每次只启用一个');
                return false;
            }
            $selectedTasks[$taskType] = true;
            $duplicate = EdSkill::where('tenant_id', static::currentTenantId())
                ->where('task_type', $taskType)
                ->where('status', 1)
                ->whereNotIn('id', $ids)
                ->count();
            if ($duplicate) {
                self::setError('匹配业务“' . $taskType . '”已有启用 Skill，请先停用旧 Skill');
                return false;
            }
        }
        return parent::status($params);
    }

    public static function delete(array $params): bool
    {
        $ids = array_filter(array_map('intval', (array)($params['id'] ?? [])));
        $codes = EdSkill::where('tenant_id', static::currentTenantId())->whereIn('id', $ids)->column('code');
        if (!empty($codes) && EdAiSceneAssignment::where('tenant_id', static::currentTenantId())->whereIn('skill_code', $codes)->count()) {
            self::setError('该 Skill 已被 AI 场景使用，请先调整场景分配；也可以直接停用该 Skill');
            return false;
        }
        return parent::delete($params);
    }

    private static function validateActiveBusiness(array $params, int $ignoreId = 0): bool
    {
        if (intval($params['status'] ?? 1) !== 1) {
            return true;
        }
        $taskType = trim((string)($params['task_type'] ?? ''));
        if ($taskType === '') {
            return true;
        }
        $query = EdSkill::where('tenant_id', static::currentTenantId())
            ->where('task_type', $taskType)
            ->where('status', 1);
        if ($ignoreId > 0) {
            $query->where('id', '<>', $ignoreId);
        }
        if ($query->count()) {
            self::setError('匹配业务“' . $taskType . '”已有启用 Skill，请先停用旧 Skill 或改用其他业务');
            return false;
        }
        return true;
    }
}
