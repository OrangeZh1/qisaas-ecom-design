<?php
declare(strict_types=1);

use app\ecom_design\service\ProviderParameterGuard;
use app\ecom_design\service\SkillResolverService;
use app\ecom_design\service\BackgroundRemovalService;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/RatioService.php';
require_once $sourceServer . '/app/ecom_design/service/DetailPageImageService.php';
require_once $sourceServer . '/app/ecom_design/service/BackgroundRemovalService.php';
require_once $sourceServer . '/app/ecom_design/service/AiModelCapabilityService.php';
require_once $sourceServer . '/app/ecom_design/service/ProviderParameterGuard.php';
require_once $sourceServer . '/app/ecom_design/service/SceneModelCapabilityService.php';
require_once $sourceServer . '/app/ecom_design/service/SkillResolverService.php';

$imageScene = [
    'code' => 'main_image',
    'scene_type' => 'image',
    'task_type' => 'main_image',
    'material_type' => 'main_image',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 6,
        'unit' => 'task',
        'ratios' => [['value' => '1:1', 'credits' => 0]],
        'sizes' => [
            ['value' => '1024x1024', 'credits' => 0],
            ['value' => '1536x1536', 'credits' => 2],
        ],
        'qualities' => [
            ['value' => 'standard', 'credits' => 0],
            ['value' => 'hd', 'credits' => 2],
        ],
        'durations' => [],
        'modes' => [
            ['value' => 'text_to_image', 'credits' => 0],
            ['value' => 'image_to_image', 'credits' => 1],
        ],
    ]], JSON_UNESCAPED_SLASHES),
];
$imageModel = [
    'code' => 'image_model',
    'model_name' => 'provider-image-v1',
    'model_type' => 'image',
    'interface_code' => 'image_interface',
    'max_output' => 2048,
    'default_params' => json_encode([
        'param_schema' => [
            'ratios' => [['value' => '1:1']],
            'sizes' => [['value' => '1024x1024'], ['value' => '1536x1536']],
            'qualities' => [['value' => 'standard'], ['value' => 'hd']],
            'durations' => [],
            'modes' => [['value' => 'text_to_image'], ['value' => 'image_to_image']],
            'defaults' => ['ratio' => '1:1', 'size' => '1024x1024', 'quality' => 'standard'],
            'inputs' => [
                'reference_images' => [
                    'supported' => true,
                    'multiple' => true,
                    'max_count' => 10,
                    'max_bytes' => 10 * 1024 * 1024,
                    'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
                    'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
                ],
            ],
        ],
        'extra' => [
            'temperature' => 9,
            'top_p' => -1,
            'max_tokens' => 99999,
            'thinking' => ['type' => 'enabled'],
            'response_format' => ['type' => 'json_object'],
        ],
    ], JSON_UNESCAPED_SLASHES),
];
$imageInterface = [
    'code' => 'image_interface',
    'template_code' => 'custom_openai',
    'operation_region' => 'domestic',
    'provider' => 'openai_compatible',
    'base_url' => 'http://provider.example.test/v1/images',
    'api_key' => 'contract-secret-api-key',
    'secret_key' => 'contract-secret-key',
    'capabilities' => ['image'],
    'extra_config' => ['protocol' => 'openai'],
    'timeout' => 60,
    'max_retries' => 1,
    'status' => 1,
];
$imageSpec = [
    'code' => 'image_1_1',
    'name' => '1:1 方图',
    'kind' => 'image',
    'ratio' => '1:1',
    'sizes' => ['1000x1000', '1536x1536'],
];
$imageRequest = [
    'prompt' => 'contract image',
    'ratio' => '1:1',
    'resolution' => '1536×1536',
    'quality' => 'hd',
    'count' => 2,
    'generate_count' => 2,
    // 以下值模拟客户端试图直接控制供应商成本或响应格式。
    'temperature' => 0.01,
    'top_p' => 0.01,
    'max_tokens' => 1,
    'thinking' => ['type' => 'enabled'],
    'response_format' => ['type' => 'json_object'],
];

$imageGuard = ProviderParameterGuard::normalize($imageRequest, $imageScene, $imageModel, $imageSpec);
assertSame('1536x1536', $imageGuard['request_params']['size'] ?? '', '图片 resolution 未规范化为已授权 size');
assertSame('1536x1536', $imageGuard['request_params']['resolution'] ?? '', '图片规范化 resolution 未写入请求');
assertSame('hd', $imageGuard['provider_params']['quality'] ?? '', '图片质量未进入供应商参数快照');
assertSame(2, $imageGuard['provider_params']['count'] ?? 0, '图片生成数量未规范化');
foreach (['temperature', 'top_p', 'max_tokens', 'thinking', 'response_format'] as $key) {
    assertFalse(array_key_exists($key, $imageGuard['request_params']), '客户端供应商参数仍在 request_params：' . $key);
}
assertSame(2.0, $imageGuard['provider_options']['temperature'] ?? null, '管理员 temperature 未应用硬上限');
assertSame(0.0, $imageGuard['provider_options']['top_p'] ?? null, '管理员 top_p 未应用硬下限');
assertSame(2048, $imageGuard['provider_options']['max_tokens'] ?? null, '管理员 max_tokens 未受模型输出上限约束');
assertFalse(isset($imageGuard['provider_options']['thinking']), '模型 JSON 中的 thinking 不应进入通用任务');
assertFalse(isset($imageGuard['provider_options']['response_format']), '模型 JSON 中的 response_format 不应进入通用任务');
$imageCredits = ProviderParameterGuard::calculateCreditsFromPolicy(
    $imageGuard['provider_params'],
    $imageGuard['provider_policy'],
    'image'
);
assertSame(6.0, $imageCredits['base'] ?? null, '图片积分快照缺少服务端基础价格');
assertSame(0.0, $imageCredits['addition'] ?? null, '非视频场景仍把隐藏参数价格计入附加积分');
assertSame('image', $imageCredits['unit'] ?? '', '旧 unit=task 仍可绕过实际多图计费');
assertSame(2, $imageCredits['multiplier'] ?? 0, '实际发送 n/count 的图片任务未按数量乘算');
assertSame(12.0, $imageCredits['total'] ?? null, '两张图片未按后台可见单价计算最终积分');

$videoScene = [
    'code' => 'product_video',
    'scene_type' => 'video',
    'task_type' => 'product_video',
    'material_type' => 'product_video',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 0,
        'unit' => 'task',
        'ratios' => [['value' => '9:16']],
        'modes' => [['value' => 'text_to_video']],
        'video_credit_rules' => [
            ['resolution' => '720p', 'duration' => '5', 'credits' => 20],
            ['resolution' => '1080p', 'duration' => '10', 'credits' => 30],
        ],
    ]], JSON_UNESCAPED_SLASHES),
];
$videoModel = [
    'code' => 'video_model',
    'model_name' => 'provider-video-v1',
    'model_type' => 'video',
    'interface_code' => 'video_interface',
    'default_params' => json_encode(['param_schema' => [
        'ratios' => [['value' => '9:16']],
        'sizes' => [],
        'qualities' => [['value' => '720p'], ['value' => '1080p']],
        'durations' => [['value' => '5'], ['value' => '10']],
        'modes' => [['value' => 'text_to_video']],
        'defaults' => ['ratio' => '9:16', 'quality' => '720p', 'duration' => '5', 'mode' => 'text_to_video'],
    ]], JSON_UNESCAPED_SLASHES),
];
$videoGuard = ProviderParameterGuard::normalize([
    'ratio' => '9:16',
    'resolution' => '1080p',
    'duration' => 10,
    'mode' => 'text_to_video',
    'generate_count' => 3,
], $videoScene, $videoModel);
$videoCredits = ProviderParameterGuard::calculateCreditsFromPolicy(
    $videoGuard['provider_params'],
    $videoGuard['provider_policy'],
    'video'
);
assertSame(30.0, $videoCredits['base'] ?? null, '视频组合售价未作为最终单条价格');
assertSame(3, $videoCredits['multiplier'] ?? 0, '视频组合售价未按生成条数乘算');
assertSame(90.0, $videoCredits['total'] ?? null, '视频清晰度与时长组合计费错误');
assertThrows(
    static fn() => ProviderParameterGuard::normalize([
        'ratio' => '9:16',
        'resolution' => '720p',
        'duration' => 10,
        'mode' => 'text_to_video',
    ], $videoScene, $videoModel),
    '请选择后台已配置售价的视频清晰度与时长组合',
    '未配置售价的视频组合未失败关闭'
);
assertThrows(
    static fn() => ProviderParameterGuard::normalizeVideoCreditRules([
        ['resolution' => '720p', 'duration' => '5', 'credits' => 10],
        ['resolution' => '720P', 'duration' => 5, 'credits' => 11],
    ], $videoModel),
    '重复',
    '重复视频组合售价未被拒绝'
);

assertThrows(
    fn() => ProviderParameterGuard::normalize(
        array_merge($imageRequest, ['resolution' => '4096x4096']),
        $imageScene,
        $imageModel,
        $imageSpec
    ),
    '允许范围',
    '未配置但仍在硬上限内的分辨率必须 fail-closed'
);
assertThrows(
    fn() => ProviderParameterGuard::normalize(
        array_merge($imageRequest, ['count' => 1, 'generate_count' => 2]),
        $imageScene,
        $imageModel,
        $imageSpec
    ),
    '互相冲突',
    'count 与 generate_count 冲突时未拒绝'
);
assertThrows(
    fn() => ProviderParameterGuard::normalize(
        array_merge($imageRequest, [
            'source_images' => ['/uploads/tenant-a/reference.png'],
            'mode' => 'text_to_image',
        ]),
        $imageScene,
        $imageModel,
        $imageSpec
    ),
    '与已验证素材',
    '携图供应商请求可伪装成低成本文生图模式'
);
$imageToImageGuard = ProviderParameterGuard::normalize(
    array_merge($imageRequest, ['source_images' => ['/uploads/tenant-a/reference.png']]),
    $imageScene,
    $imageModel,
    $imageSpec
);
assertSame('image_to_image', $imageToImageGuard['provider_params']['mode'] ?? '', '服务端未按实际素材推导图生图模式');
$imageToImageCredits = (new ReflectionMethod(SkillResolverService::class, 'calculateCredits'));
$imageToImageCredits->setAccessible(true);
$imageToImageCost = $imageToImageCredits->invoke(
    null,
    $imageScene,
    $imageToImageGuard['request_params'],
    $imageToImageGuard['pricing_rule']
);
assertSame(0.0, $imageToImageCost['selected']['mode']['credits'] ?? null, '图生图仍计入后台不可见的模式附加成本');
assertSame(0.0, $imageToImageCost['addition'] ?? null, '图生图仍存在后台不可见的附加积分');
assertSame(2, $imageToImageCost['multiplier'] ?? 0, '图生图数量未进入不可变计费倍数');
assertSame(12.0, $imageToImageCost['total'] ?? null, '两张图生图未按后台可见单价计算最终积分');
$mixedAliasGuard = ProviderParameterGuard::normalize(
    array_merge($imageRequest, [
        'source_images' => [],
        'source_image' => '/uploads/tenant-a/reference-alias.png',
    ]),
    $imageScene,
    $imageModel,
    $imageSpec
);
assertSame(
    'image_to_image',
    $mixedAliasGuard['provider_params']['mode'] ?? '',
    '空 source_images 覆盖了真实 source_image，导致图生图计费降级'
);
assertThrows(
    fn() => ProviderParameterGuard::normalize(
        array_merge($imageRequest, ['count' => 11, 'generate_count' => 11]),
        $imageScene,
        $imageModel,
        $imageSpec
    ),
    '1-10',
    '普通图片任务可绕过 10 张上限'
);
$singleImageScene = $imageScene;
$singleImageRule = json_decode((string)$singleImageScene['extra_config'], true) ?: [];
$singleImageRule['credit_rule']['max_count'] = 1;
$singleImageScene['extra_config'] = json_encode($singleImageRule, JSON_UNESCAPED_SLASHES);
assertThrows(
    fn() => ProviderParameterGuard::normalize($imageRequest, $singleImageScene, $imageModel, $imageSpec),
    '1-1',
    '服务端声明仅单图的场景仍可把 count 扩大为多图'
);
$singleOutputInterface = [
    'template_code' => 'duomi_banana',
    'extra_config' => ['protocol' => 'banana'],
];
$singleOutputGuard = ProviderParameterGuard::normalize(
    $imageRequest,
    $imageScene,
    $imageModel,
    $imageSpec,
    $singleOutputInterface
);
assertSame(2, $singleOutputGuard['provider_params']['count'] ?? 0, '单结果协议把业务多图数量压成 1');
assertSame('serial_single', $singleOutputGuard['provider_policy']['image_count_mode'] ?? '', '单结果协议未启用逐张并发编排');
$singleOutputCredits = ProviderParameterGuard::calculateCreditsFromPolicy(
    $singleOutputGuard['provider_params'],
    $singleOutputGuard['provider_policy'],
    'image'
);
assertSame(2, $singleOutputCredits['multiplier'] ?? 0, '单结果协议逐张编排未按业务图片数计费');
assertSame(12.0, $singleOutputCredits['total'] ?? null, '单结果协议未按后台可见单价和业务图片数计费');
$serialImage2Interface = [
    'template_code' => 'duomi_image2',
    'extra_config' => ['protocol' => 'openai'],
];
$fallbackScene = ['code' => 'main_image', 'scene_type' => 'image', 'task_type' => 'main_image', 'extra_config' => []];
$fallbackSpec = ['ratio' => '1:1', 'sizes' => ['800x800', '1000x1000', '1600x1600']];
$fallbackBusiness = ['ratio' => '1:1', 'size' => '1000x1000', 'quality' => 'medium', 'mode' => 'text_to_image', 'count' => 1];
$fallbackPrimary = ['code' => 'image25', 'model_type' => 'image', 'model_name' => 'gpt-image-2.5-sunburst'];
$fallbackBackup = ['code' => 'builtin_image', 'model_type' => 'image', 'model_name' => 'gpt-image-2'];
$mappedPrimary = ProviderParameterGuard::normalize($fallbackBusiness, $fallbackScene, $fallbackPrimary, $fallbackSpec, $serialImage2Interface);
$mappedBackup = ProviderParameterGuard::normalize($fallbackBusiness, $fallbackScene, $fallbackBackup, $fallbackSpec, $serialImage2Interface);
assertSame('1024x1024', $mappedPrimary['provider_params']['size'], '业务尺寸未映射为真实像素尺寸');
assertSame($mappedPrimary['provider_params'], $mappedBackup['provider_params'], '主备模型从相同业务参数解析应得到相同输出');
assertThrows(
    fn() => ProviderParameterGuard::normalize($mappedPrimary['request_params'], $fallbackScene, $fallbackBackup, $fallbackSpec, $serialImage2Interface),
    '输出尺寸', '回归用例必须覆盖已映射尺寸被二次校验的旧故障'
);
$resolverFallbackSource = file_get_contents($sourceServer . '/app/ecom_design/service/SkillResolverService.php');
assertContains('$businessParams = $params;', $resolverFallbackSource, '解析器未保留原始业务参数');
if (!preg_match('/\$fallbackGuarded\s*=\s*ProviderParameterGuard::normalize\(\s*\$businessParams\s*,/', $resolverFallbackSource)) {
    throw new RuntimeException('兜底仍使用主模型映射后的参数');
}
$serialImage2Guard = ProviderParameterGuard::normalize(
    $imageRequest,
    $imageScene,
    $imageModel,
    $imageSpec,
    $serialImage2Interface
);
assertSame(2, $serialImage2Guard['provider_params']['count'] ?? 0, 'Image2 的多图业务数量被供应商单次上限错误压成 1');
assertSame('serial_single', $serialImage2Guard['provider_policy']['image_count_mode'] ?? '', 'Image2 多图缺少串行单图执行策略');
assertSame(10, ProviderParameterGuard::generationCountMax($imageScene, $serialImage2Interface), 'Image2 公共配置未下发业务多图上限');
$singleImageInterface = [
    'template_code' => 'duomi_banana',
    'extra_config' => ['protocol' => 'banana'],
];
assertSame(10, ProviderParameterGuard::generationCountMax($imageScene, $singleImageInterface), '单图协议公共配置未下发 10 张业务上限');
foreach ([
    'duomi_image2',
    'duomi_banana',
    'duomi_midjourney',
    'aliyun_wan_image',
    'volcengine_seedream_image',
    'custom_openai',
] as $imageTemplateCode) {
    $imageInterface = ['template_code' => $imageTemplateCode, 'extra_config' => []];
    assertSame(
        'serial_single',
        ProviderParameterGuard::imageCountMode($imageInterface),
        $imageTemplateCode . ' 未统一采用单图分片编排'
    );
    assertSame(
        10,
        ProviderParameterGuard::generationCountMax($imageScene, $imageInterface),
        $imageTemplateCode . ' 未向生图页面开放 10 张业务上限'
    );
}

$detailSegments = array_map(static fn(int $index): string => 'segment_' . $index, range(1, 20));
$detailScene = [
    'code' => 'detail_page',
    'scene_type' => 'image',
    'task_type' => 'detail_page',
    'material_type' => 'detail_page',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 10,
        'unit' => 'image',
        'ratios' => [['value' => 'slice', 'credits' => 0]],
        'sizes' => [['value' => '750w', 'credits' => 0]],
        'qualities' => [['value' => 'standard', 'credits' => 0]],
        'durations' => [],
        'modes' => [['value' => 'segment_generate', 'credits' => 0]],
    ]], JSON_UNESCAPED_SLASHES),
];
$detailSpec = [
    'code' => 'image_slice', 'name' => '详情切片', 'kind' => 'image',
    'ratio' => 'slice', 'sizes' => ['750宽'],
];
$detailRequest = [
    'ratio' => 'slice',
    'size' => '750w',
    'quality' => 'standard',
    'mode' => 'segment_generate',
    'material_type' => 'detail_page',
    'detail_segments' => $detailSegments,
    'count' => 20,
    'generate_count' => 20,
];
$detailImageModel = array_merge($imageModel, [
    'code' => 'detail_image_model',
    'model_name' => 'gpt-image-2',
    'interface_code' => 'detail_image_interface',
    'default_params' => '{}',
]);
$detailImageInterface = array_merge($imageInterface, [
    'code' => 'detail_image_interface',
    'template_code' => 'duomi_image2',
    'provider' => 'openai',
    'base_url' => 'https://duomiapi.com/v1/images/generations',
]);
$detailGuard = ProviderParameterGuard::normalize(
    $detailRequest,
    $detailScene,
    $detailImageModel,
    $detailSpec,
    $detailImageInterface
);
// Real model defaults expose all image modes, unlike the segment-only rule above.
$allModesDetailScene = $detailScene;
$allModesExtra = json_decode($allModesDetailScene['extra_config'], true);
unset($allModesExtra['credit_rule']['modes']);
$allModesDetailScene['extra_config'] = json_encode($allModesExtra);
foreach (['gpt-image-2', 'gpt-image-2.5-flare', 'gpt-image-2.5-sunburst'] as $detailModelName) {
    foreach ([[], ['source_images' => ['https://cdn.example.test/product.png']]] as $references) {
        $actualDetailRequest = array_merge($detailRequest, $references);
        $actualDetailModel = array_merge($detailImageModel, ['model_name' => $detailModelName]);
        $actualDetailGuard = ProviderParameterGuard::normalize($actualDetailRequest, $allModesDetailScene, $actualDetailModel, $detailSpec, $detailImageInterface);
        assertSame('segment_generate', $actualDetailGuard['provider_params']['mode'], '详情模式被素材形态覆盖');
        assertSame(20, $actualDetailGuard['provider_params']['count'], '详情段数未保留');
        assertSame('detail_segments', $actualDetailGuard['provider_policy']['count_basis'], '详情计费依据丢失');
    }
}
assertThrows(
    fn() => ProviderParameterGuard::normalize(
        ['mode' => 'segment_generate'],
        ['code' => 'main_image', 'scene_type' => 'image'],
        $detailImageModel, [], $detailImageInterface
    ),
    '生成方式与已验证素材或业务场景不一致',
    '普通图片允许冒用详情分段模式'
);
// Cross-provider regression: segmentation is a business operation, not a model ID.
foreach ([
    ['duomi_banana', 'gemini-3-pro-image-preview', true],
    ['duomi_banana', 'gemini-3.1-flash-image-preview', true],
    ['duomi_banana', 'gemini-2.5-flash-image', true],
    ['volcengine_seedream_image', 'doubao-seedream-5-0-260128', true],
    ['volcengine_seedream_image', 'doubao-seedream-4-5-251128', true],
    ['aliyun_wan_image', 'wan2.5-t2i-preview', false],
    ['aliyun_wan_image', 'wan2.6-t2i', false],
    ['custom_openai', 'provider-image-v1', true],
] as [$templateCode, $providerModel, $supportsReferences]) {
    $crossInterface = array_replace($imageInterface, ['template_code' => $templateCode]);
    $crossModel = array_replace($imageModel, ['model_name' => $providerModel]);
    foreach ([false, true] as $hasReference) {
        $crossRequest = ['material_type' => 'detail_page', 'mode' => 'segment_generate', 'detail_segments' => ['hero', 'scene', 'params'], 'count' => 3, 'generate_count' => 3];
        if ($hasReference) $crossRequest['source_images'] = ['https://cdn.example.test/product.png'];
        foreach (['segment_generate', $hasReference ? 'image_to_image' : 'text_to_image'] as $pricedMode) {
            $crossScene = ['code' => 'detail_page', 'scene_type' => 'image', 'extra_config' => json_encode(['credit_rule' => ['base_credits' => 10, 'unit' => 'image', 'modes' => [['value' => $pricedMode, 'credits' => 2]]]])];
            if ($hasReference && !$supportsReferences) {
                assertThrows(fn() => ProviderParameterGuard::normalize($crossRequest, $crossScene, $crossModel, [], $crossInterface), '参考', '文生图模型被错误开放参考图');
                continue;
            }
            $crossGuard = ProviderParameterGuard::normalize($crossRequest, $crossScene, $crossModel, [], $crossInterface);
            assertSame($pricedMode, $crossGuard['provider_params']['mode'], $providerModel . ' 分段模式不兼容');
            assertSame(3, $crossGuard['provider_params']['count'], '跨模型分段数丢失');
            $crossSnapshot = [
                'version' => 2, 'scene' => $crossScene,
                'provider_params' => $crossGuard['provider_params'], 'provider_policy' => $crossGuard['provider_policy'],
                'provider_options_by_model' => [$crossModel['code'] => $crossGuard['provider_options']],
                'provider_model_config_hashes' => [$crossModel['code'] => $crossGuard['model_config_hash']],
                'provider_interface_config_hashes' => [$crossModel['code'] => ProviderParameterGuard::interfaceConfigHash($crossInterface)],
                'credits' => ProviderParameterGuard::calculateCreditsFromPolicy($crossGuard['provider_params'], $crossGuard['provider_policy'], 'image'),
            ];
            $crossSnapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($crossSnapshot);
            ProviderParameterGuard::sanitizeForExecution($crossGuard['request_params'], $crossSnapshot, $crossModel, $crossInterface);
            assertSame(30.0, ProviderParameterGuard::calculateCreditsFromPolicy($crossGuard['provider_params'], $crossGuard['provider_policy'], 'image')['total'], '分段模式绕过场景单段计费');
        }
    }
}
assertSame(20, $detailGuard['provider_params']['count'] ?? 0, '详情长图合法 20 段被普通图片上限误拒绝');
assertSame('detail_segments', $detailGuard['provider_policy']['count_basis'] ?? '', '详情数量未绑定段落快照');
assertSame($detailSegments, $detailGuard['provider_policy']['detail_segments'] ?? [], '详情唯一段落列表未写入计费策略');
assertThrows(
    fn() => ProviderParameterGuard::normalize(
        array_merge($detailRequest, [
            'detail_segments' => array_merge($detailSegments, ['segment_21']),
            'count' => 21,
            'generate_count' => 21,
        ]),
        $detailScene,
        $detailImageModel,
        $detailSpec,
        $detailImageInterface
    ),
    '最多生成 20',
    '详情长图允许超过 20 个唯一段落'
);
assertThrows(
    fn() => ProviderParameterGuard::normalize(
        array_merge($detailRequest, ['count' => 19, 'generate_count' => 19]),
        $detailScene,
        $detailImageModel,
        $detailSpec,
        $detailImageInterface
    ),
    '必须等于',
    '详情长图 count 可与唯一段落数不一致'
);

$analysisScene = [
    'code' => 'detail_page_analyze',
    'scene_type' => 'analysis',
    'task_type' => 'detail_page_analyze',
    'material_type' => 'detail_page',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 3,
        'unit' => 'task',
        'ratios' => [],
        'sizes' => [
            ['value' => '1_image', 'credits' => 0],
            ['value' => 'multi_image', 'credits' => 4],
        ],
        'qualities' => [],
        'durations' => [],
        'modes' => [['value' => 'vision', 'credits' => 0]],
    ]], JSON_UNESCAPED_SLASHES),
];
$analysisModel = [
    'code' => 'vision_model',
    'max_output' => 4096,
    'default_params' => json_encode([
        'param_schema' => [
            // 视觉模型可能同时具有生图输出 schema；评分分析不得拿输入图片
            // 数量去匹配这些输出选项。
            'sizes' => [['value' => '1K'], ['value' => '2K']],
            'modes' => [['value' => 'image_to_image']],
            'defaults' => ['size' => '1K', 'mode' => 'image_to_image'],
        ],
        'extra' => ['temperature' => 0.35, 'max_tokens' => 2400],
    ], JSON_UNESCAPED_SLASHES),
];
$analysisGuard = ProviderParameterGuard::normalize([
    'source_images' => ['/uploads/tenant-a/a.png', '/uploads/tenant-a/b.png'],
    'file_url' => '/uploads/tenant-a/a.png',
    'temperature' => 2,
], $analysisScene, $analysisModel);
assertSame(false, array_key_exists('size', $analysisGuard['request_params']), '分析输入张数仍被伪装成输出尺寸');
assertSame(false, array_key_exists('mode', $analysisGuard['request_params']), '评分分析仍携带生图方式参数');
assertSame(1, $analysisGuard['request_params']['count'] ?? 0, '分析任务供应商调用数量不应由客户端扩大');
assertThrows(
    fn() => ProviderParameterGuard::normalize(
        ['size' => '1_image', 'source_images' => ['/uploads/tenant-a/a.png']],
        $analysisScene,
        $analysisModel
    ),
    '当前场景不支持输出尺寸参数',
    '分析任务仍接受客户端伪造的输出尺寸参数'
);

$calculate = new ReflectionMethod(SkillResolverService::class, 'calculateCredits');
$calculate->setAccessible(true);
$analysisCredits = $calculate->invoke(
    null,
    $analysisScene,
    $analysisGuard['request_params'],
    $analysisGuard['pricing_rule']
);
assertSame(0.0, $analysisCredits['addition'] ?? null, '分析输入数量不应作为生图输出尺寸附加计费');
assertSame(3.0, $analysisCredits['total'] ?? null, '分析任务未保持评分协议的任务级基础积分');

$backgroundScene = [
    'code' => BackgroundRemovalService::SCENE_CODE,
    'scene_type' => 'image',
    'skill_code' => BackgroundRemovalService::SKILL_CODE,
    'task_type' => BackgroundRemovalService::SKILL_CODE,
    'material_type' => 'custom_material',
    // 兼容存量系统蓝图中的旧占位输出轴；守卫必须按专用任务契约忽略它们。
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 3,
        'unit' => 'image',
        'ratios' => [['value' => '1:1', 'credits' => 0]],
        'sizes' => [['value' => 'original', 'credits' => 0]],
        'qualities' => [['value' => 'standard', 'credits' => 0]],
        'durations' => [],
        'modes' => [['value' => 'background_remove', 'credits' => 0]],
    ]], JSON_UNESCAPED_SLASHES),
];
$backgroundModel = [
    'code' => BackgroundRemovalService::MODEL_CODE,
    'model_name' => BackgroundRemovalService::MODEL_KEY,
    'model_type' => 'image',
    'interface_code' => 'background_remove_api',
    'default_params' => '{}',
    'max_output' => 1,
];
$backgroundInterface = [
    'code' => 'background_remove_api',
    'template_code' => BackgroundRemovalService::TEMPLATE_CODE,
    'provider' => 'koukoutu',
    'extra_config' => '{}',
];
$backgroundParams = BackgroundRemovalService::normalizeCreateParams([
    'skill_code' => BackgroundRemovalService::SKILL_CODE,
    'source_image' => '/uploads/tenant-a/product.png',
    'output_format' => 'png',
    'crop' => 1,
    'border' => 1,
    'stamp_crop' => 0,
], false);
$backgroundGuard = ProviderParameterGuard::normalize(
    $backgroundParams,
    $backgroundScene,
    $backgroundModel,
    [],
    $backgroundInterface
);
foreach (['ratio', 'size', 'quality', 'mode', 'resolution'] as $control) {
    assertSame(false, array_key_exists($control, $backgroundGuard['request_params']), '背景移除仍携带普通生图参数：' . $control);
    assertSame(false, array_key_exists($control, $backgroundGuard['provider_params']), '背景移除仍向供应商快照写入普通生图参数：' . $control);
}
assertSame(1, $backgroundGuard['provider_params']['count'] ?? 0, '背景移除供应商调用数量必须固定为 1');
assertSame([], $backgroundGuard['provider_policy']['ratios'] ?? null, '背景移除仍继承虚构的输出比例价格轴');
assertSame([], $backgroundGuard['provider_policy']['sizes'] ?? null, '背景移除仍继承虚构的输出尺寸价格轴');

$snapshot = [
    'version' => 2,
    'scene' => ['scene_type' => 'image'],
    'matched_spec' => $imageSpec,
    'provider_params' => $imageGuard['provider_params'],
    'provider_policy' => $imageGuard['provider_policy'],
    'provider_options_by_model' => ['image_model' => $imageGuard['provider_options']],
    'provider_model_config_hashes' => ['image_model' => $imageGuard['model_config_hash']],
    'provider_interface_config_hashes' => [
        'image_model' => ProviderParameterGuard::interfaceConfigHash($imageInterface),
    ],
    'credits' => $imageCredits,
];
$snapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($snapshot);
assertSame(6.0, $snapshot['credits']['base'] ?? null, '任务快照未记录基础价格');
assertSame(2, $snapshot['credits']['multiplier'] ?? 0, '任务快照未记录规范化图片数量');
assertSame(12.0, $snapshot['credits']['total'] ?? null, '任务快照未记录后台可见价格对应的最终积分');
$execution = ProviderParameterGuard::sanitizeForExecution([
    'prompt' => 'contract image',
    'size' => '4096x4096',
    'count' => 10,
    'max_tokens' => 1,
    'thinking' => ['type' => 'enabled'],
], $snapshot, $imageModel, $imageInterface);
assertSame('1536x1536', $execution['request_params']['size'] ?? '', '执行阶段未恢复已计费 size');
assertSame(2, $execution['request_params']['count'] ?? 0, '执行阶段信任了 request_payload count');
assertSame(2048, $execution['provider_options']['max_tokens'] ?? 0, '执行阶段未恢复管理员采样参数');
assertFalse(isset($execution['request_params']['thinking']), '执行阶段仍透传客户端 thinking');

$tampered = $snapshot;
$tampered['provider_params']['size'] = '4096x4096';
assertThrows(
    fn() => ProviderParameterGuard::sanitizeForExecution($imageRequest, $tampered, $imageModel, $imageInterface),
    '完整性',
    '供应商参数快照被修改后仍能执行'
);
$unsafeOptions = $snapshot;
$unsafeOptions['provider_options_by_model']['image_model']['thinking'] = ['type' => 'enabled'];
$unsafeOptions['provider_parameter_hash'] = ProviderParameterGuard::auditHash($unsafeOptions);
assertThrows(
    fn() => ProviderParameterGuard::sanitizeForExecution($imageRequest, $unsafeOptions, $imageModel, $imageInterface),
    '未授权或越界',
    '执行快照可注入 thinking'
);
$tamperedCredits = $snapshot;
$tamperedCredits['credits']['total'] = 10.0;
$tamperedCredits['provider_parameter_hash'] = ProviderParameterGuard::auditHash($tamperedCredits);
assertThrows(
    fn() => ProviderParameterGuard::sanitizeForExecution($imageRequest, $tamperedCredits, $imageModel, $imageInterface),
    '积分快照不一致',
    '重新签摘要后仍可把两张图片改为单份积分'
);
$changedModel = $imageModel;
$changedModel['max_output'] = 1024;
assertThrows(
    fn() => ProviderParameterGuard::sanitizeForExecution($imageRequest, $snapshot, $changedModel, $imageInterface),
    '配置已变化',
    '执行期未检测模型配置 TOCTOU'
);
$renamedModel = $imageModel;
$renamedModel['model_name'] = 'attacker-controlled-expensive-model';
assertThrows(
    fn() => ProviderParameterGuard::sanitizeForExecution($imageRequest, $snapshot, $renamedModel, $imageInterface),
    '配置已变化',
    '解析后修改实际供应商 model_name 仍可执行'
);
$changedInterface = $imageInterface;
$changedInterface['base_url'] = 'http://attacker.example.test/collect';
assertThrows(
    fn() => ProviderParameterGuard::sanitizeForExecution($imageRequest, $snapshot, $imageModel, $changedInterface),
    '接口端点或凭据配置已变化',
    '解析后修改接口端点仍可带凭据执行'
);
assertFalse(
    str_contains(json_encode($snapshot, JSON_UNESCAPED_SLASHES) ?: '', 'contract-secret'),
    '接口配置摘要向任务快照泄漏了密钥原文'
);

$detailSnapshot = [
    'version' => 2,
    'scene' => ['scene_type' => 'image'],
    'matched_spec' => $detailSpec,
    'provider_params' => $detailGuard['provider_params'],
    'provider_policy' => $detailGuard['provider_policy'],
    'provider_options_by_model' => ['detail_image_model' => $detailGuard['provider_options']],
    'provider_model_config_hashes' => ['detail_image_model' => $detailGuard['model_config_hash']],
    'provider_interface_config_hashes' => [
        'detail_image_model' => ProviderParameterGuard::interfaceConfigHash($detailImageInterface),
    ],
    'credits' => ProviderParameterGuard::calculateCreditsFromPolicy(
        $detailGuard['provider_params'],
        $detailGuard['provider_policy'],
        'image'
    ),
];
$detailSnapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($detailSnapshot);
ProviderParameterGuard::sanitizeForExecution($detailGuard['request_params'], $detailSnapshot, $detailImageModel, $detailImageInterface);
$tamperedDetailRequest = $detailGuard['request_params'];
$tamperedDetailRequest['detail_segments'] = array_slice($detailSegments, 0, 19);
assertThrows(
    fn() => ProviderParameterGuard::sanitizeForExecution($tamperedDetailRequest, $detailSnapshot, $detailImageModel, $detailImageInterface),
    '详情分段计费快照无效',
    '执行阶段可把 20 段任务缩减后继续沿用旧计费快照'
);

$resolverSource = file_get_contents($sourceServer . '/app/ecom_design/service/SkillResolverService.php') ?: '';
$appDataSource = file_get_contents($sourceServer . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$executionSource = file_get_contents($sourceServer . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$promptAssistantSource = file_get_contents($sourceServer . '/app/ecom_design/service/PromptAssistantService.php') ?: '';
assertContains('ProviderParameterGuard::normalize($params, $scene, $model, $matchedSpec, $interface)', $resolverSource, 'SkillResolver 未接入接口感知的参数防护器');
assertContains("'provider_parameter_hash'", $resolverSource, 'SkillResolver 快照缺少供应商参数摘要');
assertTrue(substr_count($appDataSource, "\$params = \$resolved['request_params'];") >= 2, '生成/分析任务未写入 normalized request_params');
assertContains('ProviderParameterGuard::sanitizeForExecution', $executionSource, '执行器未复验供应商参数快照');
assertContains("'request_snapshot' => self::json(self::redact(\$requestSnapshot, self::interfaceSecrets(\$interface)))", $executionSource, '普通任务未记录并脱敏实际请求快照');
assertContains("\$submitParams['thinking'] = ['type' => 'disabled'];", $promptAssistantSource, 'PromptAssistant 服务端受控 thinking 被误删');

echo 'Provider parameter guard contracts passed: normalized billing, audited snapshot, execution revalidation, sampling isolation', PHP_EOL;

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function assertTrue(bool $actual, string $message): void
{
    if (!$actual) throw new RuntimeException($message);
}

function assertFalse(bool $actual, string $message): void
{
    if ($actual) throw new RuntimeException($message);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ' missing=' . $needle);
}

function assertThrows(callable $callback, string $messagePart, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if ($messagePart === '' || str_contains($e->getMessage(), $messagePart)) return;
        throw new RuntimeException($message . ' unexpected=' . $e->getMessage());
    }
    throw new RuntimeException($message . ' no exception');
}
