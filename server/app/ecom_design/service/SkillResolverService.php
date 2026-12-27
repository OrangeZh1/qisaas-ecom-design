<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;

class SkillResolverService
{
    public static function resolve(int $tenantId, string $skillCode, array $params = []): array
    {
        $skillCode = trim($skillCode);
        if ($tenantId <= 0) {
            throw new RuntimeException('租户不存在');
        }
        if ($skillCode === '') {
            throw new RuntimeException('请选择要调用的 Skill');
        }

        // 背景移除是程序内置工具。租户只配置供应商 API Key，不应因为曾经
        // 删除、停用或错误编辑同名 Skill/场景/模型而失去该入口。执行契约固定
        // 读取 tenant_id=0 的系统蓝图，真正的凭据仍只允许读取当前租户接口。
        $builtInBackgroundRemoval = $skillCode === BackgroundRemovalService::SKILL_CODE;
        $skill = $builtInBackgroundRemoval
            ? self::findActiveSystemRow('ed_skill', 'code', BackgroundRemovalService::SKILL_CODE)
            : self::findActiveRow('ed_skill', 'code', $skillCode, $tenantId);
        if (!$skill) {
            throw new RuntimeException('Skill 不存在或已停用：' . $skillCode);
        }

        $scene = $builtInBackgroundRemoval
            ? self::findActiveSystemRow('ed_ai_scene_assignment', 'code', BackgroundRemovalService::SCENE_CODE)
            : self::resolveScene($tenantId, $skill, $params);
        if (!$scene) {
            throw new RuntimeException('Skill 尚未配置可用场景：' . $skillCode);
        }
        $singleModelScene = SceneModelCapabilityService::isSingleModelScene(
            (string)($scene['scene_type'] ?? ''),
            (string)($scene['task_type'] ?? '')
        );
        $requiredModelCode = SceneModelCapabilityService::requiredModelCode(
            (string)($scene['scene_type'] ?? ''),
            (string)($scene['task_type'] ?? '')
        );
        if ($requiredModelCode !== '') {
            // Repair stale/forged fashion routing in memory. The database
            // migration makes this persistent, while this guard protects
            // workers that start before an upgrade SQL has been applied.
            $scene['model_code'] = $requiredModelCode;
            $scene['fallback_model_code'] = '';
            $params['model_code'] = $requiredModelCode;
        }
        // 背景移除保持输入图片几何尺寸，只有输出格式与边缘参数；它不是
        // 普通生图任务，不能用虚构的 1:1 输出规格参与模型能力交集。
        $matchedSpec = $builtInBackgroundRemoval
            ? []
            : self::assertSpecAllowed($tenantId, $scene, $params);

        $requestedModelCode = $builtInBackgroundRemoval
            ? BackgroundRemovalService::MODEL_CODE
            : ($requiredModelCode !== ''
                ? $requiredModelCode
                : trim((string)($params['model_code'] ?? '')));
        $selectableModelCodes = self::selectableModelCodes($scene);
        if ($requestedModelCode !== ''
            && !in_array($requestedModelCode, $selectableModelCodes, true)) {
            throw new RuntimeException('所选模型未被当前场景授权：' . $requestedModelCode);
        }
        $resolvedModelCode = $requestedModelCode !== '' ? $requestedModelCode : (string)$scene['model_code'];
        $model = $builtInBackgroundRemoval
            ? self::findActiveSystemRow('ed_ai_model', 'code', BackgroundRemovalService::MODEL_CODE)
            : self::findActiveRow('ed_ai_model', 'code', $resolvedModelCode, $tenantId);
        if (!$model) {
            throw new RuntimeException(($requestedModelCode !== '' ? '所选模型' : '场景主模型') . '不存在或已停用：' . $resolvedModelCode);
        }
        if (!self::supportsScene(
            $model,
            (string)($scene['scene_type'] ?? ''),
            (string)($scene['task_type'] ?? '')
        )) {
            throw new RuntimeException('所选模型不支持当前场景：' . $resolvedModelCode);
        }

        $fallbackModel = [];
        if (!$singleModelScene && !empty($scene['fallback_model_code'])) {
            $fallbackModel = self::findActiveRow(
                'ed_ai_model',
                'code',
                (string)$scene['fallback_model_code'],
                $tenantId
            );
        }
        if ($fallbackModel && (string)($fallbackModel['code'] ?? '') === (string)($model['code'] ?? '')) {
            $fallbackModel = [];
        }

        $interface = self::findActiveRow('ed_ai_interface', 'code', (string)$model['interface_code'], $tenantId, false);
        if (!$interface) {
            throw new RuntimeException('模型接口不存在或已停用：' . (string)$model['interface_code']);
        }
        AiInterfaceResourceService::assertConfigured($interface, $tenantId);
        AiInterfaceResourceService::assertModelCompatible($interface, $model);
        if (!SceneModelCapabilityService::matchesFixedModelProfile(
            $model,
            $interface,
            (string)($scene['scene_type'] ?? ''),
            (string)($scene['task_type'] ?? '')
        )) {
            throw new RuntimeException('当前时尚工具只支持内置多米 Image2（gpt-image-2 / duomi_image2），不支持自定义接口');
        }
        $fallbackInterface = [];
        if ($fallbackModel) {
            $fallbackInterface = self::findActiveRow('ed_ai_interface', 'code', (string)($fallbackModel['interface_code'] ?? ''), $tenantId, false);
            if (!$fallbackInterface || !self::supportsScene(
                $fallbackModel,
                (string)($scene['scene_type'] ?? ''),
                (string)($scene['task_type'] ?? '')
            )) {
                $fallbackModel = [];
            } else {
                try {
                    AiInterfaceResourceService::assertConfigured($fallbackInterface, $tenantId);
                    AiInterfaceResourceService::assertModelCompatible($fallbackInterface, $fallbackModel);
                } catch (\Throwable) {
                    // 兜底模型是可选项；旧占位配置无效时不阻断已正确配置的主模型。
                    $fallbackModel = [];
                }
            }
        }

        // 主备模型必须从同一份业务参数解析，不能把主模型映射后的像素尺寸当作业务尺寸再次校验。
        $businessParams = $params;
        $guarded = ProviderParameterGuard::normalize($params, $scene, $model, $matchedSpec, $interface);
        $params = $guarded['request_params'];
        $resolvedSellingPoints = self::resolveSellingPoints($tenantId, $params);
        $providerOptionsByModel = [
            (string)$model['code'] => $guarded['provider_options'],
        ];
        $providerModelConfigHashes = [
            (string)$model['code'] => $guarded['model_config_hash'],
        ];
        $providerInterfaceConfigHashes = [
            (string)$model['code'] => ProviderParameterGuard::interfaceConfigHash($interface),
        ];
        $providerParamsByModel = [
            (string)$model['code'] => $guarded['provider_params'],
        ];
        $providerPolicyByModel = [
            (string)$model['code'] => $guarded['provider_policy'],
        ];
        $guardedByModel = [
            (string)$model['code'] => $guarded,
        ];
        if ($fallbackModel) {
            try {
                $fallbackGuarded = ProviderParameterGuard::normalize(
                    $businessParams,
                    $scene,
                    $fallbackModel,
                    $matchedSpec,
                    $fallbackInterface
                );
                if ($fallbackGuarded['provider_params'] !== $guarded['provider_params']) {
                    throw new RuntimeException('兜底模型不能保持当前输出参数');
                }
                $providerOptionsByModel[(string)$fallbackModel['code']] = $fallbackGuarded['provider_options'];
                $providerModelConfigHashes[(string)$fallbackModel['code']] = $fallbackGuarded['model_config_hash'];
                $providerInterfaceConfigHashes[(string)$fallbackModel['code']] = ProviderParameterGuard::interfaceConfigHash($fallbackInterface);
                $providerParamsByModel[(string)$fallbackModel['code']] = $fallbackGuarded['provider_params'];
                $providerPolicyByModel[(string)$fallbackModel['code']] = $fallbackGuarded['provider_policy'];
                $guardedByModel[(string)$fallbackModel['code']] = $fallbackGuarded;
            } catch (\Throwable) {
                // 兜底模型不能接受同一份业务参数时禁用兜底，绝不把 10 秒等
                // 请求静默改成另一个模型的 8 秒默认值。
                $fallbackModel = [];
            }
        }

        $credits = self::calculateCredits($scene, $params, $guarded['pricing_rule']);
        $billingQuote = self::billableCreditQuote($credits);
        $creditsByModel = [(string)$model['code'] => $credits];
        foreach ($guardedByModel as $code => $modelGuarded) {
            if ($code === (string)$model['code']) continue;
            $creditsByModel[$code] = self::calculateCredits(
                $scene,
                $modelGuarded['request_params'],
                $modelGuarded['pricing_rule']
            );
        }
        $imageCopy = self::imageCopyPlan($scene, $skill, $params);
        $prompt = self::buildPrompt($skill, $params, $resolvedSellingPoints, $imageCopy['layout'] ?? '');
        // 任务和拼接保留业务规格。每段的实际比例、尺寸和计费依据已独立保存到供应商快照。
        if (isset($guarded['provider_policy']['detail_slice'])) {
            $params['ratio'] = RatioService::SLICE;
            $params['size'] = $guarded['provider_policy']['detail_slice']['width'];
            unset($params['resolution']);
        }
        $analysisRule = self::analysisRuleConfig($tenantId, $scene, $params);
        $analysisContract = $analysisRule
            ? self::buildAnalysisPromptContract($analysisRule['rule'], $analysisRule['dimensions'])
            : '';
        if ($analysisContract !== '') {
            $prompt = trim($prompt . "\n\n" . $analysisContract);
        }
        $negativePrompt = self::buildNegativePrompt($skill, $params);
        $interfaceReady = AiInterfaceResourceService::isConfigured($interface, $tenantId);
        $resolvedAt = date('Y-m-d H:i:s');
        $analysisRuleSnapshot = self::buildAnalysisRuleSnapshot($analysisRule, $resolvedAt);

        $snapshot = [
            'version' => 3,
            'resolved_at' => $resolvedAt,
            'skill' => self::only($skill, ['code', 'name', 'skill_type_code', 'task_type']),
            'scene' => self::only($scene, [
                'code', 'name', 'scene_type', 'task_type', 'material_type', 'platform_code',
                'model_code', 'fallback_model_code', 'spec_codes',
            ]),
            'model' => self::only($model, ['code', 'name', 'model_name', 'model_type', 'interface_code']),
            'fallback_model' => self::only($fallbackModel, ['code', 'name', 'model_name', 'model_type', 'interface_code']),
            'interface' => [
                'code' => (string)($interface['code'] ?? ''),
                'name' => (string)($interface['name'] ?? ''),
                'provider' => (string)($interface['provider'] ?? ''),
                'configured' => $interfaceReady,
                'template_code' => (string)($interface['template_code'] ?? ''),
                'operation_region' => (string)($interface['operation_region'] ?? ''),
            ],
            'prompt' => $prompt,
            'negative_prompt' => $negativePrompt,
            'analysis_rule' => $analysisRuleSnapshot,
            'selling_points' => $resolvedSellingPoints,
            'matched_spec' => $matchedSpec ? [
                'code' => (string)($matchedSpec['code'] ?? ''),
                'name' => (string)($matchedSpec['name'] ?? ''),
                'kind' => (string)($matchedSpec['kind'] ?? ''),
                'ratio' => (string)($matchedSpec['ratio'] ?? ''),
                'sizes' => self::normalizeStringList($matchedSpec['sizes'] ?? []),
            ] : [],
            'provider_params' => $guarded['provider_params'],
            'provider_policy' => $guarded['provider_policy'],
            'provider_params_by_model' => $providerParamsByModel,
            'provider_policy_by_model' => $providerPolicyByModel,
            'provider_options' => $guarded['provider_options'],
            'provider_options_by_model' => $providerOptionsByModel,
            'provider_model_config_hashes' => $providerModelConfigHashes,
            'provider_interface_config_hashes' => $providerInterfaceConfigHashes,
            'params' => self::only($params, [
                'ratio', 'size', 'quality', 'duration', 'mode', 'count', 'generate_count',
                'platform_code', 'industry_code', 'language_codes', 'spec_code', 'video_style_code',
                'resolution', 'camera', 'detail_segments', 'selling_points', 'sku_colors', 'model_code',
                'score_rule_code',
            ]),
            'credits' => $credits,
            'credits_by_model' => $creditsByModel,
        ];
        if (!empty($imageCopy['segments'])) {
            // 与基础提示词同时保存，重试、兜底和并发分段都沿用创建时的文字要求。
            $snapshot['detail_copy'] = $imageCopy['segments'];
        }
        $snapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($snapshot);

        return [
            'skill' => $skill,
            'scene' => $scene,
            'model' => $model,
            'fallback_model' => $fallbackModel,
            'interface' => $interface,
            'interface_ready' => $interfaceReady,
            'estimated_credits' => $billingQuote['total'],
            'billing_unit' => $billingQuote['unit'],
            'unit_credits' => $billingQuote['unit_credits'],
            'prompt' => $prompt,
            'negative_prompt' => $negativePrompt,
            'request_params' => $params,
            'snapshot' => $snapshot,
        ];
    }

    private static function resolveScene(int $tenantId, array $skill, array $params): array
    {
        $sceneCode = trim((string)($params['scene_code'] ?? ''));
        if ($sceneCode !== '') {
            $scene = self::findActiveRow('ed_ai_scene_assignment', 'code', $sceneCode, $tenantId);
            if ($scene) {
                return $scene;
            }
        }

        $scene = self::findBestScene('skill_code', (string)$skill['code'], $tenantId, $params);
        if ($scene) {
            return $scene;
        }

        return self::findBestScene('task_type', (string)($skill['task_type'] ?? ''), $tenantId, $params);
    }

    /**
     * 规格必须来自当前场景显式授权的规格库，避免前端传入任意比例绕过后台配置。
     * 兼容旧客户端只传 ratio：只要它能唯一命中场景允许规格即可。
     */
    private static function assertSpecAllowed(int $tenantId, array $scene, array $params): array
    {
        $sceneType = trim((string)($scene['scene_type'] ?? ''));
        // 分析场景消费输入素材，不产生可选比例的媒体输出。
        if (!in_array($sceneType, ['image', 'video'], true)) {
            return [];
        }

        $allowedCodes = self::normalizeStringList($scene['spec_codes'] ?? []);
        if (!$allowedCodes) {
            throw new RuntimeException('当前场景尚未配置允许规格');
        }

        $requestedCode = trim((string)($params['spec_code'] ?? ''));
        $expectedKind = $sceneType === 'video' ? 'video' : 'image';
        $requestedRatio = RatioService::normalize($params['ratio'] ?? '');
        if (!RatioService::isValid($requestedRatio, $expectedKind)) {
            throw new RuntimeException('输出比例格式无效，请使用正数 a:b' . ($expectedKind === 'image' ? ' 或详情切片' : ''));
        }
        $matched = [];
        $sceneSpecs = [];
        foreach ($allowedCodes as $code) {
            $spec = self::findActiveRow('ed_spec', 'code', $code, $tenantId);
            if (!$spec || (string)($spec['kind'] ?? '') !== $expectedKind) {
                continue;
            }
            if ($requestedRatio === RatioService::SLICE) {
                $sceneSpecs[$code] = $spec;
            }
            if ($requestedCode !== '' && $code !== $requestedCode) {
                continue;
            }
            if ($requestedRatio !== '' && (string)($spec['ratio'] ?? '') !== $requestedRatio) {
                continue;
            }
            $matched[] = $spec;
        }

        if (!$matched) {
            throw new RuntimeException('所选比例不在当前场景允许规格中');
        }
        if ($requestedCode === '' && count($matched) !== 1) {
            throw new RuntimeException('当前比例匹配到多个规格，请明确选择规格');
        }
        if ($requestedRatio === RatioService::SLICE) {
            // 只允许从本次场景授权且已启用的服务端规格中选择分段比例。
            $matched[0]['detail_specs'] = $sceneSpecs;
        }
        return $matched[0];
    }

    private static function findBestScene(
        string $field,
        string $value,
        int $tenantId,
        array $params
    ): array {
        if ($value === '') {
            return [];
        }
        $rows = Db::name('ed_ai_scene_assignment')
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->where($field, $value)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'asc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $merged = [];
        foreach ($rows as $row) {
            $key = trim((string)($row['code'] ?? '')) ?: 'id_' . intval($row['id'] ?? 0);
            $merged[$key] = $row;
        }
        $rows = array_values(array_filter($merged, static function ($row) {
            return intval($row['status'] ?? 0) === 1;
        }));
        if (!$rows) {
            return [];
        }

        $platformCode = trim((string)($params['platform_code'] ?? $params['platform'] ?? ''));
        usort($rows, function ($left, $right) use ($tenantId, $platformCode) {
            return self::sceneScore($right, $tenantId, $platformCode)
                <=> self::sceneScore($left, $tenantId, $platformCode);
        });
        return $rows[0] ?? [];
    }

    private static function sceneScore(array $scene, int $tenantId, string $platformCode): int
    {
        $score = intval($scene['priority'] ?? 0) + intval($scene['sort'] ?? 0);
        if (intval($scene['tenant_id'] ?? 0) === $tenantId) {
            $score += 10000;
        }
        $scenePlatform = trim((string)($scene['platform_code'] ?? ''));
        if ($platformCode !== '' && $scenePlatform === $platformCode) {
            $score += 1000;
        } elseif ($scenePlatform === '') {
            $score += 100;
        }
        return $score;
    }

    private static function findActiveRow(
        string $table,
        string $field,
        string $value,
        int $tenantId,
        bool $allowSystemFallback = true
    ): array {
        if ($value === '') {
            return [];
        }
        $row = Db::name($table)
            ->whereIn('tenant_id', $allowSystemFallback ? array_values(array_unique([0, $tenantId])) : [$tenantId])
            ->where($field, $value)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->find();
        return is_array($row) && intval($row['status'] ?? 0) === 1 ? $row : [];
    }

    /** Read a program-owned execution blueprint without allowing tenant shadows. */
    private static function findActiveSystemRow(string $table, string $field, string $value): array
    {
        if ($value === '') {
            return [];
        }
        $row = Db::name($table)
            ->where('tenant_id', 0)
            ->where($field, $value)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order('id', 'desc')
            ->find();
        return is_array($row) ? $row : [];
    }

    private static function supportsScene(array $model, string $sceneType, string $taskType): bool
    {
        return SceneModelCapabilityService::supports($model, $sceneType, $taskType);
    }

    private static function calculateCredits(array $scene, array $params, array $pricingRule = []): array
    {
        if ($pricingRule) {
            return ProviderParameterGuard::calculateCreditsFromPolicy(
                $params,
                $pricingRule,
                (string)($scene['scene_type'] ?? '')
            );
        }

        $extra = self::decodeObject($scene['extra_config'] ?? '');
        $rule = is_array($extra['credit_rule'] ?? null) ? $extra['credit_rule'] : [];
        $baseValue = $rule['base_credits'] ?? 0;
        if (!is_numeric($baseValue) || !is_finite(floatval($baseValue))) {
            throw new RuntimeException('场景基础积分配置无效');
        }
        $base = max(0.0, floatval($baseValue));
        $addition = 0.0;
        $selected = [];
        $mapping = [
            'ratios' => 'ratio',
            'sizes' => 'size',
            'qualities' => 'quality',
            'durations' => 'duration',
            'modes' => 'mode',
        ];
        foreach ($mapping as $group => $paramKey) {
            $value = (string)($params[$paramKey] ?? '');
            if ($value === '') {
                continue;
            }
            $options = (array)(($pricingRule ?: $rule)[$group] ?? []);
            $matched = false;
            foreach ($options as $item) {
                if ((string)($item['value'] ?? '') !== $value) {
                    continue;
                }
                $creditValue = $item['credits'] ?? 0;
                if (!is_numeric($creditValue) || !is_finite(floatval($creditValue))) {
                    throw new RuntimeException('场景参数积分配置无效');
                }
                $credits = max(0.0, floatval($creditValue));
                $addition += $credits;
                $selected[$paramKey] = [
                    'value' => $value,
                    'credits' => $credits,
                ];
                $matched = true;
                break;
            }
            if ($pricingRule && !$matched) {
                throw new RuntimeException('计费参数不在已授权供应商策略中：' . $paramKey);
            }
        }

        $detailParams = array_merge([
            'material_type' => (string)($scene['material_type'] ?? ''),
            'task_type' => (string)($scene['task_type'] ?? ''),
            'scene_code' => (string)($scene['code'] ?? ''),
        ], $params);
        $isDetailPage = (string)($scene['scene_type'] ?? '') === 'image'
            && DetailPageImageService::isDetailRequest($detailParams);
        $configuredUnit = strtolower(trim((string)($rule['unit'] ?? 'task')));
        if (!in_array($configuredUnit, ['task', 'image', 'second'], true)) {
            throw new RuntimeException('场景积分计费单位无效');
        }
        $unit = $isDetailPage ? 'image' : $configuredUnit;
        $multiplier = 1;
        if ($isDetailPage) {
            $multiplier = max(1, DetailPageImageService::effectiveCount($detailParams));
        } elseif ($unit === 'image') {
            $multiplier = max(1, intval($params['generate_count'] ?? $params['count'] ?? 1));
        } elseif ($unit === 'second') {
            $multiplier = max(1, intval($params['duration'] ?? 1));
        }
        $total = round(($base + $addition) * $multiplier, 2);
        return [
            'base' => $base,
            'addition' => $addition,
            'unit' => $unit,
            'multiplier' => $multiplier,
            'selected' => $selected,
            'total' => $total,
        ];
    }

    /**
     * 积分账户只保存整数。图片逐张结算时必须先对单张价格向上取整，再乘
     * 实际张数；否则 3.35 × 3 会错误展示 10.05、实际却扣 12。
     */
    private static function billableCreditQuote(array $credits): array
    {
        $unit = strtolower(trim((string)($credits['unit'] ?? 'task')));
        if (!in_array($unit, ['task', 'image', 'second'], true)) {
            throw new RuntimeException('场景积分计费单位无效');
        }
        $multiplier = max(1, intval($credits['multiplier'] ?? 1));
        $rawTotal = max(0.0, floatval($credits['total'] ?? 0));
        $unitCredits = 0;
        if ($unit === 'image') {
            $rawUnit = max(0.0, floatval($credits['base'] ?? 0) + floatval($credits['addition'] ?? 0));
            $unitPrice = round($rawUnit, 2);
            $unitCredits = $rawUnit > 0.0 ? max(1, (int)ceil($unitPrice)) : 0;
            $total = $unitCredits * $multiplier;
        } else {
            $total = $rawTotal > 0.0 ? max(1, (int)ceil($rawTotal)) : 0;
        }
        return [
            'unit' => $unit,
            'unit_credits' => $unitCredits,
            'multiplier' => $multiplier,
            'total' => $total,
        ];
    }

    /** 只为商品主图、长主图和详情页编排画面文字。其他业务共用的 Skill 不能继承该要求。 */
    private static function imageCopyPlan(array $scene, array $skill, array $params): array
    {
        $type = (string)($scene['task_type'] ?? '');
        if (($scene['scene_type'] ?? '') !== 'image'
            || !in_array($type, ['main_image', 'long_image', 'detail_page'], true)
            || ($params['material_type'] ?? $type) !== $type
            || ($skill['task_type'] ?? $type) !== $type) {
            return [];
        }
        $user = trim((string)($params['prompt'] ?? ''));
        $description = trim((string)($params['product_desc'] ?? ''));
        $template = (string)($skill['prompt_template'] ?? '');
        $name = trim((string)($params['product_name'] ?? ''));
        $instructions = [];
        if ($name !== '' && !str_contains($template, '{product_name}')) $instructions[] = '商品名称为「' . $name . '」。';
        if ($description !== '' && !str_contains($template, '{product_desc}')) $instructions[] = '商品资料为「' . $description . '」。';
        $specified = (bool)preg_match(
            '/(?:标题|文案|标语)\s*(?:为|是|用|写|[:：]|[“「"])|(?:写上|印上|标注|添加文字)\s*[“「"]|\b(?:headline|caption|title|text)\s*[:=]/iu',
            $user
        );
        $requirements = implode("\n", [$user, $description, $template]);
        if (self::plainImageRequested($requirements, self::buildNegativePrompt($skill, $params), $specified)) {
            $instructions[] = '保留商品及包装原有的真实标识和印刷内容，画面中不要新增文字、标题、角标或营销文案。';
            return ['layout' => implode("\n", $instructions)];
        }

        $languages = self::normalizeStringList($params['language_codes'] ?? $params['language'] ?? []);
        if (!$languages) $languages = self::normalizeStringList($skill['default_language'] ?? 'zh');
        $language = self::copyLanguages($languages);
        $instructions[] = $specified
            ? '在商品外的留白区清晰排印用户指定的文案。仅在用户要求补写时使用' . $language . '。'
            : '在商品外的留白区实际绘制清晰可读的' . $language . '标题和短文案。包装原有文字不算画面标题。';
        $instructions[] = '用户指定的文字、语言、位置和字数优先，指定原文逐字保留，不擅自增补或翻译。只排印面向买家的成稿，不印字段名、语言代码、模块名、标签或指令。';
        $instructions[] = '保持商品和包装标识原貌，文字与背景对比清楚，不遮挡主体。只采用商品资料中的事实，禁止捏造价格、折扣、成分、功效、销量、认证和服务承诺。';
        $title = $specified
            ? '直接排印用户指定的标题或文案，按指定范围用字。'
            : '以商品名为主标题，长名称提炼为简短品名，保留品牌、型号和关键限定词。没有名称时只描述可确认的商品类别。';
        if (!$specified && $language === '简体中文' && preg_match('/^[\p{Han}A-Za-z0-9· ._-]{1,20}$/uD', $name)
            && preg_match('/\p{Han}/u', $name)) {
            $title = '主标题写「' . $name . '」，不印引号。';
        }
        if ($type !== 'detail_page') {
            $instructions[] = $specified ? $title : $title . '标题醒目，最多两行。下方用一行小字突出一项有依据的卖点，缺少依据时只排主标题。';
            return ['layout' => implode("\n", $instructions)];
        }
        $instructions[] = '段落间分配不同的标题和事实，整页主标题只在首屏出现。指定给某一段的文案仅用于该段。';
        if (!$specified) $title .= '副标题只写一项最能说明商品价值的已知特点。';
        return [
            'layout' => implode("\n", $instructions),
            'segments' => DetailPageImageService::copyBySegment($params['detail_segments'] ?? [], $title),
        ];
    }

    private static function plainImageRequested(string $requirements, string $negative, bool $specified): bool
    {
        // 只匹配独立的文字禁项，避免把“错误文字、文字乱码、多余文字”解释为整图无字。
        if (preg_match('/(?:^|[,，、;；\n])\s*(?:文字|文案|所有文字|标题|text|typography)\s*(?=$|[,，、;；\n])/iu', $negative)) {
            return true;
        }
        if ($specified) {
            // “只写指定标题，不要额外文字”不能被识别为整张图禁字。
            $requirements = preg_replace('/(?:不要|无需|禁止|不)(?:再)?(?:添加|加|有)?(?:额外|其他|多余)的?(?:文字|文案)/u', '', $requirements) ?? $requirements;
        }
        $noText = '/无文字(?!水印)|无字(?:图|版|海报|[，。；、\s]|$)|无文案|纯图(?:片)?(?:版|[，。；、\s]|$)'
            . '|(?:不要|无需|不需要|禁止|不得|不允许|请勿|不)(?:添加|新增|出现|展示|显示|生成|放|带|含有?|有|加|叠加|写|配)?'
            . '(?:任何|额外的?|新的?)?(?:文字|文案|字样|字|标题)(?!水印|乱码|错误|母)'
            . '|\b(?:no (?:added )?(?:text|copy|typography)|text[- ]free|without (?:any )?text)\b/iu';
        if (preg_match($noText, $requirements)) return true;
        // 白底默认不加字，但用户可以明确给出白底海报的标题。
        return !$specified && preg_match(
            '/(?<!不要)(?<!去掉)(?<!避免)(?:纯白背景|白色背景|白底(?:图|主图|照片|[，。；、\s]|$)'
            . '|纯(?:商品|产品)(?:图|照|展示)|只(?:展示|保留)(?:商品|产品)(?:本身|主体)|\b(?:white background|product[- ]only)\b)/iu',
            $requirements
        );
    }

    private static function copyLanguages(array $codes): string
    {
        $labels = [
            'zh' => '简体中文', 'zh-cn' => '简体中文', 'zh-tw' => '繁体中文', 'zh-hk' => '繁体中文',
            'en' => '英语', 'ja' => '日语', 'ko' => '韩语', 'th' => '泰语', 'vi' => '越南语',
            'id' => '印尼语', 'ms' => '马来语', 'fil' => '菲律宾语', 'ar' => '阿拉伯语', 'he' => '希伯来语',
            'hi' => '印地语', 'es' => '西班牙语', 'fr' => '法语', 'de' => '德语', 'it' => '意大利语',
            'pt' => '葡萄牙语', 'nl' => '荷兰语', 'pl' => '波兰语', 'ru' => '俄语', 'tr' => '土耳其语',
            'uk' => '乌克兰语', 'cs' => '捷克语', 'sv' => '瑞典语', 'da' => '丹麦语', 'fi' => '芬兰语',
            'nb' => '挪威语', 'el' => '希腊语', 'ro' => '罗马尼亚语', 'hu' => '匈牙利语',
        ];
        $names = [];
        foreach ($codes as $code) {
            $key = strtolower(str_replace('_', '-', $code));
            $names[] = $labels[$key] ?? $labels[explode('-', $key)[0]] ?? $code;
        }
        return implode('、', array_unique($names)) ?: '简体中文';
    }

    private static function buildPrompt(array $skill, array $params, array $resolvedSellingPoints = [], string $layout = ''): string
    {
        $template = trim((string)($skill['prompt_template'] ?? ''));
        if ($layout !== '' && empty($params['size'])) {
            $template = str_replace('{ratio} 与 {size}', '{ratio}', $template);
        }
        $replacements = [
            '{product_name}' => trim((string)($params['product_name'] ?? '')),
            '{product_desc}' => trim((string)($params['product_desc'] ?? '')),
            '{platform_code}' => trim((string)($params['platform_code'] ?? $params['platform'] ?? '')),
            '{industry_code}' => trim((string)($params['industry_code'] ?? $params['industry'] ?? '')),
            '{ratio}' => trim((string)($params['ratio'] ?? '')),
            '{size}' => trim((string)($params['size'] ?? '')),
        ];
        $template = trim(strtr($template, $replacements));
        $userPrompt = trim((string)($params['prompt'] ?? ''));
        // 图片尺寸已交给模型和模板，不能再作为“视频要求”追加到图片提示词。
        if ($layout !== '') unset($params['resolution'], $params['size']);
        $context = self::buildPromptContext($params, $resolvedSellingPoints);
        return implode("\n", array_values(array_filter([$template, $context, $layout, $userPrompt], function ($item) {
            return $item !== '';
        })));
    }

    /**
     * Resolve the selected tenant-owned labels before building a provider prompt.
     * A tenant shadow wins even when disabled or soft-deleted, so a stale client
     * cannot silently fall back to a system label that the tenant removed.
     */
    private static function resolveSellingPoints(int $tenantId, array $params): array
    {
        $codes = self::normalizeStringList($params['selling_points'] ?? []);
        if (!$codes) {
            return [];
        }

        $rows = Db::name('ed_selling_point')
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->whereIn('code', $codes)
            ->order(['tenant_id' => 'asc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $byCode = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '') {
                $byCode[$code] = $row;
            }
        }

        $resolved = [];
        foreach ($codes as $code) {
            $row = $byCode[$code] ?? [];
            if (!$row || intval($row['status'] ?? 0) !== 1 || intval($row['delete_time'] ?? 0) > 0) {
                throw new RuntimeException('卖点标签不存在、已停用或已删除：' . $code);
            }
            $label = trim((string)($row['label'] ?? ''));
            if ($label === '') {
                $label = trim((string)($row['name'] ?? ''));
            }
            $resolved[] = [
                'code' => $code,
                'label' => $label !== '' ? $label : $code,
                'instruction' => self::sellingPointInstruction($row),
            ];
        }
        return $resolved;
    }

    private static function sellingPointInstruction(array $row): string
    {
        $instruction = trim((string)($row['prompt_instruction'] ?? ''));
        if ($instruction !== '') {
            return $instruction;
        }
        $name = trim((string)($row['name'] ?? $row['label'] ?? ''));
        if ($name === '') {
            $name = '所选卖点';
        }
        return '围绕“' . $name . '”调整构图、光影、背景或信息层级；'
            . '只表现用户明确提供且能够核实的商品信息，不新增未经提供的价格、折扣、参数、认证、包邮、功效或保障承诺。';
    }

    private static function analysisRuleConfig(int $tenantId, array $scene, array $params): array
    {
        if (strtolower(trim((string)($scene['scene_type'] ?? ''))) !== 'analysis') {
            return [];
        }
        $ruleCode = trim((string)($params['score_rule_code'] ?? 'default_ecommerce_page_score'));
        $rule = self::findActiveRow('ed_score_rule', 'code', $ruleCode, $tenantId);
        if (!$rule) {
            throw new RuntimeException('评分规则不存在或已停用：' . $ruleCode);
        }
        $rows = Db::name('ed_score_dimension')
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->where('rule_code', $ruleCode)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'sort' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $dimensions = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '' && !isset($dimensions[$code])) {
                $dimensions[$code] = $row;
            }
        }
        if (!$dimensions) {
            throw new RuntimeException('评分规则尚未配置可用维度：' . $ruleCode);
        }
        $dimensionRows = array_values($dimensions);
        $weightTotal = 0;
        foreach ($dimensionRows as $dimension) {
            $weightTotal += max(0, intval($dimension['weight'] ?? 0));
            if (trim((string)($dimension['criteria'] ?? '')) === '') {
                throw new RuntimeException('评分维度缺少可观察的判定标准：' . trim((string)($dimension['name'] ?? $dimension['code'] ?? '')));
            }
        }
        if ($weightTotal !== max(1, intval($rule['total_score'] ?? 100))) {
            throw new RuntimeException('评分规则启用维度权重合计必须等于规则总分：' . $ruleCode);
        }
        return [
            'rule' => $rule,
            'dimensions' => $dimensionRows,
        ];
    }

    private static function buildAnalysisRuleSnapshot(array $config, string $resolvedAt): array
    {
        if (!$config) {
            return [];
        }
        $payload = [
            'rule' => self::only($config['rule'] ?? [], ['code', 'name', 'total_score']),
            'dimensions' => array_map(static function (array $dimension) {
                return self::only($dimension, ['code', 'name', 'weight', 'criteria', 'sort']);
            }, $config['dimensions'] ?? []),
            'resolved_at' => $resolvedAt,
        ];
        $payload['hash'] = hash('sha256', (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $payload;
    }

    private static function buildAnalysisPromptContract(array $rule, array $dimensions): string
    {
        $totalScore = max(1, intval($rule['total_score'] ?? 100));
        $dimensionLines = [];
        foreach ($dimensions as $dimension) {
            $code = trim((string)($dimension['code'] ?? ''));
            $name = trim((string)($dimension['name'] ?? $code));
            $weight = max(1, intval($dimension['weight'] ?? 0));
            $criteria = trim((string)($dimension['criteria'] ?? ''));
            if ($code === '') {
                continue;
            }
            $dimensionLines[] = sprintf('- %s | %s | 权重 %d 分%s', $code, $name, $weight, $criteria !== '' ? ' | ' . $criteria : '');
        }
        if (!$dimensionLines) {
            throw new RuntimeException('评分规则缺少有效维度');
        }

        return "【本次评分规则（后端权威口径）】\n"
            . '规则：' . trim((string)($rule['name'] ?? $rule['code'] ?? '页面分析')) . '；总分 ' . $totalScore . " 分。\n"
            . "dimension_scores 必须且只能返回以下维度，code、name、weight 不得增删或改写：\n"
            . implode("\n", $dimensionLines)
            . "\n\n【证据与准确性纪律】\n"
            . "1. 每个判断必须先引用图片中可定位的文字、模块、布局或视觉事实，再给出判断与行动；不要把建议写成已存在事实。\n"
            . "2. 画面未覆盖、分辨率不足或无法确认的内容，必须写“画面中未见”或“无法从当前画面判断”，confidence 设为 low；不可把未知当成确定缺失。\n"
            . "3. 禁止虚构转化率、点击率、提升比例、销量、评价数量、认证、品牌年份、产品参数、竞品数据或用户反馈。行动需要这些信息时只能使用“[待提供真实数据]”占位，并在 verification 中说明需核实。\n"
            . "4. 不得使用“假设存在”继续推断；不得根据桌面截图断言移动端效果；不得承诺优化后的量化结果。\n"
            . "5. score 是该维度实际获得的加权分，范围 0 到该维度 weight；total_score 必须等于所有 score 之和，不得使用 0-10 分制。\n"
            . "\n【唯一允许的 JSON 结构】\n"
            . "只输出一个合法 JSON 对象，不要 Markdown 代码块或解释文字：\n"
            . '{"total_score":0,"dimension_scores":[{"code":"规则中的code","name":"规则中的name","score":0,"weight":0,"evidence":["画面中的可见证据"],"judgment":"基于证据的判断","confidence":"high|medium|low"}],'
            . '"structure_summary":[{"section":"可见内容结构","visible_evidence":"可定位事实","assessment":"只基于证据的评价","confidence":"high|medium|low"}],'
            . '"optimization_advice":[{"priority":1,"dimension_code":"对应维度code","issue":"证据直接支持的问题","evidence":"画面中的可见证据","action":"无需虚构数据即可执行的修改动作","verification":"无需额外数据|需提供真实参数/认证/评价"}],'
            . '"risk_summary":[{"level":"high|medium|low","issue":"风险判断","evidence":"画面中的可见证据"}],"clone_prompt":"仅复用可见构图、层级与风格，不复制品牌专属资产","negative_prompt":"需要规避的视觉问题"}'
            . "\nstructure_summary 只列当前提供素材中实际可辨认的 1-6 个内容结构；optimization_advice 只保留证据最充分的 3-6 项并按优先级排序；risk_summary 最多 3 项。";
    }

    private static function buildPromptContext(array $params, array $resolvedSellingPoints = []): string
    {
        $lines = [];
        $lists = [
            'language_codes' => '目标语言',
            'detail_segments' => '详情模块',
            'sku_colors' => 'SKU 颜色',
        ];
        foreach ($lists as $key => $label) {
            $values = self::normalizeStringList($params[$key] ?? []);
            if ($values) {
                $lines[] = $label . '：' . implode('、', $values);
            }
        }
        $sellingPointLines = [];
        foreach ($resolvedSellingPoints as $index => $sellingPoint) {
            if (!is_array($sellingPoint)) {
                continue;
            }
            $label = preg_replace('/\s+/u', ' ', trim((string)($sellingPoint['label'] ?? '')));
            $instruction = preg_replace('/\s+/u', ' ', trim((string)($sellingPoint['instruction'] ?? '')));
            if ($instruction === '') {
                continue;
            }
            $sellingPointLines[] = ($index + 1) . '. '
                . ($label !== '' ? $label . '：' : '')
                . $instruction;
        }
        if ($sellingPointLines) {
            $lines[] = "重点卖点视觉指令：\n" . implode("\n", $sellingPointLines);
            $lines[] = '卖点真实性约束：禁止新增用户未提供的价格、折扣、参数、认证、包邮、功效、销量、评价或保障承诺；需要文字时仅使用用户明确提供的真实内容。';
        }
        $style = trim((string)($params['video_style_code'] ?? ''));
        $camera = trim((string)($params['camera'] ?? ''));
        $resolution = trim((string)($params['resolution'] ?? $params['size'] ?? ''));
        $duration = intval($params['duration'] ?? 0);
        $video = [];
        if ($style !== '') {
            $video[] = '风格 ' . $style;
        }
        if ($camera !== '') {
            $video[] = '镜头 ' . $camera;
        }
        if ($resolution !== '') {
            $video[] = '分辨率 ' . $resolution;
        }
        if ($duration > 0) {
            $video[] = '时长 ' . $duration . ' 秒';
        }
        if ($video) {
            $lines[] = '视频要求：' . implode('；', $video);
        }
        return $lines ? "用户已选配置：\n" . implode("\n", $lines) : '';
    }

    /**
     * 始终返回非开放式白名单。旧场景没有客户可选模型字段时，只兼容它原先
     * 已绑定的主模型和兜底模型，不能把“缺少白名单”解释成任意同类型模型。
     */
    private static function selectableModelCodes(array $scene): array
    {
        $requiredModelCode = SceneModelCapabilityService::requiredModelCode(
            (string)($scene['scene_type'] ?? ''),
            (string)($scene['task_type'] ?? '')
        );
        if ($requiredModelCode !== '') {
            return [$requiredModelCode];
        }
        if (SceneModelCapabilityService::isSingleModelScene(
            (string)($scene['scene_type'] ?? ''),
            (string)($scene['task_type'] ?? '')
        )) {
            $primaryCode = trim((string)($scene['model_code'] ?? ''));
            return $primaryCode === '' ? [] : [$primaryCode];
        }
        $extra = self::decodeObject($scene['extra_config'] ?? []);
        $codes = array_key_exists('selectable_model_codes', $extra)
            ? self::normalizeStringList($extra['selectable_model_codes'])
            : [];
        foreach ([(string)($scene['model_code'] ?? ''), (string)($scene['fallback_model_code'] ?? '')] as $code) {
            $code = trim($code);
            if ($code !== '' && !in_array($code, $codes, true)) $codes[] = $code;
        }
        return $codes;
    }

    private static function normalizeStringList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[,，、]/u', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map(static function ($item) {
            return trim((string)$item);
        }, $value), static function ($item) {
            return $item !== '';
        })));
    }

    private static function buildNegativePrompt(array $skill, array $params): string
    {
        $items = [
            trim((string)($skill['negative_prompt'] ?? '')),
            trim((string)($params['negative_prompt'] ?? '')),
        ];
        return implode('，', array_values(array_unique(array_filter($items, function ($item) {
            return $item !== '';
        }))));
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function only(array $row, array $keys): array
    {
        if (!$row) {
            return [];
        }
        $result = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                $result[$key] = $row[$key];
            }
        }
        return $result;
    }
}
