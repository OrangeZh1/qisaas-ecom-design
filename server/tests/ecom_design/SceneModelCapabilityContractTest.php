<?php

use app\ecom_design\service\SceneModelCapabilityService;

require_once dirname(__DIR__, 2) . '/app/ecom_design/service/SceneModelCapabilityService.php';

function assertSceneCapability(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

function modelFixture(string $code, string $type, array $capabilities): array
{
    return ['code' => $code, 'model_type' => $type, 'capabilities' => $capabilities];
}

$models = [
    'builtin_image' => array_merge(
        modelFixture('builtin_image', 'image', ['image', 'image_generation', 'image_edit']),
        ['model_name' => 'gpt-image-2']
    ),
    'image2' => modelFixture('image2', 'image', ['image', 'image_generation', 'image_edit']),
    'banana' => modelFixture('banana', 'image', ['image', 'image_generation', 'image_edit', 'vision']),
    'seedream' => modelFixture('seedream', 'image', ['image', 'image_generation', 'image_edit']),
    'wan' => modelFixture('wan', 'image', ['image', 'image_generation']),
    'midjourney' => modelFixture('midjourney', 'image', ['image', 'image_generation']),
    'background' => modelFixture('background', 'image', ['image_edit', 'background_removal']),
    'glm' => modelFixture('glm', 'multimodal', ['multimodal', 'vision', 'analysis', 'image_analysis', 'prompt_reverse', 'text', 'copywriting']),
    'vision_only_multimodal' => modelFixture('vision_only_multimodal', 'multimodal', ['multimodal', 'vision', 'analysis', 'image_analysis']),
    'deepseek' => modelFixture('deepseek', 'text', ['text', 'copywriting', 'prompt_rewrite']),
    'veo' => modelFixture('veo', 'video', ['video', 'video_generation', 'reference_image']),
    'seedance' => modelFixture('seedance', 'video', ['video', 'video_generation', 'reference_video']),
    'polluted_seedance' => modelFixture('polluted_seedance', 'video', ['video', 'video_generation', 'image_generation']),
    'polluted_image' => modelFixture('polluted_image', 'image', ['image', 'image_generation', 'video_generation']),
    'polluted_analysis_video' => modelFixture('polluted_analysis_video', 'video', ['video', 'vision', 'analysis', 'image_analysis']),
    'polluted_analysis_image' => modelFixture('polluted_analysis_image', 'image', ['image', 'vision', 'analysis', 'image_analysis']),
];

$supports = static function (string $code, string $sceneType, string $taskType) use ($models): bool {
    return SceneModelCapabilityService::supports($models[$code], $sceneType, $taskType);
};

foreach (['image2', 'banana', 'seedream', 'wan', 'midjourney'] as $code) {
    assertSceneCapability($supports($code, 'image', 'main_image'), '主图生成漏掉图片生成模型：' . $code);
}
foreach (['background', 'glm', 'deepseek', 'veo'] as $code) {
    assertSceneCapability(!$supports($code, 'image', 'main_image'), '主图生成混入无关模型：' . $code);
}
assertSceneCapability(
    !$supports('polluted_seedance', 'image', 'main_image'),
    '误带 image_generation 的视频模型混入图片生成场景'
);

foreach (['image2', 'banana', 'seedream'] as $code) {
    assertSceneCapability($supports($code, 'image', 'reference_clone'), '图片编辑漏掉可编辑模型：' . $code);
}
foreach (['wan', 'midjourney', 'background', 'glm'] as $code) {
    assertSceneCapability(!$supports($code, 'image', 'reference_clone'), '图片编辑混入无关模型：' . $code);
}

assertSceneCapability($supports('background', 'image', 'background_remove'), '背景移除专用模型未入选');
foreach (['image2', 'banana', 'glm'] as $code) {
    assertSceneCapability(!$supports($code, 'image', 'background_remove'), '背景移除混入无关模型：' . $code);
}

assertSceneCapability($supports('glm', 'analysis', 'main_image_predict'), '视觉分析未显示 GLM');
assertSceneCapability(!$supports('banana', 'analysis', 'main_image_predict'), '仅有 vision 标签的生图模型不应冒充分析模型');
assertSceneCapability(!$supports('polluted_analysis_video', 'analysis', 'main_image_predict'), '误带视觉分析能力的视频模型混入分析场景');
assertSceneCapability(!$supports('polluted_analysis_image', 'analysis', 'main_image_predict'), '误带视觉分析能力的图片模型混入分析场景');
assertSceneCapability($supports('glm', 'analysis', 'viral_prompt_clone'), '提示词反推未显示 GLM');
assertSceneCapability(!$supports('deepseek', 'analysis', 'viral_prompt_clone'), '提示词反推混入普通文本模型');

foreach (['deepseek', 'glm'] as $code) {
    assertSceneCapability($supports($code, 'copywriting', 'prompt_polish'), '文案处理漏掉文本模型：' . $code);
}
assertSceneCapability(!$supports('image2', 'copywriting', 'prompt_polish'), '文案处理混入图片模型');
assertSceneCapability(!$supports('vision_only_multimodal', 'copywriting', 'prompt_polish'), '无文本能力的多模态模型混入文案处理');

foreach (['veo', 'seedance'] as $code) {
    assertSceneCapability($supports($code, 'video', 'product_video'), '产品视频漏掉视频生成模型：' . $code);
}
assertSceneCapability(!$supports('veo', 'video', 'viral_video_remix'), '爆款视频复刻混入不支持参考视频的模型');
assertSceneCapability($supports('seedance', 'video', 'viral_video_remix'), '爆款视频复刻漏掉参考视频模型');
assertSceneCapability(
    !$supports('polluted_image', 'video', 'product_video'),
    '误带 video_generation 的图片模型混入视频生成场景'
);

assertSceneCapability(!$supports('image2', 'image', 'main_image_predict'), '伪造分析 scene_type 绕过了任务类型能力边界');
assertSceneCapability($supports('glm', 'image', 'main_image_predict'), '规范任务类型未锁定为视觉分析');
assertSceneCapability(
    SceneModelCapabilityService::canonicalSceneType('image', 'competitor_compare_analyze') === 'analysis',
    '竞品视觉对比分析未锁定为规范分析场景'
);
assertSceneCapability(
    SceneModelCapabilityService::isSingleModelScene('image', 'competitor_compare_analyze'),
    '伪造竞品视觉对比 scene_type 绕过了固定单模型边界'
);
assertSceneCapability(!$supports('image2', 'image', 'competitor_compare_analyze'), '竞品视觉对比分析混入普通生图模型');
assertSceneCapability($supports('glm', 'image', 'competitor_compare_analyze'), '竞品视觉对比分析漏掉合格视觉模型');
assertSceneCapability(!$supports('veo', 'image', 'viral_video_remix'), '伪造视频复刻 scene_type 绕过了参考视频能力边界');

foreach ([['analysis', 'main_image_predict'], ['copywriting', 'prompt_polish'], ['image', 'background_remove']] as [$sceneType, $taskType]) {
    assertSceneCapability(
        SceneModelCapabilityService::isSingleModelScene($sceneType, $taskType),
        '应固定为单模型的场景仍允许多模型：' . $taskType
    );
}
foreach (['fashion_try_on', 'model_background', 'pose_variation'] as $taskType) {
    assertSceneCapability(
        SceneModelCapabilityService::isSingleModelScene('image', $taskType),
        '时尚工具未固定为单一内置 Image2：' . $taskType
    );
    assertSceneCapability(
        SceneModelCapabilityService::requiredModelCode('image', $taskType) === 'builtin_image',
        '时尚工具固定模型编码错误：' . $taskType
    );
    assertSceneCapability($supports('builtin_image', 'image', $taskType), '时尚工具漏掉内置 Image2：' . $taskType);
    foreach (['image2', 'banana', 'seedream'] as $code) {
        assertSceneCapability(!$supports($code, 'image', $taskType), '时尚工具混入非内置模型：' . $code);
    }
}
assertSceneCapability(
    SceneModelCapabilityService::matchesFixedModelProfile(
        $models['builtin_image'],
        ['template_code' => 'duomi_image2'],
        'image',
        'fashion_try_on'
    ),
    '内置多米 Image2 固定配置未被接受'
);
assertSceneCapability(
    !SceneModelCapabilityService::matchesFixedModelProfile(
        $models['builtin_image'],
        ['template_code' => 'custom_openai_image'],
        'image',
        'fashion_try_on'
    ),
    '自定义 OpenAI 图片接口绕过了时尚工具固定模板'
);
foreach ([['image', 'main_image'], ['image', 'reference_clone'], ['video', 'product_video']] as [$sceneType, $taskType]) {
    assertSceneCapability(
        !SceneModelCapabilityService::isSingleModelScene($sceneType, $taskType),
        '需要多模型选择的场景被错误固定：' . $taskType
    );
}

echo 'Scene model capability contracts passed: generation/edit/removal/analysis/copywriting/video and fixed-model boundaries', PHP_EOL;
