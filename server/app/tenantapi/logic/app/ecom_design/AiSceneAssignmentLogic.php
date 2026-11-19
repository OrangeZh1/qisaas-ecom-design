<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdAiSceneAssignment;
use app\ecom_design\model\EdAiModel;
use app\ecom_design\model\EdMaterialType;
use app\ecom_design\model\EdPlatform;
use app\ecom_design\model\EdSkill;
use app\ecom_design\model\EdSpec;
use app\ecom_design\service\AiInterfaceResourceService;
use app\ecom_design\service\RatioService;
use app\ecom_design\service\ProviderParameterGuard;
use app\ecom_design\service\SceneModelCapabilityService;
use think\facade\Db;

class AiSceneAssignmentLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdAiSceneAssignment::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'scene_type' => 'task',
        'skill_code' => '',
        'task_type' => '',
        'material_type' => '',
        'platform_code' => '',
        'spec_codes' => '[]',
        'model_code' => '',
        'fallback_model_code' => '',
        'priority' => 100,
        'extra_config' => '{}',
        'remark' => '',
        'sort' => 0,
        'status' => 1,
    ];

    public static function add(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params): bool {
                return Db::transaction(function () use ($params): bool {
                    $params = self::normalizeAndValidate($params);
                    if (false === $params) {
                        return false;
                    }
                    if (!parent::add($params)) {
                        throw new \RuntimeException(self::getError() ?: '场景新增失败，本次操作已回滚');
                    }
                    return true;
                });
            });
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
                return Db::transaction(function () use ($params, $tenantId): bool {
                    $current = EdAiSceneAssignment::withoutGlobalScope(['tenantId'])
                        ->where('tenant_id', $tenantId)
                        ->where('id', intval($params['id'] ?? 0))
                        ->lock(true)
                        ->findOrEmpty()
                        ->toArray();
                    if (!$current) {
                        self::setError('要编辑的场景不存在或不属于当前租户');
                        return false;
                    }
                    $params = self::normalizeAndValidate($params);
                    if (false === $params) {
                        return false;
                    }
                    if (!parent::edit($params)) {
                        throw new \RuntimeException(self::getError() ?: '场景编辑失败，本次操作已回滚');
                    }
                    return true;
                });
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function delete(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $tenantId): bool {
                return Db::transaction(function () use ($params, $tenantId): bool {
                    $ids = self::mutationIds($params, '请选择要删除的场景');
                    if (false === $ids) {
                        return false;
                    }
                    $targets = EdAiSceneAssignment::withoutGlobalScope(['tenantId'])
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $ids)
                        ->lock(true)
                        ->select()
                        ->toArray();
                    if (count($targets) !== count($ids)) {
                        self::setError('场景不存在或不属于当前租户');
                        return false;
                    }
                    if (!parent::delete(['id' => $ids])) {
                        throw new \RuntimeException(self::getError() ?: '场景删除失败，本次操作已回滚');
                    }
                    return true;
                });
            });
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
                return Db::transaction(function () use ($params, $tenantId): bool {
                    $ids = self::mutationIds($params, '请选择要操作的场景');
                    if (false === $ids) {
                        return false;
                    }
                    $targets = EdAiSceneAssignment::withoutGlobalScope(['tenantId'])
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $ids)
                        ->lock(true)
                        ->select()
                        ->toArray();
                    if (count($targets) !== count($ids)) {
                        self::setError('场景不存在或不属于当前租户');
                        return false;
                    }
                    if (!parent::status(['id' => $ids, 'status' => intval($params['status'] ?? 0)])) {
                        throw new \RuntimeException(self::getError() ?: '场景状态更新失败，本次操作已回滚');
                    }
                    return true;
                });
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function mutationIds(array $params, string $message)
    {
        $ids = array_values(array_unique(array_filter(array_map(
            'intval',
            (array)($params['id'] ?? [])
        ))));
        if (!$ids) {
            self::setError($message);
            return false;
        }
        return $ids;
    }

    private static function normalizeAndValidate(array $params)
    {
        $tenantId = static::currentTenantId();
        $taskType = trim((string)($params['task_type'] ?? ''));
        if ($taskType === '') {
            self::setError('请选择业务场景');
            return false;
        }
        $params['task_type'] = $taskType;
        $builtInSkillCode = self::builtInSkillCode($taskType);
        if ($builtInSkillCode !== null) {
            // 内置业务场景以系统场景分配为准；同步助手等直连场景的规范值可以为空。
            $params['skill_code'] = $builtInSkillCode;
        } elseif (trim((string)($params['skill_code'] ?? '')) === '') {
            self::setError('自定义业务场景必须选择真实可用的执行 Skill');
            return false;
        }
        $specCodes = self::decodeCodes($params['spec_codes'] ?? []);
        $sceneType = SceneModelCapabilityService::canonicalSceneType(
            (string)($params['scene_type'] ?? ''),
            $taskType
        );
        if (!in_array($sceneType, ['image', 'video', 'analysis', 'copywriting'], true)) {
            self::setError('场景类型无效，请重新选择业务场景');
            return false;
        }
        // 内置业务场景由服务端任务矩阵锁定类型，拒绝客户端把分析/文案/
        // 参考视频任务伪造成普通生图场景来绕过能力与单模型边界。
        $params['scene_type'] = $sceneType;
        $requiredModelCode = SceneModelCapabilityService::requiredModelCode($sceneType, $taskType);
        if ($requiredModelCode !== '') {
            // Fashion tools are program-owned Duomi Image2 operations. Ignore
            // stale UI values and crafted model lists instead of persisting a
            // configuration that the PC client can never execute.
            $params['model_code'] = $requiredModelCode;
            $params['fallback_model_code'] = '';
        }
        $singleModelScene = SceneModelCapabilityService::isSingleModelScene($sceneType, $taskType);
        if ($singleModelScene) {
            // Fixed scenes must never persist or execute a hidden fallback.
            $params['fallback_model_code'] = '';
        }
        if (in_array($sceneType, ['image', 'video'], true)
            && $taskType !== 'background_remove'
            && empty($specCodes)) {
            self::setError('请至少选择一个允许规格；规格内容请在通用规格库中维护');
            return false;
        }

        $references = [
            [EdSkill::class, 'skill_code', '执行 Skill'],
            [EdAiModel::class, 'model_code', '主模型'],
            [EdAiModel::class, 'fallback_model_code', '兜底模型'],
            [EdMaterialType::class, 'material_type', '生成类型'],
            [EdPlatform::class, 'platform_code', '限定平台'],
        ];
        foreach ($references as [$model, $field, $label]) {
            $code = trim((string)($params[$field] ?? ''));
            if ($code !== '' && !self::activeCodeExists($model, $code, $tenantId)) {
                self::setError($label . '不存在或已停用，请重新选择');
                return false;
            }
        }

        $selectedModels = [];
        foreach (['model_code' => '主模型', 'fallback_model_code' => '兜底模型'] as $field => $label) {
            $code = trim((string)($params[$field] ?? ''));
            if ($code === '') {
                continue;
            }
            $model = self::activeCodeRow(EdAiModel::class, $code, $tenantId);
            if (!$model || !AiModelLogic::modelAvailable($model, $tenantId)) {
                self::setError($label . '所属接口未完整配置，或模型不属于接口模板支持列表');
                return false;
            }
            if (!self::modelSupportsScene($model, $sceneType, $taskType)) {
                self::setError($label . '不具备当前场景要求的“'
                    . SceneModelCapabilityService::requirementLabel($sceneType, $taskType) . '”能力');
                return false;
            }
            if (!self::matchesFixedModelProfile($model, $tenantId, $sceneType, $taskType)) {
                self::setError($label . '必须绑定内置多米 Image2（gpt-image-2 / duomi_image2），不支持自定义接口');
                return false;
            }
            $selectedModels[$field] = $model;
        }

        $expectedKind = $sceneType === 'video' ? 'video' : 'image';
        foreach ($specCodes as $code) {
            $spec = self::activeCodeRow(EdSpec::class, $code, $tenantId);
            if (empty($spec)) {
                self::setError('允许规格不存在或已停用：' . $code);
                return false;
            }
            if (($spec['kind'] ?? '') !== $expectedKind) {
                self::setError('规格类型与场景不匹配：' . $code);
                return false;
            }
            if (!RatioService::isValid($spec['ratio'] ?? '', $expectedKind)) {
                self::setError('允许规格的比例格式无效：' . $code);
                return false;
            }
        }

        $extraConfig = $params['extra_config'] ?? [];
        if (is_string($extraConfig)) {
            $decoded = json_decode($extraConfig, true);
            if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                self::setError('场景积分配置格式无效');
                return false;
            }
            $extraConfig = $decoded;
        }
        if (!is_array($extraConfig)) {
            self::setError('场景积分配置格式无效');
            return false;
        }
        if ($sceneType === 'image') {
            $batchConcurrency = $extraConfig['image_batch_concurrency'] ?? 10;
            if (!is_numeric($batchConcurrency)
                || (string)intval($batchConcurrency) !== trim((string)$batchConcurrency)
                || intval($batchConcurrency) < 1
                || intval($batchConcurrency) > 10) {
                self::setError('批量生成并发数须为 1-10 的整数');
                return false;
            }
            $extraConfig['image_batch_concurrency'] = intval($batchConcurrency);
        } else {
            unset($extraConfig['image_batch_concurrency']);
        }
        $legacyCreditRule = is_array($extraConfig['credit_rule'] ?? null) ? $extraConfig['credit_rule'] : [];
        $rawModelCreditRules = is_array($extraConfig['model_credit_rules'] ?? null)
            ? $extraConfig['model_credit_rules']
            : [];
        if ($singleModelScene) {
            // Ignore forged/legacy extra model lists. A fixed scene is always
            // canonicalized to its administrator-selected primary model.
            $primaryCode = trim((string)($params['model_code'] ?? ''));
            $selectableCodes = $primaryCode === '' ? [] : [$primaryCode];
        } else {
            $selectableCodes = array_key_exists('selectable_model_codes', $extraConfig)
                ? self::decodeCodes($extraConfig['selectable_model_codes'])
                : [];
            foreach (['model_code', 'fallback_model_code'] as $field) {
                $code = trim((string)($params[$field] ?? ''));
                if ($code !== '' && !in_array($code, $selectableCodes, true)) $selectableCodes[] = $code;
            }
        }
        if (!$selectableCodes) {
            self::setError('请至少选择一个允许客户使用的模型');
            return false;
        }

        $modelsByCode = [];
        foreach ($selectableCodes as $code) {
            $model = self::activeCodeRow(EdAiModel::class, $code, $tenantId);
            if (!$model || !AiModelLogic::modelAvailable($model, $tenantId)) {
                self::setError('客户可选模型不可执行，请重新选择：' . $code);
                return false;
            }
            if (!self::modelSupportsScene($model, $sceneType, $taskType)) {
                self::setError('客户可选模型不具备当前场景要求的“'
                    . SceneModelCapabilityService::requirementLabel($sceneType, $taskType)
                    . '”能力：' . $code);
                return false;
            }
            if (!self::matchesFixedModelProfile($model, $tenantId, $sceneType, $taskType)) {
                self::setError('客户可选模型必须绑定内置多米 Image2，不支持自定义接口：' . $code);
                return false;
            }
            $modelsByCode[$code] = $model;
        }

        $modelCreditRules = [];
        foreach ($selectableCodes as $code) {
            $rule = is_array($rawModelCreditRules[$code] ?? null)
                ? $rawModelCreditRules[$code]
                : $legacyCreditRule;
            try {
                $modelCreditRules[$code] = self::normalizeModelCreditRule(
                    $rule,
                    $sceneType,
                    $modelsByCode[$code],
                    $tenantId,
                    $code === trim((string)($params['model_code'] ?? ''))
                );
            } catch (\Throwable $e) {
                self::setError($e->getMessage());
                return false;
            }
        }
        $primaryCode = trim((string)($params['model_code'] ?? ''));
        $extraConfig['selectable_model_codes'] = $selectableCodes;
        $extraConfig['model_credit_rules'] = $modelCreditRules;
        // 保留主模型旧字段供升级前 Worker/页面兼容；新链路只按 model_code 取价。
        $extraConfig['credit_rule'] = $modelCreditRules[$primaryCode] ?? $legacyCreditRule;
        $params['extra_config'] = json_encode($extraConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $params['spec_codes'] = json_encode($specCodes, JSON_UNESCAPED_UNICODE);
        return $params;
    }

    /**
     * A task type is canonical only when the system configuration maps it to
     * exactly one Skill value. The empty value is intentional for built-in
     * direct assistant scenes; ambiguous/custom task types must keep using an
     * explicitly selected, validated tenant/system Skill.
     */
    private static function builtInSkillCode(string $taskType): ?string
    {
        if ($taskType === '') {
            return null;
        }
        $codes = (new EdAiSceneAssignment())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', 0)
            ->where('task_type', $taskType)
            ->where('delete_time', 0)
            ->column('skill_code');
        $codes = array_values(array_unique(array_map(
            static fn($code): string => trim((string)$code),
            $codes
        )));
        return count($codes) === 1 ? $codes[0] : null;
    }

    private static function activeCodeExists(string $modelClass, string $code, int $tenantId): bool
    {
        return !empty(self::activeCodeRow($modelClass, $code, $tenantId));
    }

    private static function activeCodeRow(string $modelClass, string $code, int $tenantId): array
    {
        $row = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('code', $code)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->findOrEmpty()
            ->toArray();
        return !empty($row) && (int)($row['status'] ?? 0) === 1 ? $row : [];
    }

    private static function modelSupportsScene(array $model, string $sceneType, string $taskType): bool
    {
        return SceneModelCapabilityService::supports($model, $sceneType, $taskType);
    }

    private static function matchesFixedModelProfile(
        array $model,
        int $tenantId,
        string $sceneType,
        string $taskType
    ): bool {
        $requiredModelCode = SceneModelCapabilityService::requiredModelCode($sceneType, $taskType);
        if ($requiredModelCode === '') {
            return true;
        }
        $interface = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('code', trim((string)($model['interface_code'] ?? '')))
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order('id', 'desc')
            ->find() ?: [];
        return SceneModelCapabilityService::matchesFixedModelProfile(
            $model,
            is_array($interface) ? $interface : [],
            $sceneType,
            $taskType
        );
    }

    private static function normalizeModelCreditRule(
        array $rule,
        string $sceneType,
        array $model,
        int $tenantId,
        bool $primary
    ): array {
        if ($sceneType === 'video') {
            $interface = Db::name('ed_ai_interface')
                ->whereIn('tenant_id', [0, $tenantId])
                ->where('code', (string)($model['interface_code'] ?? ''))
                ->where('delete_time', 0)
                ->order('tenant_id', 'desc')
                ->find() ?: [];
            $videoRules = ProviderParameterGuard::normalizeVideoCreditRules(
                $rule['video_credit_rules'] ?? [],
                $model,
                $interface
            );
            if (!$videoRules) {
                throw new \RuntimeException(($primary ? '主模型' : '客户可选模型')
                    . '请至少配置一组视频清晰度、时长与积分售价：'
                    . (string)($model['name'] ?? $model['code'] ?? ''));
            }
            unset($rule['qualities'], $rule['durations']);
            $rule['base_credits'] = 0;
            $rule['unit'] = 'task';
            $rule['video_credit_rules'] = $videoRules;
            return $rule;
        }

        $base = $rule['base_credits'] ?? null;
        if (!is_numeric($base) || !is_finite(floatval($base))
            || floatval($base) < 0 || floatval($base) > 1000000) {
            throw new \RuntimeException('模型积分价格必须在 0-1000000 之间：'
                . (string)($model['name'] ?? $model['code'] ?? ''));
        }
        $baseCredits = round(floatval($base), 2);
        $unit = strtolower(trim((string)($rule['unit'] ?? 'task')));
        $billingUnit = in_array($unit, ['task', 'image', 'second'], true) ? $unit : 'task';

        // 非视频后台只有一个可见价格。保存时收敛为这两个公开字段，避免旧的
        // ratios/sizes/qualities/durations/modes credits 被页面隐藏后继续偷偷加价。
        return [
            'base_credits' => $baseCredits,
            'unit' => $billingUnit,
        ];
    }

    private static function decodeCodes($value): array
    {
        if (is_array($value)) {
            return array_values(array_unique(array_filter(array_map('strval', $value))));
        }
        $decoded = json_decode((string)$value, true);
        if (is_array($decoded)) {
            return self::decodeCodes($decoded);
        }
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$value)))));
    }
}
