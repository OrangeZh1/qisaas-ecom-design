<?php
declare(strict_types=1);

use app\api\logic\app\ecom_design\AppDataLogic;
use app\tenantapi\logic\app\ecom_design\MaterialTypeLogic;
use app\tenantapi\validate\app\ecom_design\MaterialTypeValidate;

$sourceServer = dirname(__DIR__, 2);
$runtimeServer = rtrim((string)(getenv('QISAAS_SERVER_ROOT') ?: $sourceServer), '/\\');
$autoload = $runtimeServer . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('缺少框架运行时，请设置 QISAAS_SERVER_ROOT 指向含 vendor 的 server 目录');
}
require $autoload;
require_once $sourceServer . '/app/api/logic/app/ecom_design/AppDataLogic.php';
require_once $sourceServer . '/app/tenantapi/logic/app/ecom_design/BaseEdCrudLogic.php';
require_once $sourceServer . '/app/tenantapi/logic/app/ecom_design/MaterialTypeLogic.php';
require_once $sourceServer . '/app/tenantapi/validate/app/ecom_design/BaseEdCrudValidate.php';
require_once $sourceServer . '/app/tenantapi/validate/app/ecom_design/MaterialTypeValidate.php';
$app = new think\App();
$app->initialize();

$targetMethod = privateMethod(AppDataLogic::class, 'materialTarget');
assertSame('/studio/replica', $targetMethod->invoke(null, '/studio/reference', 'image'), '历史参考图路径未兼容到真实 PC 路由');
assertSame('/studio/sku', $targetMethod->invoke(null, '/studio/sku', 'image'), '合法 SKU 路由被错误替换');
assertSame('/studio/video', $targetMethod->invoke(null, 'javascript:alert(1)', 'video'), '非法视频路由未安全回退');
assertSame('/studio/image', $targetMethod->invoke(null, 'https://evil.test', 'image'), '外部图片路由未安全回退');

$valid = [
    'code' => 'custom_demo',
    'name' => '自定义生成',
    'kind' => 'image',
    'route' => '/studio/replica',
    'default_ratio' => '1:1',
    'status' => 1,
    'sort' => 1,
];
$validator = new MaterialTypeValidate();
assertSame(true, $validator->scene('add')->check($valid), '合法 PC 工作台路由被拒绝');
$validator = new MaterialTypeValidate();
assertSame(false, $validator->scene('add')->check(array_merge($valid, ['route' => '/studio/reference'])), '不存在的旧工作台路由仍可保存');

$pickData = privateMethod(MaterialTypeLogic::class, 'pickData');
$normalized = $pickData->invoke(null, array_merge($valid, ['route' => 'javascript:alert(1)']));
assertSame('/studio/image', $normalized['route'], '逻辑层未对非法工作台路由安全回退');

echo 'Material type route contracts passed: PC route allowlist and legacy compatibility', PHP_EOL;

function privateMethod(string $class, string $name): ReflectionMethod
{
    $method = new ReflectionMethod($class, $name);
    $method->setAccessible(true);
    return $method;
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}
