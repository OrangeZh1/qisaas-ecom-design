<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$logic = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AccountLogic.php') ?: '';
$controller = file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/AccountController.php') ?: '';

assertContains('function assetDetails', $logic, '账户逻辑缺少资产明细查询');
assertContains("in_array(\$type, ['balance', 'credit'], true)", $logic, '资产明细类型缺少白名单校验');
assertContains("'tenant_id' => \$tenantId", assetSection($logic), '资产流水查询缺少租户约束');
assertContains("'user_id' => \$userId", assetSection($logic), '资产流水查询缺少当前用户约束');
assertContains("Db::name('user_account_log')", assetSection($logic), '余额明细未读取框架账户流水');
assertContains("Db::name('ed_credit_log')", assetSection($logic), '积分明细未读取真实积分流水');
assertContains("'admin_package_grant' => '后台积分方案发放'", assetSection($logic), '后台积分方案发放流水缺少用户可读名称');
assertContains('AccountLogEnum::UM', assetSection($logic), '余额明细未限制为用户余额对象');
assertContains('max(1, min(50', assetSection($logic), '资产明细分页大小缺少边界限制');
assertContains('function assetDetails', $controller, '账户控制器缺少资产明细入口');
assertContains('$this->checkApp()', controllerAssetSection($controller), '资产明细接口未校验应用访问权限');
assertContains('AccountLogic::assetDetails($this->userId', controllerAssetSection($controller), '资产明细接口未绑定当前登录用户');

echo "Account asset details contract passed: type validation, tenant/user scope, real ledgers and pagination\n";

function assetSection(string $source): string
{
    $start = strpos($source, 'function assetDetails');
    $end = strpos($source, 'function purchaseWithBalance', $start ?: 0);
    return $start === false ? '' : substr($source, $start, $end === false ? null : $end - $start);
}

function controllerAssetSection(string $source): string
{
    $start = strpos($source, 'function assetDetails');
    $end = strpos($source, 'function purchaseWithBalance', $start ?: 0);
    return $start === false ? '' : substr($source, $start, $end === false ? null : $end - $start);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}
