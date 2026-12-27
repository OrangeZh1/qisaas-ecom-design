<?php
namespace app\ecom_design\service;

use RuntimeException;

/**
 * 将接口模板、服务商模型与租户模型配置收敛为一份可公开、可执行的有效能力。
 *
 * 内置模板只使用已经核对过的服务商文档；自定义模板才回退到管理员录入的
 * param_schema。这样 PC 展示、创建阶段校验和供应商组包不会各自维护一套上限。
 */
class AiModelCapabilityService
{
    private const PLATFORM_MAX_REFERENCE_IMAGES = 10;
    private const PLATFORM_MAX_REFERENCE_BYTES = 10 * 1024 * 1024;
    private const PLATFORM_MAX_REFERENCE_VIDEOS = 4;
    private const PLATFORM_MAX_REFERENCE_VIDEO_BYTES = 100 * 1024 * 1024;
    private const PLATFORM_MAX_REFERENCE_VIDEO_DURATION_SECONDS = 15.0;
    public const TT26_REFERENCE_SOURCE = 'lk888:tt-image-2.6:reference';
    public const TT26_RATIOS = [
        'auto', '1:1', '16:9', '9:16', '4:3', '3:4', '3:2', '2:3', '5:4', '4:5', '2:1', '1:2', '21:9', '9:21',
    ];

    /**
     * Return the canonical capability set only for known legacy fingerprints
     * of the program-owned Image2 model. Arbitrary customer models and any
     * already-complete capability set are deliberately left untouched.
     */
    public static function repairableLegacyImage2Capabilities(array $model, array $interface): array
    {
        if (strtolower(trim((string)($model['code'] ?? ''))) !== 'builtin_image'
            || strtolower(trim((string)($model['model_name'] ?? ''))) !== 'gpt-image-2'
            || strtolower(trim((string)($model['model_type'] ?? ''))) !== 'image'
            || strtolower(trim((string)($interface['template_code'] ?? ''))) !== 'duomi_image2') {
            return [];
        }

        $current = $model['capabilities'] ?? [];
        if (is_string($current)) {
            $decoded = json_decode($current, true);
            $current = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($current)) {
            return [];
        }
        $current = array_values(array_unique(array_filter(array_map(
            static fn($capability): string => strtolower(trim((string)$capability)),
            $current
        ), static fn(string $capability): bool => $capability !== '')));
        sort($current, SORT_STRING);

        $legacySets = [
            ['image_edit'],
            ['image', 'image_edit'],
            ['image_edit', 'image_generation'],
        ];
        foreach ($legacySets as $legacy) {
            sort($legacy, SORT_STRING);
            if ($current === $legacy) {
                return ['image', 'image_generation', 'image_edit'];
            }
        }
        return [];
    }

    /**
     * Repair only the released builtin_video fingerprints that accidentally
     * inherited image_edit. The provider model and template pair define the
     * canonical video capability set; arbitrary tenant video models are never
     * rewritten.
     */
    public static function repairableLegacyBuiltinVideoCapabilities(array $model, array $interface): array
    {
        if (strtolower(trim((string)($model['code'] ?? ''))) !== 'builtin_video'
            || strtolower(trim((string)($model['model_type'] ?? ''))) !== 'video') {
            return [];
        }

        $templateCode = strtolower(trim((string)($interface['template_code'] ?? '')));
        $modelName = strtolower(trim((string)($model['model_name'] ?? '')));
        $canonical = [];
        $legacySets = [];
        if (in_array($templateCode, ['duomi_seedance2', 'volcengine_seedance2'], true)
            && $modelName === 'doubao-seedance-2-0-260128') {
            $canonical = ['video', 'video_generation', 'reference_video'];
            $legacySets = [
                ['video', 'image_edit', 'reference_video'],
                ['video', 'video_generation', 'image_edit', 'reference_video'],
            ];
        } elseif ($templateCode === 'duomi_veo_grok_video' && $modelName === 'veo3.1-fast') {
            $canonical = ['video', 'video_generation', 'reference_image'];
            $legacySets = [
                ['video', 'video_generation', 'image_edit', 'reference_video'],
            ];
        } else {
            return [];
        }

        $current = $model['capabilities'] ?? [];
        if (is_string($current)) {
            $decoded = json_decode($current, true);
            $current = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($current)) {
            return [];
        }
        $current = array_values(array_unique(array_filter(array_map(
            static fn($capability): string => strtolower(trim((string)$capability)),
            $current
        ), static fn(string $capability): bool => $capability !== '')));
        sort($current, SORT_STRING);
        foreach ($legacySets as $legacy) {
            sort($legacy, SORT_STRING);
            if ($current === $legacy) {
                return $canonical;
            }
        }
        return [];
    }

    /**
     * Remove one ineligible model from a scene whitelist and its independent
     * price without relying on MySQL JSON functions. Invalid or unrelated
     * customer JSON is returned byte-for-byte unchanged.
     */
    public static function removeModelFromSceneExtraConfig(string $raw, string $modelCode): string
    {
        $modelCode = trim($modelCode);
        if ($modelCode === '' || $raw === '') {
            return $raw;
        }
        $extra = json_decode($raw, true);
        if (!is_array($extra)) {
            return $raw;
        }

        $changed = false;
        if (is_array($extra['selectable_model_codes'] ?? null)) {
            $codes = [];
            foreach ($extra['selectable_model_codes'] as $code) {
                $code = trim((string)$code);
                if ($code === $modelCode) {
                    $changed = true;
                    continue;
                }
                if ($code !== '' && !in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
            $extra['selectable_model_codes'] = $codes;
        }
        if (is_array($extra['model_credit_rules'] ?? null)
            && array_key_exists($modelCode, $extra['model_credit_rules'])) {
            unset($extra['model_credit_rules'][$modelCode]);
            $changed = true;
        }

        return $changed
            ? (string)json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $raw;
    }

    public static function effectiveProfile(array $model, array $interface): array
    {
        $verified = self::verifiedProfile(
            (string)($interface['template_code'] ?? ''),
            (string)($model['model_name'] ?? '')
        );
        if ($verified) {
            // 背景移除与已知视频模板目前只核验“参考素材输入”协议，不能用空的
            // output 占位覆盖租户已经配置的比例、清晰度、时长和生成方式。
            if (empty($verified['verified'])) {
                $configured = self::configuredProfile($model);
                $configured['input_verified'] = true;
                $configured['source'] = (string)($verified['source'] ?? 'verified-input-contract');
                foreach (['reference_images', 'reference_videos'] as $inputKey) {
                    if (!is_array($verified['inputs'][$inputKey] ?? null)) continue;
                    $configured['inputs'][$inputKey] = $inputKey === 'reference_videos'
                        ? self::normalizeReferenceVideoCapability($verified['inputs'][$inputKey])
                        : self::normalizeReferenceCapability($verified['inputs'][$inputKey]);
                }
                return $configured;
            }
            return self::normalizeReferenceProfile($verified);
        }

        $profile = self::configuredProfile($model);
        if (!empty($profile['inputs']['reference_images']) || !self::matchesTt26Media($model, $interface)) {
            return $profile;
        }
        // 只补齐缺失的输入能力，保留租户的输出规格和显式禁用设置。
        // https://api.lk888.ai/doc/api/models/tt-image-2.6.md
        $profile['source'] = self::TT26_REFERENCE_SOURCE;
        $profile['input_verified'] = true;
        $profile['inputs']['reference_images'] = self::normalizeReferenceCapability([
            'supported' => true, 'multiple' => true, 'max_count' => min(16, self::PLATFORM_MAX_REFERENCE_IMAGES),
            'limit_basis' => 'platform_safety_cap', 'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
            'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
            'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
            'provider_field' => 'params.images',
        ]);
        return $profile;
    }

    private static function matchesTt26Media(array $model, array $interface): bool
    {
        $tenantId = (int)($model['tenant_id'] ?? 0);
        if (($model['model_type'] ?? '') !== 'image'
            || ($model['model_name'] ?? '') !== 'tt-image-2.6'
            || ($interface['template_code'] ?? '') !== 'custom_openai'
            || $tenantId < 1 || (int)($interface['tenant_id'] ?? 0) !== $tenantId
            || trim((string)($model['interface_code'] ?? '')) === ''
            || $model['interface_code'] !== ($interface['code'] ?? null)) {
            return false;
        }
        $extra = self::decodeObject($interface['extra_config'] ?? []);
        $base = trim((string)($interface['base_url'] ?? ''));
        $query = trim((string)($extra['query_api_url'] ?? ''));
        return strtolower((string)($extra['protocol'] ?? 'openai')) === 'openai'
            && trim((string)($extra['edit_api_url'] ?? '')) === ''
            && preg_match('~^https://api\.lk888\.ai(?::443)?/v1/media/generate/?(?:\?[^#]*)?$~D', $base)
            && preg_match('~^https://api\.lk888\.ai(?::443)?/v1/(?:media/status|skills/task-status)/?\?[^#]+$~D', $query)
            && preg_match('~(?:^|&)task_id=\{task_id\}(?:&|$)~', (string)parse_url($query, PHP_URL_QUERY));
    }

    public static function verifiedProfile(string $templateCode, string $modelName): array
    {
        $templateCode = strtolower(trim($templateCode));
        $modelName = strtolower(trim($modelName));
        $verifiedOutputProfile = self::verifiedOutputProfile($templateCode, $modelName);
        if ($verifiedOutputProfile) {
            return self::normalizeReferenceProfile($verifiedOutputProfile);
        }
        $videoReferenceProfile = self::verifiedVideoReferenceProfile($templateCode, $modelName);
        if ($videoReferenceProfile) {
            return $videoReferenceProfile;
        }
        if ($templateCode === 'koukoutu_background_removal'
            && $modelName === 'background-removal') {
            // 背景移除本质上是单图编辑。它不使用普通生图模型的输出尺寸映射，
            // 但必须在通用参数守卫前明确声明单张参考图能力，否则 source_image
            // 会被 configuredProfile() 当成“不支持参考图”而在供应商请求前误拦截。
            return [
                'verified' => false,
                'source' => 'koukoutu:background-removal@server-contract',
                'output' => [
                    'business_ratios' => [],
                    'provider_ratios' => [],
                    'sizes' => [],
                    'qualities' => [],
                    'durations' => [],
                    'modes' => [],
                    'defaults' => [],
                    'size_map' => [],
                    'quality_map' => [],
                    'constraints' => [],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => true,
                        'multiple' => false,
                        'max_count' => 1,
                        'limit_basis' => 'provider_contract',
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                        'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                        'provider_field' => 'image_url',
                    ],
                ],
            ];
        }
        if ($templateCode !== 'duomi_image2'
            || !in_array($modelName, ['gpt-image-2', 'gpt-image-2.5-flare', 'gpt-image-2.5-sunburst'], true)) {
            return [];
        }

        // 多米官方 Apifox 文档（最后修改 2026-07-04）声明：
        // - size 支持 widthxheight，边长 16-3840、宽高均为 16 的倍数；
        // - 总像素 655,360-8,294,400；也支持 1:1、3:2、2:3、auto；
        // - image 支持单张字符串或多张数组，但未公开供应商最大张数。
        // 因此参考图数量采用“模型支持多图 + 平台素材守卫最多 10 张”的有效交集。
        $sizeMap = [
            'auto' => 'auto',
            '1:1' => '1024x1024',
            '3:2' => '1536x1024',
            '2:3' => '1024x1536',
            '3:4' => '1152x1536',
            '4:3' => '1536x1152',
            '16:9' => '1792x1008',
            '9:16' => '1008x1792',
            '1:2' => '1024x2048',
            '2:1' => '2048x1024',
            '4:5' => '1024x1280',
            '5:4' => '1280x1024',
            // slice 是详情长图的业务布局；每个分段按真实竖图规格生成后再由服务端拼接。
            'slice' => '1024x1536',
        ];
        // auto 是供应商 size 的取值，不是业务 aspect ratio；比例守卫只接受 a:b/slice。
        $businessRatios = array_values(array_filter(
            array_keys($sizeMap),
            static fn(string $ratio): bool => $ratio !== 'auto'
        ));
        $sizes = array_values(array_unique(array_values($sizeMap)));

        return [
            'verified' => true,
            'input_verified' => true,
            'output_verified' => true,
            'transport_verified' => true,
            'source' => $modelName === 'gpt-image-2'
                ? 'duomi_image2:gpt-image-2@2026-07-04'
                : 'duomi_image2:' . $modelName . '@2026-09-09/doc-55/api-192667743',
            'output' => [
                'business_ratios' => $businessRatios,
                'provider_ratios' => ['auto', '1:1', '3:2', '2:3'],
                'sizes' => $sizes,
                'qualities' => ['low', 'medium', 'high'],
                'durations' => [],
                'modes' => ['text_to_image', 'image_to_image', 'reference_clone', 'segment_generate', 'page_generate'],
                'defaults' => [
                    'ratio' => '1:1',
                    'size' => '1024x1024',
                    'quality' => 'medium',
                    'mode' => 'text_to_image',
                ],
                'size_map' => $sizeMap,
                'quality_map' => [
                    'standard' => 'medium',
                    'hd' => 'high',
                    'low' => 'low',
                    'medium' => 'medium',
                    'high' => 'high',
                ],
                'business_qualities' => ['standard', 'hd', 'low', 'medium', 'high'],
                'parameter_strategy' => 'ratio_to_size',
                'constraints' => [
                    'edge_min' => 16,
                    'edge_max' => 3840,
                    'edge_multiple' => 16,
                    'pixels_min' => 655360,
                    'pixels_max' => 8294400,
                ],
            ],
            'inputs' => [
                'reference_images' => [
                    'supported' => true,
                    'multiple' => true,
                    'max_count' => self::PLATFORM_MAX_REFERENCE_IMAGES,
                    'limit_basis' => 'platform_safety_cap',
                    'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                    'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                    'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                    'provider_field' => 'image',
                ],
            ],
        ];
    }

    /**
     * 返回创建、预估、后台编辑与 PC 共同使用的模型业务参数 schema。
     * 已核验内置模型以文档能力覆盖历史空 schema；自定义模型继续使用管理员配置。
     */
    public static function effectiveSchema(array $model, array $interface): array
    {
        $params = self::decodeObject($model['default_params'] ?? []);
        $configured = is_array($params['param_schema'] ?? null) ? $params['param_schema'] : $params;
        $profile = self::effectiveProfile($model, $interface);
        if (empty($profile['verified']) || empty($profile['output_verified'])) {
            $configured['_capability'] = [
                'verified' => false,
                'source' => (string)($profile['source'] ?? 'model.param_schema'),
                'parameter_strategy' => 'configured',
                'video_combinations' => [],
            ];
            return $configured;
        }

        $output = (array)($profile['output'] ?? []);
        return [
            'ratios' => self::optionRows((array)($output['business_ratios'] ?? [])),
            'sizes' => self::optionRows((array)($output['business_sizes'] ?? $output['sizes'] ?? [])),
            'qualities' => self::optionRows((array)($output['business_qualities'] ?? $output['qualities'] ?? [])),
            'durations' => self::optionRows((array)($output['durations'] ?? [])),
            'modes' => self::optionRows((array)($output['modes'] ?? [])),
            'defaults' => (array)($output['defaults'] ?? []),
            'inputs' => (array)($profile['inputs'] ?? []),
            '_capability' => [
                'verified' => true,
                'source' => (string)($profile['source'] ?? ''),
                'parameter_strategy' => (string)($output['parameter_strategy'] ?? 'direct'),
                'video_combinations' => (array)($output['video_combinations'] ?? []),
                'profile_hash' => self::profileHash($profile),
            ],
        ];
    }

    public static function profileHash(array $profile): string
    {
        $json = json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('模型能力档案无法生成摘要');
        }
        return hash('sha256', $json);
    }

    public static function normalizeModelDefaultParams(array $model, array $interface): string
    {
        $params = self::decodeObject($model['default_params'] ?? []);
        $profile = self::effectiveProfile($model, $interface);
        if (empty($profile['verified'])) {
            $json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return is_string($json) ? $json : '{}';
        }

        $output = (array)($profile['output'] ?? []);
        // slice 是电商详情页的业务布局语义，不是服务商模型的比例枚举；
        // 它只保留在 capability_profile 供 PC 场景求交集，不写进后台“模型输出比例”。
        $modelRatios = array_values(array_filter(
            (array)($output['business_ratios'] ?? []),
            static fn($value): bool => (string)$value !== 'slice'
        ));
        $schema = [
            'ratios' => self::optionRows($modelRatios),
            'sizes' => self::optionRows((array)($output['sizes'] ?? [])),
            'qualities' => self::optionRows((array)($output['qualities'] ?? [])),
            'durations' => self::optionRows((array)($output['durations'] ?? [])),
            'modes' => self::optionRows((array)($output['modes'] ?? [])),
            'defaults' => (array)($output['defaults'] ?? []),
            'inputs' => (array)($profile['inputs'] ?? []),
            'provider_profile' => [
                'verified' => true,
                'source' => (string)($profile['source'] ?? ''),
                'profile_hash' => self::profileHash($profile),
                'parameter_strategy' => (string)($output['parameter_strategy'] ?? 'direct'),
                'size_map' => (array)($output['size_map'] ?? []),
                'quality_map' => (array)($output['quality_map'] ?? []),
                'constraints' => (array)($output['constraints'] ?? []),
                'video_combinations' => (array)($output['video_combinations'] ?? []),
            ],
        ];
        $params['param_schema'] = $schema;
        if (!isset($params['extra']) || !is_array($params['extra'])) {
            $params['extra'] = (object)[];
        }
        $json = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('模型真实能力配置无法序列化');
        }
        return $json;
    }

    /** 只转换已通过场景、规格与计费校验的选项。实际图片由 Worker 核对素材归属后填入。 */
    private static function tt26MediaParams(array $providerParams, bool $hasImages): array
    {
        if ($hasImages && ($providerParams['mode'] ?? '') === 'text_to_image') {
            throw new RuntimeException('当前场景的生成方式只允许文生图，请核对图生图设置');
        }
        $ratio = (string)($providerParams['ratio'] ?? '');
        $size = (string)($providerParams['size'] ?? '');
        $quality = (string)($providerParams['quality'] ?? '');
        $media = [];
        if ($ratio !== '' && $ratio !== 'slice') {
            if (!in_array($ratio, self::TT26_RATIOS, true)) {
                throw new RuntimeException('当前模型不支持所选参考图输出比例');
            }
            $media['aspect_ratio'] = $ratio;
        }
        if (in_array(strtoupper($size), ['1K', '2K', '4K'], true)) {
            $media['resolution'] = strtoupper($size);
        } elseif (preg_match('/^(\d+)x(\d+)$/D', $size, $dim)) {
            $w = (int)$dim[1];
            $h = (int)$dim[2];
            $aspect = $media['aspect_ratio'] ?? 'auto';
            [$rw, $rh] = $aspect === 'auto' ? [$w, $h] : array_map('intval', explode(':', $aspect));
            if ($w * $rh !== $h * $rw) {
                // 正方形规格档不能覆盖用户选择的竖图或横图比例。
                if ($w !== $h || !in_array($w, [1024, 2048, 4096], true)) {
                    throw new RuntimeException('所选参考图输出尺寸与比例不一致');
                }
                $media['resolution'] = intdiv($w, 1024) . 'K';
            } else {
                self::assertVerifiedSize($size, ['edge_multiple' => 16, 'pixels_min' => 655360, 'pixels_max' => 8294400]);
                if (max($w, $h) > 3 * min($w, $h)) throw new RuntimeException('参考图输出宽高比超限');
                unset($media['aspect_ratio']);
                $media['size'] = $size;
            }
        } elseif ($size !== '' && $size !== 'auto') {
            throw new RuntimeException('当前模型不支持所选参考图输出尺寸');
        }
        if ($quality !== '') {
            $quality = ['standard' => 'medium', 'hd' => 'high'][$quality] ?? $quality;
            if (!in_array($quality, ['auto', 'low', 'medium', 'high', 'xhigh', 'max'], true)) {
                throw new RuntimeException('当前模型不支持所选参考图画质');
            }
            $media['quality'] = $quality;
        }
        return $media;
    }

    /** @return array{params:array,policy:array} */
    public static function normalizeImageProviderParams(
        array $providerParams,
        array $providerPolicy,
        array $model,
        array $interface,
        array $requestParams
    ): array {
        $profile = self::effectiveProfile($model, $interface);
        $referenceAudit = self::referenceInputAudit($requestParams, $model, $interface);
        $reference = $referenceAudit['capability'];

        // 详情切片无论是否携图都要按媒体协议发送分段比例，其他无图任务保持原路径。
        if (($profile['source'] ?? '') === self::TT26_REFERENCE_SOURCE
            && ($referenceAudit['count'] > 0 || isset($providerPolicy['detail_slice']))) {
            $providerPolicy['capability_profile_hash'] = self::profileHash($profile);
            $providerPolicy['reference_images'] = $reference;
            $providerPolicy['reference_image_count'] = $referenceAudit['count'];
            $providerPolicy['tt26_reference_params'] = self::tt26MediaParams($providerParams, $referenceAudit['count'] > 0);
        }

        if (empty($profile['verified'])) {
            return ['params' => $providerParams, 'policy' => $providerPolicy];
        }

        $output = (array)($profile['output'] ?? []);
        if ((string)($output['parameter_strategy'] ?? '') === 'direct') {
            $ratio = trim((string)($providerParams['ratio'] ?? ''));
            $size = trim((string)($providerParams['size'] ?? ''));
            $quality = trim((string)($providerParams['quality'] ?? ''));
            foreach ([
                '输出比例' => [$ratio, (array)($output['business_ratios'] ?? [])],
                '输出尺寸' => [$size, (array)($output['sizes'] ?? [])],
                '清晰度' => [$quality, (array)($output['qualities'] ?? [])],
            ] as $label => [$selected, $allowed]) {
                $allowed = array_map('strval', $allowed);
                if ($selected !== '' && !in_array(strtolower($selected), array_map('strtolower', $allowed), true)) {
                    throw new RuntimeException('当前真实模型不支持所选' . $label . '：' . $selected);
                }
            }
            $providerPolicy['capability_source'] = (string)($profile['source'] ?? '');
            $providerPolicy['capability_profile_hash'] = self::profileHash($profile);
            $providerPolicy['reference_images'] = $reference;
            if (!isset($providerPolicy['origins']) || !is_array($providerPolicy['origins'])) {
                $providerPolicy['origins'] = [];
            }
            foreach (['ratios', 'sizes', 'qualities', 'modes'] as $originKey) {
                $providerPolicy['origins'][$originKey] = 'verified_model_capability_intersection';
            }
            return ['params' => $providerParams, 'policy' => $providerPolicy];
        }

        $businessRatio = (string)($providerParams['ratio'] ?? '');
        $businessSize = (string)($providerParams['size'] ?? '');
        $businessQuality = (string)($providerParams['quality'] ?? '');
        $sizeMap = (array)($output['size_map'] ?? []);
        $qualityMap = (array)($output['quality_map'] ?? []);
        $providerSize = trim((string)($sizeMap[$businessRatio] ?? ''));
        if ($providerSize === '') {
            throw new RuntimeException('当前真实模型没有与业务比例匹配的合法输出尺寸：' . $businessRatio);
        }
        self::assertVerifiedSize($providerSize, (array)($output['constraints'] ?? []));

        $providerQuality = trim((string)($qualityMap[$businessQuality] ?? $businessQuality));
        $allowedQualities = array_map('strval', (array)($output['qualities'] ?? []));
        if ($providerQuality !== '' && !in_array($providerQuality, $allowedQualities, true)) {
            throw new RuntimeException('当前真实模型不支持所选清晰度：' . $businessQuality);
        }

        // 已核验模型的实际像素规格由业务比例唯一映射。客户端仍可能携带旧的
        // “1024/1536/2048 档位”，但这些档位不会改变供应商 size，不能继续据此
        // 加收积分；只有租户价格表明确命中真实 provider size 时才允许计费。
        $sizeCredits = self::selectedCredits((array)($providerPolicy['sizes'] ?? []), $providerSize);
        $qualityCredits = self::selectedCredits((array)($providerPolicy['qualities'] ?? []), $businessQuality);
        $providerParams['size'] = $providerSize;
        $providerParams['resolution'] = $providerSize;
        if ($providerQuality !== '') {
            $providerParams['quality'] = $providerQuality;
        } else {
            unset($providerParams['quality']);
        }
        $providerPolicy['sizes'] = [[
            'value' => $providerSize,
            'credits' => $sizeCredits,
            'business_value' => $businessSize,
        ]];
        $providerPolicy['qualities'] = $providerQuality === '' ? [] : [[
            'value' => $providerQuality,
            'credits' => $qualityCredits,
            'business_value' => $businessQuality,
        ]];
        $providerPolicy['business_params'] = [
            'ratio' => $businessRatio,
            'size' => $businessSize,
            'quality' => $businessQuality,
        ];
        $providerPolicy['capability_source'] = (string)($profile['source'] ?? '');
        $providerPolicy['capability_profile_hash'] = self::profileHash($profile);
        $providerPolicy['reference_images'] = $reference;
        if (!isset($providerPolicy['origins']) || !is_array($providerPolicy['origins'])) {
            $providerPolicy['origins'] = [];
        }
        $providerPolicy['origins']['sizes'] = 'verified_model_capability';
        $providerPolicy['origins']['qualities'] = 'verified_model_capability';

        return ['params' => $providerParams, 'policy' => $providerPolicy];
    }

    /**
     * 将视频选择限制为文档明确列出的“比例 × 清晰度 × 时长 × 模式”组合。
     * Adapter 只能组装这里确认后的字段，不得再静默改成另一组真实参数。
     *
     * @return array{params:array,policy:array}
     */
    public static function normalizeVideoProviderParams(
        array $providerParams,
        array $providerPolicy,
        array $model,
        array $interface,
        array $requestParams
    ): array {
        $profile = self::effectiveProfile($model, $interface);
        if (empty($profile['verified']) || empty($profile['output_verified'])) {
            return ['params' => $providerParams, 'policy' => $providerPolicy];
        }

        $output = (array)($profile['output'] ?? []);
        $combinations = array_values(array_filter(
            (array)($output['video_combinations'] ?? []),
            'is_array'
        ));
        if (!$combinations) {
            throw new RuntimeException('当前真实视频模型尚未配置已核验的参数组合');
        }
        $selected = [
            'ratio' => trim((string)($providerParams['ratio'] ?? '')),
            'resolution' => strtolower(trim((string)($providerParams['quality'] ?? $providerParams['resolution'] ?? ''))),
            'duration' => trim((string)($providerParams['duration'] ?? '')),
            'mode' => strtolower(trim((string)($providerParams['mode'] ?? $providerParams['video_mode'] ?? ''))),
        ];
        $singleDimensionChecks = [
            'ratio' => [
                'allowed' => array_map('strval', (array)($output['business_ratios'] ?? [])),
                'message' => '当前真实模型不支持所选输出比例：',
            ],
            'resolution' => [
                'allowed' => array_map(
                    static fn($value): string => strtolower(trim((string)$value)),
                    (array)($output['qualities'] ?? [])
                ),
                'message' => '当前真实模型不支持所选清晰度：',
            ],
            'duration' => [
                'allowed' => array_map('strval', (array)($output['durations'] ?? [])),
                'message' => '当前真实模型不支持所选视频时长：',
            ],
            'mode' => [
                'allowed' => array_map(
                    static fn($value): string => strtolower(trim((string)$value)),
                    (array)($output['modes'] ?? [])
                ),
                'message' => '当前真实模型不支持所选生成方式：',
            ],
        ];
        foreach ($singleDimensionChecks as $key => $check) {
            if ($selected[$key] !== '' && !in_array($selected[$key], $check['allowed'], true)) {
                throw new RuntimeException($check['message'] . $selected[$key]);
            }
        }
        $matched = [];
        foreach ($combinations as $combination) {
            if (trim((string)($combination['ratio'] ?? '')) !== $selected['ratio']
                || strtolower(trim((string)($combination['resolution'] ?? ''))) !== $selected['resolution']
                || trim((string)($combination['duration'] ?? '')) !== $selected['duration']
                || strtolower(trim((string)($combination['mode'] ?? ''))) !== $selected['mode']) {
                continue;
            }
            $matched = $combination;
            break;
        }
        if (!$matched) {
            throw new RuntimeException('所选比例、清晰度、时长与生成方式不是当前真实模型支持的组合');
        }

        $imageCount = count(self::sourceImageValues($requestParams));
        $videoCount = count(self::sourceVideoValues($requestParams));
        $limits = (array)($output['mode_input_limits'][$selected['mode']] ?? []);
        if ($limits) {
            $imageMin = max(0, intval($limits['images_min'] ?? 0));
            $imageMax = max($imageMin, intval($limits['images_max'] ?? 0));
            if ($imageCount < $imageMin || $imageCount > $imageMax) {
                throw new RuntimeException('当前真实模型的所选生成方式要求参考图数量为 ' . $imageMin . '-' . $imageMax . ' 张');
            }
            $videoMin = max(0, intval($limits['videos_min'] ?? 0));
            $videoMax = max($videoMin, intval($limits['videos_max'] ?? 0));
            if ($videoCount < $videoMin || $videoCount > $videoMax) {
                throw new RuntimeException('当前真实模型的所选生成方式要求参考视频数量为 ' . $videoMin . '-' . $videoMax . ' 个');
            }
            $mediaCount = $imageCount + $videoCount;
            $mediaMin = max(0, intval($limits['media_min'] ?? 0));
            $mediaMax = max($mediaMin, intval($limits['media_max'] ?? ($imageMax + $videoMax)));
            if ($mediaCount < $mediaMin || $mediaCount > $mediaMax) {
                throw new RuntimeException('当前真实模型的所选生成方式要求参考素材总数为 ' . $mediaMin . '-' . $mediaMax . ' 个');
            }
        }
        $referenceVideos = (array)($profile['inputs']['reference_videos'] ?? []);
        if ($videoCount > 0 && empty($referenceVideos['supported'])) {
            throw new RuntimeException('当前已核验视频模型不支持参考视频输入');
        }

        $providerPolicy['capability_source'] = (string)($profile['source'] ?? '');
        $providerPolicy['capability_profile_hash'] = self::profileHash($profile);
        $providerPolicy['video_combination'] = $matched;
        if (!isset($providerPolicy['origins']) || !is_array($providerPolicy['origins'])) {
            $providerPolicy['origins'] = [];
        }
        foreach (['ratios', 'qualities', 'durations', 'modes'] as $originKey) {
            $providerPolicy['origins'][$originKey] = 'verified_model_capability_intersection';
        }
        return ['params' => $providerParams, 'policy' => $providerPolicy];
    }

    /**
     * 创建、预估和 Worker 执行共用的参考图能力校验与审计摘要。
     * 摘要只保存顺序稳定的 URL 哈希，不复制租户素材地址到能力快照。
     *
     * @return array{capability:array,count:int,hash:string}
     */
    public static function referenceInputAudit(
        array $requestParams,
        array $model,
        array $interface
    ): array {
        $profile = self::effectiveProfile($model, $interface);
        $reference = (array)($profile['inputs']['reference_images'] ?? []);
        $sourceImages = self::sourceImageValues($requestParams);
        $sourceCount = count($sourceImages);
        if ($sourceCount > 0) {
            if (empty($reference['supported'])) {
                throw new RuntimeException('当前模型不支持参考图输入');
            }
            $maxCount = intval($reference['max_count'] ?? 0);
            if ($maxCount < 1 || $sourceCount > $maxCount) {
                throw new RuntimeException('当前模型每个任务最多支持 ' . max(0, $maxCount) . ' 张参考图');
            }
            self::assertReferenceImages($sourceImages, $reference);
        }
        $json = json_encode($sourceImages, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('参考图审计摘要无法生成');
        }
        return [
            'capability' => $reference,
            'count' => $sourceCount,
            'hash' => hash('sha256', $json),
        ];
    }

    /**
     * 创建、预估和 Worker 共用的参考视频能力校验与审计摘要。
     * 创建链只会落库 SourceAssetGuard 已收敛的 source_videos；旧别名只用于
     * 守卫前的兼容输入，不能成为供应商参数的第二事实来源。
     *
     * @return array{capability:array,count:int,hash:string}
     */
    public static function referenceVideoInputAudit(
        array $requestParams,
        array $model,
        array $interface
    ): array {
        $profile = self::effectiveProfile($model, $interface);
        $reference = (array)($profile['inputs']['reference_videos'] ?? []);
        $sourceVideos = self::sourceVideoValues($requestParams);
        $sourceCount = count($sourceVideos);
        if ($sourceCount > 0) {
            if (empty($reference['supported'])) {
                throw new RuntimeException('当前模型不支持参考视频输入');
            }
            $maxCount = intval($reference['max_count'] ?? 0);
            if ($maxCount < 1 || $sourceCount > $maxCount) {
                throw new RuntimeException('当前模型每个任务最多支持 ' . max(0, $maxCount) . ' 个参考视频');
            }
            self::assertReferenceVideos($sourceVideos, $reference);
        }
        $json = json_encode($sourceVideos, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('参考视频审计摘要无法生成');
        }
        return [
            'capability' => $reference,
            'count' => $sourceCount,
            'hash' => hash('sha256', $json),
        ];
    }

    /**
     * 只登记有精确供应商文档证据的完整输出能力。模型名、组合或字段有歧义时
     * 必须留在待核验路径，不能因为模板里曾经出现过该字符串就自动开放。
     */
    private static function verifiedOutputProfile(string $templateCode, string $modelName): array
    {
        $standardSeedance = $modelName === 'doubao-seedance-2-0-260128';
        $volcSeedanceVariant = $templateCode === 'volcengine_seedance2'
            && in_array($modelName, [
                'doubao-seedance-2-0-fast-260128',
                'doubao-seedance-2-0-mini-260615',
            ], true);
        if (($standardSeedance && in_array($templateCode, ['duomi_seedance2', 'volcengine_seedance2'], true))
            || $volcSeedanceVariant) {
            // 多米与火山是两套独立接口，不能把一方的模型清单外推给另一方。
            // 标准 ID 已由两边文档分别确认；Fast/Mini 精确 ID 只由火山官方教程
            // 82379/2291680 确认，因此多米模板仍只开放标准模型。
            $ratios = ['16:9', '4:3', '1:1', '3:4', '9:16', '21:9'];
            $providerRatios = array_merge($ratios, ['adaptive']);
            $qualities = $standardSeedance
                ? ['480p', '720p', '1080p', '4k']
                : ['480p', '720p'];
            // duration=-1 是供应商自动时长值，无法与固定秒数售价建立确定映射，
            // 因此只记录在 provider_durations，不作为可计费业务时长开放。
            $durations = range(4, 15);
            $providerDurations = array_merge([-1], $durations);
            $modes = ['text_to_video', 'image_to_video', 'reference_to_video'];
            $combinations = [];
            foreach ($ratios as $ratio) {
                foreach ($qualities as $quality) {
                    foreach ($durations as $duration) {
                        foreach ($modes as $mode) {
                            $combinations[] = [
                                'ratio' => $ratio,
                                'resolution' => $quality,
                                'duration' => (string)$duration,
                                'mode' => $mode,
                            ];
                        }
                    }
                }
            }
            $source = $templateCode === 'duomi_seedance2'
                ? 'duomi_seedance:' . $modelName . '@doc-8493970/api-439407283/api-439543594'
                : 'volcengine_seedance:' . $modelName . '@docs-82379/1520757/1521309/2291680';
            return [
                'verified' => true,
                'input_verified' => true,
                'output_verified' => true,
                'transport_verified' => true,
                'source' => $source,
                'output' => [
                    'business_ratios' => $ratios,
                    'provider_ratios' => $providerRatios,
                    'sizes' => [],
                    'qualities' => $qualities,
                    'durations' => $durations,
                    'provider_durations' => $providerDurations,
                    'modes' => $modes,
                    'defaults' => [
                        // adaptive 是官方默认值，但平台规格与计费必须使用确定比例。
                        'ratio' => '16:9',
                        'quality' => '720p',
                        'duration' => '5',
                        'mode' => 'text_to_video',
                    ],
                    'provider_defaults' => [
                        'ratio' => 'adaptive',
                        'quality' => '720p',
                        'duration' => '5',
                        'generate_audio' => true,
                    ],
                    'size_map' => [],
                    'quality_map' => [],
                    'constraints' => [],
                    'parameter_strategy' => 'direct',
                    'video_combinations' => $combinations,
                    'mode_input_limits' => [
                        'text_to_video' => [
                            'images_min' => 0, 'images_max' => 0,
                            'videos_min' => 0, 'videos_max' => 0,
                            'media_min' => 0, 'media_max' => 0,
                        ],
                        'image_to_video' => [
                            'images_min' => 1, 'images_max' => 1,
                            'videos_min' => 0, 'videos_max' => 0,
                            'media_min' => 1, 'media_max' => 1,
                        ],
                        'reference_to_video' => [
                            'images_min' => 0, 'images_max' => 9,
                            'videos_min' => 0, 'videos_max' => 3,
                            'media_min' => 1, 'media_max' => 12,
                        ],
                    ],
                    // 官方还支持最多 3 段 reference_audio；平台当前没有受控音频
                    // 素材链，先记录但不接受客户端音频 URL，避免绕过归属与时长校验。
                    'documented_not_exposed' => [
                        'reference_audio_max_count' => 3,
                        'reference_audio_total_duration_seconds' => 15,
                    ],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => true,
                        'multiple' => true,
                        'max_count' => 9,
                        'limit_basis' => 'provider_contract',
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                        'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                        'provider_field' => 'content.image_url',
                    ],
                    'reference_videos' => [
                        'supported' => true,
                        'max_count' => 3,
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_VIDEO_BYTES,
                        'min_duration_seconds' => 2,
                        'max_duration_seconds' => self::PLATFORM_MAX_REFERENCE_VIDEO_DURATION_SECONDS,
                        'max_total_duration_seconds' => self::PLATFORM_MAX_REFERENCE_VIDEO_DURATION_SECONDS,
                        'mime_types' => ['video/mp4', 'video/quicktime'],
                        'extensions' => ['.mp4', '.mov'],
                        'provider_field' => 'content.video_url',
                        'provider_role' => 'reference_video',
                    ],
                ],
            ];
        }

        if ($templateCode === 'duomi_veo_grok_video'
            && in_array($modelName, ['veo3.1-fast', 'veo3.1-pro'], true)) {
            $ratios = ['16:9', '9:16'];
            $qualities = ['720p', '1080p', '4k'];
            $durations = [8];
            $modes = ['text_to_video', 'image_to_video', 'reference_to_video'];
            $combinations = [];
            foreach ($ratios as $ratio) {
                foreach ($qualities as $quality) {
                    foreach (['text_to_video', 'image_to_video'] as $mode) {
                        $combinations[] = [
                            'ratio' => $ratio,
                            'resolution' => $quality,
                            'duration' => '8',
                            'mode' => $mode,
                        ];
                    }
                    // 多米文档明确 REFERENCE 暂不支持 9:16。
                    if ($ratio === '16:9') {
                        $combinations[] = [
                            'ratio' => $ratio,
                            'resolution' => $quality,
                            'duration' => '8',
                            'mode' => 'reference_to_video',
                        ];
                    }
                }
            }
            return [
                'verified' => true,
                'input_verified' => true,
                'output_verified' => true,
                'transport_verified' => true,
                'source' => 'duomi_veo:' . $modelName . '@api-393471292/api-395241449',
                'output' => [
                    'business_ratios' => $ratios,
                    'provider_ratios' => $ratios,
                    'sizes' => [],
                    'qualities' => $qualities,
                    'durations' => $durations,
                    'modes' => $modes,
                    'defaults' => [
                        'ratio' => '16:9',
                        'quality' => '720p',
                        'duration' => '8',
                        'mode' => 'text_to_video',
                    ],
                    'size_map' => [],
                    'quality_map' => [],
                    'constraints' => [],
                    'parameter_strategy' => 'direct',
                    'video_combinations' => $combinations,
                    'mode_input_limits' => [
                        'text_to_video' => ['images_min' => 0, 'images_max' => 0],
                        'image_to_video' => ['images_min' => 1, 'images_max' => 1],
                        'reference_to_video' => ['images_min' => 2, 'images_max' => 3],
                    ],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => true,
                        'multiple' => true,
                        'max_count' => 3,
                        'limit_basis' => 'provider_contract',
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                        'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                        'provider_field' => 'image_urls',
                    ],
                ],
            ];
        }

        if ($templateCode === 'duomi_veo_grok_video'
            && in_array($modelName, ['grok-video', 'grok-video-1.5'], true)) {
            $ratios = ['2:3', '3:2', '1:1', '9:16', '16:9'];
            $qualities = ['720p'];
            $durations = $modelName === 'grok-video-1.5'
                ? [6, 10, 15]
                : [6, 10, 15, 20, 25, 30];
            $maxImages = $modelName === 'grok-video-1.5' ? 1 : 7;
            $modes = $maxImages > 1
                ? ['text_to_video', 'image_to_video', 'reference_to_video']
                : ['text_to_video', 'image_to_video'];
            $combinations = [];
            foreach ($ratios as $ratio) {
                foreach ($durations as $duration) {
                    foreach ($modes as $mode) {
                        $combinations[] = [
                            'ratio' => $ratio,
                            'resolution' => '720p',
                            'duration' => (string)$duration,
                            'mode' => $mode,
                        ];
                    }
                }
            }
            return [
                'verified' => true,
                'input_verified' => true,
                'output_verified' => true,
                'transport_verified' => true,
                'source' => 'duomi_grok:' . $modelName . '@api-427255838/api-427255848',
                'output' => [
                    'business_ratios' => $ratios,
                    'provider_ratios' => $ratios,
                    'sizes' => [],
                    'qualities' => $qualities,
                    'durations' => $durations,
                    'modes' => $modes,
                    'defaults' => [
                        'ratio' => '16:9',
                        'quality' => '720p',
                        'duration' => '10',
                        'mode' => 'text_to_video',
                    ],
                    'size_map' => [],
                    'quality_map' => [],
                    'constraints' => [],
                    'parameter_strategy' => 'direct',
                    'video_combinations' => $combinations,
                    'mode_input_limits' => [
                        'text_to_video' => ['images_min' => 0, 'images_max' => 0],
                        'image_to_video' => ['images_min' => 1, 'images_max' => 1],
                        'reference_to_video' => ['images_min' => 2, 'images_max' => $maxImages],
                    ],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => true,
                        'multiple' => $maxImages > 1,
                        'max_count' => $maxImages,
                        'limit_basis' => 'provider_contract',
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                        'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                        'provider_field' => 'image_urls',
                    ],
                ],
            ];
        }

        if ($templateCode === 'duomi_banana'
            && in_array($modelName, [
                'gemini-3-pro-image-preview',
                'gemini-3.1-flash-image-preview',
                'gemini-2.5-flash-image',
            ], true)) {
            $providerRatios = ['auto', '1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'];
            // auto 是供应商 aspect_ratio 的便捷值，不是可计费的业务比例。
            // 业务层只公开确定比例，避免 canonical ratio 将 auto 当成非法值。
            $businessRatios = array_values(array_filter(
                $providerRatios,
                static fn(string $ratio): bool => $ratio !== 'auto'
            ));
            // 文档只把 image_size 开放给 Pro 与 Nano 2；2.5 不发送该字段。
            $sizes = $modelName === 'gemini-2.5-flash-image' ? [] : ['1K', '2K', '4K'];
            return [
                'verified' => true,
                'input_verified' => true,
                'output_verified' => true,
                'transport_verified' => true,
                'source' => 'duomi_banana:' . $modelName . '@api-346130262/api-346293340/api-346151382',
                'output' => [
                    'business_ratios' => $businessRatios,
                    'provider_ratios' => $providerRatios,
                    'business_sizes' => $sizes,
                    'sizes' => $sizes,
                    'qualities' => [],
                    'durations' => [],
                    'modes' => ['text_to_image', 'image_to_image'],
                    'defaults' => array_filter([
                        'ratio' => '1:1',
                        'size' => $sizes ? '1K' : '',
                        'mode' => 'text_to_image',
                    ], static fn($value): bool => $value !== ''),
                    'size_map' => [],
                    'quality_map' => [],
                    'constraints' => [],
                    'parameter_strategy' => 'direct',
                    'video_combinations' => [],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => true,
                        'multiple' => true,
                        'max_count' => 10,
                        'limit_basis' => 'provider_contract',
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                        'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                        'provider_field' => 'image_urls',
                    ],
                ],
            ];
        }

        if ($templateCode === 'aliyun_wan_image'
            && in_array($modelName, ['wan2.6-t2i', 'wan2.5-t2i-preview'], true)) {
            // 阿里云百炼官方文生图文档分别确认了 2.6 与 2.5 的异步协议；
            // 平台只开放文档给出的常用比例，并映射为其推荐像素，避免任意尺寸
            // 在租户计费配置与供应商真实请求之间产生歧义。
            $sizeMap = [
                '1:1' => '1280x1280',
                '3:4' => '1104x1472',
                '4:3' => '1472x1104',
                '9:16' => '960x1696',
                '16:9' => '1696x960',
            ];
            return [
                'verified' => true,
                'input_verified' => true,
                'output_verified' => true,
                'transport_verified' => true,
                'source' => 'aliyun_wan:' . $modelName . '@text-to-image-v2-api-reference',
                'output' => [
                    'business_ratios' => array_keys($sizeMap),
                    // Wan 只接收 size，不接收独立 ratio 字段。
                    'provider_ratios' => [],
                    'sizes' => array_values($sizeMap),
                    'qualities' => [],
                    'durations' => [],
                    'modes' => ['text_to_image'],
                    'defaults' => [
                        'ratio' => '1:1',
                        'size' => '1280x1280',
                        'mode' => 'text_to_image',
                    ],
                    'size_map' => $sizeMap,
                    'quality_map' => [],
                    'constraints' => [
                        'edge_min' => 1,
                        'edge_max' => 8192,
                        'edge_multiple' => 1,
                        // 官方推荐的 3:4（1104x1472）是已明确合法的最小常用规格；
                        // 以精确推荐值为边界，避免用概述中的约数反向拒绝官方示例。
                        'pixels_min' => 1625088,
                        'pixels_max' => 2073600,
                        'aspect_ratio_min' => '1:4',
                        'aspect_ratio_max' => '4:1',
                        'count_min' => 1,
                        'count_max' => 4,
                        'provider_default_count' => 4,
                        'platform_default_count' => 1,
                    ],
                    'parameter_strategy' => 'ratio_to_size',
                    'video_combinations' => [],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => false,
                        'multiple' => false,
                        'max_count' => 0,
                        'limit_basis' => 'provider_contract',
                        'mime_types' => [],
                        'extensions' => [],
                        'provider_field' => '',
                    ],
                ],
            ];
        }

        if ($templateCode === 'volcengine_seedream_image'
            && in_array($modelName, [
                'doubao-seedream-5-0-260128',
                'doubao-seedream-4-5-251128',
            ], true)) {
            // Seedream 没有独立 aspect_ratio 字段。为保证后台比例、计费规格和
            // 最终请求一致，这里把常用业务比例固定映射到满足官方像素下限的精确尺寸。
            $sizeMap = [
                '1:1' => '2048x2048',
                '4:3' => '2304x1728',
                '3:4' => '1728x2304',
                '16:9' => '2560x1440',
                '9:16' => '1440x2560',
            ];
            $providerSizeTiers = $modelName === 'doubao-seedream-5-0-260128'
                ? ['2K', '3K', '4K']
                : ['2K', '4K'];
            return [
                'verified' => true,
                'input_verified' => true,
                'output_verified' => true,
                'transport_verified' => true,
                'source' => 'volcengine_seedream:' . $modelName . '@docs-82379/1541523/1824121',
                'output' => [
                    'business_ratios' => array_keys($sizeMap),
                    // Seedream 只接收 size，不接收独立 ratio 字段。
                    'provider_ratios' => [],
                    'sizes' => array_values($sizeMap),
                    'provider_size_tiers' => $providerSizeTiers,
                    'qualities' => [],
                    'durations' => [],
                    'modes' => ['text_to_image', 'image_to_image'],
                    'defaults' => [
                        'ratio' => '1:1',
                        'size' => '2048x2048',
                        'mode' => 'text_to_image',
                    ],
                    'size_map' => $sizeMap,
                    'quality_map' => [],
                    'constraints' => [
                        'edge_min' => 1,
                        'edge_max' => 8192,
                        'edge_multiple' => 1,
                        'pixels_min' => 3686400,
                        'pixels_max' => 16777216,
                        'aspect_ratio_min' => '1:16',
                        'aspect_ratio_max' => '16:1',
                        'provider_max_reference_images' => 14,
                        'platform_max_reference_images' => self::PLATFORM_MAX_REFERENCE_IMAGES,
                    ],
                    'parameter_strategy' => 'ratio_to_size',
                    'video_combinations' => [],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => true,
                        'multiple' => true,
                        'max_count' => self::PLATFORM_MAX_REFERENCE_IMAGES,
                        'limit_basis' => 'platform_safety_cap',
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                        'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                        'provider_field' => 'image',
                    ],
                ],
            ];
        }

        if ($templateCode === 'aliyun_happyhorse_t2v'
            && in_array($modelName, ['happyhorse-1.1', 'happyhorse-1.0'], true)) {
            $ratios = ['16:9', '9:16', '1:1', '4:3', '3:4', '4:5', '5:4', '9:21', '21:9'];
            $qualities = ['480p', '720p', '1080p'];
            $durations = range(3, 15);
            $modes = ['text_to_video', 'image_to_video', 'reference_to_video'];
            $combinations = [];
            foreach ($ratios as $ratio) {
                foreach ($qualities as $quality) {
                    foreach ($durations as $duration) {
                        foreach ($modes as $mode) {
                            $combination = [
                                'ratio' => $ratio,
                                'resolution' => $quality,
                                'duration' => (string)$duration,
                                'mode' => $mode,
                            ];
                            if ($mode === 'image_to_video') {
                                // I2V 官方不接收 ratio，输出比例跟随首帧；保留此审计
                                // 标记，供应商适配器必须省略 ratio，不能静默发送伪参数。
                                $combination['provider_ratio_strategy'] = 'follow_first_frame';
                            }
                            $combinations[] = $combination;
                        }
                    }
                }
            }
            return [
                'verified' => true,
                'input_verified' => true,
                'output_verified' => true,
                'transport_verified' => true,
                'source' => 'aliyun_happyhorse:' . $modelName
                    . '@happyhorse-text-to-video-api-reference/'
                    . 'happyhorse-image-to-video-api-reference/'
                    . 'happyhorse-reference-to-video-api-reference',
                'output' => [
                    'business_ratios' => $ratios,
                    'provider_ratios' => $ratios,
                    'sizes' => [],
                    'qualities' => $qualities,
                    'provider_qualities' => ['480P', '720P', '1080P'],
                    'durations' => $durations,
                    'modes' => $modes,
                    'defaults' => [
                        'ratio' => '16:9',
                        'quality' => '1080p',
                        'duration' => '5',
                        'mode' => 'text_to_video',
                    ],
                    'size_map' => [],
                    'quality_map' => [
                        '480p' => '480P',
                        '720p' => '720P',
                        '1080p' => '1080P',
                    ],
                    'constraints' => [],
                    'parameter_strategy' => 'direct',
                    'video_combinations' => $combinations,
                    'mode_input_limits' => [
                        'text_to_video' => ['images_min' => 0, 'images_max' => 0],
                        'image_to_video' => ['images_min' => 1, 'images_max' => 1],
                        'reference_to_video' => ['images_min' => 1, 'images_max' => 9],
                    ],
                ],
                'inputs' => [
                    'reference_images' => [
                        'supported' => true,
                        'multiple' => true,
                        'max_count' => 9,
                        'limit_basis' => 'provider_contract_count_and_platform_size_cap',
                        'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                        'provider_max_bytes' => 20 * 1024 * 1024,
                        'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                        'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                        'provider_field' => 'input.media',
                    ],
                ],
            ];
        }

        return [];
    }

    /** 仅声明已核验的输入协议；视频输出规格与价格仍由租户模型和场景配置决定。 */
    private static function verifiedVideoReferenceProfile(string $templateCode, string $modelName): array
    {
        $contract = [];
        if ($templateCode === 'duomi_veo_grok_video'
            && in_array($modelName, ['veo3.1-fast', 'veo3.1-pro', 'grok-video', 'grok-video-1.5'], true)) {
            // 多米聚合协议虽使用 image_urls 数组，为避免不同下游模型上限漂移，
            // 平台统一按单张参考图开放，不把数组字段误表述成多图能力。
            $contract = [
                'source' => 'duomi_video:' . $modelName . '@image_urls-single',
                'multiple' => false,
                'max_count' => 1,
                'limit_basis' => 'provider_contract_conservative',
                'provider_field' => 'image_urls',
            ];
        }
        if (!$contract) return [];

        return [
            // 这里只核验了参考图/视频输入；false 可避免覆盖租户自定义的视频输出与价格参数。
            'verified' => false,
            'input_verified' => true,
            'source' => (string)$contract['source'],
            'output' => [
                'business_ratios' => [], 'provider_ratios' => [], 'sizes' => [],
                'qualities' => [], 'durations' => [], 'modes' => [], 'defaults' => [],
                'size_map' => [], 'quality_map' => [], 'constraints' => [],
            ],
            'inputs' => [
                'reference_images' => [
                    'supported' => true,
                    'multiple' => boolval($contract['multiple']),
                    'max_count' => intval($contract['max_count']),
                    'limit_basis' => (string)$contract['limit_basis'],
                    'max_bytes' => self::PLATFORM_MAX_REFERENCE_BYTES,
                    'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                    'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                    'provider_field' => (string)$contract['provider_field'],
                ],
                'reference_videos' => (array)($contract['reference_videos'] ?? []),
            ],
        ];
    }

    private static function configuredProfile(array $model): array
    {
        $params = self::decodeObject($model['default_params'] ?? []);
        $schema = is_array($params['param_schema'] ?? null) ? $params['param_schema'] : $params;
        $inputs = is_array($schema['inputs'] ?? null) ? $schema['inputs'] : [];
        $reference = is_array($inputs['reference_images'] ?? null) ? $inputs['reference_images'] : [];
        if ($reference) {
            $inputs['reference_images'] = self::normalizeReferenceCapability($reference);
        }
        $referenceVideos = is_array($inputs['reference_videos'] ?? null) ? $inputs['reference_videos'] : [];
        if ($referenceVideos) {
            $inputs['reference_videos'] = self::normalizeReferenceVideoCapability($referenceVideos);
        }
        return [
            'verified' => false,
            'source' => 'model.param_schema',
            'output' => [
                'business_ratios' => self::optionValues($schema['ratios'] ?? []),
                'provider_ratios' => self::optionValues($schema['ratios'] ?? []),
                'sizes' => self::optionValues($schema['sizes'] ?? []),
                'qualities' => self::optionValues($schema['qualities'] ?? []),
                'durations' => self::optionValues($schema['durations'] ?? []),
                'modes' => self::optionValues($schema['modes'] ?? []),
                'defaults' => is_array($schema['defaults'] ?? null) ? $schema['defaults'] : [],
                'size_map' => [],
                'quality_map' => [],
                'constraints' => [],
            ],
            'inputs' => $inputs,
        ];
    }

    /**
     * 将模型声明收敛成唯一有效输入能力：不支持时上限必为 0；单图模型即使
     * 配错了更大的 max_count，也只能得到 1。PC、创建接口和 Worker 共用该结果。
     */
    public static function normalizeReferenceCapability(array $reference): array
    {
        $supported = !empty($reference['supported']);
        $multiple = $supported && !empty($reference['multiple']);
        $declaredMax = max(0, min(
            self::PLATFORM_MAX_REFERENCE_IMAGES,
            intval($reference['max_count'] ?? 0)
        ));
        $effectiveMax = $supported
            ? ($multiple ? $declaredMax : min(1, $declaredMax))
            : 0;
        $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];
        $allowedExtensions = ['.jpg', '.jpeg', '.png', '.webp'];

        $reference['supported'] = $supported && $effectiveMax > 0;
        $reference['multiple'] = $reference['supported'] && $multiple && $effectiveMax > 1;
        $reference['max_count'] = $reference['supported'] ? $effectiveMax : 0;
        $reference['max_bytes'] = max(1, min(
            self::PLATFORM_MAX_REFERENCE_BYTES,
            intval($reference['max_bytes'] ?? self::PLATFORM_MAX_REFERENCE_BYTES)
        ));
        $reference['mime_types'] = array_values(array_intersect(
            $allowedMimeTypes,
            array_map(static fn($value): string => strtolower(trim((string)$value)), (array)($reference['mime_types'] ?? []))
        ));
        $reference['extensions'] = array_values(array_intersect(
            $allowedExtensions,
            array_map(static function ($value): string {
                $extension = strtolower(trim((string)$value));
                return $extension !== '' && !str_starts_with($extension, '.') ? '.' . $extension : $extension;
            }, (array)($reference['extensions'] ?? []))
        ));
        return $reference;
    }

    /** 将参考视频声明限制在平台可安全上传、探测和供应商审计的交集内。 */
    public static function normalizeReferenceVideoCapability(array $reference): array
    {
        $supported = !empty($reference['supported']);
        $effectiveMax = $supported ? max(0, min(
            self::PLATFORM_MAX_REFERENCE_VIDEOS,
            intval($reference['max_count'] ?? 0)
        )) : 0;
        $allowedMimeTypes = ['video/mp4', 'video/quicktime', 'video/webm'];
        $allowedExtensions = ['.mp4', '.mov', '.webm'];
        $mimeTypes = array_values(array_intersect(
            $allowedMimeTypes,
            array_map(static fn($value): string => strtolower(trim((string)$value)), (array)($reference['mime_types'] ?? []))
        ));
        $extensions = array_values(array_intersect(
            $allowedExtensions,
            array_map(static function ($value): string {
                $extension = strtolower(trim((string)$value));
                return $extension !== '' && !str_starts_with($extension, '.') ? '.' . $extension : $extension;
            }, (array)($reference['extensions'] ?? []))
        ));
        $maxDuration = max(0.0, min(
            self::PLATFORM_MAX_REFERENCE_VIDEO_DURATION_SECONDS,
            floatval($reference['max_duration_seconds'] ?? 0)
        ));
        $minDuration = max(0.0, min(
            $maxDuration,
            floatval($reference['min_duration_seconds'] ?? 0)
        ));
        $maxTotalDuration = max(0.0, min(
            self::PLATFORM_MAX_REFERENCE_VIDEO_DURATION_SECONDS,
            floatval($reference['max_total_duration_seconds'] ?? $maxDuration)
        ));
        $providerField = trim((string)($reference['provider_field'] ?? ''));
        $providerRole = trim((string)($reference['provider_role'] ?? ''));
        $supported = $supported && $effectiveMax > 0 && $mimeTypes && $extensions
            && $maxDuration > 0 && $maxTotalDuration > 0
            && $providerField !== '' && $providerRole !== '';

        $reference['supported'] = $supported;
        $reference['max_count'] = $supported ? $effectiveMax : 0;
        $reference['max_bytes'] = max(1, min(
            self::PLATFORM_MAX_REFERENCE_VIDEO_BYTES,
            intval($reference['max_bytes'] ?? self::PLATFORM_MAX_REFERENCE_VIDEO_BYTES)
        ));
        $reference['min_duration_seconds'] = $supported ? $minDuration : 0.0;
        $reference['max_duration_seconds'] = $supported ? $maxDuration : 0.0;
        $reference['max_total_duration_seconds'] = $supported ? $maxTotalDuration : 0.0;
        $reference['mime_types'] = $mimeTypes;
        $reference['extensions'] = $extensions;
        $reference['provider_field'] = $supported ? $providerField : '';
        $reference['provider_role'] = $supported ? $providerRole : '';
        return $reference;
    }

    private static function normalizeReferenceProfile(array $profile): array
    {
        if (is_array($profile['inputs']['reference_images'] ?? null)) {
            $profile['inputs']['reference_images'] = self::normalizeReferenceCapability(
                $profile['inputs']['reference_images']
            );
        }
        if (is_array($profile['inputs']['reference_videos'] ?? null)) {
            $profile['inputs']['reference_videos'] = self::normalizeReferenceVideoCapability(
                $profile['inputs']['reference_videos']
            );
        }
        return $profile;
    }

    private static function assertVerifiedSize(string $size, array $constraints): void
    {
        if (in_array($size, ['auto', '1:1', '3:2', '2:3'], true)) {
            return;
        }
        if (!preg_match('/^(\d{2,5})x(\d{2,5})$/', $size, $matches)) {
            throw new RuntimeException('真实模型输出尺寸格式无效');
        }
        $width = intval($matches[1]);
        $height = intval($matches[2]);
        $min = max(1, intval($constraints['edge_min'] ?? 1));
        $max = max($min, intval($constraints['edge_max'] ?? 8192));
        $multiple = max(1, intval($constraints['edge_multiple'] ?? 1));
        $pixels = $width * $height;
        if ($width < $min || $height < $min || $width > $max || $height > $max
            || $width % $multiple !== 0 || $height % $multiple !== 0
            || $pixels < intval($constraints['pixels_min'] ?? 1)
            || $pixels > intval($constraints['pixels_max'] ?? PHP_INT_MAX)) {
            throw new RuntimeException('真实模型输出尺寸超出服务商支持范围');
        }
    }

    private static function selectedCredits(array $options, string $selected): float
    {
        foreach ($options as $option) {
            $value = is_array($option) ? (string)($option['value'] ?? '') : (string)$option;
            if ($value === $selected) {
                return max(0.0, floatval(is_array($option) ? ($option['credits'] ?? 0) : 0));
            }
        }
        return 0.0;
    }

    private static function sourceImageValues(array $params): array
    {
        $values = [];
        foreach (['source_images', 'images'] as $key) {
            $items = $params[$key] ?? [];
            if (!is_array($items)) $items = $items !== '' && $items !== null ? [$items] : [];
            array_push($values, ...$items);
        }
        foreach (['source_image', 'file_url'] as $key) {
            if (($params[$key] ?? '') !== '' && ($params[$key] ?? null) !== null) $values[] = $params[$key];
        }
        $unique = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) continue;
            $value = trim((string)$value);
            if ($value !== '') $unique[$value] = true;
        }
        return array_keys($unique);
    }

    private static function sourceVideoValues(array $params): array
    {
        $values = [];
        $items = $params['source_videos'] ?? [];
        if (!is_array($items)) $items = $items !== '' && $items !== null ? [$items] : [];
        array_push($values, ...$items);
        if (($params['source_video'] ?? '') !== '' && ($params['source_video'] ?? null) !== null) {
            $values[] = $params['source_video'];
        }
        $unique = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) continue;
            $value = trim((string)$value);
            if ($value !== '') $unique[$value] = true;
        }
        return array_keys($unique);
    }

    private static function assertReferenceImages(array $images, array $capability): void
    {
        $extensions = array_values(array_unique(array_map(
            static fn($value): string => strtolower(trim((string)$value)),
            (array)($capability['extensions'] ?? [])
        )));
        $mimeTypes = array_values(array_unique(array_map(
            static fn($value): string => strtolower(trim((string)$value)),
            (array)($capability['mime_types'] ?? [])
        )));
        $maxBytes = max(1, intval($capability['max_bytes'] ?? self::PLATFORM_MAX_REFERENCE_BYTES));

        foreach ($images as $image) {
            $path = (string)(parse_url($image, PHP_URL_PATH) ?: $image);
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!$extensions || $extension === '' || !in_array('.' . $extension, $extensions, true)) {
                throw new RuntimeException('当前模型不支持该参考图格式：' . ($extension !== '' ? strtoupper($extension) : '未知格式'));
            }

            $localPath = self::localReferencePath($image);
            if ($localPath === '') continue;
            $bytes = filesize($localPath);
            if ($bytes === false || $bytes <= 0 || $bytes > $maxBytes) {
                throw new RuntimeException('参考图文件大小超出当前模型有效上限');
            }
            $info = @getimagesize($localPath);
            $mime = strtolower(trim((string)($info['mime'] ?? '')));
            if (!$info || !$mimeTypes || !in_array($mime, $mimeTypes, true)) {
                throw new RuntimeException('参考图文件内容不属于当前模型支持的图片格式');
            }
        }
    }

    private static function assertReferenceVideos(array $videos, array $capability): void
    {
        $extensions = array_values(array_unique(array_map(
            static fn($value): string => strtolower(trim((string)$value)),
            (array)($capability['extensions'] ?? [])
        )));
        $mimeTypes = array_values(array_unique(array_map(
            static fn($value): string => strtolower(trim((string)$value)),
            (array)($capability['mime_types'] ?? [])
        )));
        $maxBytes = max(1, intval($capability['max_bytes'] ?? self::PLATFORM_MAX_REFERENCE_VIDEO_BYTES));
        $minDuration = max(0.0, floatval($capability['min_duration_seconds'] ?? 0));
        $maxDuration = max(0.0, floatval($capability['max_duration_seconds'] ?? 0));
        $maxTotalDuration = max(0.0, floatval($capability['max_total_duration_seconds'] ?? $maxDuration));
        $totalDuration = 0.0;

        foreach ($videos as $video) {
            $path = (string)(parse_url($video, PHP_URL_PATH) ?: $video);
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!$extensions || $extension === '' || !in_array('.' . $extension, $extensions, true)) {
                throw new RuntimeException('当前模型不支持该参考视频格式：' . ($extension !== '' ? strtoupper($extension) : '未知格式'));
            }

            $localPath = self::localReferencePath($video);
            if ($localPath === '') continue;
            $bytes = filesize($localPath);
            if ($bytes === false || $bytes <= 0 || $bytes > $maxBytes) {
                throw new RuntimeException('参考视频文件大小超出当前模型有效上限');
            }
            $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
            $mime = $finfo ? strtolower(trim((string)finfo_file($finfo, $localPath))) : '';
            if ($finfo) finfo_close($finfo);
            if (!$mimeTypes || $mime === '' || !in_array($mime, $mimeTypes, true)) {
                throw new RuntimeException('参考视频文件内容不属于当前模型支持的视频格式');
            }
            $probe = FfmpegCoverService::inspect($localPath);
            if (empty($probe['success'])) {
                throw new RuntimeException('参考视频内容校验失败：' . (string)($probe['message'] ?? 'FFprobe 无法解析视频'));
            }
            $duration = floatval($probe['duration'] ?? 0);
            if ($maxDuration <= 0 || $duration <= 0
                || $duration + 0.001 < $minDuration
                || $duration > $maxDuration + 0.001) {
                throw new RuntimeException('参考视频时长超过当前模型有效上限');
            }
            $totalDuration += $duration;
        }
        if ($totalDuration > 0 && ($maxTotalDuration <= 0 || $totalDuration > $maxTotalDuration + 0.001)) {
            throw new RuntimeException('参考视频总时长超过当前模型有效上限');
        }
    }

    private static function localReferencePath(string $image): string
    {
        if (!function_exists('public_path') || str_contains($image, "\0")) return '';
        // 外部 URL 只做扩展名与模型能力校验，绝不能把其 path 映射到本站 public
        // 目录；否则未登录预估请求可利用错误差异探测本地文件是否存在。
        if (preg_match('#^https?://#i', trim($image))) return '';
        $urlPath = (string)(parse_url($image, PHP_URL_PATH) ?: $image);
        $urlPath = rawurldecode(str_replace('\\', '/', $urlPath));
        if ($urlPath === '' || str_starts_with($urlPath, '//') || preg_match('/^[a-zA-Z]:/', $urlPath)
            || preg_match('#(^|/)\.\.(/|$)#', $urlPath)) {
            return '';
        }
        $root = realpath((string)public_path());
        if ($root === false) return '';
        $candidate = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($urlPath, '/')));
        if ($candidate === false || !is_file($candidate)) return '';
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $normalizedPath = str_replace('\\', '/', $candidate);
        if (DIRECTORY_SEPARATOR === '\\') {
            $normalizedRoot = strtolower($normalizedRoot);
            $normalizedPath = strtolower($normalizedPath);
        }
        return str_starts_with($normalizedPath, $normalizedRoot) ? $candidate : '';
    }

    private static function optionRows(array $values): array
    {
        return array_map(static fn($value): array => ['label' => (string)$value, 'value' => (string)$value], $values);
    }

    private static function optionValues($value): array
    {
        if (!is_array($value)) return [];
        $values = [];
        foreach ($value as $item) {
            $item = is_array($item) ? ($item['value'] ?? '') : $item;
            if (!is_scalar($item)) continue;
            $item = trim((string)$item);
            if ($item !== '') $values[$item] = true;
        }
        return array_keys($values);
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) return $value;
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
