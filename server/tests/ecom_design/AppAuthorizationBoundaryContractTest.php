<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$appData = source($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php');
$access = section($appData, 'public static function checkAccess', 'public static function initConfig');
$adminBase = source($serverRoot . '/app/tenantapi/controller/app/ecom_design/BaseEcomDesignAdminController.php');
$crudBase = source($serverRoot . '/app/tenantapi/controller/app/ecom_design/BaseCrudController.php');

assertContains("verifyAppCode('ecom_design')", $access, '客户 API 未调用 ecom 独立中央授权');
assertContains("method_exists(QiAuthService::class, 'verifyAppCode')", $access, '旧框架缺少按代码接口时未显式失败');
assertContains("Db::name('app')->where('code', 'ecom_design')->where('status', 1)", $access, '本地应用启用状态校验丢失');
assertContains("Db::name('tenant_app')", $access, '本地租户应用启用校验丢失');
assertOrdered("Db::name('tenant_app')", "verifyAppCode('ecom_design')", $access, '无本地应用权限时不应请求中央授权');
assertNotContains('verifyApp()', $access, 'ecom 回退到了共享无参应用授权');
assertNotContains('verifyPlatform()', $access, 'ecom 按代码授权错误回退到平台凭据');
assertNotContains('env(', $access, 'ecom 授权门禁存在未约定的环境绕过开关');

assertContains('class BaseEcomDesignAdminController extends BaseAdminController', $adminBase, '缺少 ecom 租户后台专用基类');
assertContains('parent::initialize();', $adminBase, 'ecom 租户后台未保留框架初始化');
assertContains('AppDataLogic::checkAccess()', $adminBase, 'ecom 租户后台未复用中央+本地门禁');
assertContains('JsonService::throw', $adminBase, 'ecom 租户后台授权失败未中止请求');
assertContains('class BaseCrudController extends BaseEcomDesignAdminController', $crudBase, 'CRUD 控制器未接入 ecom 专用门禁');

$tenantControllerDir = $serverRoot . '/app/tenantapi/controller/app/ecom_design';
$tenantControllers = glob($tenantControllerDir . '/*Controller.php') ?: [];
$checkedTenantControllers = 0;
foreach ($tenantControllers as $file) {
    $name = basename($file);
    if (in_array($name, ['BaseCrudController.php', 'BaseEcomDesignAdminController.php'], true)) {
        continue;
    }
    $controller = source($file);
    if (!preg_match('/class\s+\w+Controller\s+extends\s+(BaseCrudController|BaseEcomDesignAdminController)\b/', $controller)) {
        throw new RuntimeException($name . ' 未接入 ecom 租户后台授权基类');
    }
    if (str_contains($controller, 'extends BaseAdminController')) {
        throw new RuntimeException($name . ' 仍可绕过 ecom 专用授权基类');
    }
    $checkedTenantControllers++;
}
assertSameValue(28, $checkedTenantControllers, '租户后台控制器覆盖数量发生变化，请复核新增控制器门禁');

$apiControllerDir = $serverRoot . '/app/api/controller/app/ecom_design';
$apiControllers = glob($apiControllerDir . '/*Controller.php') ?: [];
$checkedCustomerControllers = 0;
foreach ($apiControllers as $file) {
    $name = basename($file);
    if (in_array($name, ['BaseEcomDesignController.php', 'AiCallbackController.php'], true)) {
        continue;
    }
    $controller = source($file);
    assertContains('extends BaseEcomDesignController', $controller, $name . ' 未继承客户 API 授权基类');
    assertContains('$this->checkApp()', $controller, $name . ' 未执行客户 API 授权门禁');
    $checkedCustomerControllers++;
}
assertSameValue(13, $checkedCustomerControllers, '客户 API 控制器覆盖数量发生变化，请复核新增控制器门禁');

echo 'Ecom authorization boundary contracts passed: explicit central credential, local enablement, customer and tenant-admin coverage', PHP_EOL;

function source(string $path): string
{
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException('无法读取：' . $path);
    }
    return $source;
}

function section(string $source, string $start, string $end): string
{
    $startPos = strpos($source, $start);
    $endPos = strpos($source, $end, $startPos === false ? 0 : $startPos);
    if ($startPos === false || $endPos === false || $endPos <= $startPos) {
        throw new RuntimeException('无法定位源码区段：' . $start . ' -> ' . $end);
    }
    return substr($source, $startPos, $endPos - $startPos);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}

function assertOrdered(string $first, string $second, string $source, string $message): void
{
    $firstPos = strpos($source, $first);
    $secondPos = strpos($source, $second);
    if ($firstPos === false || $secondPos === false || $firstPos >= $secondPos) {
        throw new RuntimeException($message);
    }
}

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected=' . json_encode($expected) . ', actual=' . json_encode($actual));
    }
}
