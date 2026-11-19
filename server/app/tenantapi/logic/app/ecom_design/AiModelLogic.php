<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdAiModel;
use app\ecom_design\model\EdAiInterface;
use app\ecom_design\service\AiInterfaceResourceService;
use app\ecom_design\service\AiModelCapabilityService;
use app\ecom_design\service\SceneModelCapabilityService;
use think\facade\Db;

class AiModelLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdAiModel::class;
    protected static $optionFields = 'id,code,name,model_name,model_type,capabilities,default_params,unit_cost,status';
    protected static $fields = [
        'code' => '',
        'name' => '',
        'interface_code' => '',
        'model_name' => '',
        'model_type' => 'text',
        'capabilities' => '[]',
        'default_params' => '{}',
        'context_length' => 0,
        'max_output' => 0,
        'unit_cost' => 0,
        'remark' => '',
        'sort' => 0,
        'status' => 1,
    ];

    public static function add(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock(
                $tenantId,
                static function () use ($params): bool {
                    if (!self::validateInterface($params)) return false;
                    return parent::add(self::applyVerifiedCapability($params));
                }
            );
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function edit(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $tenantId): bool {
                $current = EdAiModel::withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->where('id', intval($params['id'] ?? 0))
                    ->where('delete_time', 0)
                    ->findOrEmpty()
                    ->toArray();
                if (!$current) {
                    self::setError('要编辑的模型不存在');
                    return false;
                }
                if (static::hasActiveAttempts([(string)($current['code'] ?? '')])) {
                    self::setError('模型仍被进行中的任务使用，请等待任务结束后再修改执行配置');
                    return false;
                }
                if (!self::validateInterface($params)) return false;
                return parent::edit(self::applyVerifiedCapability($params));
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function options(array $params = []): array
    {
        $tenantId = static::currentTenantId();
        $includeCodes = $params['include_codes'] ?? [];
        if (is_string($includeCodes)) {
            $includeCodes = preg_split('/\s*,\s*/', trim($includeCodes), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $includeCodes = array_values(array_unique(array_filter(array_map(
            static fn($code): string => trim((string)$code),
            is_array($includeCodes) ? $includeCodes : []
        ), static fn(string $code): bool => preg_match('/^[a-z0-9_]{1,64}$/', $code) === 1)));
        $sceneType = strtolower(trim((string)($params['scene_type'] ?? '')));
        $taskType = strtolower(trim((string)($params['task_type'] ?? '')));

        $result = [];
        foreach (parent::options($params) as $row) {
            $model = EdAiModel::withoutGlobalScope(['tenantId'])
                ->whereIn('tenant_id', [0, $tenantId])
                ->where('code', $row['code'])
                ->where('delete_time', 0)
                ->order('tenant_id', 'desc')
                ->findOrEmpty()
                ->toArray();
            $available = $model && AiInterfaceResourceService::modelAvailable($model, $tenantId);
            $code = trim((string)($row['code'] ?? ''));
            $compatible = $sceneType === ''
                || SceneModelCapabilityService::supports($model, $sceneType, $taskType);
            if ($compatible && SceneModelCapabilityService::requiredModelCode($sceneType, $taskType) !== '') {
                $interface = Db::name('ed_ai_interface')
                    ->where('tenant_id', $tenantId)
                    ->where('code', trim((string)($model['interface_code'] ?? '')))
                    ->where('status', 1)
                    ->where('delete_time', 0)
                    ->order('id', 'desc')
                    ->find() ?: [];
                $compatible = SceneModelCapabilityService::matchesFixedModelProfile(
                    $model,
                    is_array($interface) ? $interface : [],
                    $sceneType,
                    $taskType
                );
            }
            if (!$available && !in_array($code, $includeCodes, true)) {
                continue;
            }
            if (!$compatible && !in_array($code, $includeCodes, true)) {
                continue;
            }
            // 已绑定但当前未连接或能力不匹配的模型只用于回显历史配置，
            // 不得重新进入当前场景候选列表。
            $row['available'] = $available;
            $row['scene_compatible'] = $compatible;
            $row['scene_requirement'] = $sceneType === ''
                ? ''
                : SceneModelCapabilityService::requirementLabel($sceneType, $taskType);
            $result[] = $row;
        }
        return $result;
    }

    public static function delete(array $params): bool
    {
        try {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($params['id'] ?? [])))));
            if (!$ids) throw new \RuntimeException('请选择要删除的模型');
            $tenantId = static::currentTenantId();
            AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($ids, $tenantId): void {
              Db::transaction(function () use ($ids, $tenantId): void {
                $models = EdAiModel::withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->where('delete_time', 0)
                    ->lock(true)
                    ->select()
                    ->toArray();
                if (count($models) !== count($ids)) {
                    throw new \RuntimeException('模型不存在或不属于当前租户');
                }
                $codes = array_values(array_unique(array_filter(array_map(
                    static fn(array $row): string => trim((string)($row['code'] ?? '')),
                    $models
                ))));
                $active = $codes ? Db::name('ed_ai_execution_attempt')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('model_code', $codes)
                    ->whereIn('status', ['queued', 'submitting', 'processing', 'persisting'])
                    ->lock(true)
                    ->count() : 0;
                if (intval($active) > 0) {
                    throw new \RuntimeException('模型仍被进行中的任务使用，请先停用并等待任务结束');
                }
                // 删除模型不能被场景引用永久卡死。租户场景有可用兜底时提升兜底为主模型；
                // 没有兜底时清空模型并停用场景，避免悬空引用，也不修改系统租户公共种子。
                self::detachSceneAssignments($tenantId, $codes);
                // EdAiModel 未使用 ThinkPHP SoftDelete；显式物理删除配置，但保留所有
                // 任务与 execution_attempt 编码/脱敏快照作为历史审计证据。
                $deleted = Db::name('ed_ai_model')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->where('delete_time', 0)
                    ->delete();
                if (intval($deleted) !== count($ids)) {
                    throw new \RuntimeException('模型删除不完整，本次操作已回滚');
                }
              });
            });
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function status(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $tenantId): bool {
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($params['id'] ?? [])))));
                $codes = $ids ? EdAiModel::withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->where('delete_time', 0)
                    ->column('code') : [];
                if (static::hasActiveAttempts($codes)) {
                    self::setError('模型仍被进行中的任务使用，请先取消任务再停用');
                    return false;
                }
                return parent::status($params);
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function hasActiveAttempts(array $codes): bool
    {
        $codes = array_values(array_unique(array_filter(array_map('strval', $codes))));
        if (!$codes) return false;
        return Db::name('ed_ai_execution_attempt')
            ->where('tenant_id', static::currentTenantId())
            ->whereIn('model_code', $codes)
            ->whereIn('status', ['queued', 'submitting', 'processing', 'persisting'])
            ->count() > 0;
    }

    /**
     * Remove model references from this tenant's scenes before deleting model
     * records directly or as children of a deleted AI interface.
     */
    public static function detachSceneAssignments(
        int $tenantId,
        array $deletedCodes,
        array $deletedInterfaceCodes = []
    ): void
    {
        $deletedCodes = array_values(array_unique(array_filter(array_map(
            static fn($code): string => trim((string)$code),
            $deletedCodes
        ))));
        $deletedInterfaceCodes = array_values(array_unique(array_filter(array_map(
            static fn($code): string => trim((string)$code),
            $deletedInterfaceCodes
        ))));
        if ($tenantId <= 0 || (!$deletedCodes && !$deletedInterfaceCodes)) return;

        $assignmentQuery = Db::name('ed_ai_scene_assignment')
            ->where('tenant_id', $tenantId)
            ->where('delete_time', 0);
        if (!$deletedInterfaceCodes) {
            $assignmentQuery->where(function ($query) use ($deletedCodes) {
                $query->whereIn('model_code', $deletedCodes)
                    ->whereOr('fallback_model_code', 'in', $deletedCodes);
            });
        }
        $assignments = $assignmentQuery->lock(true)
            ->select()
            ->toArray();
        $now = time();
        foreach ($assignments as $assignment) {
            $primary = trim((string)($assignment['model_code'] ?? ''));
            $fallback = trim((string)($assignment['fallback_model_code'] ?? ''));
            $primaryDeleted = in_array($primary, $deletedCodes, true)
                || self::effectiveModelUsesDeletedInterface($tenantId, $primary, $deletedInterfaceCodes);
            $fallbackDeleted = in_array($fallback, $deletedCodes, true)
                || self::effectiveModelUsesDeletedInterface($tenantId, $fallback, $deletedInterfaceCodes);
            $updates = ['update_time' => $now];

            if ($primaryDeleted) {
                if (!$fallbackDeleted && $fallback !== '' && self::isUsableModelForScene(
                    $tenantId,
                    $fallback,
                    (string)($assignment['scene_type'] ?? ''),
                    (string)($assignment['task_type'] ?? ''),
                    $deletedInterfaceCodes
                )) {
                    $updates['model_code'] = $fallback;
                    $updates['fallback_model_code'] = '';
                } else {
                    $updates['model_code'] = '';
                    $updates['fallback_model_code'] = '';
                    // 分析能力的可见性由评分规则、Skill 与场景自身共同控制。
                    // 删除供应商模型只清空执行绑定，不能把租户创建的动态入口
                    // 一并隐藏；再次配置模型或编辑能力后即可恢复执行。其他生成
                    // 场景仍按原行为停用，避免暴露不可执行的固定生产入口。
                    if (strtolower(trim((string)($assignment['scene_type'] ?? ''))) !== 'analysis') {
                        $updates['status'] = 0;
                    }
                }
            } elseif ($fallbackDeleted) {
                $updates['fallback_model_code'] = '';
            } else {
                continue;
            }

            Db::name('ed_ai_scene_assignment')
                ->where('tenant_id', $tenantId)
                ->where('id', intval($assignment['id']))
                ->update($updates);
        }
    }

    private static function effectiveModelUsesDeletedInterface(
        int $tenantId,
        string $code,
        array $deletedInterfaceCodes
    ): bool {
        if ($code === '' || !$deletedInterfaceCodes) return false;
        $model = Db::name('ed_ai_model')
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('code', $code)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->lock(true)
            ->find();
        return is_array($model)
            && in_array(trim((string)($model['interface_code'] ?? '')), $deletedInterfaceCodes, true);
    }

    private static function isUsableModelForScene(
        int $tenantId,
        string $code,
        string $sceneType,
        string $taskType,
        array $excludedInterfaceCodes = []
    ): bool
    {
        $model = Db::name('ed_ai_model')
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('code', $code)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->lock(true)
            ->find();
        return is_array($model)
            && !in_array(
                trim((string)($model['interface_code'] ?? '')),
                $excludedInterfaceCodes,
                true
            )
            && AiInterfaceResourceService::modelAvailable($model, $tenantId)
            && SceneModelCapabilityService::supports($model, $sceneType, $taskType);
    }

    public static function interfaceAvailable(string $code, int $tenantId): bool
    {
        $interface = EdAiInterface::withoutGlobalScope(['tenantId'])->where('tenant_id', $tenantId)
            ->where('code', $code)->where('status', 1)->where('delete_time', 0)->order('id', 'desc')->findOrEmpty()->toArray();
        return $interface && AiInterfaceResourceService::isConfigured($interface, $tenantId);
    }

    public static function modelAvailable(array $model, int $tenantId): bool
    {
        return AiInterfaceResourceService::modelAvailable($model, $tenantId);
    }

    private static function validateInterface(array $params): bool
    {
        $interfaceCode = trim((string)($params['interface_code'] ?? ''));
        if (!self::interfaceAvailable($interfaceCode, static::currentTenantId())) {
            self::setError('所属 AI 接口不存在、已停用或不属于当前运营模式');
            return false;
        }
        $interface = EdAiInterface::withoutGlobalScope(['tenantId'])->where('tenant_id', static::currentTenantId())
            ->where('code', $interfaceCode)->where('delete_time', 0)->order('id', 'desc')->findOrEmpty()->toArray();
        $template = AiInterfaceResourceService::template((string)($interface['template_code'] ?? ''));
        if ($template && empty($template['custom'])) {
            $allowedModels = array_column((array)($template['model_options'] ?? []), 'value');
            if ($allowedModels && !in_array(trim((string)($params['model_name'] ?? '')), $allowedModels, true)) {
                self::setError('内置接口只能选择模板支持的服务商模型');
                return false;
            }
            if (!AiInterfaceResourceService::supportsModelType(
                $interface['capabilities'] ?? [],
                (string)($params['model_type'] ?? '')
            )) {
                self::setError('模型类型不属于所属接口能力');
                return false;
            }
        }
        return true;
    }

    private static function applyVerifiedCapability(array $params): array
    {
        $interfaceCode = trim((string)($params['interface_code'] ?? ''));
        $interface = EdAiInterface::withoutGlobalScope(['tenantId'])
            ->where('tenant_id', static::currentTenantId())
            ->where('code', $interfaceCode)
            ->order('id', 'desc')
            ->findOrEmpty()
            ->toArray();
        if (!$interface) return $params;

        $model = [
            'model_name' => trim((string)($params['model_name'] ?? '')),
            'default_params' => $params['default_params'] ?? '{}',
        ];
        $profile = AiModelCapabilityService::effectiveProfile($model, $interface);
        if (!empty($profile['verified'])) {
            $params['default_params'] = AiModelCapabilityService::normalizeModelDefaultParams($model, $interface);
        }
        return $params;
    }
}
