<?php
declare(strict_types=1);

use app\ecom_design\service\AiModelCapabilityService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/AiModelCapabilityService.php';

$pollutedSeedance = [
    'code' => 'builtin_video',
    'model_name' => 'doubao-seedance-2-0-260128',
    'model_type' => 'video',
    'capabilities' => '["video","image_edit","reference_video"]',
];

crossSame(
    ['video', 'video_generation', 'reference_video'],
    AiModelCapabilityService::repairableLegacyBuiltinVideoCapabilities(
        $pollutedSeedance,
        ['template_code' => 'volcengine_seedance2']
    ),
    '火山 Seedance 内置视频模型未恢复视频生成能力'
);
crossSame(
    [],
    AiModelCapabilityService::repairableLegacyBuiltinVideoCapabilities(
        array_merge($pollutedSeedance, ['code' => 'customer_seedance']),
        ['template_code' => 'volcengine_seedance2']
    ),
    '客户自定义视频模型被错误纳入内置指纹修复'
);
crossSame(
    [],
    AiModelCapabilityService::repairableLegacyBuiltinVideoCapabilities(
        array_merge($pollutedSeedance, ['capabilities' => '["video","video_generation","reference_video"]']),
        ['template_code' => 'volcengine_seedance2']
    ),
    '正常视频模型被重复修复'
);

$sceneExtra = json_encode([
    'selectable_model_codes' => ['builtin_video', 'builtin_image', 'builtin_video'],
    'model_credit_rules' => [
        'builtin_video' => ['base_credits' => 30],
        'builtin_image' => ['base_credits' => 8],
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$cleanedSceneExtra = json_decode(
    AiModelCapabilityService::removeModelFromSceneExtraConfig($sceneExtra, 'builtin_video'),
    true
);
crossSame(['builtin_image'], $cleanedSceneExtra['selectable_model_codes'] ?? [], '图片场景仍残留视频模型或重复项');
crossSame(
    ['builtin_image' => ['base_credits' => 8]],
    $cleanedSceneExtra['model_credit_rules'] ?? [],
    '图片场景视频模型独立价格未清理或图片价格被破坏'
);
crossSame(
    '{invalid-json',
    AiModelCapabilityService::removeModelFromSceneExtraConfig('{invalid-json', 'builtin_video'),
    '无效客户 JSON 被破坏性改写'
);

foreach (['install.sql', 'update.sql'] as $file) {
    $sql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/' . $file);
    crossContains('`ecom_v154_cross_media_builtin_video`', $sql, $file . ' 缺少跨媒体能力修复范围');
    crossContains('["video","video_generation","reference_video"]', $sql, $file . ' 缺少 Seedance 规范能力');
    crossContains('由租户初始化服务使用 PHP 精确解析并清理', $sql, $file . ' 缺少 MySQL 5.6 兼容的场景清理说明');
}

$defaults = (string)file_get_contents($serverRoot . '/app/ecom_design/service/TenantDefaultDataService.php');
crossContains('repairCrossMediaSceneWhitelists($tenantId)', $defaults, '租户初始化未执行跨媒体场景清理');

$taskViews = [
    '图片任务' => (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/generation-image/index.vue'),
    '视频任务' => (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/generation-video/index.vue'),
    '分析任务' => (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/analysis-task/index.vue'),
];
foreach ($taskViews as $label => $source) {
    crossContains('type="selection"', $source, $label . '列表缺少复选框');
    crossContains('handleBatchDelete', $source, $label . '列表缺少批量删除');
    crossContains('selectedTaskIds.length', $source, $label . '没有显示已选择数量');
}
crossContains("pose_variation: '动作裂变'", $taskViews['图片任务'], '图片任务场景未中文化');
crossContains("model_background: '模特换背景'", $taskViews['图片任务'], '模特换背景场景未中文化');
crossContains("fashion_try_on: 'AI 换装'", $taskViews['图片任务'], 'AI 换装场景未中文化');
crossContains("product_video: '产品短视频'", $taskViews['视频任务'], '视频场景未中文化');

echo 'Cross-media and task operation contracts passed: canonical video repair, Chinese scenes and batch deletion', PHP_EOL;

function crossContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': missing=' . $needle);
    }
}

function crossSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ': expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE)
            . ', actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE)
        );
    }
}
