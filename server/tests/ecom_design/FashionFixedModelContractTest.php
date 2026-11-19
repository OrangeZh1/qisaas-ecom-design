<?php
declare(strict_types=1);

use app\ecom_design\service\SceneModelCapabilityService;
use app\ecom_design\service\SkillResolverService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/SceneModelCapabilityService.php';
require_once $serverRoot . '/app/ecom_design/service/SkillResolverService.php';

$builtin = [
    'code' => 'builtin_image',
    'model_name' => 'gpt-image-2',
    'model_type' => 'image',
    'capabilities' => ['image', 'image_generation', 'image_edit'],
];
$duomi = ['template_code' => 'duomi_image2'];

foreach (['fashion_try_on', 'model_background', 'pose_variation'] as $taskType) {
    fashionFixedAssert(SceneModelCapabilityService::requiredModelCode('image', $taskType) === 'builtin_image', '固定模型编码错误：' . $taskType);
    fashionFixedAssert(SceneModelCapabilityService::isSingleModelScene('image', $taskType), '时尚场景仍允许多模型：' . $taskType);
    fashionFixedAssert(SceneModelCapabilityService::supports($builtin, 'image', $taskType), '内置 Image2 未通过场景能力：' . $taskType);
    fashionFixedAssert(SceneModelCapabilityService::matchesFixedModelProfile($builtin, $duomi, 'image', $taskType), '多米 Image2 固定配置不匹配：' . $taskType);
    fashionFixedAssert(!SceneModelCapabilityService::supports(array_merge($builtin, ['code' => 'banana31_flash_image']), 'image', $taskType), 'Banana 被错误放入时尚场景：' . $taskType);
    fashionFixedAssert(!SceneModelCapabilityService::supports(array_merge($builtin, ['code' => 'seedream50_lite']), 'image', $taskType), 'Seedream 被错误放入时尚场景：' . $taskType);
    fashionFixedAssert(!SceneModelCapabilityService::matchesFixedModelProfile($builtin, ['template_code' => 'custom_openai'], 'image', $taskType), '自定义 OpenAI 接口绕过固定模板：' . $taskType);
    fashionFixedAssert(!SceneModelCapabilityService::matchesFixedModelProfile(array_merge($builtin, ['model_name' => 'gpt-image-2-all']), $duomi, 'image', $taskType), '其他中转站模型名绕过固定服务商模型：' . $taskType);
}

$selectable = new ReflectionMethod(SkillResolverService::class, 'selectableModelCodes');
$selectable->setAccessible(true);
fashionFixedAssert(
    $selectable->invoke(null, [
        'scene_type' => 'image',
        'task_type' => 'fashion_try_on',
        'model_code' => 'banana31_flash_image',
        'fallback_model_code' => 'seedream50_lite',
        'extra_config' => '{"selectable_model_codes":["custom_image2"]}',
    ]) === ['builtin_image'],
    '运行时未覆盖旧错误主模型、兜底模型或自定义白名单'
);

$sources = [
    'save' => fixedRead($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiSceneAssignmentLogic.php'),
    'public' => fixedRead($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php'),
    'models' => fixedRead($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiModelLogic.php'),
    'resolver' => fixedRead($serverRoot . '/app/ecom_design/service/SkillResolverService.php'),
    'ui' => fixedRead($projectRoot . '/tenant/ecom_design/views/ai-scene-assignment/index.vue'),
    'install' => fixedRead($projectRoot . '/app/ecom_design/database/install.sql'),
    'update' => fixedRead($projectRoot . '/app/ecom_design/database/update.sql'),
    'manifest' => fixedRead($projectRoot . '/app/ecom_design/manifest.json'),
    'package' => fixedRead($projectRoot . '/pc/package.json'),
];

foreach (['save', 'public', 'models', 'resolver'] as $key) {
    fashionFixedContains('matchesFixedModelProfile(', $sources[$key], $key . ' 缺少固定服务商配置校验');
}
fashionFixedContains("\$params['model_code'] = \$requiredModelCode;", $sources['save'], '保存端未强制 builtin_image');
fashionFixedContains("\$params['model_code'] = \$requiredModelCode;", $sources['resolver'], '运行时未忽略旧错误模型');
fashionFixedContains("const FASHION_MODEL_CODE = 'builtin_image'", $sources['ui'], '租户后台未锁定内置 Image2');
fashionFixedContains(':disabled="isFashionFixedScene"', $sources['ui'], '租户后台仍可修改时尚主模型');
fashionFixedContains('不支持自定义接口、兜底模型或客户切换模型', $sources['ui'], '租户后台缺少固定策略说明');
foreach (['fashion_try_on', 'model_background', 'pose_variation'] as $taskType) {
    fashionFixedContains($taskType, $sources['ui'], '租户后台缺少时尚场景选项：' . $taskType);
    fashionFixedContains($taskType, $sources['update'], '升级 SQL 未修复时尚场景：' . $taskType);
}
fashionFixedContains('ecom_v153_fashion_scene_price', $sources['update'], '升级 SQL 未保留客户基础积分');
fashionFixedContains('"selectable_model_codes":["builtin_image"]', $sources['install'], '新装 SQL 未收敛时尚模型白名单');
fashionFixedContains("SET `version` = '1.6.4'", $sources['update'], '升级 SQL 版本不是 1.6.4');
fashionFixedContains('"version": "1.6.4"', $sources['manifest'], '应用清单版本不是 1.6.4');
fashionFixedContains('"version": "1.6.4"', $sources['package'], 'PC 版本不是 1.6.4');

echo "Fashion fixed-model contracts passed: builtin Duomi Image2 only, legacy repair and v1.6.4 release backfill\n";

function fixedRead(string $path): string
{
    $source = file_get_contents($path);
    if (!is_string($source) || $source === '') throw new RuntimeException('无法读取合同文件：' . $path);
    return str_replace(["\r\n", "\r"], "\n", $source);
}

function fashionFixedAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function fashionFixedContains(string $needle, string $source, string $message): void
{
    if (!str_contains($source, $needle)) throw new RuntimeException($message . ' missing=' . $needle);
}
