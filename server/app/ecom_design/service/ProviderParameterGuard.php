<?php
namespace app\ecom_design\service;

use RuntimeException;

/**
 * 将客户端业务参数收敛为服务端可计费、可审计的供应商参数快照。
 *
 * 媒体规格只允许来自场景积分规则、已匹配规格或模型参数配置；采样参数只允许
 * 来自租户管理员保存的模型 default_params.extra。任务执行时会再次验证快照、
 * 模型配置摘要与硬上限，request_payload 中的同名字段永远不能覆盖快照。
 */
class ProviderParameterGuard
{
    private const MAX_DURATION_SECONDS = 120;
    private const MAX_IMAGE_EDGE = 8192;
    private const MAX_IMAGE_PIXELS = 16777216;
    private const MAX_VIDEO_QUALITY = 2160;
    private const MAX_OUTPUT_TOKENS = 32768;

    private const CONTROL_KEYS = [
        'ratio', 'size', 'resolution', 'quality', 'duration', 'mode', 'video_mode',
        'video_style', 'video_style_code',
        'count', 'generate_count', 'temperature', 'max_tokens', 'top_p',
        'response_format', 'thinking',
    ];

    private const GROUPS = [
        'ratios' => 'ratio',
        'sizes' => 'size',
        'qualities' => 'quality',
        'durations' => 'duration',
        'modes' => 'mode',
    ];

    private const LABELS = [
        'ratio' => '输出比例',
        'size' => '输出尺寸',
        'quality' => '清晰度',
        'duration' => '视频时长',
        'mode' => '生成方式',
    ];

    public static function normalize(
        array $params,
        array $scene,
        array $model,
        array $spec = [],
        array $interface = []
    ): array
    {
        $sceneType = strtolower(trim((string)($scene['scene_type'] ?? '')));
        if (!in_array($sceneType, ['image', 'video', 'analysis', 'copywriting'], true)) {
            throw new RuntimeException('场景类型不支持安全供应商参数解析');
        }
        $backgroundRemoval = self::isBackgroundRemovalContract($params, $scene, $model, $interface);
        self::assertRequiredReferenceVideo($params, $scene, $sceneType);
        if ($sceneType === 'image' && self::sourceImageCount($params) > 0) {
            // 素材能力应在输出选项之前失败关闭，避免空 schema 把真正的问题伪装成比例错误。
            AiModelCapabilityService::referenceInputAudit($params, $model, $interface);
        }

        $safe = self::stripControls($params);
        $schema = AiModelCapabilityService::effectiveSchema($model, $interface);
        $modelDefaults = is_array($schema['defaults'] ?? null) ? $schema['defaults'] : [];
        $sceneRule = self::sceneRule($scene, (string)($model['code'] ?? ''));
        $slice = null;
        if (($spec['ratio'] ?? '') === RatioService::SLICE) {
            $requested = self::canonical('ratio', $params['ratio'] ?? '');
            if ($requested !== '' && $requested !== RatioService::SLICE) {
                throw new RuntimeException('所选输出比例与规格不一致');
            }
            $target = self::detailSliceTarget($scene, (string)($model['code'] ?? ''), $schema, $spec['detail_specs'] ?? []);
            if (!$target) {
                throw new RuntimeException('详情切片缺少可用竖图规格，请为当前场景和模型同时配置 3:4 或 2:3 等竖图比例');
            }
            if ($target['ratio'] !== RatioService::SLICE) {
                $width = self::detailSliceWidth($params, $spec, $sceneRule);
                $slice = ['ratio' => $target['ratio'], 'spec_code' => $target['code'], 'width' => $width];
                $spec = $target;
                $params['ratio'] = $target['ratio'];
                unset($params['size'], $params['resolution']);
                // 拼接宽度不参与单段生成。只把已经求交集的分段选项交给下方通用校验。
                $sceneRule['ratios'] = [$target['ratio']];
                $sceneRule['sizes'] = $target['sizes'];
                if (!$target['sizes']) $schema['sizes'] = [];
            }
        }
        $detailContext = array_merge([
            'scene_code' => (string)($scene['code'] ?? ''),
            'task_type' => (string)($scene['task_type'] ?? ''),
            'material_type' => (string)($scene['material_type'] ?? ''),
        ], $params);
        if ($sceneType === 'image' && DetailPageImageService::isDetailRequest($detailContext)) {
            // Segmentation is platform orchestration, not a provider-specific
            // capability. Derive it only from a supported per-segment input mode.
            $inputMode = self::sourceImageCount($params) > 0 ? 'image_to_image' : 'text_to_image';
            $modelModes = self::options($schema['modes'] ?? [], 'mode');
            if (!self::contains($modelModes, 'segment_generate') && self::contains($modelModes, $inputMode)) {
                $schema['modes'][] = ['value' => 'segment_generate'];
            }
        }
        $providerParams = [];
        $providerPolicy = [];
        if ($slice !== null) $providerPolicy['detail_slice'] = $slice;
        $origins = [];

        foreach (self::GROUPS as $group => $key) {
            if (!self::groupApplies($sceneType, $key, $backgroundRemoval)) {
                if (self::hasNonEmptyControl($params, $key, $sceneType)) {
                    throw new RuntimeException('当前场景不支持' . self::LABELS[$key] . '参数');
                }
                $providerPolicy[$group] = [];
                $origins[$group] = 'not_applicable';
                continue;
            }

            [$options, $origin] = self::effectiveOptions($sceneRule, $schema, $spec, $group, $key);
            $providerPolicy[$group] = $options;
            $origins[$group] = $origin;

            $requested = self::requestedValue($params, $key, $sceneType, $options);
            if ($key === 'mode') {
                $requested = self::authorizedMode($requested, $params, $scene, $sceneType, $options);
            }

            if ($key === 'ratio' && trim((string)($spec['ratio'] ?? '')) !== '') {
                $specRatio = self::canonical('ratio', $spec['ratio']);
                if ($requested !== '' && $requested !== $specRatio) {
                    throw new RuntimeException('所选输出比例与规格不一致');
                }
                $requested = $specRatio;
            }

            if ($requested === '' && array_key_exists($key, $modelDefaults)) {
                $candidate = self::canonical($key, $modelDefaults[$key]);
                // 模型默认值只能在当前有效策略中使用；配置不一致时使用策略首项，
                // 不能让模型默认值绕过场景计费规则或已匹配规格。
                if ($candidate !== '' && self::contains($options, $candidate)) {
                    $requested = $candidate;
                }
            }
            if ($requested === '' && $options) {
                $requested = (string)$options[0]['value'];
            }
            if ($requested === '') {
                continue;
            }
            if (!$options || !self::contains($options, $requested)) {
                throw new RuntimeException('所选' . self::LABELS[$key] . '不在当前场景、规格或模型允许范围内');
            }
            $providerParams[$key] = $requested;
        }

        $countPolicy = self::countPolicy($sceneType, $scene, $params, $interface);
        $count = self::count(
            $params,
            $sceneType,
            intval($countPolicy['max']),
            $countPolicy['expected']
        );
        $providerParams['count'] = $count;
        $providerParams['generate_count'] = $count;
        $providerPolicy['count_min'] = 1;
        $providerPolicy['count_max'] = intval($countPolicy['max']);
        $providerPolicy['count_basis'] = (string)$countPolicy['basis'];
        if ($sceneType === 'image') {
            $providerPolicy['image_count_mode'] = (string)$countPolicy['mode'];
        }
        if ($countPolicy['expected'] !== null) {
            $providerPolicy['count_expected'] = intval($countPolicy['expected']);
            $providerPolicy['detail_segments'] = $countPolicy['segments'];
        }
        if ($sceneType === 'image'
            && in_array((string)$countPolicy['mode'], ['detail_segments', 'serial_single'], true)) {
            $providerPolicy['orchestration_concurrency'] = self::imageBatchConcurrency($scene);
            $providerPolicy['orchestration_max_retries'] = 3;
        }
        [$baseCredits, $configuredUnit] = self::pricingMetadata($sceneRule);
        $providerPolicy['base_credits'] = $baseCredits;
        $providerPolicy['configured_unit'] = $configuredUnit;
        // 所有实际把 n/count 发给图片供应商的任务必须按图片数结算；旧 unit=task
        // 只能作为历史配置展示，不能继续成为多图成本绕过入口。
        $providerPolicy['billing_unit'] = $sceneType === 'image' ? 'image' : $configuredUnit;
        $providerPolicy['origins'] = $origins;

        if ($sceneType === 'image') {
            $effectiveImage = AiModelCapabilityService::normalizeImageProviderParams(
                $providerParams,
                $providerPolicy,
                $model,
                $interface,
                $params
            );
            $providerParams = $effectiveImage['params'];
            $providerPolicy = $effectiveImage['policy'];
        }

        if ($sceneType === 'video') {
            $referenceAudit = AiModelCapabilityService::referenceInputAudit($params, $model, $interface);
            $referenceVideoAudit = AiModelCapabilityService::referenceVideoInputAudit($params, $model, $interface);
            // 纯文生视频不把未使用的输入能力写进策略，避免主/兜底供应商仅因
            // 参考图上限不同而被误判为计费策略不一致。
            $providerPolicy['reference_images'] = $referenceAudit['count'] > 0
                ? $referenceAudit['capability']
                : [];
            $providerPolicy['reference_image_count'] = $referenceAudit['count'];
            $providerPolicy['reference_image_hash'] = $referenceAudit['hash'];
            $providerPolicy['reference_videos'] = $referenceVideoAudit['count'] > 0
                ? $referenceVideoAudit['capability']
                : [];
            $providerPolicy['reference_video_count'] = $referenceVideoAudit['count'];
            $providerPolicy['reference_video_hash'] = $referenceVideoAudit['hash'];
            $videoRules = self::normalizeVideoCreditRules(
                $sceneRule['video_credit_rules'] ?? [],
                $model,
                $interface
            );
            if (!$videoRules) {
                throw new RuntimeException('当前视频场景尚未配置清晰度与时长售价');
            }
            $effectiveVideo = AiModelCapabilityService::normalizeVideoProviderParams(
                $providerParams,
                $providerPolicy,
                $model,
                $interface,
                $params
            );
            $providerParams = $effectiveVideo['params'];
            $providerPolicy = $effectiveVideo['policy'];
            self::assertVideoCreditSelection($providerParams, $videoRules);
            $providerPolicy['video_credit_rules'] = $videoRules;
        }

        if ($sceneType === 'video' && isset($providerParams['mode'])) {
            $providerParams['video_mode'] = $providerParams['mode'];
        }
        if ($sceneType === 'image' && isset($providerParams['size'])) {
            $providerParams['resolution'] = $providerParams['size'];
        } elseif ($sceneType === 'video') {
            $resolution = (string)($providerParams['quality'] ?? $providerParams['size'] ?? '');
            if ($resolution !== '') {
                $providerParams['resolution'] = $resolution;
            }
        }

        foreach ($providerParams as $key => $value) {
            $safe[$key] = in_array($key, ['duration', 'count', 'generate_count'], true)
                ? intval($value)
                : $value;
        }

        return [
            'request_params' => $safe,
            'provider_params' => $providerParams,
            'provider_options' => self::modelProviderOptions($model),
            'provider_policy' => $providerPolicy,
            // 兼容 calculateCredits 的命名；其中每个选项已做非负积分规范化。
            'pricing_rule' => $providerPolicy,
            'scene_type' => $sceneType,
            'model_config_hash' => self::modelConfigHash($model),
        ];
    }

    /**
     * 执行阶段只恢复服务端解析快照，不信任 request_payload 中同名字段。
     */
    public static function sanitizeForExecution(
        array $params,
        array $snapshot,
        array $model,
        array $interface = []
    ): array
    {
        if (intval($snapshot['version'] ?? 0) < 2
            || !is_array($snapshot['provider_params'] ?? null)
            || !is_array($snapshot['provider_policy'] ?? null)) {
            throw new RuntimeException('[nonretryable]任务缺少安全供应商参数快照，请重新创建任务');
        }
        $expectedHash = trim((string)($snapshot['provider_parameter_hash'] ?? ''));
        if ($expectedHash === '' || !hash_equals($expectedHash, self::auditHash($snapshot))) {
            throw new RuntimeException('[nonretryable]供应商参数快照完整性校验失败');
        }

        $sceneType = strtolower(trim((string)($snapshot['scene']['scene_type'] ?? '')));
        if (!in_array($sceneType, ['image', 'video', 'analysis', 'copywriting'], true)) {
            throw new RuntimeException('[nonretryable]供应商参数快照的场景类型无效');
        }
        self::assertRequiredReferenceVideo(
            $params,
            is_array($snapshot['scene'] ?? null) ? $snapshot['scene'] : [],
            $sceneType,
            true
        );
        $modelCode = trim((string)($model['code'] ?? ''));
        $configHashes = is_array($snapshot['provider_model_config_hashes'] ?? null)
            ? $snapshot['provider_model_config_hashes']
            : [];
        if ($modelCode === ''
            || !isset($configHashes[$modelCode])
            || !hash_equals((string)$configHashes[$modelCode], self::modelConfigHash($model))) {
            throw new RuntimeException('[nonretryable]任务模型参数配置已变化，请重新创建任务');
        }
        $interfaceHashes = is_array($snapshot['provider_interface_config_hashes'] ?? null)
            ? $snapshot['provider_interface_config_hashes']
            : [];
        if (!$interface
            || !isset($interfaceHashes[$modelCode])
            || !hash_equals((string)$interfaceHashes[$modelCode], self::interfaceConfigHash($interface))) {
            throw new RuntimeException('[nonretryable]任务接口端点或凭据配置已变化，请重新创建任务');
        }

        $paramsByModel = is_array($snapshot['provider_params_by_model'] ?? null)
            ? $snapshot['provider_params_by_model']
            : [];
        $policiesByModel = is_array($snapshot['provider_policy_by_model'] ?? null)
            ? $snapshot['provider_policy_by_model']
            : [];
        $creditsByModel = is_array($snapshot['credits_by_model'] ?? null)
            ? $snapshot['credits_by_model']
            : [];
        $providerParams = isset($paramsByModel[$modelCode]) && is_array($paramsByModel[$modelCode])
            ? $paramsByModel[$modelCode]
            : $snapshot['provider_params'];
        $policy = isset($policiesByModel[$modelCode]) && is_array($policiesByModel[$modelCode])
            ? $policiesByModel[$modelCode]
            : $snapshot['provider_policy'];
        $profileHash = trim((string)($policy['capability_profile_hash'] ?? ''));
        if ($profileHash !== '') {
            $currentProfile = AiModelCapabilityService::effectiveProfile($model, $interface);
            if (!$currentProfile
                || !hash_equals($profileHash, AiModelCapabilityService::profileHash($currentProfile))) {
                throw new RuntimeException('[nonretryable]任务模型能力档案已变化，请重新创建任务');
            }
        }
        if ($sceneType === 'video') {
            $referenceAudit = AiModelCapabilityService::referenceInputAudit($params, $model, $interface);
            $referenceVideoAudit = AiModelCapabilityService::referenceVideoInputAudit($params, $model, $interface);
            $hasReferenceAudit = array_key_exists('reference_image_count', $policy)
                && array_key_exists('reference_image_hash', $policy);
            // 兼容升级时已经入队的纯文生视频；旧快照只要携图就必须失败关闭，
            // 不能在没有素材摘要和模式绑定的情况下继续提交供应商。
            if (!$hasReferenceAudit && $referenceAudit['count'] > 0) {
                throw new RuntimeException('[nonretryable]旧版携图视频任务缺少参考图审计快照，请重新创建任务');
            }
            if ($hasReferenceAudit
                && (intval($policy['reference_image_count']) !== $referenceAudit['count']
                    || !hash_equals((string)$policy['reference_image_hash'], $referenceAudit['hash']))) {
                throw new RuntimeException('[nonretryable]任务参考图与已计费供应商参数快照不一致');
            }
            $snapshottedCapability = is_array($policy['reference_images'] ?? null)
                ? $policy['reference_images']
                : [];
            $effectiveCapability = $referenceAudit['count'] > 0 ? $referenceAudit['capability'] : [];
            if ($hasReferenceAudit
                && self::stableJson($snapshottedCapability) !== self::stableJson($effectiveCapability)) {
                throw new RuntimeException('[nonretryable]任务参考图模型能力快照不一致');
            }
            $hasReferenceVideoAudit = array_key_exists('reference_video_count', $policy)
                && array_key_exists('reference_video_hash', $policy);
            if (!$hasReferenceVideoAudit && $referenceVideoAudit['count'] > 0) {
                throw new RuntimeException('[nonretryable]旧版携视频任务缺少参考视频审计快照，请重新创建任务');
            }
            if ($hasReferenceVideoAudit
                && (intval($policy['reference_video_count']) !== $referenceVideoAudit['count']
                    || !hash_equals((string)$policy['reference_video_hash'], $referenceVideoAudit['hash']))) {
                throw new RuntimeException('[nonretryable]任务参考视频与已计费供应商参数快照不一致');
            }
            $snapshottedVideoCapability = is_array($policy['reference_videos'] ?? null)
                ? $policy['reference_videos']
                : [];
            $effectiveVideoCapability = $referenceVideoAudit['count'] > 0
                ? $referenceVideoAudit['capability']
                : [];
            if ($hasReferenceVideoAudit
                && self::stableJson($snapshottedVideoCapability) !== self::stableJson($effectiveVideoCapability)) {
                throw new RuntimeException('[nonretryable]任务参考视频模型能力快照不一致');
            }
        }
        $allowedKeys = [
            'ratio', 'size', 'resolution', 'quality', 'duration', 'mode', 'video_mode',
            'count', 'generate_count',
        ];
        foreach (array_keys($providerParams) as $key) {
            if (!in_array((string)$key, $allowedKeys, true)) {
                throw new RuntimeException('[nonretryable]供应商参数快照包含未授权字段');
            }
        }

        foreach (self::GROUPS as $group => $key) {
            if (!array_key_exists($key, $providerParams)) {
                continue;
            }
            if (!self::groupApplies($sceneType, $key)) {
                throw new RuntimeException('[nonretryable]供应商参数快照包含当前场景不适用的字段');
            }
            $value = self::canonical($key, $providerParams[$key]);
            $options = self::options($policy[$group] ?? [], $key);
            if (!$options || !self::contains($options, $value)) {
                throw new RuntimeException('[nonretryable]供应商参数快照超出已计费策略');
            }
            $providerParams[$key] = $value;
        }

        $countBasis = (string)($policy['count_basis'] ?? 'request_count');
        $hardMax = $countBasis === 'detail_segments' ? 20 : self::countMax($sceneType);
        $expectedMax = intval($policy['count_max'] ?? 0);
        if ($expectedMax < 1 || $expectedMax > $hardMax) {
            throw new RuntimeException('[nonretryable]供应商参数快照的生成数量上限无效');
        }
        $expectedCount = $countBasis === 'detail_segments'
            ? intval($policy['count_expected'] ?? 0)
            : null;
        if ($countBasis === 'detail_segments') {
            $snapshotSegments = DetailPageImageService::segments($policy['detail_segments'] ?? []);
            $requestSegments = DetailPageImageService::segments($params['detail_segments'] ?? []);
            if ($expectedCount < 2
                || $expectedCount > 20
                || count($snapshotSegments) !== $expectedCount
                || $requestSegments !== $snapshotSegments) {
                throw new RuntimeException('[nonretryable]详情分段计费快照无效');
            }
        } elseif ($countBasis !== 'request_count') {
            throw new RuntimeException('[nonretryable]供应商参数快照的数量依据无效');
        }
        $imageCountMode = (string)($policy['image_count_mode'] ?? 'provider_multi');
        if ($sceneType === 'image' && in_array($imageCountMode, ['detail_segments', 'serial_single'], true)) {
            $orchestrationConcurrency = intval($policy['orchestration_concurrency'] ?? 1);
            $orchestrationMaxRetries = intval($policy['orchestration_max_retries'] ?? 0);
            if ($orchestrationConcurrency < 1 || $orchestrationConcurrency > 10
                || $orchestrationMaxRetries < 0 || $orchestrationMaxRetries > 3) {
                throw new RuntimeException('[nonretryable]图片批量编排快照无效');
            }
        }
        $count = self::count($providerParams, $sceneType, $expectedMax, $expectedCount);
        if (intval($policy['count_min'] ?? 0) !== 1
            || intval($policy['count_max'] ?? 0) !== $expectedMax
            || intval($providerParams['count'] ?? 0) !== $count
            || intval($providerParams['generate_count'] ?? 0) !== $count) {
            throw new RuntimeException('[nonretryable]供应商参数快照的生成数量无效');
        }
        $providerParams['count'] = $count;
        $providerParams['generate_count'] = $count;

        if ($sceneType === 'video' && isset($providerParams['mode'])) {
            if (($providerParams['video_mode'] ?? '') !== $providerParams['mode']) {
                throw new RuntimeException('[nonretryable]供应商参数快照的生成方式不一致');
            }
            $authorizedMode = self::authorizedMode(
                (string)$providerParams['mode'],
                $params,
                is_array($snapshot['scene'] ?? null) ? $snapshot['scene'] : [],
                'video',
                self::options($policy['modes'] ?? [], 'mode')
            );
            if ($authorizedMode !== $providerParams['mode']) {
                throw new RuntimeException('[nonretryable]视频生成方式与实际参考素材不一致');
            }
        } elseif (array_key_exists('video_mode', $providerParams)) {
            throw new RuntimeException('[nonretryable]供应商参数快照包含无效视频方式');
        }
        $expectedResolution = $sceneType === 'image'
            ? (string)($providerParams['size'] ?? '')
            : ($sceneType === 'video'
                ? (string)($providerParams['quality'] ?? $providerParams['size'] ?? '')
                : '');
        if ($expectedResolution === '') {
            if (array_key_exists('resolution', $providerParams)) {
                throw new RuntimeException('[nonretryable]供应商参数快照包含无效分辨率');
            }
        } elseif ((string)($providerParams['resolution'] ?? '') !== $expectedResolution) {
            throw new RuntimeException('[nonretryable]供应商参数快照的分辨率不一致');
        }

        $expectedCredits = self::calculateCreditsFromPolicy($providerParams, $policy, $sceneType);
        $snapshottedCredits = isset($creditsByModel[$modelCode]) && is_array($creditsByModel[$modelCode])
            ? $creditsByModel[$modelCode]
            : ($snapshot['credits'] ?? null);
        if (!is_array($snapshottedCredits)
            || self::stableJson($snapshottedCredits) !== self::stableJson($expectedCredits)) {
            throw new RuntimeException('[nonretryable]任务供应商参数与积分快照不一致');
        }

        $optionsByModel = is_array($snapshot['provider_options_by_model'] ?? null)
            ? $snapshot['provider_options_by_model']
            : [];
        if (!isset($optionsByModel[$modelCode]) || !is_array($optionsByModel[$modelCode])) {
            throw new RuntimeException('[nonretryable]任务缺少当前模型的安全采样参数快照');
        }
        $rawOptions = $optionsByModel[$modelCode];
        $options = self::sanitizeProviderOptions($rawOptions, $model);
        if (self::stableJson($options) !== self::stableJson($rawOptions)) {
            throw new RuntimeException('[nonretryable]模型采样参数快照包含未授权或越界字段');
        }

        $safe = self::stripControls($params);
        foreach ($providerParams as $key => $value) {
            $safe[$key] = in_array($key, ['duration', 'count', 'generate_count'], true)
                ? intval($value)
                : $value;
        }

        return [
            'request_params' => $safe,
            'provider_options' => $options,
            // 供应商适配器只能读取已经计费并在 Worker 阶段复核过的策略快照，
            // 不能再按协议或模型名称维护另一套参考素材数量上限。
            'provider_policy' => $policy,
        ];
    }

    /** 对供应商参数子快照生成稳定摘要，便于审计并检测意外篡改。 */
    public static function auditHash(array $snapshot): string
    {
        $payload = [
            'scene_type' => strtolower(trim((string)($snapshot['scene']['scene_type'] ?? ''))),
            'matched_spec' => is_array($snapshot['matched_spec'] ?? null) ? $snapshot['matched_spec'] : [],
            'provider_params' => is_array($snapshot['provider_params'] ?? null) ? $snapshot['provider_params'] : [],
            'provider_policy' => is_array($snapshot['provider_policy'] ?? null) ? $snapshot['provider_policy'] : [],
            'provider_options_by_model' => is_array($snapshot['provider_options_by_model'] ?? null)
                ? $snapshot['provider_options_by_model']
                : [],
            'provider_model_config_hashes' => is_array($snapshot['provider_model_config_hashes'] ?? null)
                ? $snapshot['provider_model_config_hashes']
                : [],
            'provider_interface_config_hashes' => is_array($snapshot['provider_interface_config_hashes'] ?? null)
                ? $snapshot['provider_interface_config_hashes']
                : [],
            'credits' => is_array($snapshot['credits'] ?? null) ? $snapshot['credits'] : [],
        ];
        // v2 活动任务的摘要结构必须保持不变；v3 才把逐模型参数和价格纳入完整性校验。
        if (intval($snapshot['version'] ?? 0) >= 3) {
            $payload['provider_params_by_model'] = is_array($snapshot['provider_params_by_model'] ?? null)
                ? $snapshot['provider_params_by_model']
                : [];
            $payload['provider_policy_by_model'] = is_array($snapshot['provider_policy_by_model'] ?? null)
                ? $snapshot['provider_policy_by_model']
                : [];
            $payload['credits_by_model'] = is_array($snapshot['credits_by_model'] ?? null)
                ? $snapshot['credits_by_model']
                : [];
        }
        return hash('sha256', self::stableJson($payload));
    }

    public static function modelConfigHash(array $model): string
    {
        return hash('sha256', self::stableJson([
            'code' => trim((string)($model['code'] ?? '')),
            'model_name' => trim((string)($model['model_name'] ?? '')),
            'model_type' => strtolower(trim((string)($model['model_type'] ?? ''))),
            'interface_code' => trim((string)($model['interface_code'] ?? '')),
            'capabilities' => self::decodeList($model['capabilities'] ?? []),
            'default_params' => self::decodeObject($model['default_params'] ?? []),
            'max_output' => max(0, intval($model['max_output'] ?? 0)),
            'unit_cost' => max(0.0, floatval($model['unit_cost'] ?? 0)),
            'status' => intval($model['status'] ?? 0),
        ]));
    }

    /**
     * 摘要覆盖实际端点、协议、凭据和超时，但快照只保存最终 SHA-256，绝不保存密钥原文。
     */
    public static function interfaceConfigHash(array $interface): string
    {
        return hash('sha256', self::stableJson([
            'code' => trim((string)($interface['code'] ?? '')),
            'template_code' => trim((string)($interface['template_code'] ?? '')),
            'operation_region' => trim((string)($interface['operation_region'] ?? '')),
            'provider' => trim((string)($interface['provider'] ?? '')),
            'base_url' => trim((string)($interface['base_url'] ?? '')),
            'api_key' => (string)($interface['api_key'] ?? ''),
            'secret_key' => (string)($interface['secret_key'] ?? ''),
            'capabilities' => self::decodeList($interface['capabilities'] ?? []),
            'extra_config' => self::decodeObject($interface['extra_config'] ?? []),
            'timeout' => max(0, intval($interface['timeout'] ?? 0)),
            'max_retries' => max(0, intval($interface['max_retries'] ?? 0)),
            'status' => intval($interface['status'] ?? 0),
        ]));
    }

    /** 按已规范化、已授权的供应商参数重新计算不可变积分快照。 */
    public static function calculateCreditsFromPolicy(
        array $providerParams,
        array $policy,
        string $sceneType
    ): array {
        $sceneType = strtolower(trim($sceneType));
        $baseValue = $policy['base_credits'] ?? 0;
        if (!is_numeric($baseValue) || !is_finite(floatval($baseValue))) {
            throw new RuntimeException('场景基础积分配置无效');
        }
        $base = max(0.0, floatval($baseValue));

        if ($sceneType === 'video') {
            $rules = self::normalizeVideoCreditRules($policy['video_credit_rules'] ?? []);
            if (!$rules) {
                throw new RuntimeException('当前视频场景尚未配置清晰度与时长售价');
            }
            $matchedCredits = self::assertVideoCreditSelection($providerParams, $rules);
            $count = max(1, intval($providerParams['generate_count'] ?? $providerParams['count'] ?? 1));
            return [
                'base' => $matchedCredits,
                'addition' => 0.0,
                'unit' => 'task',
                'multiplier' => $count,
                'selected' => [
                    'quality' => ['value' => (string)($providerParams['quality'] ?? ''), 'credits' => 0.0],
                    'duration' => ['value' => (string)($providerParams['duration'] ?? ''), 'credits' => 0.0],
                    'video_credit_rule' => [
                        'resolution' => (string)($providerParams['quality'] ?? ''),
                        'duration' => (string)($providerParams['duration'] ?? ''),
                        'credits' => $matchedCredits,
                    ],
                ],
                'total' => round($matchedCredits * $count, 2),
            ];
        }

        // 非视频场景的租户后台只展示一个价格，因此该价格必须就是最终单价。
        // 旧数据中的选项 credits 仍用于兼容参数白名单结构，但不得继续形成隐藏加价。
        $addition = 0.0;
        $selected = [];
        foreach (self::GROUPS as $group => $key) {
            $value = (string)($providerParams[$key] ?? '');
            if ($value === '') continue;
            $matched = false;
            foreach (self::options($policy[$group] ?? [], $key) as $option) {
                if ((string)$option['value'] !== $value) continue;
                $selected[$key] = ['value' => $value, 'credits' => 0.0];
                $matched = true;
                break;
            }
            if (!$matched) {
                throw new RuntimeException('计费参数不在已授权供应商策略中：' . $key);
            }
        }

        $configuredUnit = strtolower(trim((string)($policy['configured_unit'] ?? 'task')));
        $billingUnit = strtolower(trim((string)($policy['billing_unit'] ?? $configuredUnit)));
        if (!in_array($configuredUnit, ['task', 'image', 'second'], true)
            || !in_array($billingUnit, ['task', 'image', 'second'], true)
            || ($sceneType === 'image' && $billingUnit !== 'image')) {
            throw new RuntimeException('场景积分计费单位无效');
        }

        $count = intval($providerParams['generate_count'] ?? $providerParams['count'] ?? 1);
        $multiplier = 1;
        if ($billingUnit === 'image') {
            $multiplier = max(1, $count);
        } elseif ($billingUnit === 'second') {
            $multiplier = max(1, intval($providerParams['duration'] ?? 1));
        }
        return [
            'base' => $base,
            'addition' => $addition,
            'unit' => $billingUnit,
            'multiplier' => $multiplier,
            'selected' => $selected,
            'total' => round(($base + $addition) * $multiplier, 2),
        ];
    }

    /**
     * 将视频“清晰度 × 时长”售价规范化为服务端唯一计费表。
     * 传入模型时还会校验每个组合都属于该模型声明的真实能力。
     */
    public static function normalizeVideoCreditRules($rules, array $model = [], array $interface = []): array
    {
        if (!is_array($rules)) {
            throw new RuntimeException('视频售价规则格式无效');
        }
        $schema = $model ? AiModelCapabilityService::effectiveSchema($model, $interface) : [];
        $allowedQualities = $model ? self::options($schema['qualities'] ?? [], 'quality') : [];
        $allowedDurations = $model ? self::options($schema['durations'] ?? [], 'duration') : [];
        $verifiedCapability = $model && !empty($schema['_capability']['verified']);
        if ($model && (!$allowedQualities || !$allowedDurations)) {
            throw new RuntimeException('主模型必须先配置支持的清晰度和视频时长');
        }

        $normalized = [];
        $seen = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) {
                throw new RuntimeException('视频售价规则格式无效');
            }
            $resolution = self::canonical('quality', $rule['resolution'] ?? $rule['quality'] ?? '');
            $duration = self::canonical('duration', $rule['duration'] ?? '');
            $credits = $rule['credits'] ?? null;
            if ($resolution === '' || $duration === '') {
                throw new RuntimeException('视频售价规则必须填写清晰度和时长');
            }
            if (!is_numeric($credits) || !is_finite(floatval($credits))
                || floatval($credits) < 0 || floatval($credits) > 1000000) {
                throw new RuntimeException('视频售价积分必须在 0-1000000 之间');
            }
            if ($model && (!self::contains($allowedQualities, $resolution)
                || !self::contains($allowedDurations, $duration))) {
                // 已核验内置模型会和租户历史售价表做有效交集。旧售价仍可供
                // 其它模型使用，不能因为当前主模型不支持就让整个场景不可用。
                if ($verifiedCapability) {
                    continue;
                }
                throw new RuntimeException('视频售价组合不属于主模型支持的清晰度或时长');
            }
            if ($verifiedCapability && !self::videoResolutionDurationSupported(
                (array)($schema['_capability']['video_combinations'] ?? []),
                $resolution,
                $duration
            )) {
                continue;
            }
            $key = $resolution . '|' . $duration;
            if (isset($seen[$key])) {
                throw new RuntimeException('视频售价规则存在重复的清晰度与时长组合');
            }
            $seen[$key] = true;
            $normalized[] = [
                'resolution' => $resolution,
                'duration' => $duration,
                'credits' => round(floatval($credits), 2),
            ];
        }
        return $normalized;
    }

    private static function assertVideoCreditSelection(array $params, array $rules): float
    {
        $resolution = self::canonical('quality', $params['quality'] ?? $params['resolution'] ?? '');
        $duration = self::canonical('duration', $params['duration'] ?? '');
        if ($resolution === '' || $duration === '') {
            throw new RuntimeException('请选择视频清晰度和时长');
        }
        foreach ($rules as $rule) {
            if ((string)($rule['resolution'] ?? '') === $resolution
                && (string)($rule['duration'] ?? '') === $duration) {
                return floatval($rule['credits'] ?? 0);
            }
        }
        throw new RuntimeException('请选择后台已配置售价的视频清晰度与时长组合');
    }

    private static function stripControls(array $params): array
    {
        foreach (self::CONTROL_KEYS as $key) {
            unset($params[$key]);
        }
        return $params;
    }

    private static function groupApplies(string $sceneType, string $key, bool $backgroundRemoval = false): bool
    {
        // 背景移除是保留原图几何尺寸的单图变换，只有 output_format/crop/
        // border/stamp_crop 专用参数，不存在普通生图的输出控制轴。
        if ($backgroundRemoval) {
            return false;
        }
        if (in_array($sceneType, ['image', 'video'], true)) {
            return true;
        }
        // 分析任务只有输入素材，没有输出比例、尺寸、清晰度或生成方式。
        // 输入张数由 AnalysisScenarioService 的来源策略校验，不能借用 size
        // 的 1_image/multi_image 伪值，否则任意视觉模型都会被其生图输出
        // schema 错误拦截，并向用户显示无意义的“输出尺寸”错误。
        return false;
    }

    private static function isBackgroundRemovalContract(
        array $params,
        array $scene,
        array $model,
        array $interface
    ): bool {
        return BackgroundRemovalService::isRequest($params)
            && trim((string)($scene['code'] ?? '')) === BackgroundRemovalService::SCENE_CODE
            && trim((string)($scene['skill_code'] ?? '')) === BackgroundRemovalService::SKILL_CODE
            && trim((string)($scene['task_type'] ?? '')) === BackgroundRemovalService::SKILL_CODE
            && trim((string)($model['code'] ?? '')) === BackgroundRemovalService::MODEL_CODE
            && BackgroundRemovalService::isServerOnlyCredentialInterface($interface);
    }

    private static function hasNonEmptyControl(array $params, string $key, string $sceneType): bool
    {
        $keys = [$key];
        if ($key === 'size' && $sceneType === 'image') $keys[] = 'resolution';
        if ($key === 'quality' && $sceneType === 'video') $keys[] = 'resolution';
        if ($key === 'mode' && $sceneType === 'video') $keys[] = 'video_mode';
        foreach ($keys as $candidate) {
            if (!array_key_exists($candidate, $params)) continue;
            $value = $params[$candidate];
            if (is_array($value) || is_object($value)) return true;
            if (trim((string)$value) !== '') return true;
        }
        return false;
    }

    /**
     * 预览、创建及 PC 选项共用。specs 只接受按编码索引的已启用服务端规格。
     * 原生 slice 映射优先，其他模型按场景和模型的实际交集选择竖图。
     */
    public static function detailSliceTarget(array $scene, string $modelCode, array $schema, array $specs): array
    {
        if (($scene['scene_type'] ?? '') !== 'image'
            || !DetailPageImageService::isDetailRequest(['scene_code' => $scene['code'] ?? ''] + $scene)) {
            return [];
        }
        $rule = self::sceneRule($scene, $modelCode);
        $ratios = array_column(self::options($schema['ratios'] ?? [], 'ratio'), 'value');
        $priced = array_column(self::options($rule['ratios'] ?? [], 'ratio'), 'value');
        $nativeMedia = ($schema['_capability']['source'] ?? '') === AiModelCapabilityService::TT26_REFERENCE_SOURCE;
        if ($nativeMedia) $ratios = array_intersect($ratios, AiModelCapabilityService::TT26_RATIOS);
        $enabled = [];
        $hasSlice = false;
        foreach (self::decodeList($scene['spec_codes'] ?? []) as $code) {
            $item = $specs[$code] ?? [];
            if (($item['kind'] ?? '') !== 'image') continue;
            $ratio = (string)($item['ratio'] ?? '');
            if ($ratio === RatioService::SLICE) {
                $hasSlice = true;
                continue;
            }
            if (!in_array($ratio, $ratios, true) || !RatioService::isValid($ratio, 'image')) continue;
            if ($priced && $priced !== [RatioService::SLICE] && !in_array($ratio, $priced, true)) continue;
            [$w, $h] = array_map('floatval', explode(':', $ratio));
            if ($w < $h) $enabled[$ratio][] = $item;
        }
        if (!$hasSlice && ($specs || !empty($scene['spec_codes']))) return [];
        if (in_array(RatioService::SLICE, $ratios, true)
            && (!$priced || in_array(RatioService::SLICE, $priced, true))) {
            return ['ratio' => RatioService::SLICE];
        }

        $strategy = $schema['_capability']['parameter_strategy'] ?? 'configured';
        $sizeRule = self::options($rule['sizes'] ?? [], 'size');
        $segmentSizes = array_values(array_filter($sizeRule, static fn($row) => !str_ends_with($row['value'], 'w')));
        foreach (array_unique(array_merge(['3:4', '2:3'], array_keys($enabled))) as $ratio) {
            foreach ($enabled[$ratio] ?? [] as $item) {
                $sizes = [];
                if ($strategy !== 'ratio_to_size') {
                    [$choices] = self::effectiveOptions(['sizes' => $segmentSizes], $schema, $item, 'sizes', 'size');
                    [$rw, $rh] = array_map('floatval', explode(':', $ratio));
                    foreach ($choices as $choice) {
                        $size = $choice['value'];
                        if (preg_match('/^(\d+)x(\d+)$/D', $size, $m)) {
                            if ((int)$m[1] * $rh !== (int)$m[2] * $rw) continue;
                            if ($nativeMedia && ((int)$m[1] % 16 || (int)$m[2] % 16)) continue;
                        } elseif (($nativeMedia && !in_array($size, ['1k', '2k', '4k'], true))
                            || (!$nativeMedia && $strategy === 'configured') || str_ends_with($size, 'w')) {
                            continue;
                        }
                        $sizes[] = $choice;
                    }
                    // 未声明比例字段的通用图片接口只能用真实像素尺寸表达竖图。
                    if (!$sizes && ($segmentSizes || (!$nativeMedia && $strategy === 'configured'))) continue;
                }
                return ['code' => $item['code'], 'ratio' => $ratio, 'sizes' => $sizes];
            }
        }
        return [];
    }

    private static function detailSliceWidth(array $params, array $spec, array $rule): string
    {
        $widths = array_column(self::options(self::decodeList($spec['sizes'] ?? []), 'size'), 'value');
        $widths = array_values(array_filter($widths, static fn($value) => preg_match('/^\d+w$/D', $value)));
        $priced = array_column(self::options($rule['sizes'] ?? [], 'size'), 'value');
        $priced = array_filter($priced, static fn($value) => preg_match('/^\d+w$/D', $value));
        if ($priced) {
            $widths = array_values(array_intersect($widths, $priced));
            if (!$widths) throw new RuntimeException('场景与详情切片规格没有共同允许的拼接宽度');
        }
        $width = self::requestedValue($params, 'size', 'image', []);
        if ($width !== '' && !in_array($width, $widths, true)) {
            throw new RuntimeException('所选详情拼接宽度不在当前规格允许范围内');
        }
        return $width !== '' ? $width : ($widths[0] ?? '');
    }

    /** @return array{0:array,1:string} */
    private static function effectiveOptions(
        array $sceneRule,
        array $schema,
        array $spec,
        string $group,
        string $key
    ): array {
        $sceneOptions = self::options($sceneRule[$group] ?? [], $key);
        $modelOptions = self::options($schema[$group] ?? [], $key);
        $candidate = [];
        $origin = '';
        if ($sceneOptions) {
            $candidate = $sceneOptions;
            $origin = 'scene.credit_rule';
        } elseif ($key === 'ratio' && trim((string)($spec['ratio'] ?? '')) !== '') {
            $candidate = self::options([(string)$spec['ratio']], $key);
            $origin = 'matched_spec.ratio';
        } elseif ($key === 'size') {
            $candidate = self::options(self::decodeList($spec['sizes'] ?? []), $key);
            if ($candidate) $origin = 'matched_spec.sizes';
        }
        if (!$candidate) {
            return [$modelOptions, $modelOptions ? 'model.effective_profile' : 'unconfigured'];
        }

        $verified = !empty($schema['_capability']['verified']);
        $strategy = (string)($schema['_capability']['parameter_strategy'] ?? 'configured');
        // Image2 的旧业务“尺寸档”只用于展示/价格兼容，真实 size 由比例唯一映射。
        // 该轴不能与供应商像素尺寸做字符串交集，最终会在能力服务中改写并去除虚假加价。
        if ($verified && $key === 'size' && $strategy === 'ratio_to_size') {
            return [$candidate, $origin . '+verified_ratio_size_map'];
        }
        if (!$modelOptions) {
            return [[], $origin . '+model_unconfigured'];
        }
        $intersection = array_values(array_filter(
            $candidate,
            static fn(array $option): bool => self::contains($modelOptions, (string)($option['value'] ?? ''))
        ));
        return [$intersection, $origin . '+model.effective_profile'];
    }

    private static function requestedValue(array $params, string $key, string $sceneType, array $options): string
    {
        if ($key === 'size') {
            $primary = $params['size'] ?? '';
            $alias = $sceneType === 'image' ? ($params['resolution'] ?? '') : '';
            return self::sameOrPrimary('size', $primary, $alias);
        }
        if ($key === 'quality') {
            $primary = $params['quality'] ?? '';
            $alias = $sceneType === 'video' ? ($params['resolution'] ?? '') : '';
            return self::sameOrPrimary('quality', $primary, $alias);
        }
        if ($key === 'mode') {
            $primary = $params['mode'] ?? '';
            $alias = $sceneType === 'video' ? ($params['video_mode'] ?? '') : '';
            return self::sameOrPrimary('mode', $primary, $alias);
        }
        return self::canonical($key, $params[$key] ?? '');
    }

    /**
     * 生成方式必须与服务端已验证的素材形态和业务场景一致，避免“按文生图计费、
     * 实际携图调用图生图”或“普通图生视频计费、实际参考复刻”的成本绕过。
     */
    private static function authorizedMode(
        string $requested,
        array $params,
        array $scene,
        string $sceneType,
        array $options
    ): string {
        if (!in_array($sceneType, ['image', 'video'], true)) return $requested;

        $sourceCount = self::sourceImageCount($params);
        $sourceVideoCount = self::sourceVideoCount($params);
        $identity = strtolower(implode('|', [
            (string)($scene['code'] ?? ''),
            (string)($scene['skill_code'] ?? ''),
            (string)($scene['task_type'] ?? ''),
            (string)($scene['material_type'] ?? ''),
        ]));
        $required = '';
        if ($sceneType === 'image') {
            // Use the same detail identity as countPolicy: orchestration mode is
            // independent of whether each segment has reference images.
            $detailContext = array_merge([
                'scene_code' => (string)($scene['code'] ?? ''),
                'task_type' => (string)($scene['task_type'] ?? ''),
                'material_type' => (string)($scene['material_type'] ?? ''),
            ], $params);
            if (DetailPageImageService::isDetailRequest($detailContext)) {
                $required = self::contains($options, 'segment_generate')
                    ? 'segment_generate'
                    : ($sourceCount > 0 ? 'image_to_image' : 'text_to_image');
                // A scene may price its ordinary input mode instead of the
                // orchestration alias. Keep that mode and its configured cost.
                if ($requested === 'segment_generate') $requested = $required;
            } elseif ($requested === 'segment_generate') {
                throw new RuntimeException('生成方式与已验证素材或业务场景不一致');
            } elseif (str_contains($identity, 'reference_clone')) {
                $required = 'reference_clone';
            } elseif ($sourceCount > 0 && self::contains($options, 'image_to_image')) {
                $required = 'image_to_image';
            } elseif ($sourceCount === 0 && self::contains($options, 'text_to_image')) {
                $required = 'text_to_image';
            }
        } elseif ($sourceVideoCount > 0) {
            $required = 'reference_to_video';
        } elseif ($sourceCount > 0) {
            $required = $sourceCount > 1 ? 'reference_to_video' : 'image_to_video';
        } else {
            $required = 'text_to_video';
        }

        if ($required === '') return $requested;
        if (!self::contains($options, $required)) {
            throw new RuntimeException('当前场景或模型不支持实际参考素材所需的生成方式');
        }
        if ($requested !== '' && $requested !== $required) {
            throw new RuntimeException('生成方式与已验证素材或业务场景不一致');
        }
        return $required;
    }

    private static function sameOrPrimary(string $key, $primary, $alias): string
    {
        $left = self::canonical($key, $primary);
        $right = self::canonical($key, $alias);
        if ($left !== '' && $right !== '' && $left !== $right) {
            throw new RuntimeException(self::LABELS[$key] . '参数互相冲突');
        }
        return $left !== '' ? $left : $right;
    }

    private static function canonical(string $key, $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_scalar($value)) {
            throw new RuntimeException(self::LABELS[$key] . '参数格式无效');
        }
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }

        if ($key === 'ratio') {
            $value = RatioService::normalize($value);
            if (!RatioService::isValid($value, 'image')) {
                throw new RuntimeException('输出比例格式无效');
            }
            return $value;
        }
        if ($key === 'duration') {
            if (!preg_match('/^\d+$/', $value)) {
                throw new RuntimeException('视频时长必须为整数秒');
            }
            $duration = intval($value);
            if ($duration < 1 || $duration > self::MAX_DURATION_SECONDS) {
                throw new RuntimeException('视频时长超出 1-' . self::MAX_DURATION_SECONDS . ' 秒安全上限');
            }
            return (string)$duration;
        }
        if ($key === 'size') {
            $value = strtolower(str_replace(['×', '*', ' '], ['x', 'x', ''], $value));
            if (preg_match('/^(\d{2,5})(?:宽|w)$/u', $value, $matches)) {
                $edge = intval($matches[1]);
                if ($edge > self::MAX_IMAGE_EDGE) throw new RuntimeException('输出尺寸超过安全上限');
                return $edge . 'w';
            }
            if (strlen($value) > 64) {
                throw new RuntimeException('输出尺寸参数过长');
            }
            if (preg_match('/^(\d{2,5})x(\d{2,5})$/', $value, $matches)) {
                $width = intval($matches[1]);
                $height = intval($matches[2]);
                if ($width > self::MAX_IMAGE_EDGE || $height > self::MAX_IMAGE_EDGE
                    || $width * $height > self::MAX_IMAGE_PIXELS) {
                    throw new RuntimeException('输出尺寸超过安全上限');
                }
                return $width . 'x' . $height;
            }
            return $value;
        }
        if ($key === 'quality') {
            $value = strtolower(str_replace(['×', '*', ' '], ['x', 'x', ''], $value));
            if (preg_match('/^(\d{3,5})x(\d{3,5})$/', $value, $matches)) {
                $value = min(intval($matches[1]), intval($matches[2])) . 'p';
            }
            if (preg_match('/^(\d{3,5})p$/', $value, $matches)
                && intval($matches[1]) > self::MAX_VIDEO_QUALITY) {
                throw new RuntimeException('视频清晰度超过 ' . self::MAX_VIDEO_QUALITY . 'p 安全上限');
            }
            if (strlen($value) > 32) {
                throw new RuntimeException('清晰度参数过长');
            }
            return $value;
        }
        if ($key === 'mode') {
            $value = strtolower(str_replace('-', '_', $value));
            $aliases = [
                't2v' => 'text_to_video', 'i2v' => 'image_to_video', 'r2v' => 'reference_to_video',
                't2i' => 'text_to_image', 'i2i' => 'image_to_image',
            ];
            $value = $aliases[$value] ?? $value;
            if (!preg_match('/^[a-z0-9_]{1,64}$/', $value)) {
                throw new RuntimeException('生成方式参数格式无效');
            }
            return $value;
        }
        throw new RuntimeException('不支持的供应商参数字段');
    }

    private static function count(
        array $params,
        string $sceneType,
        ?int $maximum = null,
        ?int $expected = null
    ): int
    {
        $hasCount = array_key_exists('count', $params) && $params['count'] !== '' && $params['count'] !== null;
        $hasGenerateCount = array_key_exists('generate_count', $params)
            && $params['generate_count'] !== '' && $params['generate_count'] !== null;
        $left = $hasCount ? self::integerCount($params['count']) : null;
        $right = $hasGenerateCount ? self::integerCount($params['generate_count']) : null;
        if ($left !== null && $right !== null && $left !== $right) {
            throw new RuntimeException('生成数量参数互相冲突');
        }
        $count = $right ?? $left ?? 1;
        $max = $maximum ?? self::countMax($sceneType);
        if ($count < 1 || $count > $max) {
            throw new RuntimeException('生成数量须在 1-' . $max . ' 之间');
        }
        if ($expected !== null && $count !== $expected) {
            throw new RuntimeException('详情长图生成数量必须等于已验证的唯一详情段落数');
        }
        return $count;
    }

    /** @return array{max:int,expected:?int,basis:string,segments:array,mode:string} */
    private static function countPolicy(
        string $sceneType,
        array $scene,
        array $params,
        array $interface = []
    ): array
    {
        $detailContext = array_merge([
            'scene_code' => (string)($scene['code'] ?? ''),
            'task_type' => (string)($scene['task_type'] ?? ''),
            'material_type' => (string)($scene['material_type'] ?? ''),
        ], $params);
        if ($sceneType === 'image' && DetailPageImageService::isDetailRequest($detailContext)) {
            $segments = DetailPageImageService::assertSegments($detailContext);
            return [
                'max' => 20,
                'expected' => count($segments),
                'basis' => 'detail_segments',
                'segments' => $segments,
                'mode' => 'detail_segments',
            ];
        }
        $imageCountMode = $sceneType === 'image' && $interface
            ? self::imageCountMode($interface)
            : 'provider_multi';
        return [
            'max' => self::generationCountMax($scene, $interface),
            'expected' => null,
            'basis' => 'request_count',
            'segments' => [],
            'mode' => $imageCountMode,
        ];
    }

    /**
     * Public configuration and execution advertise the same business-task
     * limit. A single-output provider is expanded into recoverable image units.
     */
    public static function generationCountMax(array $scene, array $interface = []): int
    {
        $sceneType = strtolower(trim((string)($scene['scene_type'] ?? 'image')));
        $hardMax = self::countMax($sceneType);
        $rule = self::sceneRule($scene);
        $configuredMax = $rule['max_count'] ?? $rule['count_max'] ?? $hardMax;
        if (!is_numeric($configuredMax)
            || (string)intval($configuredMax) !== trim((string)$configuredMax)
            || intval($configuredMax) < 1
            || intval($configuredMax) > $hardMax) {
            throw new RuntimeException('场景生成数量上限配置无效');
        }
        $providerMax = $sceneType === 'image'
            && $interface
            && self::imageCountMode($interface) === 'single'
                ? 1
                : $hardMax;
        return min(intval($configuredMax), $providerMax);
    }

    private static function integerCount($value): int
    {
        if (!is_scalar($value) || !preg_match('/^\d+$/', trim((string)$value))) {
            throw new RuntimeException('生成数量格式无效');
        }
        return intval($value);
    }

    private static function countMax(string $sceneType): int
    {
        if (in_array($sceneType, ['analysis', 'copywriting'], true)) return 1;
        return $sceneType === 'video' ? 4 : 10;
    }

    private static function imageBatchConcurrency(array $scene): int
    {
        $extra = self::decodeObject($scene['extra_config'] ?? []);
        $value = $extra['image_batch_concurrency'] ?? 10;
        if (!is_numeric($value)
            || (string)intval($value) !== trim((string)$value)
            || intval($value) < 1
            || intval($value) > 10) {
            throw new RuntimeException('批量生成并发数须为 1-10 的整数');
        }
        return intval($value);
    }

    /**
     * 区分业务任务数量与供应商单次请求数量。默认采用 N 次单图编排，保证
     * Banana、Midjourney、Seedream、Wan、自定义接口等即使单次只可靠返回
     * 一张，也能统一承接 1-10 张业务请求并对失败分片独立重试和结算。
     *
     * 旧任务快照仍可保留 provider_multi 原有执行语义；新任务统一采用
     * serial_single，避免把租户自定义参数误当成已核验的原生多图能力。
     */
    public static function imageCountMode(array $interface): string
    {
        return 'serial_single';
    }

    private static function sourceImageCount(array $params): int
    {
        $values = [];
        foreach (['source_images', 'images'] as $key) {
            $items = $params[$key] ?? [];
            if (!is_array($items)) $items = $items !== '' && $items !== null ? [$items] : [];
            array_push($values, ...$items);
        }
        foreach (['source_image', 'file_url'] as $key) {
            if (($params[$key] ?? '') !== '' && ($params[$key] ?? null) !== null) {
                $values[] = $params[$key];
            }
        }
        foreach ((array)($params['sources'] ?? []) as $source) {
            if (is_array($source) && !empty($source['file_url'])) $values[] = $source['file_url'];
        }
        $unique = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                throw new RuntimeException('素材参数格式无效');
            }
            $value = trim((string)$value);
            if ($value !== '') $unique[$value] = true;
        }
        return count($unique);
    }

    private static function sourceVideoCount(array $params): int
    {
        $items = $params['source_videos'] ?? [];
        if (!is_array($items)) $items = $items !== '' && $items !== null ? [$items] : [];
        if (($params['source_video'] ?? '') !== '' && ($params['source_video'] ?? null) !== null) {
            $items[] = $params['source_video'];
        }
        $unique = [];
        foreach ($items as $value) {
            if (!is_scalar($value)) throw new RuntimeException('参考视频参数格式无效');
            $value = trim((string)$value);
            if ($value !== '') $unique[$value] = true;
        }
        return count($unique);
    }

    /** 爆款复刻是参考视频业务；创建、预估和 Worker 都必须独立失败关闭。 */
    private static function assertRequiredReferenceVideo(
        array $params,
        array $scene,
        string $sceneType,
        bool $execution = false
    ): void {
        if ($sceneType !== 'video') return;
        $identifiers = [
            strtolower(trim((string)($scene['code'] ?? ''))),
            strtolower(trim((string)($scene['skill_code'] ?? ''))),
            strtolower(trim((string)($scene['task_type'] ?? ''))),
            strtolower(trim((string)($scene['material_type'] ?? ''))),
        ];
        if (!in_array('viral_video_remix', $identifiers, true)
            && !in_array('viral_remix', $identifiers, true)) {
            return;
        }
        if (self::sourceVideoCount($params) > 0) return;
        throw new RuntimeException(
            ($execution ? '[nonretryable]' : '') . '爆款视频复刻必须上传参考视频'
        );
    }

    private static function options($items, string $key): array
    {
        if (!is_array($items)) {
            return [];
        }
        $result = [];
        foreach ($items as $item) {
            $raw = is_array($item) ? ($item['value'] ?? '') : $item;
            $value = self::canonical($key, $raw);
            if ($value === '' || isset($result[$value])) {
                continue;
            }
            $credits = is_array($item) ? ($item['credits'] ?? 0) : 0;
            if (!is_numeric($credits) || !is_finite(floatval($credits))) {
                throw new RuntimeException(self::LABELS[$key] . '积分配置无效');
            }
            $result[$value] = [
                'value' => $value,
                'credits' => max(0.0, floatval($credits)),
            ];
        }
        return array_values($result);
    }

    private static function contains(array $options, string $value): bool
    {
        foreach ($options as $option) {
            if ((string)($option['value'] ?? '') === $value) {
                return true;
            }
        }
        return false;
    }

    private static function videoResolutionDurationSupported(
        array $combinations,
        string $resolution,
        string $duration
    ): bool {
        foreach ($combinations as $combination) {
            if (!is_array($combination)) continue;
            if (self::canonical('quality', $combination['resolution'] ?? '') === $resolution
                && self::canonical('duration', $combination['duration'] ?? '') === $duration) {
                return true;
            }
        }
        return false;
    }

    private static function sceneRule(array $scene, string $modelCode = ''): array
    {
        $extra = self::decodeObject($scene['extra_config'] ?? []);
        $modelRules = is_array($extra['model_credit_rules'] ?? null)
            ? $extra['model_credit_rules']
            : [];
        $rule = $modelCode !== '' && is_array($modelRules[$modelCode] ?? null)
            ? $modelRules[$modelCode]
            : (is_array($extra['credit_rule'] ?? null) ? $extra['credit_rule'] : []);
        // 视频场景以组合售价为唯一商业事实，但参数选择仍需要两个维度。
        // 这里只从同一张组合表投影清晰度和时长，绝不额外制造笛卡尔组合。
        $videoRules = is_array($rule['video_credit_rules'] ?? null)
            ? $rule['video_credit_rules']
            : [];
        if ($videoRules) {
            $qualities = [];
            $durations = [];
            foreach ($videoRules as $videoRule) {
                if (!is_array($videoRule)) continue;
                $quality = self::canonical('quality', $videoRule['resolution'] ?? $videoRule['quality'] ?? '');
                $duration = self::canonical('duration', $videoRule['duration'] ?? '');
                if ($quality !== '') $qualities[$quality] = ['value' => $quality, 'credits' => 0];
                if ($duration !== '') $durations[$duration] = ['value' => $duration, 'credits' => 0];
            }
            $rule['qualities'] = array_values($qualities);
            $rule['durations'] = array_values($durations);
        }
        return $rule;
    }

    /** @return array{0:float,1:string} */
    private static function pricingMetadata(array $rule): array
    {
        $base = $rule['base_credits'] ?? 0;
        if (!is_numeric($base) || !is_finite(floatval($base))) {
            throw new RuntimeException('场景基础积分配置无效');
        }
        $unit = strtolower(trim((string)($rule['unit'] ?? 'task')));
        if (!in_array($unit, ['task', 'image', 'second'], true)) {
            throw new RuntimeException('场景积分计费单位无效');
        }
        return [max(0.0, floatval($base)), $unit];
    }

    private static function modelSchema(array $model): array
    {
        $params = self::decodeObject($model['default_params'] ?? []);
        return is_array($params['param_schema'] ?? null) ? $params['param_schema'] : $params;
    }

    private static function modelProviderOptions(array $model): array
    {
        $params = self::decodeObject($model['default_params'] ?? []);
        $extra = is_array($params['extra'] ?? null) ? $params['extra'] : [];
        return self::sanitizeProviderOptions($extra, $model);
    }

    private static function sanitizeProviderOptions(array $options, array $model): array
    {
        $safe = [];
        if (isset($options['temperature']) && is_numeric($options['temperature'])) {
            $safe['temperature'] = max(0.0, min(2.0, floatval($options['temperature'])));
        }
        if (isset($options['top_p']) && is_numeric($options['top_p'])) {
            $safe['top_p'] = max(0.0, min(1.0, floatval($options['top_p'])));
        }
        if (isset($options['max_tokens']) && is_numeric($options['max_tokens'])) {
            $modelLimit = intval($model['max_output'] ?? 0);
            $limit = $modelLimit > 0
                ? min(self::MAX_OUTPUT_TOKENS, $modelLimit)
                : self::MAX_OUTPUT_TOKENS;
            $safe['max_tokens'] = max(1, min($limit, intval($options['max_tokens'])));
        }
        // thinking / response_format 只能由 PromptAssistant 等专用服务在服务端显式传入；
        // 通用异步任务既不继承客户端值，也不从模型 JSON 自动继承。
        return $safe;
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function decodeList($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function stableJson($value): string
    {
        $normalize = static function ($item) use (&$normalize) {
            if (!is_array($item)) return $item;
            $keys = array_keys($item);
            $isList = $item === [] || $keys === range(0, count($item) - 1);
            if (!$isList) ksort($item, SORT_STRING);
            foreach ($item as $key => $child) $item[$key] = $normalize($child);
            return $item;
        };
        $json = json_encode($normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) throw new RuntimeException('供应商参数快照无法序列化');
        return $json;
    }
}
