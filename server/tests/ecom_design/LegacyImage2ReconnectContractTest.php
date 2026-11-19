<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;
use app\ecom_design\service\AiModelCapabilityService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);

require_once $serverRoot . '/app/ecom_design/service/AiModelCapabilityService.php';
require_once $serverRoot . '/app/ecom_design/service/FashionToolService.php';
require_once $serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php';

$legacyModel = [
    'code' => 'builtin_image',
    'model_name' => 'gpt-image-2',
    'model_type' => 'image',
    'capabilities' => '["image_edit"]',
];
$duomiImage2 = ['template_code' => 'duomi_image2'];

assertSameValue(
    ['image', 'image_generation', 'image_edit'],
    AiModelCapabilityService::repairableLegacyImage2Capabilities($legacyModel, $duomiImage2),
    '旧租户 builtin_image 仅编辑能力未恢复普通图片生成能力'
);
assertSameValue(
    ['image', 'image_generation', 'image_edit'],
    AiModelCapabilityService::repairableLegacyImage2Capabilities(
        array_merge($legacyModel, ['capabilities' => '["image_edit","image"]']),
        $duomiImage2
    ),
    '旧租户 builtin_image 旧双能力指纹未恢复'
);
assertSameValue(
    [],
    AiModelCapabilityService::repairableLegacyImage2Capabilities(
        array_merge($legacyModel, ['code' => 'customer_image2']),
        $duomiImage2
    ),
    '客户自定义 Image2 模型被错误纳入内置能力修复'
);
assertSameValue(
    [],
    AiModelCapabilityService::repairableLegacyImage2Capabilities(
        array_merge($legacyModel, ['capabilities' => '["image"]']),
        $duomiImage2
    ),
    '未知客户能力指纹被过度修复'
);

$automaticCapabilities = new ReflectionMethod(AiInterfaceResourceService::class, 'automaticModelCapabilities');
$automaticCapabilities->setAccessible(true);
assertSameValue(
    ['image', 'image_generation', 'image_edit'],
    $automaticCapabilities->invoke(null, AiInterfaceResourceService::template('duomi_image2'), 'image', 'gpt-image-2'),
    '重新连接多米 Image2 时自动模型仍缺少 image_generation'
);

$routeUpdates = new ReflectionMethod(AiInterfaceResourceService::class, 'legacyImage2SceneRouteUpdates');
$routeUpdates->setAccessible(true);
$updates = $routeUpdates->invoke(null, [
    'model_code' => 'ai_model_image_2',
    'fallback_model_code' => 'ai_model_image_2',
    'extra_config' => json_encode([
        'selectable_model_codes' => ['banana31_flash_image', 'ai_model_image_2', 'builtin_image'],
        'model_credit_rules' => [
            'builtin_image' => ['base_credits' => 9],
            'ai_model_image_2' => ['base_credits' => 6],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
], ['ai_model_image_2' => true]);
$updatedExtra = json_decode((string)($updates['extra_config'] ?? ''), true);
assertSameValue('builtin_image', $updates['model_code'] ?? '', '旧主模型未迁移到 builtin_image');
assertSameValue('builtin_image', $updates['fallback_model_code'] ?? '', '旧兜底模型未迁移到 builtin_image');
assertSameValue(
    ['banana31_flash_image', 'builtin_image'],
    $updatedExtra['selectable_model_codes'] ?? [],
    'Image2 白名单迁移后未去重或破坏了原顺序'
);
assertSameValue(
    ['builtin_image' => ['base_credits' => 9]],
    $updatedExtra['model_credit_rules'] ?? [],
    '客户已有 builtin_image 独立价格被旧模型价格覆盖'
);
assertSameValue(
    [],
    $routeUpdates->invoke(null, [
        'model_code' => 'banana31_flash_image',
        'fallback_model_code' => '',
        'extra_config' => '{"selectable_model_codes":["banana31_flash_image"]}',
    ], ['ai_model_image_2' => true]),
    '无关场景被旧 Image2 路由修复修改'
);

$resource = (string)file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php');
$defaults = (string)file_get_contents($serverRoot . '/app/ecom_design/service/TenantDefaultDataService.php');
$installSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/update.sql');

foreach ([
    'repairLegacyImage2SceneRoutes($tenantId)' => '重新连接 Image2 后未触发旧场景路由修复',
    "trim((string)(\$builtinInterface['template_code'] ?? '')) !== FashionToolService::TEMPLATE_CODE" => '场景修复未验证目标内置接口模板',
    '!self::isConfigured($builtinInterface, $tenantId)' => '场景修复可能迁移到未配置 API Key 的目标接口',
    "if (!\$available)" => '正常工作的客户自定义 Image2 被错误迁移',
    "is_array(\$extra['selectable_model_codes'] ?? null)" => '旧场景模型白名单未迁移',
    "is_array(\$extra['model_credit_rules'] ?? null)" => '旧场景逐模型价格未迁移',
    "!array_key_exists(FashionToolService::MODEL_CODE, \$extra['model_credit_rules'])" => '已有 builtin_image 客户价格可能被旧价格覆盖',
] as $needle => $message) {
    assertContains($needle, $resource, $message);
}
assertContains(
    'AiInterfaceResourceService::repairLegacyImage2SceneRoutes($tenantId);',
    $defaults,
    '升级后首次读取租户默认数据时未兜底修复旧 Image2 场景'
);

foreach (['install.sql' => $installSql, 'update.sql' => $updateSql] as $name => $sql) {
    assertNotContains('+-- v1.5.4', $sql, $name . ' 含补丁标记导致 SQL 语法错误');
    assertContains("models.`capabilities` = '[\"image\",\"image_generation\",\"image_edit\"]'", $sql, $name . ' 未迁移旧内置 Image2 能力');
    assertContains('`ecom_v154_legacy_image2_route`', $sql, $name . ' 未建立旧 Image2 场景路由映射');
    assertContains("THEN 'builtin_image'", $sql, $name . ' 未迁移场景主模型或兜底模型');
    assertContains('CONCAT(\'"\', legacy.`legacy_model_code`, \'"\')', $sql, $name . ' 未按完整模型编码边界迁移 JSON 文本');
    assertContains("'1.6.4'", $sql, $name . ' 未写入 v1.6.4 应用版本');
}

echo 'Legacy Image2 reconnect contracts passed: generation capability, safe unavailable-route repair and v1.6.4 release backfill', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': missing=' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': unexpected=' . $needle);
    }
}

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $message . ': expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE)
            . ', actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE)
        );
    }
}
