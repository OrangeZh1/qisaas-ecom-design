<?php
declare(strict_types=1);

use app\ecom_design\service\AiModelCapabilityService;
use app\ecom_design\service\BackgroundRemovalService;
use app\ecom_design\service\ProviderParameterGuard;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/RatioService.php';
require_once $sourceServer . '/app/ecom_design/service/DetailPageImageService.php';
require_once $sourceServer . '/app/ecom_design/service/BackgroundRemovalService.php';
require_once $sourceServer . '/app/ecom_design/service/AiModelCapabilityService.php';
require_once $sourceServer . '/app/ecom_design/service/ProviderParameterGuard.php';

$interface = [
    'code' => 'duomi_image2_verified',
    'template_code' => 'duomi_image2',
    'provider' => 'openai',
];
$model = [
    'code' => 'default_image',
    'model_name' => 'gpt-image-2',
    'model_type' => 'image',
    'interface_code' => 'duomi_image2_verified',
    'capabilities' => '["image_generation","image_edit"]',
    'default_params' => '{}',
    'max_output' => 0,
    'unit_cost' => 0,
    'status' => 1,
];

$profile = AiModelCapabilityService::effectiveProfile($model, $interface);
assertSame(true, $profile['verified'] ?? false, '多米 gpt-image-2 未识别为已核验模型');
assertSame('image', $profile['inputs']['reference_images']['provider_field'] ?? '', '参考图供应商字段不符合官方协议');
assertSame(true, $profile['inputs']['reference_images']['multiple'] ?? false, '官方多图输入能力未公开');
assertSame(10, $profile['inputs']['reference_images']['max_count'] ?? 0, '平台素材安全上限未进入有效能力');
assertSame('platform_safety_cap', $profile['inputs']['reference_images']['limit_basis'] ?? '', '平台上限被错误冒充为模型上限');
assertSame('1024x1536', $profile['output']['size_map']['slice'] ?? '', '详情分段未映射为真实供应商尺寸');
assertSame('1152x1536', $profile['output']['size_map']['3:4'] ?? '', '3:4 未映射为合法 16 倍数尺寸');
assertSame('high', $profile['output']['quality_map']['hd'] ?? '', '高清业务档未映射为供应商 high');

$normalizedDefaults = json_decode(AiModelCapabilityService::normalizeModelDefaultParams($model, $interface), true) ?: [];
assertSame('1024x1024', $normalizedDefaults['param_schema']['defaults']['size'] ?? '', '模型默认尺寸未写入真实能力配置');
assertSame(10, $normalizedDefaults['param_schema']['inputs']['reference_images']['max_count'] ?? 0, '参考图能力未写入模型默认参数');
assertSame(false, in_array('slice', array_column($normalizedDefaults['param_schema']['ratios'] ?? [], 'value'), true), '业务详情布局被错误登记为模型输出比例');

// Both Image2.5 variants share the documented image creation contract.
foreach (['gpt-image-2.5-flare', 'gpt-image-2.5-sunburst'] as $variant) {
    $variantModel = array_replace($model, ['model_name' => $variant]);
    $variantProfile = AiModelCapabilityService::effectiveProfile($variantModel, $interface);
    assertSame(true, $variantProfile['verified'] ?? false, $variant . ' must be verified');
    assertSame($profile['output'], $variantProfile['output'], $variant . ' output parameters drifted');
    assertSame($profile['inputs'], $variantProfile['inputs'], $variant . ' reference inputs drifted');
    assertContains($variant, $variantProfile['source'], 'Capability evidence must identify the variant');
    $defaults = json_decode(AiModelCapabilityService::normalizeModelDefaultParams($variantModel, $interface), true);
    assertSame('medium', $defaults['param_schema']['defaults']['quality'], 'Explicit platform quality default missing');
    assertSame('1024x1024', $defaults['param_schema']['defaults']['size'], 'Explicit platform size default missing');
}
assertSame([], AiModelCapabilityService::verifiedProfile('duomi_image2', 'gpt-image-2.5'), 'Undocumented model alias must not be accepted');
$backgroundInterface = [
    'code' => 'background_remove_api',
    'template_code' => BackgroundRemovalService::TEMPLATE_CODE,
    'provider' => 'koukoutu',
];
$backgroundModel = [
    'code' => 'background_remove_model',
    'model_name' => BackgroundRemovalService::MODEL_KEY,
    'model_type' => 'image',
    'interface_code' => 'background_remove_api',
    'default_params' => '{}',
];
$backgroundProfile = AiModelCapabilityService::effectiveProfile($backgroundModel, $backgroundInterface);
assertSame(true, $backgroundProfile['inputs']['reference_images']['supported'] ?? false, '背景移除仍被通用能力层判定为不支持参考图');
assertSame(false, $backgroundProfile['inputs']['reference_images']['multiple'] ?? true, '背景移除未限制为单图输入');
assertSame(1, $backgroundProfile['inputs']['reference_images']['max_count'] ?? 0, '背景移除参考图数量上限不正确');
assertSame('image_url', $backgroundProfile['inputs']['reference_images']['provider_field'] ?? '', '背景移除供应商图片字段不正确');
$backgroundNormalized = AiModelCapabilityService::normalizeImageProviderParams(
    [],
    [],
    $backgroundModel,
    $backgroundInterface,
    ['source_image' => '/uploads/tenant/background-source.png']
);
assertSame([], $backgroundNormalized['params'] ?? null, '背景移除能力校验意外改写通用图片输出参数');

$scene = [
    'code' => 'main_image',
    'scene_type' => 'image',
    'task_type' => 'main_image',
    'material_type' => 'main_image',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 6,
        'unit' => 'image',
        'ratios' => [['value' => '3:4', 'credits' => 0]],
        'sizes' => [
            ['value' => '1024x1024', 'credits' => 0],
            ['value' => '1536x1536', 'credits' => 2],
        ],
        'qualities' => [['value' => 'hd', 'credits' => 2]],
        'durations' => [],
        'modes' => [
            ['value' => 'text_to_image', 'credits' => 0],
            ['value' => 'image_to_image', 'credits' => 1],
        ],
    ]], JSON_UNESCAPED_SLASHES),
];
$spec = [
    'code' => 'image_3_4',
    'kind' => 'image',
    'ratio' => '3:4',
    'sizes' => ['1024x1024', '1536x1536'],
];
$request = [
    'ratio' => '3:4',
    'size' => '1536x1536',
    'quality' => 'hd',
    'source_images' => ['/uploads/tenant/reference-a.png', '/uploads/tenant/reference-b.webp'],
    'count' => 1,
    'generate_count' => 1,
];
$guarded = ProviderParameterGuard::normalize($request, $scene, $model, $spec, $interface);
assertSame('1152x1536', $guarded['provider_params']['size'] ?? '', '业务尺寸进入供应商请求，未按真实模型能力转换');
assertSame('1152x1536', $guarded['provider_params']['resolution'] ?? '', '供应商分辨率未跟随转换后尺寸');
assertSame('high', $guarded['provider_params']['quality'] ?? '', '业务清晰度未转换为真实供应商值');
assertSame('image_to_image', $guarded['provider_params']['mode'] ?? '', '携图任务未按素材形态锁定为图生图');
assertSame('1536x1536', $guarded['provider_policy']['business_params']['size'] ?? '', '计费策略未保留业务尺寸');
assertSame('hd', $guarded['provider_policy']['business_params']['quality'] ?? '', '计费策略未保留业务清晰度');
assertSame(0.0, floatval($guarded['provider_policy']['sizes'][0]['credits'] ?? -1), '未改变真实输出的旧业务尺寸档仍被加收积分');
$guardedCredits = ProviderParameterGuard::calculateCreditsFromPolicy(
    $guarded['provider_params'],
    $guarded['provider_policy'],
    'image'
);
assertSame(0.0, floatval($guardedCredits['addition'] ?? -1), '真实输出仍被叠加后台不可见的旧参数积分');
assertSame(6.0, floatval($guardedCredits['total'] ?? -1), '真实输出未按后台唯一可见价格计费');
$multiImage2Request = $request;
$multiImage2Request['count'] = 2;
$multiImage2Request['generate_count'] = 2;
$multiImage2 = ProviderParameterGuard::normalize($multiImage2Request, $scene, $model, $spec, $interface);
assertSame(2, $multiImage2['provider_params']['count'] ?? 0, '多米 Image2 业务任务数量未保留为 2 张');
assertSame('serial_single', $multiImage2['provider_policy']['image_count_mode'] ?? '', '多米 Image2 未声明为 N 次单图编排');

$lowerBusinessSizeRequest = $request;
$lowerBusinessSizeRequest['size'] = '1024x1024';
$lowerBusinessSize = ProviderParameterGuard::normalize($lowerBusinessSizeRequest, $scene, $model, $spec, $interface);
assertSame('1152x1536', $lowerBusinessSize['provider_params']['size'] ?? '', '同一 3:4 比例因旧业务尺寸档产生不同供应商输出');
$lowerBusinessSizeCredits = ProviderParameterGuard::calculateCreditsFromPolicy(
    $lowerBusinessSize['provider_params'],
    $lowerBusinessSize['provider_policy'],
    'image'
);
assertSame(
    floatval($guardedCredits['total'] ?? -1),
    floatval($lowerBusinessSizeCredits['total'] ?? -2),
    '同一真实供应商输出因无效业务尺寸档产生不同费用'
);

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
$detailRequest = [
    'ratio' => 'slice',
    'size' => '750w',
    'quality' => 'standard',
    'mode' => 'segment_generate',
    'detail_segments' => ['hero', 'selling_point'],
    'count' => 2,
    'generate_count' => 2,
];
$detail = ProviderParameterGuard::normalize(
    $detailRequest,
    $detailScene,
    $model,
    ['code' => 'image_slice', 'kind' => 'image', 'ratio' => 'slice', 'sizes' => ['750宽']],
    $interface
);
assertSame('1024x1536', $detail['provider_params']['size'] ?? '', '详情业务规格 slice/750w 被直接发送给供应商');
assertSame('medium', $detail['provider_params']['quality'] ?? '', '详情 standard 未转换为供应商 medium');

$tooMany = $request;
$tooMany['source_images'] = array_map(static fn(int $index): string => '/uploads/tenant/ref-' . $index . '.png', range(1, 11));
assertThrows(
    static fn() => ProviderParameterGuard::normalize($tooMany, $scene, $model, $spec, $interface),
    '最多支持 10 张参考图',
    '参考图数量可绕过模型与平台有效上限'
);

$unsupportedFormat = $request;
$unsupportedFormat['source_images'] = ['/uploads/tenant/animated-reference.gif'];
assertThrows(
    static fn() => ProviderParameterGuard::normalize($unsupportedFormat, $scene, $model, $spec, $interface),
    '不支持该参考图格式',
    '服务端只在 PC 校验参考图格式，创建接口仍可绕过'
);

$unsupportedModel = $model;
$unsupportedModel['model_name'] = 'custom-image-model';
assertThrows(
    static fn() => ProviderParameterGuard::normalize($request, $scene, $unsupportedModel, $spec, ['template_code' => 'custom_openai']),
    '不支持参考图输入',
    '未声明参考图能力的模型仍接受携图任务'
);

$videoReferenceCases = [
    ['duomi_seedance2', 'doubao-seedance-2-0-260128', 9, true, 'content.image_url'],
    ['volcengine_seedance2', 'doubao-seedance-2-0-260128', 9, true, 'content.image_url'],
    ['duomi_veo_grok_video', 'veo3.1-fast', 3, true, 'image_urls'],
    ['duomi_veo_grok_video', 'grok-video', 7, true, 'image_urls'],
    ['duomi_veo_grok_video', 'grok-video-1.5', 1, false, 'image_urls'],
];
foreach ($videoReferenceCases as [$templateCode, $modelName, $maxImages, $multiple, $providerField]) {
    $videoProfile = AiModelCapabilityService::effectiveProfile(
        ['model_name' => $modelName, 'default_params' => '{}'],
        ['template_code' => $templateCode]
    );
    assertSame(true, $videoProfile['input_verified'] ?? false, $templateCode . ' 未声明可审计的视频参考图输入能力');
    assertSame(true, $videoProfile['inputs']['reference_images']['supported'] ?? false, $templateCode . ' 未开放参考图输入');
    assertSame($maxImages, $videoProfile['inputs']['reference_images']['max_count'] ?? 0, $templateCode . ' 参考图数量上限不保守');
    assertSame($multiple, $videoProfile['inputs']['reference_images']['multiple'] ?? null, $templateCode . ' 多图能力声明不正确');
    assertSame($providerField, $videoProfile['inputs']['reference_images']['provider_field'] ?? '', $templateCode . ' 供应商参考图字段不可审计');
}

$veoProfile = AiModelCapabilityService::effectiveProfile(
    ['model_name' => 'veo3.1-fast', 'default_params' => '{}'],
    ['template_code' => 'duomi_veo_grok_video']
);
assertSame(['16:9', '9:16'], $veoProfile['output']['business_ratios'] ?? [], 'Veo 公开了文档未支持的输出比例');
assertSame(['720p', '1080p', '4k'], $veoProfile['output']['qualities'] ?? [], 'Veo 清晰度矩阵不符合文档');
assertSame([8], $veoProfile['output']['durations'] ?? [], 'Veo 未固定为官方 8 秒');
$veoCombinations = $veoProfile['output']['video_combinations'] ?? [];
assertSame(
    false,
    in_array(['ratio' => '9:16', 'resolution' => '720p', 'duration' => '8', 'mode' => 'reference_to_video'], $veoCombinations, true),
    'Veo REFERENCE 错误开放 9:16'
);
assertSame(
    true,
    in_array(['ratio' => '16:9', 'resolution' => '720p', 'duration' => '8', 'mode' => 'reference_to_video'], $veoCombinations, true),
    'Veo REFERENCE 合法 16:9 组合缺失'
);

$grokProfile = AiModelCapabilityService::effectiveProfile(
    ['model_name' => 'grok-video', 'default_params' => '{}'],
    ['template_code' => 'duomi_veo_grok_video']
);
$grok15Profile = AiModelCapabilityService::effectiveProfile(
    ['model_name' => 'grok-video-1.5', 'default_params' => '{}'],
    ['template_code' => 'duomi_veo_grok_video']
);
assertSame(['720p'], $grokProfile['output']['qualities'] ?? [], 'Grok 错误开放非 720p 清晰度');
assertSame([6, 10, 15, 20, 25, 30], $grokProfile['output']['durations'] ?? [], 'Grok 时长矩阵不完整');
assertSame([6, 10, 15], $grok15Profile['output']['durations'] ?? [], 'Grok 1.5 时长矩阵不正确');
assertSame(7, $grokProfile['inputs']['reference_images']['max_count'] ?? 0, 'Grok 最大参考图数量不是 7');
assertSame(1, $grok15Profile['inputs']['reference_images']['max_count'] ?? 0, 'Grok 1.5 未限制为单图');

$bananaProfile = AiModelCapabilityService::effectiveProfile(
    ['model_name' => 'gemini-3-pro-image-preview', 'default_params' => '{}'],
    ['template_code' => 'duomi_banana']
);
assertSame(10, $bananaProfile['inputs']['reference_images']['max_count'] ?? 0, 'Banana 编辑参考图上限不是 10');
assertSame(false, in_array('auto', $bananaProfile['output']['business_ratios'] ?? [], true), 'Banana 把供应商 auto 冒充为业务比例');
assertSame(true, in_array('auto', $bananaProfile['output']['provider_ratios'] ?? [], true), 'Banana 丢失供应商 auto 能力记录');

$duomiSeedanceProfile = AiModelCapabilityService::effectiveProfile(
    ['model_name' => 'doubao-seedance-2-0-260128', 'default_params' => '{}'],
    ['template_code' => 'duomi_seedance2']
);
$volcSeedanceProfile = AiModelCapabilityService::effectiveProfile(
    ['model_name' => 'doubao-seedance-2-0-260128', 'default_params' => '{}'],
    ['template_code' => 'volcengine_seedance2']
);
assertSame(true, $duomiSeedanceProfile['verified'] ?? false, '多米标准 Seedance 未登记完整已核验能力');
assertSame(true, $volcSeedanceProfile['verified'] ?? false, '火山标准 Seedance 未登记完整已核验能力');
assertSame(
    ['16:9', '4:3', '1:1', '3:4', '9:16', '21:9'],
    $volcSeedanceProfile['output']['business_ratios'] ?? [],
    'Seedance 固定业务比例矩阵不符合官方文档'
);
assertSame(true, in_array('adaptive', $volcSeedanceProfile['output']['provider_ratios'] ?? [], true), 'Seedance 丢失供应商 adaptive 能力记录');
assertSame(false, in_array('adaptive', $volcSeedanceProfile['output']['business_ratios'] ?? [], true), 'Seedance 把无法确定计费的 adaptive 冒充为固定业务比例');
assertSame(['480p', '720p', '1080p', '4k'], $volcSeedanceProfile['output']['qualities'] ?? [], 'Seedance 标准版清晰度矩阵错误');
assertSame(range(4, 15), $volcSeedanceProfile['output']['durations'] ?? [], 'Seedance 标准版固定时长矩阵错误');
assertSame(true, in_array(-1, $volcSeedanceProfile['output']['provider_durations'] ?? [], true), 'Seedance 丢失供应商自动时长能力记录');
assertSame(false, in_array(-1, $volcSeedanceProfile['output']['durations'] ?? [], true), 'Seedance 自动时长被错误开放为固定计费时长');
assertSame('720p', $volcSeedanceProfile['output']['defaults']['quality'] ?? '', 'Seedance 默认清晰度不是官方 720p');
assertSame(9, $volcSeedanceProfile['inputs']['reference_images']['max_count'] ?? 0, 'Seedance 多模态参考图上限不是 9 张');
assertSame(3, $volcSeedanceProfile['inputs']['reference_videos']['max_count'] ?? 0, 'Seedance 多模态参考视频上限不是 3 个');
assertSame(false, in_array('.webm', $volcSeedanceProfile['inputs']['reference_videos']['extensions'] ?? [], true), 'Seedance 开放了官方输入文档未声明的 WebM');
assertSame(false, str_starts_with((string)($duomiSeedanceProfile['source'] ?? ''), 'volcengine_'), '多米 Seedance 被错误标记为火山官方接口');
assertSame(true, str_starts_with((string)($volcSeedanceProfile['source'] ?? ''), 'volcengine_'), '火山 Seedance 能力证据来源不明确');

foreach (['doubao-seedance-2-0-fast-260128', 'doubao-seedance-2-0-mini-260615'] as $unverifiedSeedanceId) {
    $unverifiedSeedance = AiModelCapabilityService::effectiveProfile(
        ['model_name' => $unverifiedSeedanceId, 'default_params' => '{}'],
        ['template_code' => 'duomi_seedance2']
    );
    assertSame(false, $unverifiedSeedance['verified'] ?? false, $unverifiedSeedanceId . ' 被火山文档错误外推给多米接口');
    assertSame(false, $unverifiedSeedance['inputs']['reference_images']['supported'] ?? false, $unverifiedSeedanceId . ' 在多米模板中被前缀正则错误开放参考图能力');
    assertSame(false, $unverifiedSeedance['inputs']['reference_videos']['supported'] ?? false, $unverifiedSeedanceId . ' 在多米模板中被前缀正则错误开放参考视频能力');
    $verifiedVolcVariant = AiModelCapabilityService::effectiveProfile(
        ['model_name' => $unverifiedSeedanceId, 'default_params' => '{}'],
        ['template_code' => 'volcengine_seedance2']
    );
    assertSame(true, $verifiedVolcVariant['verified'] ?? false, $unverifiedSeedanceId . ' 火山官方精确 ID 未登记');
    assertSame(['480p', '720p'], $verifiedVolcVariant['output']['qualities'] ?? [], $unverifiedSeedanceId . ' 错误开放 1080p 或 4k');
    assertSame(range(4, 15), $verifiedVolcVariant['output']['durations'] ?? [], $unverifiedSeedanceId . ' 官方时长范围错误');
}

$verifiedVeoScene = [
    'code' => 'verified_veo_video',
    'skill_code' => 'product_video',
    'scene_type' => 'video',
    'task_type' => 'product_video',
    'material_type' => 'product_video',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 0,
        'unit' => 'task',
        'ratios' => [
            ['value' => '16:9', 'credits' => 0],
            ['value' => '9:16', 'credits' => 0],
        ],
        'modes' => [
            ['value' => 'text_to_video', 'credits' => 0],
            ['value' => 'image_to_video', 'credits' => 0],
            ['value' => 'reference_to_video', 'credits' => 0],
        ],
        'video_credit_rules' => [
            // 历史 5 秒售价必须被模型能力交集排除。
            ['resolution' => '720p', 'duration' => '5', 'credits' => 12],
            ['resolution' => '720p', 'duration' => '8', 'credits' => 20],
            ['resolution' => '1080p', 'duration' => '8', 'credits' => 30],
        ],
    ]], JSON_UNESCAPED_SLASHES),
];
$verifiedVeoModel = [
    'code' => 'verified_veo',
    'model_name' => 'veo3.1-fast',
    'model_type' => 'video',
    'interface_code' => 'verified_duomi_video',
    'default_params' => '{}',
];
$verifiedVeoInterface = [
    'code' => 'verified_duomi_video',
    'template_code' => 'duomi_veo_grok_video',
    'provider' => 'duomi_video',
    'base_url' => 'https://duomiapi.com/v1/videos/generations',
    'extra_config' => '{"protocol":"duomi_video"}',
];
$verifiedVeoSpec = ['code' => 'video_16_9', 'kind' => 'video', 'ratio' => '16:9', 'sizes' => []];
$verifiedVeoRequest = [
    'ratio' => '16:9',
    'resolution' => '720p',
    'duration' => 8,
    'mode' => 'text_to_video',
    'source_images' => [],
    'count' => 1,
    'generate_count' => 1,
];
$verifiedVeoGuarded = ProviderParameterGuard::normalize(
    $verifiedVeoRequest,
    $verifiedVeoScene,
    $verifiedVeoModel,
    $verifiedVeoSpec,
    $verifiedVeoInterface
);
assertSame('8', $verifiedVeoGuarded['provider_params']['duration'] ?? '', 'Veo 最终供应商时长不是已计费的 8 秒');
assertSame('720p', $verifiedVeoGuarded['provider_params']['resolution'] ?? '', 'Veo 最终清晰度与计费快照不一致');
assertSame(2, count($verifiedVeoGuarded['provider_policy']['video_credit_rules'] ?? []), '视频售价未与 Veo 固定 8 秒能力求交集');
assertSame(
    false,
    in_array('5', array_map(static fn(array $row): string => (string)($row['duration'] ?? ''), $verifiedVeoGuarded['provider_policy']['video_credit_rules'] ?? []), true),
    'Veo 仍保留无法执行的 5 秒售价'
);
$invalidVeoDuration = $verifiedVeoRequest;
$invalidVeoDuration['duration'] = 5;
assertThrows(
    static fn() => ProviderParameterGuard::normalize($invalidVeoDuration, $verifiedVeoScene, $verifiedVeoModel, $verifiedVeoSpec, $verifiedVeoInterface),
    '视频时长',
    'Veo 仍接受非官方 5 秒时长'
);
$invalidVeoRatioParams = [
    'ratio' => '3:4',
    'quality' => '720p',
    'duration' => '8',
    'mode' => 'text_to_video',
];
assertThrows(
    static fn() => AiModelCapabilityService::normalizeVideoProviderParams(
        $invalidVeoRatioParams,
        [],
        $verifiedVeoModel,
        $verifiedVeoInterface,
        []
    ),
    '当前真实模型不支持所选输出比例：3:4',
    'Veo 的 3:4 + 720p + 8 秒错误仍被误报为清晰度或组合问题'
);
$invalidVeoReference = $verifiedVeoRequest;
$invalidVeoReference['ratio'] = '9:16';
$invalidVeoReference['mode'] = 'reference_to_video';
$invalidVeoReference['source_images'] = ['/uploads/tenant/ref-a.jpg', '/uploads/tenant/ref-b.jpg'];
$invalidVeoReferenceSpec = ['code' => 'video_9_16', 'kind' => 'video', 'ratio' => '9:16', 'sizes' => []];
assertThrows(
    static fn() => ProviderParameterGuard::normalize(
        $invalidVeoReference,
        $verifiedVeoScene,
        $verifiedVeoModel,
        $invalidVeoReferenceSpec,
        $verifiedVeoInterface
    ),
    '不是当前真实模型支持的组合',
    'Veo REFERENCE + 9:16 未在计费前失败关闭'
);
$verifiedVeoSnapshot = [
    'version' => 2,
    'scene' => $verifiedVeoScene,
    'matched_spec' => $verifiedVeoSpec,
    'provider_params' => $verifiedVeoGuarded['provider_params'],
    'provider_policy' => $verifiedVeoGuarded['provider_policy'],
    'provider_options_by_model' => ['verified_veo' => $verifiedVeoGuarded['provider_options']],
    'provider_model_config_hashes' => ['verified_veo' => ProviderParameterGuard::modelConfigHash($verifiedVeoModel)],
    'provider_interface_config_hashes' => ['verified_veo' => ProviderParameterGuard::interfaceConfigHash($verifiedVeoInterface)],
    'credits' => ProviderParameterGuard::calculateCreditsFromPolicy(
        $verifiedVeoGuarded['provider_params'],
        $verifiedVeoGuarded['provider_policy'],
        'video'
    ),
];
$verifiedVeoSnapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($verifiedVeoSnapshot);
ProviderParameterGuard::sanitizeForExecution(
    $verifiedVeoRequest,
    $verifiedVeoSnapshot,
    $verifiedVeoModel,
    $verifiedVeoInterface
);
$changedCapabilitySnapshot = $verifiedVeoSnapshot;
$changedCapabilitySnapshot['provider_policy']['capability_profile_hash'] = str_repeat('0', 64);
$changedCapabilitySnapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($changedCapabilitySnapshot);
assertThrows(
    static fn() => ProviderParameterGuard::sanitizeForExecution(
        $verifiedVeoRequest,
        $changedCapabilitySnapshot,
        $verifiedVeoModel,
        $verifiedVeoInterface
    ),
    '模型能力档案已变化',
    'Worker 未在执行期复核模型能力 profile hash'
);
$seedanceMultimodalProfile = AiModelCapabilityService::effectiveProfile(
    ['model_name' => 'doubao-seedance-2-0-260128', 'default_params' => '{}'],
    ['template_code' => 'volcengine_seedance2']
);
assertSame(true, $seedanceMultimodalProfile['inputs']['reference_videos']['supported'] ?? false, 'Seedance 2.0 未登记参考视频能力');
assertSame(3, $seedanceMultimodalProfile['inputs']['reference_videos']['max_count'] ?? 0, 'Seedance 参考视频上限未按已核验契约收敛');
assertSame(2.0, $seedanceMultimodalProfile['inputs']['reference_videos']['min_duration_seconds'] ?? 0, 'Seedance 单个参考视频最小时长缺失');
assertSame(15.0, $seedanceMultimodalProfile['inputs']['reference_videos']['max_duration_seconds'] ?? 0, 'Seedance 参考视频时长上限缺失');
assertSame(15.0, $seedanceMultimodalProfile['inputs']['reference_videos']['max_total_duration_seconds'] ?? 0, 'Seedance 参考视频总时长上限缺失');
assertSame('content.video_url', $seedanceMultimodalProfile['inputs']['reference_videos']['provider_field'] ?? '', 'Seedance 参考视频供应商字段错误');
assertSame('reference_video', $seedanceMultimodalProfile['inputs']['reference_videos']['provider_role'] ?? '', 'Seedance 参考视频供应商角色错误');
foreach (['happyhorse-1.1', 'happyhorse-1.0'] as $happyHorseModelName) {
    $happyHorseProfile = AiModelCapabilityService::effectiveProfile(
        ['model_name' => $happyHorseModelName, 'default_params' => '{}'],
        ['template_code' => 'aliyun_happyhorse_t2v']
    );
    assertSame(true, $happyHorseProfile['verified'] ?? false, $happyHorseModelName . ' 官方能力未登记');
    assertSame(['480p', '720p', '1080p'], $happyHorseProfile['output']['qualities'] ?? [], $happyHorseModelName . ' 清晰度枚举错误');
    assertSame(range(3, 15), $happyHorseProfile['output']['durations'] ?? [], $happyHorseModelName . ' 3-15 秒整数时长未完整开放');
    assertSame(9, $happyHorseProfile['inputs']['reference_images']['max_count'] ?? 0, $happyHorseModelName . ' R2V 参考图上限错误');
    assertSame('input.media', $happyHorseProfile['inputs']['reference_images']['provider_field'] ?? '', $happyHorseModelName . ' 图片供应商字段错误');
    assertSame(false, $happyHorseProfile['inputs']['reference_videos']['supported'] ?? false, $happyHorseModelName . ' 被错误开放参考视频能力');
    assertSame(1, $happyHorseProfile['output']['mode_input_limits']['image_to_video']['images_min'] ?? 0, $happyHorseModelName . ' I2V 未要求首帧');
    assertSame(1, $happyHorseProfile['output']['mode_input_limits']['image_to_video']['images_max'] ?? 0, $happyHorseModelName . ' I2V 未限制为单张首帧');
}
$happyHorseModel = ['model_name' => 'happyhorse-1.1', 'default_params' => '{}'];
$happyHorseInterface = ['template_code' => 'aliyun_happyhorse_t2v'];
foreach ([
    [['ratio' => '2:1', 'quality' => '720p', 'duration' => '5', 'mode' => 'text_to_video'], '当前真实模型不支持所选输出比例：2:1'],
    [['ratio' => '16:9', 'quality' => '4k', 'duration' => '5', 'mode' => 'text_to_video'], '当前真实模型不支持所选清晰度：4k'],
    [['ratio' => '16:9', 'quality' => '720p', 'duration' => '2', 'mode' => 'text_to_video'], '当前真实模型不支持所选视频时长：2'],
    [['ratio' => '16:9', 'quality' => '720p', 'duration' => '5', 'mode' => 'video_extend'], '当前真实模型不支持所选生成方式：video_extend'],
] as [$invalidHappyHorseParams, $expectedHappyHorseError]) {
    assertThrows(
        static fn() => AiModelCapabilityService::normalizeVideoProviderParams(
            $invalidHappyHorseParams,
            [],
            $happyHorseModel,
            $happyHorseInterface,
            []
        ),
        $expectedHappyHorseError,
        'HappyHorse 单维度错误未准确定位'
    );
}
assertThrows(
    static fn() => AiModelCapabilityService::normalizeVideoProviderParams(
        ['ratio' => '16:9', 'quality' => '720p', 'duration' => '5', 'mode' => 'image_to_video'],
        [],
        $happyHorseModel,
        $happyHorseInterface,
        []
    ),
    '要求参考图数量为 1-1 张',
    'HappyHorse I2V 缺少首帧时未在提交前失败关闭'
);

foreach (['wan2.6-t2i', 'wan2.5-t2i-preview'] as $wanModelName) {
    $wanProfile = AiModelCapabilityService::effectiveProfile(
        ['model_name' => $wanModelName, 'default_params' => '{}'],
        ['template_code' => 'aliyun_wan_image']
    );
    assertSame(true, $wanProfile['verified'] ?? false, $wanModelName . ' 官方能力未登记');
    assertSame('1280x1280', $wanProfile['output']['size_map']['1:1'] ?? '', $wanModelName . ' 默认推荐尺寸错误');
    assertSame('1696x960', $wanProfile['output']['size_map']['16:9'] ?? '', $wanModelName . ' 16:9 推荐尺寸错误');
    assertSame(false, $wanProfile['inputs']['reference_images']['supported'] ?? true, $wanModelName . ' 文生图接口被错误开放参考图');
}
$wanNormalized = AiModelCapabilityService::normalizeImageProviderParams(
    ['ratio' => '16:9', 'size' => '1280x1280'],
    [],
    ['model_name' => 'wan2.6-t2i', 'default_params' => '{}'],
    ['template_code' => 'aliyun_wan_image'],
    []
);
assertSame('1696x960', $wanNormalized['params']['size'] ?? '', 'Wan 16:9 未在供应商提交前转换为推荐尺寸');

foreach (['doubao-seedream-5-0-260128', 'doubao-seedream-4-5-251128'] as $seedreamModelName) {
    $seedreamProfile = AiModelCapabilityService::effectiveProfile(
        ['model_name' => $seedreamModelName, 'default_params' => '{}'],
        ['template_code' => 'volcengine_seedream_image']
    );
    assertSame(true, $seedreamProfile['verified'] ?? false, $seedreamModelName . ' 官方能力未登记');
    assertSame('2560x1440', $seedreamProfile['output']['size_map']['16:9'] ?? '', $seedreamModelName . ' 16:9 未映射为合法精确尺寸');
    assertSame('image', $seedreamProfile['inputs']['reference_images']['provider_field'] ?? '', $seedreamModelName . ' 参考图字段不是官方 image');
    assertSame(10, $seedreamProfile['inputs']['reference_images']['max_count'] ?? 0, $seedreamModelName . ' 未收敛到平台 10 张安全上限');
    assertSame(
        $seedreamModelName === 'doubao-seedream-5-0-260128' ? ['2K', '3K', '4K'] : ['2K', '4K'],
        $seedreamProfile['output']['provider_size_tiers'] ?? [],
        $seedreamModelName . ' 官方尺寸档位错误'
    );
}
foreach (['doubao-seedream-5-0-lite', 'doubao-seedream-4-5'] as $legacySeedreamGuess) {
    $legacySeedreamProfile = AiModelCapabilityService::effectiveProfile(
        ['model_name' => $legacySeedreamGuess, 'default_params' => '{}'],
        ['template_code' => 'volcengine_seedream_image']
    );
    assertSame(false, $legacySeedreamProfile['verified'] ?? false, $legacySeedreamGuess . ' 历史猜测 ID 被错误标记为官方已核验');
}

$configuredSingleModel = [
    'model_name' => 'configured-video-model',
    'default_params' => json_encode(['param_schema' => ['inputs' => ['reference_images' => [
        'supported' => true,
        'multiple' => false,
        // 管理员历史数据即使误填更大值，effective capability 也必须收敛为单图。
        'max_count' => 9,
        'max_bytes' => 1048576,
        'mime_types' => ['image/jpeg', 'image/png'],
        'extensions' => ['.jpg', '.png'],
    ]]]], JSON_UNESCAPED_SLASHES),
];
$configuredSingleProfile = AiModelCapabilityService::effectiveProfile(
    $configuredSingleModel,
    ['template_code' => 'custom_video_contract']
);
assertSame(false, $configuredSingleProfile['inputs']['reference_images']['multiple'] ?? true, '单图能力被错误提升为多图');
assertSame(1, $configuredSingleProfile['inputs']['reference_images']['max_count'] ?? 0, '单图模型未将错误的 max_count 收敛为 1');
assertThrows(
    static fn() => AiModelCapabilityService::referenceInputAudit(
        ['source_images' => ['/uploads/tenant/a.jpg', '/uploads/tenant/b.png']],
        $configuredSingleModel,
        ['template_code' => 'custom_video_contract']
    ),
    '最多支持 1 张参考图',
    '服务端只读取 max_count，未同时尊重 multiple=false'
);
$disabledReference = AiModelCapabilityService::normalizeReferenceCapability([
    'supported' => false,
    'multiple' => true,
    'max_count' => 9,
]);
assertSame(0, $disabledReference['max_count'] ?? -1, '不支持参考图的模型仍保留有效上限');
assertSame(false, $disabledReference['multiple'] ?? true, '不支持参考图的模型仍声明多图');

$videoScene = [
    'code' => 'product_video',
    'skill_code' => 'product_video',
    'scene_type' => 'video',
    'task_type' => 'product_video',
    'material_type' => 'product_video',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 0,
        'unit' => 'task',
        'ratios' => [['value' => '9:16', 'credits' => 0]],
        'modes' => [
            ['value' => 'text_to_video', 'credits' => 0],
            ['value' => 'image_to_video', 'credits' => 0],
            ['value' => 'reference_to_video', 'credits' => 0],
        ],
        'video_credit_rules' => [
            ['resolution' => '720p', 'duration' => '5', 'credits' => 20],
        ],
    ]], JSON_UNESCAPED_SLASHES),
];
$videoModel = [
    'code' => 'default_video',
    'model_name' => 'configured-video-model',
    'model_type' => 'video',
    'interface_code' => 'happyhorse_default',
    'capabilities' => '["video_generation"]',
    'default_params' => json_encode(['param_schema' => [
        'ratios' => [['value' => '9:16']],
        'qualities' => [['value' => '720p']],
        'durations' => [['value' => '5']],
        'modes' => [
            ['value' => 'text_to_video'],
            ['value' => 'image_to_video'],
            ['value' => 'reference_to_video'],
        ],
        'defaults' => ['ratio' => '9:16', 'quality' => '720p', 'duration' => '5', 'mode' => 'text_to_video'],
        'inputs' => ['reference_images' => [
            'supported' => true,
            'multiple' => true,
            'max_count' => 9,
            'max_bytes' => 10485760,
            'mime_types' => ['image/jpeg', 'image/png', 'image/webp'],
            'extensions' => ['.jpg', '.jpeg', '.png', '.webp'],
            'provider_field' => 'input.media',
        ]],
    ]], JSON_UNESCAPED_SLASHES),
    'max_output' => 0,
    'unit_cost' => 0,
    'status' => 1,
];
$videoInterface = [
    'code' => 'happyhorse_default',
    'template_code' => 'custom_video_contract',
    'provider' => 'dashscope_video',
    'base_url' => 'https://dashscope.aliyuncs.com/api/v1/services/aigc/video-generation/video-synthesis',
    'api_key' => 'contract-key',
    'extra_config' => '{"protocol":"dashscope_video"}',
    'status' => 1,
];
$videoSpec = ['code' => 'video_9_16', 'kind' => 'video', 'ratio' => '9:16', 'sizes' => []];
$mergedVideoProfile = AiModelCapabilityService::effectiveProfile($videoModel, $videoInterface);
assertSame(['9:16'], $mergedVideoProfile['output']['business_ratios'] ?? [], '已核验视频参考图能力覆盖了租户输出比例');
assertSame(['720p'], $mergedVideoProfile['output']['qualities'] ?? [], '已核验视频参考图能力覆盖了租户清晰度');
assertSame([5], $mergedVideoProfile['output']['durations'] ?? [], '已核验视频参考图能力覆盖了租户时长');
assertSame(
    ['text_to_video', 'image_to_video', 'reference_to_video'],
    $mergedVideoProfile['output']['modes'] ?? [],
    '已核验视频参考图能力覆盖了租户生成方式'
);
$videoRequest = [
    'ratio' => '9:16',
    'resolution' => '720p',
    'duration' => 5,
    'source_images' => ['/uploads/tenant/video-a.jpg', '/uploads/tenant/video-b.webp'],
    'count' => 1,
    'generate_count' => 1,
];
$videoGuarded = ProviderParameterGuard::normalize($videoRequest, $videoScene, $videoModel, $videoSpec, $videoInterface);
assertSame('reference_to_video', $videoGuarded['provider_params']['mode'] ?? '', '多张视频参考图未自动锁定 reference_to_video');
assertSame('reference_to_video', $videoGuarded['provider_params']['video_mode'] ?? '', '供应商视频方式未同步 reference_to_video');
assertSame(2, $videoGuarded['provider_policy']['reference_image_count'] ?? 0, '视频参考图数量未写入计费快照');
assertSame(64, strlen((string)($videoGuarded['provider_policy']['reference_image_hash'] ?? '')), '视频参考图审计哈希缺失');

$singleVideoRequest = $videoRequest;
$singleVideoRequest['source_images'] = ['/uploads/tenant/video-a.jpg'];
$singleVideo = ProviderParameterGuard::normalize($singleVideoRequest, $videoScene, $videoModel, $videoSpec, $videoInterface);
assertSame('image_to_video', $singleVideo['provider_params']['mode'] ?? '', '单张视频参考图未自动锁定 image_to_video');
$textVideoRequest = $videoRequest;
$textVideoRequest['source_images'] = [];
$textVideo = ProviderParameterGuard::normalize($textVideoRequest, $videoScene, $videoModel, $videoSpec, $videoInterface);
assertSame('text_to_video', $textVideo['provider_params']['mode'] ?? '', '无参考图视频未锁定 text_to_video');
assertSame([], $textVideo['provider_policy']['reference_images'] ?? null, '纯文生视频快照仍因未使用的参考图能力阻断兜底模型');
assertSame([], $textVideo['provider_policy']['reference_videos'] ?? null, '纯文生视频快照仍因未使用的参考视频能力阻断兜底模型');

$viralScene = $videoScene;
$viralScene['code'] = 'viral_video_remix';
$viralScene['skill_code'] = 'viral_remix';
$viralScene['task_type'] = 'viral_video_remix';
$viralScene['material_type'] = 'viral_video_remix';
assertThrows(
    static fn() => ProviderParameterGuard::normalize($textVideoRequest, $viralScene, $videoModel, $videoSpec, $videoInterface),
    '爆款视频复刻必须上传参考视频',
    'viral/remix 场景在没有参考视频时未失败关闭'
);

$seedanceModel = $videoModel;
$seedanceModel['code'] = 'seedance_video';
$seedanceModel['model_name'] = 'doubao-seedance-2-0-260128';
$seedanceModel['interface_code'] = 'seedance_default';
$seedanceInterface = $videoInterface;
$seedanceInterface['code'] = 'seedance_default';
$seedanceInterface['template_code'] = 'volcengine_seedance2';
$seedanceInterface['provider'] = 'seedance';
$seedanceInterface['base_url'] = 'https://ark.cn-beijing.volces.com/api/v3/contents/generations/tasks';
$seedanceInterface['extra_config'] = '{"protocol":"seedance"}';
$referenceVideoRequest = $textVideoRequest;
$referenceVideoRequest['source_videos'] = ['/uploads/tenant/reference.mp4'];
$referenceVideoGuarded = ProviderParameterGuard::normalize(
    $referenceVideoRequest,
    $viralScene,
    $seedanceModel,
    $videoSpec,
    $seedanceInterface
);
assertSame('reference_to_video', $referenceVideoGuarded['provider_params']['mode'] ?? '', '真实参考视频未锁定 reference_to_video');
assertSame(1, $referenceVideoGuarded['provider_policy']['reference_video_count'] ?? 0, '参考视频数量未写入计费快照');
assertSame(64, strlen((string)($referenceVideoGuarded['provider_policy']['reference_video_hash'] ?? '')), '参考视频审计哈希缺失');
assertSame('content.video_url', $referenceVideoGuarded['provider_policy']['reference_videos']['provider_field'] ?? '', '计费快照缺少参考视频供应商字段');
$unknownVideoModel = $seedanceModel;
$unknownVideoModel['model_name'] = 'unknown-video-model';
assertThrows(
    static fn() => ProviderParameterGuard::normalize($referenceVideoRequest, $viralScene, $unknownVideoModel, $videoSpec, $seedanceInterface),
    '不支持参考视频输入',
    '未知模型未对参考视频 fail-closed'
);
$fakeReferenceVideo = $referenceVideoRequest;
$fakeReferenceVideo['source_videos'] = ['/uploads/tenant/reference.jpg'];
assertThrows(
    static fn() => ProviderParameterGuard::normalize($fakeReferenceVideo, $viralScene, $seedanceModel, $videoSpec, $seedanceInterface),
    '不支持该参考视频格式',
    '参考视频扩展名只由前端校验'
);
$referenceVideoSnapshot = [
    'version' => 2,
    'scene' => $viralScene,
    'matched_spec' => $videoSpec,
    'provider_params' => $referenceVideoGuarded['provider_params'],
    'provider_policy' => $referenceVideoGuarded['provider_policy'],
    'provider_options_by_model' => ['seedance_video' => $referenceVideoGuarded['provider_options']],
    'provider_model_config_hashes' => ['seedance_video' => ProviderParameterGuard::modelConfigHash($seedanceModel)],
    'provider_interface_config_hashes' => ['seedance_video' => ProviderParameterGuard::interfaceConfigHash($seedanceInterface)],
    'credits' => ProviderParameterGuard::calculateCreditsFromPolicy(
        $referenceVideoGuarded['provider_params'],
        $referenceVideoGuarded['provider_policy'],
        'video'
    ),
];
$referenceVideoSnapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($referenceVideoSnapshot);
$executionReferenceVideo = ProviderParameterGuard::sanitizeForExecution(
    $referenceVideoRequest,
    $referenceVideoSnapshot,
    $seedanceModel,
    $seedanceInterface
);
assertSame($referenceVideoRequest['source_videos'], $executionReferenceVideo['request_params']['source_videos'] ?? [], 'Worker 执行校验丢失参考视频');
assertSame($referenceVideoGuarded['provider_policy'], $executionReferenceVideo['provider_policy'] ?? [], 'Worker 未向适配器传递已计费参考视频能力');
$missingExecutionReferenceVideo = $referenceVideoRequest;
unset($missingExecutionReferenceVideo['source_videos']);
assertThrows(
    static fn() => ProviderParameterGuard::sanitizeForExecution($missingExecutionReferenceVideo, $referenceVideoSnapshot, $seedanceModel, $seedanceInterface),
    '爆款视频复刻必须上传参考视频',
    'Worker 未对爆款复刻缺少参考视频独立失败关闭'
);
$tamperedReferenceVideo = $referenceVideoRequest;
$tamperedReferenceVideo['source_videos'] = ['/uploads/tenant/replaced.mp4'];
assertThrows(
    static fn() => ProviderParameterGuard::sanitizeForExecution($tamperedReferenceVideo, $referenceVideoSnapshot, $seedanceModel, $seedanceInterface),
    '任务参考视频与已计费供应商参数快照不一致',
    'Worker 未拦截创建后被替换的参考视频'
);

$videoSnapshot = [
    'version' => 2,
    'scene' => $videoScene,
    'matched_spec' => $videoSpec,
    'provider_params' => $videoGuarded['provider_params'],
    'provider_policy' => $videoGuarded['provider_policy'],
    'provider_options_by_model' => ['default_video' => $videoGuarded['provider_options']],
    'provider_model_config_hashes' => ['default_video' => ProviderParameterGuard::modelConfigHash($videoModel)],
    'provider_interface_config_hashes' => ['default_video' => ProviderParameterGuard::interfaceConfigHash($videoInterface)],
    'credits' => ProviderParameterGuard::calculateCreditsFromPolicy(
        $videoGuarded['provider_params'],
        $videoGuarded['provider_policy'],
        'video'
    ),
];
$videoSnapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($videoSnapshot);
$executionVideo = ProviderParameterGuard::sanitizeForExecution($videoRequest, $videoSnapshot, $videoModel, $videoInterface);
assertSame($videoRequest['source_images'], $executionVideo['request_params']['source_images'] ?? [], 'Worker 执行校验丢失视频参考图');
assertSame($videoGuarded['provider_policy'], $executionVideo['provider_policy'] ?? [], 'Worker 未把已计费能力策略交给供应商适配器');
$tamperedVideo = $videoRequest;
$tamperedVideo['source_images'][1] = '/uploads/tenant/replaced.png';
assertThrows(
    static fn() => ProviderParameterGuard::sanitizeForExecution($tamperedVideo, $videoSnapshot, $videoModel, $videoInterface),
    '任务参考图与已计费供应商参数快照不一致',
    'Worker 未拦截创建后被替换的视频参考图'
);
$tooManyHappyHorse = $videoRequest;
$tooManyHappyHorse['source_images'] = array_map(static fn(int $index): string => '/uploads/tenant/video-' . $index . '.jpg', range(1, 10));
assertThrows(
    static fn() => ProviderParameterGuard::normalize($tooManyHappyHorse, $videoScene, $videoModel, $videoSpec, $videoInterface),
    '最多支持 9 张参考图',
    'HappyHorse 视频参考图上限可被绕过'
);
$badVideoFormat = $singleVideoRequest;
$badVideoFormat['source_images'] = ['/uploads/tenant/video.gif'];
assertThrows(
    static fn() => ProviderParameterGuard::normalize($badVideoFormat, $videoScene, $videoModel, $videoSpec, $videoInterface),
    '不支持该参考图格式',
    '视频参考图格式仅由 PC 校验，服务端可绕过'
);

foreach (['install.sql', 'update.sql'] as $sqlName) {
    $sql = file_get_contents(dirname($sourceServer) . '/app/ecom_design/database/' . $sqlName) ?: '';
    assertContains("interfaces.`template_code` = 'duomi_image2'", $sql, $sqlName . ' 未按真实接口模板定向升级模型能力');
    assertContains('"provider_field":"image"', $sql, $sqlName . ' 未登记官方参考图字段');
    assertContains('"limit_basis":"platform_safety_cap"', $sql, $sqlName . ' 未区分平台安全上限与模型上限');
    assertContains('"slice":"1024x1536"', $sql, $sqlName . ' 未升级详情业务规格转换');
    assertContains('"multiple":false,"max_count":1,"limit_basis":"provider_contract"', $sql, $sqlName . ' 未登记背景移除单图输入契约');
    assertContains('"provider_field":"image_url"', $sql, $sqlName . ' 未登记背景移除供应商图片字段');
}

echo 'AI model capability contracts passed: verified sizes, qualities, references and provider policy', PHP_EOL;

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

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}
