<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;
use app\ecom_design\service\FashionToolService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);

require_once $serverRoot . '/app/ecom_design/service/FashionToolService.php';
require_once $serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php';

$defaultCode = new ReflectionMethod(AiInterfaceResourceService::class, 'defaultModelCodeForTemplate');
$defaultCode->setAccessible(true);

isolationSame(
    FashionToolService::MODEL_CODE,
    $defaultCode->invoke(null, AiInterfaceResourceService::template('duomi_image2'), 'image'),
    '多米 Image2 未继续占用程序固定 builtin_image'
);
foreach ([
    'volcengine_seedream_image',
    'aliyun_wan_image',
    'duomi_banana',
    'duomi_midjourney',
] as $templateCode) {
    isolationSame(
        '',
        $defaultCode->invoke(null, AiInterfaceResourceService::template($templateCode), 'image'),
        $templateCode . ' 仍会覆盖程序固定 builtin_image'
    );
}
isolationSame(
    'builtin_video',
    $defaultCode->invoke(null, AiInterfaceResourceService::template('volcengine_seedance2'), 'video'),
    '非图片稳定路由被意外取消'
);

$restore = new ReflectionMethod(AiInterfaceResourceService::class, 'shouldRestoreProgramOwnedModel');
$restore->setAccessible(true);
$image2Template = AiInterfaceResourceService::template('duomi_image2');
isolationSame(
    ['gpt-image-2', 'gpt-image-2.5-flare', 'gpt-image-2.5-sunburst'],
    array_column($image2Template['model_options'], 'value'),
    'Image2.5 must be additive; original Image2 must stay first for default synchronization'
);
isolationSame('gpt-image-2', FashionToolService::MODEL_NAME, 'Existing fashion model binding must remain unchanged');
$contaminated = [
    'code' => FashionToolService::MODEL_CODE,
    'model_name' => 'doubao-seedream-5-0-260128',
    'model_type' => 'image',
    'interface_code' => 'volcengine_seedream_image_api',
];
isolationAssert(
    $restore->invoke(
        null,
        $contaminated,
        ['template_code' => 'volcengine_seedream_image'],
        $image2Template,
        FashionToolService::MODEL_CODE
    ) === true,
    '被火山模型污染的 builtin_image 未被识别为需要恢复'
);
isolationAssert(
    $restore->invoke(
        null,
        [
            'code' => FashionToolService::MODEL_CODE,
            'model_name' => FashionToolService::MODEL_NAME,
            'model_type' => 'image',
            'interface_code' => 'duomi_image_api',
        ],
        ['template_code' => FashionToolService::TEMPLATE_CODE],
        $image2Template,
        FashionToolService::MODEL_CODE
    ) === false,
    '正常 Image2 客户模型会被错误重建并覆盖自定义定价或参数'
);
isolationAssert(
    $restore->invoke(
        null,
        $contaminated,
        ['template_code' => 'volcengine_seedream_image'],
        AiInterfaceResourceService::template('volcengine_seedream_image'),
        FashionToolService::MODEL_CODE
    ) === false,
    '非 Image2 保存流程获得了恢复程序固定模型的权限'
);

$service = isolationRead($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php');
foreach ([
    'defaultModelCodeForTemplate($template, $modelType)',
    'shouldRestoreProgramOwnedModel(',
    'normalizeModelDefaultParams(',
] as $needle) {
    isolationContains($needle, $service, '默认模型隔离服务缺少防覆盖或完整恢复逻辑');
}

foreach (['install.sql', 'update.sql'] as $sqlFile) {
    $sql = isolationRead($projectRoot . '/app/ecom_design/database/' . $sqlFile);
    foreach ([
        'ecom_v156_image2_builtin_target',
        "BINARY models.`code` = BINARY 'builtin_image'",
        "BINARY blueprint.`model_name` = BINARY 'gpt-image-2'",
        "BINARY current_interfaces.`template_code` <> BINARY 'duomi_image2'",
        'models.`default_params` = blueprint.`default_params`',
    ] as $needle) {
        isolationContains($needle, $sql, $sqlFile . ' 缺少存量 builtin_image 污染修复门禁');
    }
}

echo "Image provider default isolation contracts passed: Image2 stays stable and contaminated tenants are repairable\n";

function isolationRead(string $path): string
{
    $content = file_get_contents($path);
    if (!is_string($content) || $content === '') {
        throw new RuntimeException('无法读取合同文件：' . $path);
    }
    return str_replace(["\r\n", "\r"], "\n", $content);
}

function isolationAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function isolationSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function isolationContains(string $needle, string $source, string $message): void
{
    if (!str_contains($source, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}
