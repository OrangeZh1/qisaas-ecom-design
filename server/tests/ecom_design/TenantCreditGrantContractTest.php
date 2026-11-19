<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
$userLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/UserLogic.php') ?: '';
$userController = file_get_contents($serverRoot . '/app/tenantapi/controller/app/ecom_design/UserController.php') ?: '';
$userValidate = file_get_contents($serverRoot . '/app/tenantapi/validate/app/ecom_design/UserValidate.php') ?: '';
$packageLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/PackageLogic.php') ?: '';
$creditService = file_get_contents($serverRoot . '/app/ecom_design/service/CreditService.php') ?: '';
$creditLogLists = file_get_contents($serverRoot . '/app/tenantapi/lists/app/ecom_design/CreditLogLists.php') ?: '';
$userView = file_get_contents($projectRoot . '/tenant/ecom_design/views/user/index.vue') ?: '';
$tenantApi = file_get_contents($projectRoot . '/tenant/ecom_design/api/ecom_design.ts') ?: '';
$permissions = file_get_contents($projectRoot . '/app/ecom_design/config/permissions.json') ?: '';
$menus = file_get_contents($projectRoot . '/app/ecom_design/config/menus.json') ?: '';
$menuSql = file_get_contents($projectRoot . '/app/ecom_design/database/menu.sql') ?: '';
$updateSql = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql') ?: '';

assertContains("packageOptions({ status: 1, product_type: 'package' })", $userView, '额度套餐选项没有显式限定 package 类型');
assertContains("packageOptions({ status: 1, product_type: 'credit' })", $userView, '积分方案选项仍未请求 credit 类型');
assertContains('creditPackageOptionsList', $userView, '积分方案没有独立选项集合');
assertContains('app.ecom_design.user/grant_credit', $userView, '积分发放按钮缺少独立权限');
assertContains('userGrantCredit', $userView, '积分弹窗没有调用独立发放接口');
assertContains('app.ecom_design.user/adjust_credit', $userView, '自定义积分调整按钮缺少独立权限');
assertContains('userAdjustCredit', $userView, '自定义积分调整弹窗没有调用独立接口');
assertNotContains('v-model="packageForm.credit_balance"', $userView, '套餐弹窗仍直接覆盖积分余额');
assertNotContains('v-model="quotaForm.credit_balance"', $userView, '额度弹窗仍直接覆盖积分余额');
assertContains('user/grant_credit', $tenantApi, '租户前端 API 缺少积分发放接口');
assertContains('user/adjust_credit', $tenantApi, '租户前端 API 缺少自定义积分调整接口');

assertContains('function grant_credit()', $userController, '控制器缺少积分发放动作');
assertContains("goCheck('grantCredit')", $userController, '积分发放动作缺少独立参数场景');
assertContains('function sceneGrantCredit()', $userValidate, '积分发放缺少参数白名单');
$grantValidation = sourceSection($userValidate, 'public function sceneGrantCredit', 'public function sceneAdjustCredit');
assertNotContains('credit_amount', $grantValidation, '积分发放参数白名单接受了前端自定义积分数量');
assertNotContains("'amount'", $grantValidation, '积分发放参数白名单接受了前端自定义发放数量');
assertContains('function sceneAdjustCredit()', $userValidate, '自定义积分调整缺少独立参数场景');
$adjustValidation = sourceSection($userValidate, 'public function sceneAdjustCredit', 'public function sceneSaveBalance');
assertContains("'action'", $adjustValidation, '自定义积分调整缺少增加/扣减动作');
assertContains("'credit_amount'", $adjustValidation, '自定义积分调整缺少整数积分数量');
assertContains('between:1,1000000000', $adjustValidation, '自定义积分调整缺少服务端安全上限');

$grantCredit = sourceSection($userLogic, 'public static function grantCredit', 'public static function adjustCredit');
assertContains('self::userModel($tenantId, $userId, true)', $grantCredit, '积分发放没有锁定当前租户用户');
assertContains('self::creditPackageByCode($tenantId, $packageCode, true)', $grantCredit, '积分发放没有锁定并复核积分方案');
assertContains("CreditService::grant(", $grantCredit, '积分发放没有走统一积分服务');
assertContains("\$amount = intval(\$package['credit_amount'] ?? 0)", $grantCredit, '发放数量没有读取服务端已校验方案');
assertNotContains("\$params['credit_amount']", $grantCredit, '后端接受了前端自定义积分数量');
assertContains("'admin_credit_package'", $grantCredit, '积分流水缺少后台积分方案来源');
assertContains('$requestKey', $grantCredit, '积分发放没有使用稳定请求标识防重');
assertContains("'admin_package_grant'", $grantCredit, '后台发放仍冒充购买到账');
assertContains("'operation' => 'admin_package_grant'", $grantCredit, '后台积分发放没有绑定幂等操作类型');
assertContains("'package_code' => \$packageCode", $grantCredit, '后台积分发放没有绑定服务端方案编码');
assertContains("'amount' => \$amount", $grantCredit, '后台积分发放没有绑定服务端到账积分');

$adjustCredit = sourceSection($userLogic, 'public static function adjustCredit', 'public static function saveBalance');
assertContains('self::userModel($tenantId, $userId, true)', $adjustCredit, '自定义积分调整没有锁定当前租户用户');
assertContains('CreditService::adjust(', $adjustCredit, '自定义积分调整没有走统一积分服务');
assertContains("AccountLogEnum::INC ? 'inc' : 'dec'", $adjustCredit, '自定义积分调整未明确映射增加与扣减动作');
assertContains('$requestKey', $adjustCredit, '自定义积分调整缺少幂等请求标识');

$adjustService = sourceSection($creditService, 'public static function adjust(', 'public static function consume(');
assertContains("['tenant_id' => \$tenantId, 'user_id' => \$userId, 'log_no' => \$logNo]", $adjustService, '自定义积分调整幂等查询缺少租户与用户隔离');
assertContains("->where('balance', '>=', \$amount)", $adjustService, '自定义积分扣减缺少余额原子守卫');
assertContains("'admin_adjust'", $adjustService, '自定义积分调整未写入后台调整流水');
assertContains("'admin_credit_adjust'", $adjustService, '自定义积分调整流水缺少独立来源类型');
assertContains('assertAdjustReplayMatches', $adjustService, '自定义积分调整重复请求未复核原始内容');

$productLookup = sourceSection($userLogic, 'private static function activeProductByCode', 'private static function creditAccount');
assertContains("->whereIn('tenant_id', [0, \$tenantId])", $productLookup, '方案校验没有限制系统默认与当前租户');
assertContains("->where('delete_time', 0)", $productLookup, '方案校验没有排除已删除方案');
assertContains("intval(\$product['status'] ?? 0) !== 1", $productLookup, '方案校验没有拒绝停用方案');
assertContains('$productType !== $expectedType', $productLookup, '方案校验没有区分额度套餐与积分商品');
assertOrdered('$product = $row', "intval(\$product['status'] ?? 0) !== 1", $productLookup, '必须先应用租户同编码覆盖，再校验状态，不能回退到全局启用项');

assertContains("\$rowType !== '' ? \$rowType : 'package'", $packageLogic, '历史 pro 等套餐没有兼容缺失类型值');
assertContains("['purchase_grant', 'admin_package_grant']", $creditService, '积分服务未区分购买到账与后台发放');
assertContains("'admin_package_grant' => '后台积分方案发放'", $creditLogLists, '积分流水没有展示后台方案发放语义');
$grant = sourceSection($creditService, 'public static function grant', 'public static function refund');
assertContains("->where(['tenant_id' => \$tenantId, 'user_id' => \$userId, 'log_no' => \$logNo])", $grant, '积分发放幂等查询缺少租户与用户隔离');
assertContains('if ($existing)', $grant, '积分发放没有命中既有流水的幂等返回');
assertContains('normalizeGrantMetadata($metadata, $amount, $changeType)', $grant, '积分发放没有规范化幂等内容');
assertContains('assertGrantReplayMatches($existing, $sourceType, $amount, $changeType, $metadata)', $grant, '命中既有流水时没有复核请求内容');
assertContains("(string)(\$existing['change_type'] ?? '') !== \$changeType", $creditService, '重复积分发放没有核对流水类型');
assertContains("(string)(\$existing['source_type'] ?? '') !== \$sourceType", $creditService, '重复积分发放没有核对来源类型');
assertContains("intval(\$existing['change_amount'] ?? 0) !== \$amount", $creditService, '重复积分发放没有核对到账积分');
assertContains("(string)(\$stored['operation'] ?? '')", $creditService, '重复积分发放没有核对操作元数据');
assertContains("(string)(\$stored['package_code'] ?? '')", $creditService, '重复积分发放没有核对方案元数据');
assertContains("intval(\$stored['amount'] ?? 0)", $creditService, '重复积分发放没有核对金额元数据');
assertContains('历史积分发放记录缺少请求内容，无法安全重放', $creditService, '旧空元数据后台流水仍可能被不安全回放');
assertContains('积分发放请求标识已被不同内容使用', $creditService, '同请求键不同发放内容缺少明确冲突');
assertContains("'extra' => \$encodedExtra", $creditService, '积分流水没有持久化规范化幂等元数据');

foreach ([$permissions, $menus, $updateSql] as $permissionSource) {
    assertContains('app.ecom_design.user/grant_credit', $permissionSource, '积分发放权限未完整登记');
    assertContains('app.ecom_design.user/adjust_credit', $permissionSource, '自定义积分调整权限未完整登记');
}
assertContains("SELECT 'grant_credit', '发放积分'", $menuSql, '模板菜单缺少积分发放动作');
assertContains("SELECT 'adjust_credit', '自定义调整积分'", $menuSql, '模板菜单缺少自定义积分调整动作');
assertContains("existing_actions.`tenant_id` = pages.`tenant_id`", $updateSql, '积分权限升级缺少租户级幂等守卫');
assertContains("package_actions.`perms` = 'app.ecom_design.user/save_package'", $updateSql, '积分权限升级没有保守继承原套餐调整角色');
assertContains("BINARY balance_actions.`perms`=BINARY 'app.ecom_design.user/save_balance'", $updateSql, '旧站余额权限动作缺少精确排序迁移');
assertContains('SET balance_actions.`sort`=8', $updateSql, '旧站余额权限动作未与新装排序对齐');
assertContains('balance_actions.`sort`=7', $updateSql, '余额动作排序迁移未保护客户自定义值');
assertContains("balance_actions.`perms` = 'app.ecom_design.user/save_balance'", $updateSql, '自定义积分调整权限没有保守继承资金调整角色');

echo 'Tenant credit grant contracts passed: typed options, tenant-safe idempotent grant/adjust, audited ledger and isolated permissions', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertOrdered(string $first, string $second, string $haystack, string $message): void
{
    $firstAt = strpos($haystack, $first);
    $secondAt = strpos($haystack, $second);
    if ($firstAt === false || $secondAt === false || $firstAt >= $secondAt) {
        throw new RuntimeException($message . ': ' . $first . ' -> ' . $second);
    }
}

function sourceSection(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = strpos($source, $end, $startAt === false ? 0 : $startAt);
    if ($startAt === false || $endAt === false || $endAt <= $startAt) {
        throw new RuntimeException('无法提取源码契约区段');
    }
    return substr($source, $startAt, $endAt - $startAt);
}
