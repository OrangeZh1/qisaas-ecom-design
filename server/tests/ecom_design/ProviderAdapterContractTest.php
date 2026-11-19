<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;
use app\ecom_design\service\provider\GenericProviderAdapter;

$sourceServer = dirname(__DIR__, 2);
if (!defined('CURLE_OPERATION_TIMEDOUT')) define('CURLE_OPERATION_TIMEDOUT', 28);
if (!function_exists('mb_substr')) {
    function mb_substr(string $value, int $offset, ?int $length = null): string
    {
        return $length === null ? substr($value, $offset) : substr($value, $offset, $length);
    }
}
$contractPublicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ecom-design-provider-contract-public';
if (!function_exists('public_path')) {
    function public_path(string $path = ''): string
    {
        global $contractPublicRoot;
        return rtrim($contractPublicRoot, '/\\') . ($path !== '' ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }
}
require_once $sourceServer . '/app/ecom_design/service/provider/ProviderAdapterInterface.php';
require_once $sourceServer . '/app/ecom_design/service/OutboundUrlGuard.php';
require_once $sourceServer . '/app/ecom_design/service/BackgroundRemovalService.php';
require_once $sourceServer . '/app/ecom_design/service/AiModelCapabilityService.php';
require_once $sourceServer . '/app/ecom_design/service/AiInterfaceResourceService.php';
require_once $sourceServer . '/app/ecom_design/service/provider/GenericProviderAdapter.php';

$templates = AiInterfaceResourceService::templatesForConfig('domestic');
$expectedCodes = [
    'aliyun_wan_image', 'volcengine_seedream_image', 'duomi_seedance2',
    'volcengine_seedance2', 'aliyun_happyhorse_t2v', 'duomi_image2',
    'duomi_banana', 'duomi_midjourney', 'duomi_veo_grok_video',
    'koukoutu_background_removal', 'deepseek_chat', 'zhipu_glm', 'custom_openai',
];
$actualCodes = array_column($templates, 'code');
assertSame($expectedCodes, $actualCodes, '接口模板集合不符合约定');
$zhipuTemplate = array_values(array_filter($templates, fn($item) => ($item['code'] ?? '') === 'zhipu_glm'))[0] ?? [];
assertSame(180, intval($zhipuTemplate['task_timeout'] ?? 0), 'GLM-4.6V 模板默认超时应为 180 秒');
$duomiImageTemplate = array_values(array_filter($templates, fn($item) => ($item['code'] ?? '') === 'duomi_image2'))[0] ?? [];
assertSame('https://duomiapi.com/v1/images/generations', $duomiImageTemplate['api_url'] ?? '', '多米 Image2 创建地址仍携带文档未声明的 async 查询参数');
assertSame('https://duomiapi.com/v1/images/generations', $duomiImageTemplate['edit_api_url'] ?? '', '多米 Image2 编辑地址仍携带文档未声明的 async 查询参数');

$enriched = AiInterfaceResourceService::enrich([
    'template_code' => 'duomi_image2',
    'operation_region' => 'foreign',
    'extra_config' => '{"model_options":[{"label":"gpt-image-1","value":"gpt-image-1"}]}',
], 0);
$enrichedExtra = json_decode((string)$enriched['extra_config'], true);
assertSame('gpt-image-2', $enrichedExtra['model_options'][0]['value'] ?? '', '内置接口模型选项未跟随当前模板刷新');
assertSame(0, $enriched['configured'] ?? null, '未配置 API Key 的接口不应标记为可用');
$duomiInterface = [
    'name' => '多米 Image2',
    'template_code' => 'duomi_image2',
    'capabilities' => '["image"]',
];
AiInterfaceResourceService::assertModelCompatible($duomiInterface, [
    'name' => 'Image2', 'model_name' => 'gpt-image-2', 'model_type' => 'image',
]);
assertThrows(
    fn() => AiInterfaceResourceService::assertModelCompatible($duomiInterface, [
        'name' => '旧占位图片模型', 'model_name' => 'gpt-image-1', 'model_type' => 'image',
    ]),
    '不属于接口',
    '占位模型不应通过服务商模板兼容性校验'
);
$zhipuInterface = [
    'name' => '智谱 GLM-4.6V',
    'template_code' => 'zhipu_glm',
    'capabilities' => '["vision","multimodal"]',
];
AiInterfaceResourceService::assertModelCompatible($zhipuInterface, [
    'name' => '默认视觉模型', 'model_name' => 'glm-4.6v', 'model_type' => 'vision',
]);
assertThrows(
    fn() => AiInterfaceResourceService::assertModelCompatible($zhipuInterface, [
        'name' => '错误图片生成模型', 'model_name' => 'glm-4.6v', 'model_type' => 'image',
    ]),
    '模型类型不属于接口能力',
    '多模态接口只能兼容视觉理解，不能自动扩大为图片生成接口'
);
$normalizedZhipu = AiInterfaceResourceService::normalizeForSave([
    'template_code' => 'zhipu_glm',
    'capabilities' => '["vision"]',
], 0);
assertSame('["vision"]', $normalizedZhipu['capabilities'] ?? '', '内置模板不应覆盖管理员选择的接口能力');
$builtinEndpointGuard = AiInterfaceResourceService::normalizeForSave([
    'template_code' => 'zhipu_glm',
    'capabilities' => '["vision"]',
    'extra_config' => json_encode([
        'cancel_api_url' => 'http://127.0.0.1/steal-provider-key',
        'callback_url' => 'http://127.0.0.1/steal-callback',
        'headers' => ['Authorization' => 'Bearer attacker-controlled'],
    ], JSON_UNESCAPED_SLASHES),
], 0);
$builtinEndpointExtra = json_decode((string)($builtinEndpointGuard['extra_config'] ?? ''), true) ?: [];
assertSame('', $builtinEndpointExtra['cancel_api_url'] ?? null, '内置模板继承了恶意 cancel_api_url');
assertSame(false, array_key_exists('callback_url', $builtinEndpointExtra), '内置模板保留了非模板 callback_url');
assertSame([], $builtinEndpointExtra['headers'] ?? null, '内置模板保留了后台注入请求头');

$httpCustom = AiInterfaceResourceService::normalizeForSave([
    'template_code' => 'custom_openai',
    'operation_region' => 'domestic',
    'capabilities' => '["text"]',
    'base_url' => 'http://8.8.8.8/v1/chat/completions',
    'extra_config' => '{}',
], 0);
assertSame('http://8.8.8.8/v1/chat/completions', $httpCustom['base_url'] ?? '', '自定义供应商 HTTP 兼容被安全修复误伤');
$currentCustom = [
    'template_code' => 'custom_openai',
    'operation_region' => 'domestic',
    'provider' => 'openai_compatible',
    'base_url' => 'http://8.8.8.8/v1/chat/completions',
    'api_key' => 'old-api-key-must-not-move',
    'secret_key' => 'old-secret-key-must-not-move',
    'capabilities' => '["text"]',
    'extra_config' => json_encode([
        'protocol' => 'openai',
        'edit_api_url' => '',
        'query_api_url' => '',
        'cancel_api_url' => '',
        'headers' => ['X-Provider-Token' => 'old-extra-secret'],
        'callback_secret' => 'old-callback-secret',
    ], JSON_UNESCAPED_SLASHES),
];
$unchangedInput = [
    'template_code' => 'custom_openai',
    'operation_region' => 'domestic',
    'capabilities' => '["text"]',
    'base_url' => 'http://8.8.8.8/v1/chat/completions',
    'api_key' => AiInterfaceResourceService::CREDENTIAL_MASK,
    'secret_key' => AiInterfaceResourceService::CREDENTIAL_MASK,
    'extra_config' => json_encode([
        'headers' => ['X-Provider-Token' => AiInterfaceResourceService::CREDENTIAL_MASK],
        'callback_secret' => AiInterfaceResourceService::CREDENTIAL_MASK,
    ], JSON_UNESCAPED_SLASHES),
];
$unchangedNormalized = AiInterfaceResourceService::normalizeForSave($unchangedInput, 0, $currentCustom);
$unchangedCredentials = AiInterfaceResourceService::credentialFieldsForSave($unchangedInput, $currentCustom, $unchangedNormalized);
assertSame('old-api-key-must-not-move', $unchangedCredentials['api_key'] ?? '', '目标未变时掩码保存意外清空 API Key');

$redirectInput = $unchangedInput;
$redirectInput['base_url'] = 'http://1.1.1.1/v1/chat/completions';
$redirectNormalized = AiInterfaceResourceService::normalizeForSave($redirectInput, 0, $currentCustom);
$redirectCredentials = AiInterfaceResourceService::credentialFieldsForSave($redirectInput, $currentCustom, $redirectNormalized);
$redirectExtra = json_decode((string)($redirectNormalized['extra_config'] ?? ''), true) ?: [];
assertSame('', $redirectCredentials['api_key'] ?? null, '端点变化后仍复用旧 API Key');
assertSame('', $redirectCredentials['secret_key'] ?? null, '端点变化后仍复用旧 Secret Key');
assertSame([], $redirectExtra['headers'] ?? null, '端点变化后仍复用旧敏感请求头');
assertSame('', $redirectExtra['callback_secret'] ?? null, '端点变化后仍复用旧 callback_secret');

$newCredentialInput = $redirectInput;
$newCredentialInput['api_key'] = 'explicit-new-api-key';
$newCredentialInput['secret_key'] = 'explicit-new-secret-key';
$newCredentialInput['extra_config'] = json_encode([
    'headers' => ['X-Provider-Token' => 'explicit-new-header-secret'],
    'callback_secret' => 'explicit-new-callback-secret',
], JSON_UNESCAPED_SLASHES);
$newCredentialNormalized = AiInterfaceResourceService::normalizeForSave($newCredentialInput, 0, $currentCustom);
$newCredentials = AiInterfaceResourceService::credentialFieldsForSave($newCredentialInput, $currentCustom, $newCredentialNormalized);
$newCredentialExtra = json_decode((string)($newCredentialNormalized['extra_config'] ?? ''), true) ?: [];
assertSame('explicit-new-api-key', $newCredentials['api_key'] ?? '', '端点变化时显式新 API Key 未保留');
assertSame('explicit-new-secret-key', $newCredentials['secret_key'] ?? '', '端点变化时显式新 Secret Key 未保留');
assertSame('explicit-new-header-secret', $newCredentialExtra['headers']['X-Provider-Token'] ?? '', '端点变化时显式新请求头未保留');
assertSame('explicit-new-callback-secret', $newCredentialExtra['callback_secret'] ?? '', '端点变化时显式新 callback_secret 未保留');
assertThrows(
    fn() => AiInterfaceResourceService::normalizeForSave([
        'template_code' => 'custom_openai',
        'operation_region' => 'domestic',
        'capabilities' => '["text"]',
        'base_url' => 'http://8.8.8.8/v1/chat/completions',
        'extra_config' => '{"cancel_api_url":"http://127.0.0.1/steal-provider-key"}',
    ], 0),
    '禁止访问',
    '自定义接口 cancel_api_url 未经过统一出站安全校验'
);
$defaultZhipu = AiInterfaceResourceService::normalizeForSave([
    'template_code' => 'zhipu_glm',
], 0);
assertSame('["vision","multimodal"]', $defaultZhipu['capabilities'] ?? '', 'GLM-4.6V 模板默认能力不正确');
assertThrows(
    fn() => AiInterfaceResourceService::normalizeForSave([
        'template_code' => 'zhipu_glm',
        'capabilities' => '[]',
    ], 0),
    '至少选择一项接口能力',
    '接口不应允许保存空能力分配'
);
assertSame(true, method_exists(AiInterfaceResourceService::class, 'syncDefaultModels'), '默认接口保存后缺少模板模型同步能力');
foreach (['apimart_omni_flash_ext', 'custom_banana'] as $excluded) {
    if (in_array($excluded, $actualCodes, true)) {
        throw new RuntimeException('检测到已排除模板：' . $excluded);
    }
}

$build = new ReflectionMethod(GenericProviderAdapter::class, 'buildSubmitBody');
$build->setAccessible(true);
$submitEndpoint = new ReflectionMethod(GenericProviderAdapter::class, 'submitEndpoint');
$submitEndpoint->setAccessible(true);
$authorizationValue = new ReflectionMethod(GenericProviderAdapter::class, 'authorizationValue');
$authorizationValue->setAccessible(true);
$normalize = new ReflectionMethod(GenericProviderAdapter::class, 'normalize');
$normalize->setAccessible(true);
$busyAdapter = new GenericProviderAdapter(['template_code' => 'duomi_image2']);
foreach ([
    ['provider_failed', '抱歉，系统繁忙，请稍后重试', true],
    ['provider_failed', '抱歉，系统忙，请稍后重试', true],
    ['service_unavailable', 'Service unavailable', true],
    ['invalid_request', 'Invalid size', false],
    ['content_policy_violation', 'Content rejected', false],
    ['provider_failed', 'Unknown error', false],
] as [$failureCode, $failureMessage, $expectedRetryable]) {
    $failure = $normalize->invoke($busyAdapter, [
        'status' => 'failed', 'task_id' => 'fallback-regression',
        'error' => ['code' => $failureCode, 'message' => $failureMessage],
    ], []);
    assertSame($expectedRetryable, $failure['error']['retryable'], '供应商临时故障分类错误：' . $failureCode . '/' . $failureMessage);
}
$transportFailure = new ReflectionMethod(GenericProviderAdapter::class, 'transportFailureMessage');
$transportFailure->setAccessible(true);
$safeProviderMessage = new ReflectionMethod(GenericProviderAdapter::class, 'safeProviderMessage');
$safeProviderMessage->setAccessible(true);
$querySecretsFromUrl = new ReflectionMethod(GenericProviderAdapter::class, 'querySecretsFromUrl');
$querySecretsFromUrl->setAccessible(true);
$requestUrlSecrets = new ReflectionProperty(GenericProviderAdapter::class, 'requestUrlSecrets');
$requestUrlSecrets->setAccessible(true);
$defaultWanEndpoint = 'https://dashscope.aliyuncs.com/api/v1/services/aigc/image-generation/generation';
$wanAdapter = new GenericProviderAdapter([
    'template_code' => 'aliyun_wan_image',
    'base_url' => $defaultWanEndpoint,
    'extra_config' => '{"protocol":"dashscope_image"}',
]);
assertSame(
    $defaultWanEndpoint,
    $submitEndpoint->invoke($wanAdapter, [], ['model_name' => 'wan2.6-t2i']),
    'Wan 2.6 未使用已核验异步创建地址'
);
assertSame(
    'https://dashscope.aliyuncs.com/api/v1/services/aigc/text2image/image-synthesis',
    $submitEndpoint->invoke($wanAdapter, [], ['model_name' => 'wan2.5-t2i-preview']),
    'Wan 2.5 未按精确模型切换异步协议地址'
);
$workspaceWanEndpoint = 'https://workspace-id.cn-beijing.maas.aliyuncs.com/api/v1/services/aigc/image-generation/generation';
$workspaceWanAdapter = new GenericProviderAdapter([
    'template_code' => 'aliyun_wan_image',
    'base_url' => $workspaceWanEndpoint,
    'extra_config' => '{"protocol":"dashscope_image"}',
]);
assertSame(
    $workspaceWanEndpoint,
    $submitEndpoint->invoke($workspaceWanAdapter, [], ['model_name' => 'wan2.5-t2i-preview']),
    'Wan 适配器覆盖了客户配置的 Workspace 专属地址'
);
$wan26Body = $build->invoke($wanAdapter, 'dashscope_image', [
    'model_name' => 'wan2.6-t2i',
    'model_type' => 'image',
    'prompt' => 'verified Wan 2.6 request',
    'params' => ['size' => '1696x960', 'count' => 1],
]);
assertSame('verified Wan 2.6 request', $wan26Body['input']['messages'][0]['content'][0]['text'] ?? '', 'Wan 2.6 未使用新版 messages 输入');
assertSame('1696*960', $wan26Body['parameters']['size'] ?? '', 'Wan 2.6 尺寸未转换为官方宽*高格式');
$wan25Body = $build->invoke($wanAdapter, 'dashscope_image', [
    'model_name' => 'wan2.5-t2i-preview',
    'model_type' => 'image',
    'prompt' => 'verified Wan 2.5 request',
    'params' => ['size' => '1280x1280', 'count' => 1],
]);
assertSame('verified Wan 2.5 request', $wan25Body['input']['prompt'] ?? '', 'Wan 2.5 未使用官方 input.prompt');
assertSame(false, array_key_exists('messages', $wan25Body['input'] ?? []), 'Wan 2.5 错误复用了 2.6 messages 协议');
$seedreamAdapter = new GenericProviderAdapter([
    'template_code' => 'volcengine_seedream_image',
    'base_url' => 'https://ark.cn-beijing.volces.com/api/v3/images/generations',
    'extra_config' => '{"protocol":"volcengine_image"}',
]);
$seedreamBody = $build->invoke($seedreamAdapter, 'volcengine_image', [
    'model_name' => 'doubao-seedream-5-0-260128',
    'model_type' => 'image',
    'prompt' => 'verified Seedream request',
    'params' => [
        'size' => '2560x1440',
        'count' => 1,
        'source_images' => [
            'https://cdn.example.test/reference-a.jpg',
            'https://cdn.example.test/reference-b.webp',
        ],
        '_source_assets_verified' => true,
    ],
]);
assertSame('2560x1440', $seedreamBody['size'] ?? '', 'Seedream 未发送已计费精确尺寸');
assertSame(2, count($seedreamBody['image'] ?? []), 'Seedream 参考图未使用官方 image 字段');
assertSame(false, array_key_exists('image_input', $seedreamBody), 'Seedream 仍发送错误的 image_input 字段');
assertSame(false, array_key_exists('n', $seedreamBody), 'Seedream 仍发送官方未声明的 n 字段');
assertThrows(
    fn() => $build->invoke($seedreamAdapter, 'volcengine_image', [
        'model_name' => 'doubao-seedream-5-0-lite',
        'model_type' => 'image',
        'prompt' => 'must fail closed',
        'params' => ['size' => '2048x2048', 'count' => 1],
    ]),
    '模型 ID 尚未通过官方文档核验',
    'Seedream 适配器仍接受未核验的历史占位模型 ID'
);
$duomiImageAdapter = new GenericProviderAdapter([
    'template_code' => 'duomi_image2',
    'base_url' => 'https://duomiapi.com/v1/images/generations',
    'api_key' => 'duomi-raw-token',
    'extra_config' => '{"protocol":"openai"}',
]);
assertSame('duomi-raw-token', $authorizationValue->invoke($duomiImageAdapter, 'duomi-raw-token'), '多米令牌被错误添加 Bearer 前缀');
assertSame('Bearer aliyun-key', $authorizationValue->invoke($wanAdapter, 'aliyun-key'), '阿里百炼令牌缺少 Bearer 前缀');
$duomiImageBody = $build->invoke($duomiImageAdapter, 'openai', [
    'model_name' => 'gpt-image-2',
    'model_type' => 'image',
    'prompt' => 'contract image with references',
    'params' => [
        'size' => '1024x1536',
        'quality' => 'medium',
        'count' => 1,
        'source_images' => [
            'https://cdn.example.test/reference-a.png',
            'https://cdn.example.test/reference-b.webp',
        ],
        '_source_assets_verified' => true,
    ],
]);
assertSame('gpt-image-2', $duomiImageBody['model'] ?? '', '多米 Image2 未使用已核验模型名');
assertSame('1024x1536', $duomiImageBody['size'] ?? '', '多米 Image2 未使用已转换的合法输出尺寸');
assertSame('medium', $duomiImageBody['quality'] ?? '', '多米 Image2 未使用官方清晰度枚举');
assertSame(false, array_key_exists('n', $duomiImageBody), '多米 Image2 仍发送文档未声明的 n 字段');
assertSame([
    'https://cdn.example.test/reference-a.png',
    'https://cdn.example.test/reference-b.webp',
], $duomiImageBody['image'] ?? [], '多米 Image2 参考图未使用官方 image 数组字段');
assertSame(false, array_key_exists('image_urls', $duomiImageBody), '多米 Image2 仍发送错误的 image_urls 字段');

$singleVideoReferencePolicy = ['reference_images' => [
    'supported' => true,
    'multiple' => false,
    'max_count' => 1,
]];
$twoVideoReferencePolicy = ['reference_images' => [
    'supported' => true,
    'multiple' => true,
    'max_count' => 2,
]];
$threeVideoReferencePolicy = ['reference_images' => [
    'supported' => true,
    'multiple' => true,
    'max_count' => 3,
]];
$singleReferenceVideoPolicy = ['reference_videos' => [
    'supported' => true,
    'max_count' => 1,
    'provider_field' => 'content.video_url',
    'provider_role' => 'reference_video',
]];

$seedanceAdapter = new GenericProviderAdapter([
    'template_code' => 'duomi_seedance2',
    'base_url' => 'https://duomiapi.com/api/v3/contents/generations/tasks',
    'extra_config' => '{"protocol":"seedance"}',
]);
$seedanceBody = $build->invoke($seedanceAdapter, 'seedance', [
    'model_name' => 'doubao-seedance-2-0-260128',
    'model_type' => 'video',
    'prompt' => 'product turntable',
    'provider_policy' => $singleVideoReferencePolicy,
    'params' => [
        'video_mode' => 'image_to_video',
        'source_images' => ['https://cdn.example.test/product.jpg'],
        '_source_assets_verified' => true,
    ],
]);
assertSame('first_frame', $seedanceBody['content'][1]['role'] ?? '', 'Seedance 单图图生视频未真实传入首帧角色');
assertSame('https://cdn.example.test/product.jpg', $seedanceBody['content'][1]['image_url']['url'] ?? '', 'Seedance 丢失商品视频参考图');
$seedanceReferenceVideoBody = $build->invoke($seedanceAdapter, 'seedance', [
    'model_name' => 'doubao-seedance-2-0-260128',
    'model_type' => 'video',
    'prompt' => 'follow the reference pacing',
    'provider_policy' => $singleReferenceVideoPolicy,
    'params' => [
        'video_mode' => 'reference_to_video',
        'source_videos' => ['https://cdn.example.test/reference.mp4'],
        '_source_assets_verified' => true,
    ],
]);
assertSame('video_url', $seedanceReferenceVideoBody['content'][1]['type'] ?? '', 'Seedance 参考视频 content 类型错误');
assertSame('https://cdn.example.test/reference.mp4', $seedanceReferenceVideoBody['content'][1]['video_url']['url'] ?? '', 'Seedance 丢失参考视频 URL');
assertSame('reference_video', $seedanceReferenceVideoBody['content'][1]['role'] ?? '', 'Seedance 未使用能力快照中的参考视频角色');
assertThrows(
    fn() => $build->invoke($seedanceAdapter, 'seedance', [
        'model_name' => 'doubao-seedance-2-0-260128',
        'model_type' => 'video',
        'prompt' => 'must fail without billed capability',
        'provider_policy' => [],
        'params' => [
            'video_mode' => 'reference_to_video',
            'source_videos' => ['https://cdn.example.test/reference.mp4'],
            '_source_assets_verified' => true,
        ],
    ]),
    '缺少已计费的参考视频模型能力快照',
    'Seedance 适配器未对缺失的参考视频计费快照 fail-closed'
);
assertThrows(
    fn() => $build->invoke($seedanceAdapter, 'seedance', [
        'model_name' => 'doubao-seedance-2-0-260128',
        'model_type' => 'video',
        'prompt' => 'must not submit media as text-to-video',
        'provider_policy' => $singleReferenceVideoPolicy,
        'params' => [
            'video_mode' => 'text_to_video',
            'source_videos' => ['https://cdn.example.test/reference.mp4'],
            '_source_assets_verified' => true,
        ],
    ]),
    '不能按文生视频提交',
    'Seedance 参考视频仍可伪装成文生视频'
);

$happyHorseAdapter = new GenericProviderAdapter([
    'template_code' => 'aliyun_happyhorse_t2v',
    'base_url' => 'https://dashscope.aliyuncs.com/api/v1/services/aigc/video-generation/video-synthesis',
    'extra_config' => '{"protocol":"dashscope_video"}',
]);
$happyHorseBody = $build->invoke($happyHorseAdapter, 'dashscope_video', [
    'model_name' => 'happyhorse-1.1',
    'model_type' => 'video',
    'prompt' => 'preserve product identity',
    'provider_policy' => $twoVideoReferencePolicy,
    'params' => [
        'ratio' => '16:9',
        'quality' => '720p',
        'duration' => 5,
        'video_mode' => 'reference_to_video',
        'source_images' => [
            'https://cdn.example.test/product-front.png',
            'https://cdn.example.test/product-side.webp',
        ],
        '_source_assets_verified' => true,
    ],
]);
assertSame('happyhorse-1.1-r2v', $happyHorseBody['model'] ?? '', 'HappyHorse 多图任务未选择真实 r2v 模型');
assertSame(2, count($happyHorseBody['input']['media'] ?? []), 'HappyHorse 多张参考图未完整透传');
assertSame('reference_image', $happyHorseBody['input']['media'][0]['type'] ?? '', 'HappyHorse r2v 媒体类型错误');
assertSame('720P', $happyHorseBody['parameters']['resolution'] ?? '', 'HappyHorse 分辨率未映射为供应商大写枚举');
assertSame('16:9', $happyHorseBody['parameters']['ratio'] ?? '', 'HappyHorse T2V/R2V 比例未传给供应商');
$happyHorseI2vBody = $build->invoke($happyHorseAdapter, 'dashscope_video', [
    'model_name' => 'happyhorse-1.0',
    'model_type' => 'video',
    'prompt' => 'animate first frame',
    'provider_policy' => $singleVideoReferencePolicy,
    'params' => [
        'ratio' => '9:16',
        'quality' => '1080p',
        'duration' => 5,
        'video_mode' => 'image_to_video',
        'source_images' => ['https://cdn.example.test/first-frame.webp'],
        '_source_assets_verified' => true,
    ],
]);
assertSame('happyhorse-1.0-i2v', $happyHorseI2vBody['model'] ?? '', 'HappyHorse 单图任务未选择真实 i2v 模型');
assertSame('first_frame', $happyHorseI2vBody['input']['media'][0]['type'] ?? '', 'HappyHorse I2V 未使用首帧媒体类型');
assertSame(false, array_key_exists('ratio', $happyHorseI2vBody['parameters'] ?? []), 'HappyHorse I2V 仍发送官方不支持的 ratio');
assertThrows(
    fn() => $build->invoke($happyHorseAdapter, 'dashscope_video', [
        'model_name' => 'happyhorse-9.9',
        'model_type' => 'video',
        'prompt' => 'must fail closed',
        'provider_policy' => [],
        'params' => ['ratio' => '16:9', 'quality' => '720p', 'duration' => 5, 'video_mode' => 'text_to_video'],
    ]),
    '模型 ID 尚未通过官方文档核验',
    'HappyHorse 适配器仍按正则猜测未核验模型 ID'
);
assertThrows(
    fn() => $build->invoke($happyHorseAdapter, 'dashscope_video', [
        'model_name' => 'happyhorse-1.1',
        'model_type' => 'video',
        'prompt' => 'must follow the billed capability snapshot',
        'provider_policy' => $twoVideoReferencePolicy,
        'params' => [
            'video_mode' => 'reference_to_video',
            'source_images' => [
                'https://cdn.example.test/product-front.png',
                'https://cdn.example.test/product-side.webp',
                'https://cdn.example.test/product-back.jpg',
            ],
            '_source_assets_verified' => true,
        ],
    ]),
    '超过已计费模型能力上限',
    '视频适配器仍使用协议内置上限而非已计费能力快照'
);

$duomiVideoAdapter = new GenericProviderAdapter([
    'template_code' => 'duomi_veo_grok_video',
    'base_url' => 'https://duomiapi.com/v1/videos/generations',
    'extra_config' => '{"protocol":"duomi_video"}',
]);
$grokVideoBody = $build->invoke($duomiVideoAdapter, 'duomi_video', [
    'model_name' => 'grok-video-1.5',
    'model_type' => 'video',
    'prompt' => 'product detail motion',
    'provider_policy' => $singleVideoReferencePolicy,
    'params' => [
        'ratio' => '16:9',
        'resolution' => '720p',
        'duration' => 10,
        'video_mode' => 'image_to_video',
        'source_images' => ['https://cdn.example.test/product.png'],
        '_source_assets_verified' => true,
    ],
]);
assertSame(['https://cdn.example.test/product.png'], $grokVideoBody['image_urls'] ?? [], '多米 Grok 商品视频参考图未真实透传');
assertSame('16:9', $grokVideoBody['aspect_ratio'] ?? '', 'Grok 供应商比例与已计费快照不一致');
assertSame(10, $grokVideoBody['duration'] ?? 0, 'Grok 供应商时长与已计费快照不一致');
assertSame('720p', $grokVideoBody['quality'] ?? '', 'Grok 被适配器静默降级清晰度');
$veoImageBody = $build->invoke($duomiVideoAdapter, 'duomi_video', [
    'model_name' => 'veo3.1-fast',
    'model_type' => 'video',
    'prompt' => 'animate the first frame',
    'provider_policy' => $threeVideoReferencePolicy,
    'params' => [
        'ratio' => '9:16',
        'resolution' => '1080p',
        'duration' => 8,
        'video_mode' => 'image_to_video',
        'source_images' => ['https://cdn.example.test/first-frame.png'],
        '_source_assets_verified' => true,
    ],
]);
assertSame('FIRST&LAST', $veoImageBody['generation_type'] ?? '', 'Veo 图生视频未映射为 FIRST&LAST');
assertSame(8, $veoImageBody['duration'] ?? 0, 'Veo 适配器静默篡改固定 8 秒');
assertSame('1080p', $veoImageBody['quality'] ?? '', 'Veo 适配器静默篡改清晰度');
$veoReferenceBody = $build->invoke($duomiVideoAdapter, 'duomi_video', [
    'model_name' => 'veo3.1-pro',
    'model_type' => 'video',
    'prompt' => 'follow both references',
    'provider_policy' => $threeVideoReferencePolicy,
    'params' => [
        'ratio' => '16:9',
        'resolution' => '720p',
        'duration' => 8,
        'video_mode' => 'reference_to_video',
        'source_images' => [
            'https://cdn.example.test/reference-a.png',
            'https://cdn.example.test/reference-b.png',
        ],
        '_source_assets_verified' => true,
    ],
]);
assertSame('REFERENCE', $veoReferenceBody['generation_type'] ?? '', 'Veo 多参考图未映射为 REFERENCE');
assertThrows(
    fn() => $build->invoke($duomiVideoAdapter, 'duomi_video', [
        'model_name' => 'veo3.1-pro',
        'model_type' => 'video',
        'prompt' => 'unsupported portrait reference mode',
        'provider_policy' => $threeVideoReferencePolicy,
        'params' => [
            'ratio' => '9:16',
            'resolution' => '720p',
            'duration' => 8,
            'video_mode' => 'reference_to_video',
            'source_images' => [
                'https://cdn.example.test/reference-a.png',
                'https://cdn.example.test/reference-b.png',
            ],
            '_source_assets_verified' => true,
        ],
    ]),
    'REFERENCE 模式暂不支持 9:16',
    'Veo 适配器仍提交官方不支持的 REFERENCE + 9:16'
);
assertThrows(
    fn() => $build->invoke($duomiVideoAdapter, 'duomi_video', [
        'model_name' => 'grok-video-1.5',
        'model_type' => 'video',
        'prompt' => 'must fail closed',
        'provider_policy' => $singleVideoReferencePolicy,
        'params' => [
            'ratio' => '16:9',
            'resolution' => '720p',
            'duration' => 10,
            'video_mode' => 'text_to_video',
            'source_images' => ['https://cdn.example.test/product.png'],
            '_source_assets_verified' => true,
        ],
    ]),
    '不能按文生视频提交',
    '视频适配器在携图后仍静默走 text-to-video'
);
$bananaAdapter = new GenericProviderAdapter([
    'template_code' => 'duomi_banana',
    'base_url' => 'http://8.8.8.8/api/gemini/nano-banana?submit_auth=base-secret',
    'extra_config' => json_encode([
        'protocol' => 'banana',
        'edit_api_url' => 'http://8.8.8.8/api/gemini/nano-banana-edit?edit_auth=edit-secret',
    ], JSON_UNESCAPED_SLASHES),
]);
$bananaBody = $build->invoke($bananaAdapter, 'banana', [
    'model_name' => 'gemini-3-pro-image-preview',
    'model_type' => 'image',
    'prompt' => 'keep the product proportions',
    'params' => [
        'ratio' => '3:4',
        'size' => '2k',
        'source_images' => [
            'https://cdn.example.test/product-front.png',
            'https://cdn.example.test/product-back.png',
        ],
        '_source_assets_verified' => true,
    ],
]);
assertSame('3:4', $bananaBody['aspect_ratio'] ?? '', 'Banana 未发送已计费业务比例');
assertSame('2K', $bananaBody['image_size'] ?? '', 'Banana image_size 未来自已核验尺寸');
assertSame(2, count($bananaBody['image_urls'] ?? []), 'Banana 编辑参考图未完整透传');
assertSame(false, array_key_exists('oversea', $bananaBody), 'Banana 仍发送文档未声明的 oversea');
$midjourneyAdapter = new GenericProviderAdapter([
    'template_code' => 'duomi_midjourney',
    'base_url' => 'https://duomiapi.com/mj/submit/imagine',
    'extra_config' => '{"protocol":"duomi_midjourney"}',
]);
$midjourneyBody = $build->invoke($midjourneyAdapter, 'duomi_midjourney', [
    'model_name' => 'midjourney',
    'model_type' => 'image',
    'prompt' => 'premium product photograph',
    'params' => ['ratio' => '3:4', 'quality' => 'hd'],
]);
assertSame('generate', $midjourneyBody['action'] ?? '', 'Midjourney action 不符合创建文档');
assertSame(true, str_contains((string)($midjourneyBody['prompt'] ?? ''), '--ar 3:4'), 'Midjourney 比例未写入 prompt');
foreach (['model', 'aspect_ratio', 'quality', 'image_urls'] as $unsupportedMidjourneyField) {
    assertSame(false, array_key_exists($unsupportedMidjourneyField, $midjourneyBody), 'Midjourney 仍发送文档未声明字段：' . $unsupportedMidjourneyField);
}
assertSame(
    'http://8.8.8.8/api/gemini/nano-banana?submit_auth=base-secret',
    $submitEndpoint->invoke($bananaAdapter, ['model_type' => 'image']),
    '纯文本请求被客户端 model_type 伪造后错误选择编辑端点'
);
assertSame(
    'http://8.8.8.8/api/gemini/nano-banana-edit?edit_auth=edit-secret',
    $submitEndpoint->invoke($bananaAdapter, [
        'model_type' => 'text',
        'source_images' => [],
        'source_image' => 'https://cdn.example.test/reference.png',
        '_source_assets_verified' => true,
    ]),
    '已验证图生图素材被空别名覆盖后未选择供应商编辑端点'
);
$timeoutMessage = (string)$transportFailure->invoke(
    new GenericProviderAdapter(['template_code' => 'zhipu_glm']),
    CURLE_OPERATION_TIMEDOUT,
    'Operation timed out after 180002 milliseconds with 0 bytes received'
);
assertSame(
    '供应商连接或响应超时，本次请求结果未知。为避免重复计费，请稍后确认后再重新提交。',
    $timeoutMessage,
    '供应商超时错误未转换为中文业务提示'
);

$queryAuthAdapter = new GenericProviderAdapter([
    'template_code' => 'custom_openai',
    'base_url' => 'http://8.8.8.8/v1/submit?partner_slot=submit-query-secret',
    'api_key' => 'header-api-key',
    'extra_config' => json_encode([
        'protocol' => 'openai',
        'query_api_url' => 'http://8.8.8.8/v1/query?opaque_name={task_id}',
        'cancel_api_url' => 'http://8.8.8.8/v1/cancel?customer_value=cancel-query-secret',
    ], JSON_UNESCAPED_SLASHES),
]);
$finalEndpointCases = [
    ['submit', 'http://8.8.8.8/v1/submit?partner_slot=submit-query-secret', 'submit-query-secret'],
    ['query', 'http://8.8.8.8/v1/query?opaque_name=live-query-secret', 'live-query-secret'],
    ['cancel', 'http://8.8.8.8/v1/cancel?customer_value=cancel-query-secret', 'cancel-query-secret'],
];
foreach ($finalEndpointCases as [$operation, $finalUrl, $secret]) {
    $requestUrlSecrets->setValue($queryAuthAdapter, $querySecretsFromUrl->invoke($queryAuthAdapter, $finalUrl));
    $safeMessage = (string)$safeProviderMessage->invoke(
        $queryAuthAdapter,
        $operation . ' failed url=' . $finalUrl . ' reflected=' . $secret
    );
    assertSame(false, str_contains($safeMessage, $secret), $operation . ' 错误泄露自定义 query 鉴权值');
    assertSame(true, str_contains($safeMessage, '=***'), $operation . ' 错误未保留可排障的脱敏 query 结构');
}
$reflectionSecrets = [
    'reflected-header-api-key',
    'reflected-custom-header',
    'reflected-query-secret',
];
$reflectionAdapter = new GenericProviderAdapter([
    'template_code' => 'custom_openai',
    'base_url' => 'http://8.8.8.8/v1/submit?opaque_name=reflected-query-secret',
    'api_key' => $reflectionSecrets[0],
    'extra_config' => json_encode([
        'protocol' => 'openai',
        'edit_api_url' => 'http://8.8.8.8/v1/edit?customer_value=reflected-edit-secret',
        'headers' => ['X-Partner' => $reflectionSecrets[1]],
    ], JSON_UNESCAPED_SLASHES),
]);
$reflected = $normalize->invoke($reflectionAdapter, [
    'status' => 'succeeded',
    'text' => json_encode([
        'summary' => implode(' | ', $reflectionSecrets),
        'nested' => ['ordinary' => 'provider echoed reflected-query-secret'],
    ], JSON_UNESCAPED_SLASHES),
    'usage' => ['debug' => implode(' | ', $reflectionSecrets)],
], []);
$reflectedJson = json_encode([
    'outputs' => $reflected['outputs'] ?? [],
    'usage' => $reflected['usage'] ?? [],
], JSON_UNESCAPED_SLASHES) ?: '';
foreach ($reflectionSecrets as $secret) {
    assertSame(false, str_contains($reflectedJson, $secret), '供应商成功结果向业务输出反射凭据：' . $secret);
}
$editEcho = $normalize->invoke($reflectionAdapter, [
    'status' => 'succeeded',
    'content' => [
        'image_url' => 'http://8.8.8.8/v1/edit?customer_value=reflected-edit-secret',
    ],
], []);
assertSame([], $editEcho['outputs'] ?? null, '供应商回显 edit_api_url 被误识别为生成结果');
$executionSource = file_get_contents($sourceServer . '/app/ecom_design/service/AiExecutionService.php') ?: '';
assertSame(true, str_contains($executionSource, 'self::urlQuerySecrets((string)$endpointUrl)'), '执行 trace 未把端点 query 值加入动态密钥集合');
assertSame(true, str_contains($executionSource, 'self::interfaceSecrets($interface)'), '执行 trace 未使用接口动态密钥集合脱敏');
assertSame(true, str_contains($executionSource, 'self::sanitizeProviderResult($result, $interfaceSecrets, true)'), '供应商成功落盘后 trace 仍保留远端媒体凭据');
assertSame(true, str_contains($executionSource, 'self::sanitizeProviderResult('), 'signed_full/普通供应商结果未统一递归脱敏');

foreach ($templates as $template) {
    $isKoukoutu = ($template['code'] ?? '') === 'koukoutu_background_removal';
    $interface = [
        'template_code' => $template['code'],
        'base_url' => $template['api_url'] ?: 'https://example.test/v1/images/generations',
        'api_key' => 'contract-test-key',
        'extra_config' => json_encode([
            'protocol' => $template['protocol'],
            'query_api_url' => $template['query_api_url'],
        ], JSON_UNESCAPED_SLASHES),
    ];
    $adapter = new GenericProviderAdapter($interface);
    $model = (string)($template['model_options'][0]['value'] ?? 'custom-model');
    $modelType = in_array('video', $template['capabilities'], true)
        ? 'video'
        : (in_array('multimodal', $template['capabilities'], true)
            ? 'multimodal'
            : (in_array('text', $template['capabilities'], true) ? 'text' : 'image'));
    $body = $build->invoke($adapter, $template['protocol'], [
        'model_name' => $model,
        'model_type' => $modelType,
        'system_prompt' => 'contract system prompt',
        'negative_prompt' => '不得虚构转化率、认证或用户评价',
        'prompt' => 'contract prompt',
        'params' => [
            'ratio' => '16:9', 'quality' => '720p', 'duration' => 10, 'generate_count' => 1,
            'source_images' => $modelType === 'multimodal' ? ['https://cdn.example.test/reference.jpg'] : [],
            'source_image' => $isKoukoutu ? 'https://cdn.example.test/product.png' : '',
            '_source_assets_verified' => true,
            'temperature' => 0.35, 'max_tokens' => 1200, 'thinking' => ['type' => 'disabled'],
        ],
    ]);
    if ($isKoukoutu) {
        assertSame('background-removal', $body['model_key'] ?? '', '背景移除供应商模型未固定');
        assertSame('url', $body['response'] ?? '', '背景移除供应商结果未使用 URL 模式');
        continue;
    }
    if ($template['code'] === 'duomi_midjourney') {
        assertSame('generate', $body['action'] ?? '', 'Midjourney 未按文档生成 action');
        assertSame(true, str_contains((string)($body['prompt'] ?? ''), '--ar 16:9'), 'Midjourney 比例未进入 prompt');
        assertSame(false, array_key_exists('model', $body), 'Midjourney 仍发送文档未声明的 model');
        continue;
    }
    if (!is_array($body) || !$body || empty($body['model'])) {
        throw new RuntimeException($template['code'] . ' 未生成有效提交参数');
    }
    if (in_array($modelType, ['text', 'multimodal'], true)) {
        assertSame('system', $body['messages'][0]['role'] ?? '', $template['code'] . ' 未保留系统提示词');
        if (!str_contains((string)($body['messages'][0]['content'] ?? ''), '不得虚构转化率、认证或用户评价')) {
            throw new RuntimeException($template['code'] . ' 的 negative_prompt 未进入实际 chat system message');
        }
        assertSame(0.35, $body['temperature'] ?? null, $template['code'] . ' 未透传 temperature');
    }
    if ($modelType === 'multimodal') {
        assertSame('image_url', $body['messages'][1]['content'][1]['type'] ?? '', 'GLM 多模态参考图组包失败');
    }
}

$localFixtureDir = rtrim((string)public_path(), '/\\') . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'ecom-design-contract';
$localFixturePath = $localFixtureDir . DIRECTORY_SEPARATOR . 'vision-local.png';
if (!is_dir($localFixtureDir) && !mkdir($localFixtureDir, 0777, true) && !is_dir($localFixtureDir)) {
    throw new RuntimeException('无法创建本地视觉图片契约测试目录');
}
$fixturePng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z8e0AAAAASUVORK5CYII=', true);
if ($fixturePng === false || file_put_contents($localFixturePath, $fixturePng) === false) {
    throw new RuntimeException('无法写入本地视觉图片契约测试文件');
}
try {
    $localUrl = 'http://127.0.0.1:8000/uploads/ecom-design-contract/vision-local.png';
    $zhipuAdapter = new GenericProviderAdapter([
        'template_code' => 'zhipu_glm',
        'base_url' => 'https://open.bigmodel.cn/api/paas/v4/chat/completions',
        'api_key' => 'contract-test-key',
        'extra_config' => '{"protocol":"openai"}',
    ]);
    $zhipuBody = $build->invoke($zhipuAdapter, 'openai', [
        'model_name' => 'glm-4.6v',
        'model_type' => 'vision',
        'prompt' => 'describe image',
        'params' => ['source_images' => [$localUrl], '_source_assets_verified' => true],
    ]);
    $zhipuImage = (string)($zhipuBody['messages'][0]['content'][1]['image_url']['url'] ?? '');
    assertSame(base64_encode($fixturePng), $zhipuImage, 'GLM 本地图片未转换为原始 Base64');

    $openAiAdapter = new GenericProviderAdapter([
        'template_code' => 'custom_openai',
        'base_url' => 'https://example.test/v1/chat/completions',
        'api_key' => 'contract-test-key',
        'extra_config' => '{"protocol":"openai"}',
    ]);
    $openAiBody = $build->invoke($openAiAdapter, 'openai', [
        'model_name' => 'vision-model',
        'model_type' => 'vision',
        'prompt' => 'describe image',
        'params' => ['source_images' => [$localUrl], '_source_assets_verified' => true],
    ]);
    assertSame(
        'data:image/png;base64,' . base64_encode($fixturePng),
        $openAiBody['messages'][0]['content'][1]['image_url']['url'] ?? '',
        'OpenAI 兼容接口本地图片未转换为 Data URL'
    );

    $publicUrl = 'https://cdn.example.test/reference.png';
    $publicBody = $build->invoke($zhipuAdapter, 'openai', [
        'model_name' => 'glm-4.6v',
        'model_type' => 'vision',
        'prompt' => 'describe image',
        'params' => ['source_images' => [$publicUrl], '_source_assets_verified' => true],
    ]);
    assertSame($publicUrl, $publicBody['messages'][0]['content'][1]['image_url']['url'] ?? '', '公网图片 URL 不应被改写');
    assertThrows(
        fn() => $build->invoke($zhipuAdapter, 'openai', [
            'model_name' => 'glm-4.6v',
            'model_type' => 'vision',
            'prompt' => 'describe image',
            'params' => ['source_images' => ['http://127.0.0.1:8000/uploads/ecom-design-contract/missing.png'], '_source_assets_verified' => true],
        ]),
        '本地上传图片不存在或不可读取',
        '缺失的本地视觉图片未被提前拒绝'
    );
    $missingResult = $zhipuAdapter->submit([
        'model_name' => 'glm-4.6v',
        'model_type' => 'vision',
        'prompt' => 'describe image',
        'params' => ['source_images' => ['http://127.0.0.1:8000/uploads/ecom-design-contract/missing.png'], '_source_assets_verified' => true],
    ]);
    assertSame('failed', $missingResult['status'] ?? '', '本地图片预检失败未标准化为失败结果');
    assertSame('provider_request_invalid', $missingResult['error']['code'] ?? '', '本地图片预检失败错误码不正确');
} finally {
    @unlink($localFixturePath);
    @rmdir($localFixtureDir);
}

$adapter = new GenericProviderAdapter([
    'template_code' => 'custom_openai',
    'base_url' => 'https://example.test/v1/images/generations',
    'api_key' => 'contract-test-key',
    'extra_config' => '{"protocol":"openai"}',
]);
$fixtures = [
    [['data' => [['url' => 'https://cdn.example.test/result.png']]], 'succeeded', 'image'],
    [['id' => 'task-1', 'status' => 'queued'], 'processing', ''],
    [['status' => 'failed', 'code' => 'invalid_request', 'message' => 'bad request'], 'failed', ''],
    [['status' => 'succeeded', 'content' => ['video_url' => 'https://cdn.example.test/result.mp4', 'thumbnail_url' => 'https://cdn.example.test/provider-cover.jpg']], 'succeeded', 'video'],
    [['output' => ['task_status' => 'SUCCEEDED', 'choices' => [['message' => ['content' => [['image' => 'https://cdn.example.test/wan-result.png']]]]]]], 'succeeded', 'image'],
    [['choices' => [['message' => ['content' => 'plain response']]]], 'succeeded', 'text'],
    [['text' => [['text' => 'structured response']]], 'succeeded', 'text'],
    [['text' => 123], 'succeeded', 'json'],
];
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_WARNING | E_NOTICE);
try {
    foreach ($fixtures as [$fixture, $status, $type]) {
        $result = $normalize->invoke($adapter, $fixture, []);
        assertSame($status, $result['status'] ?? '', '状态归一化失败');
        if ($type !== '') assertSame($type, $result['outputs'][0]['type'] ?? '', '输出类型归一化失败');
        if ($type === 'video' && count($result['outputs']) !== 1) throw new RuntimeException('供应商缩略图不应进入标准输出');
        foreach ((array)($result['outputs'] ?? []) as $output) {
            if (!in_array($output['type'] ?? '', ['image', 'video', 'text', 'json'], true)) {
                throw new RuntimeException('出现非标准输出类型');
            }
        }
    }
} finally {
    restore_error_handler();
}

$seedancePrivacy = $normalize->invoke($adapter, [
    'error' => json_encode([
        'code' => 'InputImageSensitiveContentDetected.PrivacyInformation',
        'message' => 'The request failed because the input image may contain real person.',
        'type' => 'BadRequest',
    ], JSON_UNESCAPED_SLASHES),
], []);
assertSame('failed', $seedancePrivacy['status'] ?? '', 'Seedance 隐私拦截未归一化为失败状态');
assertSame('input_image_privacy_sensitive', $seedancePrivacy['error']['code'] ?? '', 'Seedance 隐私拦截缺少稳定错误码');
assertSame(
    'Seedance 拒绝了这张参考图：图片疑似包含真人或隐私信息。请改用无人像商品图、降低人物写实程度，或切换为文生视频后重新提交。',
    $seedancePrivacy['error']['message'] ?? '',
    'Seedance 隐私错误没有转换为可操作的中文提示'
);
if (str_contains((string)($seedancePrivacy['error']['message'] ?? ''), 'InputImageSensitiveContentDetected')) {
    throw new RuntimeException('Seedance 原始错误 JSON 仍直接暴露给前台');
}

$seedanceSensitive = $normalize->invoke($adapter, [
    'error' => json_encode([
        'code' => 'InputImageSensitiveContentDetected',
        'message' => 'The input image failed the content safety check.',
        'type' => 'BadRequest',
    ], JSON_UNESCAPED_SLASHES),
], []);
assertSame('input_image_sensitive', $seedanceSensitive['error']['code'] ?? '', 'Seedance 普通内容安全拒绝被误报为隐私错误');
assertSame(
    'Seedance 拒绝了这张参考图：图片未通过内容安全检查。请更换合规的商品参考图后重新提交。',
    $seedanceSensitive['error']['message'] ?? '',
    'Seedance 普通内容安全拒绝没有转换为中文提示'
);

echo 'Provider adapter contracts passed: 13 templates, normalized fixtures and Seedance privacy guidance', PHP_EOL;

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertThrows(callable $callback, string $expectedMessage, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), $expectedMessage)) {
            throw new RuntimeException($message . ' actual=' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException($message . ' expected exception');
}

foreach (['gpt-image-2.5-flare', 'gpt-image-2.5-sunburst'] as $variant) {
    $template = AiInterfaceResourceService::template('duomi_image2');
    assertSame(true, in_array($variant, array_column($template['model_options'], 'value'), true), 'Image2.5 template option missing');
    $adapter = new GenericProviderAdapter(['template_code' => 'duomi_image2']);
    $method = new ReflectionMethod($adapter, 'buildSubmitBody');
    $body = $method->invoke($adapter, 'openai', [
        'model_name' => $variant, 'prompt' => 'Product photo',
        'params' => ['size' => '3840x2160', 'quality' => 'high', 'source_images' => ['https://cdn.example.test/product.png'], '_source_assets_verified' => true],
    ]);
    assertSame($variant, $body['model'], 'Image2.5 model identifier was rewritten');
    assertSame('3840x2160', $body['size'], 'Image2.5 4K size missing');
    assertSame('high', $body['quality'], 'Image2.5 thinking depth missing');
    assertSame(['https://cdn.example.test/product.png'], $body['image'], 'Image2.5 reference image missing');
    assertSame(false, isset($body['n']), 'Duomi must not send undocumented count');
    $result = $adapter->parseCallback(['id' => 'test', 'state' => 'succeeded', 'data' => ['images' => [['url' => 'https://cdn.example.test/result.png']]]]);
    assertSame('succeeded', $result['status'], 'Image2.5 async result was not recognized');
}
