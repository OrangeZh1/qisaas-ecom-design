<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
$credit = file_get_contents($serverRoot . '/app/ecom_design/service/CreditService.php') ?: '';
$entitlement = file_get_contents($serverRoot . '/app/ecom_design/service/EntitlementService.php') ?: '';
$billing = file_get_contents($serverRoot . '/app/ecom_design/service/TaskBillingService.php') ?: '';
$subscription = file_get_contents($serverRoot . '/app/ecom_design/service/PackageSubscriptionService.php') ?: '';
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$createLogic = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$installSql = file_get_contents($projectRoot . '/app/ecom_design/database/install.sql') ?: '';
$updateSql = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql') ?: '';
$studio = file_get_contents($projectRoot . '/pc/src/components/studio/GenerationStudio.vue') ?: '';
$userLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/UserLogic.php') ?: '';
$userLists = file_get_contents($serverRoot . '/app/tenantapi/lists/app/ecom_design/UserLists.php') ?: '';
$userView = file_get_contents($projectRoot . '/tenant/ecom_design/views/user/index.vue') ?: '';
$menus = file_get_contents($projectRoot . '/app/ecom_design/config/menus.json') ?: '';
$permissions = file_get_contents($projectRoot . '/app/ecom_design/config/permissions.json') ?: '';
$menuSql = file_get_contents($projectRoot . '/app/ecom_design/database/menu.sql') ?: '';

assertContains('->lock(true)', $entitlement, '套餐额度预占缺少行锁');
assertContains('ACTIVE_TASK_STATUSES', $entitlement, '并发额度没有统计真实活动任务');
assertContains("->where('balance', '>=', \$credits)", $credit, '积分预扣缺少余额原子下限');
assertContains("if (\$credits === 0)", $credit, '免费积分任务缺少显式账户锁路径');
assertContains("Db::name('ed_credit_account')", $credit, '免费积分任务没有保持账户调整与创建顺序');
assertContains("'purchase_grant'", $credit, '积分方案购买缺少到账流水');
assertContains('EntitlementService::reserve', $billing, '统一结算未优先尝试套餐额度');
assertContains('CreditService::consume', $billing, '套餐额度不足时未使用积分兜底');
assertContains('CreditService::refund', $billing, '积分任务失败或取消未退款');
assertContains("floatval(\$locked['estimated_credits'] ?? 0) > 0.0 && \$refunded <= 0", $billing, '整任务积分退款未实际入账仍标记 released');
assertContains('reserveWithSnapshot', $billing, '任务预占未返回不可变计费快照');
assertContains('entitlement_revision', $billing, '套餐预占未快照授予版本');
assertContains("'quota_entitlement_revision'", $createLogic, '任务创建未保存套餐授予版本快照');
assertContains("'quota_entitlement_revision'", $execution, 'Worker 历史任务预占未保存授予版本快照');
assertContains("'quota_status' => 'manual_review'", $entitlement, '缺失历史快照未转入人工核对状态');
assertContains("intval(\$assignment['entitlement_revision'] ?? 0) === \$reservedRevision", $entitlement, '套餐退款未同时比对授予版本');
assertContains("max(0, intval(\$assignment[\$usedField] ?? 0)) < \$amount", $entitlement, '套餐计数不足仍标记全额释放');
assertContains("'phase' => 'billing_manual_review'", $entitlement, '套餐退回异常未转人工核对终态');
assertContains('billingManualReviewSummary', $entitlement, '套餐退回异常终态未更新用户可见摘要');
assertContains('$entitlementRevision = $current', $subscription, '套餐切换重置额度时未递增授予版本');
assertContains("'quota_status' => 'reserved'", $createLogic, '任务创建没有记录额度预占状态');
assertContains('TaskBillingService::reserve', $createLogic, '任务创建未进入套餐额度预占');
assertContains('ensureBillingReserved', $execution, 'Worker提交供应商前未二次确认计费预占');
assertContains('TaskBillingService::settle', $execution, 'Worker任务终态未进入统一结算');
assertContains("['succeeded', 'failed', 'cancelled']", $execution, '任务终态结算不完整');
assertContains('const count = ref(1)', $studio, 'PC生成数量默认值不是1');
assertContains('本次额度', $studio, 'PC创作台未展示本次套餐额度');
assertContains('积分兜底', $studio, 'PC创作台未说明套餐额度不足时的积分兜底');
assertContains('saveQuota', $userLogic, '用户后台缺少独立额度保存逻辑');
assertContains('$revisionChanged = $record && (', $userLogic, '后台套餐保存未区分真正重置已用额度与普通编辑');
assertContains('function savePackage', $userLogic, '用户后台缺少套餐保存逻辑');
$savePackage = sourceSection($userLogic, 'function savePackage', 'public static function saveQuota');
assertContains('Db::startTrans()', $savePackage, '套餐调整没有进入事务');
assertContains('->lock(true)', $savePackage, '套餐保存未锁定用户套餐台账');
assertContains('reconcileUsedValue', $savePackage, '套餐保存未合并表单旧值与最新预占值');
assertNotContains('CreditService::setBalance', $savePackage, '套餐保存仍混入积分余额覆盖语义');
assertContains('Db::commit()', $savePackage, '套餐调整事务没有提交');
assertContains('Db::rollback()', $savePackage, '套餐调整失败时没有整体回滚');
assertContains("'original_' . \$field", $userLogic, '套餐保存未读取表单打开时的已用额度快照');
assertContains('if ($requested === $original)', $userLogic, '未手改已用量时不能保留锁内最新预占值');
assertContains('if ($current !== $original)', $userLogic, '手改已用量时未检测并发预占冲突');
assertContains('original_generation_used', $userView, '租户套餐弹窗未提交生成已用量快照');
assertContains('original_analysis_used', $userView, '租户套餐弹窗未提交分析已用量快照');
assertContains('original_video_used', $userView, '租户套餐弹窗未提交视频已用量快照');
assertNotContains('packageForm.credit_balance', $userView, '租户套餐弹窗仍直接覆盖积分余额');
assertNotContains('quotaForm.credit_balance', $userView, '租户额度弹窗仍直接覆盖积分余额');
assertContains('grantCredit', $userLogic, '用户后台缺少独立积分发放逻辑');
assertContains('CreditService::grant(', $userLogic, '后台积分发放未走统一积分服务');
assertContains("'admin_package_grant'", $userLogic, '后台积分发放未写独立审计类型');
assertContains("packageOptions({ status: 1, product_type: 'credit' })", $userView, '租户积分弹窗未加载启用积分方案');
assertContains('userGrantCredit', $userView, '租户积分弹窗未调用独立发放接口');
assertContains('credit_balance', $userLists, '用户列表未返回积分余额');
assertContains('openQuota', $userView, '用户后台缺少独立额度入口');
assertContains('saveBalance', $userLogic, '用户后台缺少独立账户余额调整逻辑');
assertContains("->where(['tenant_id' => \$tenantId, 'id' => \$userId])", $userLogic, '账户余额调整缺少租户与用户双重约束');
assertContains('->lock(true)', $userLogic, '账户余额调整缺少用户行锁');
assertContains('AccountLogLogic::add', $userLogic, '账户余额调整未写框架账户流水');
assertContains("Db::name('user_account_log')", $userLogic, '账户余额调整缺少幂等流水查询');
assertContains("'request_key' => \$requestKey", $userLogic, '账户余额调整流水未记录幂等请求标识');
assertContains("if (\$saved === false)", $userLogic, '账户余额保存失败时未显式中止事务');
assertContains('账户余额更新失败，本次调整已回滚', $userLogic, '账户余额保存失败时缺少回滚错误');
assertContains('账户流水记录失败，本次余额调整已回滚', $userLogic, '账户流水写入失败时未回滚余额调整');
assertContains('openBalance', $userView, '用户后台缺少独立余额入口');
assertContains('userSaveBalance', $userView, '用户后台余额弹窗未调用真实保存接口');
assertContains('app.ecom_design.user/save_balance', $permissions, '应用权限配置缺少余额调整权限');
assertContains('app.ecom_design.user/grant_credit', $permissions, '应用权限配置缺少积分发放权限');
assertContains("SELECT 'save_quota', '调整额度'", $menuSql, '菜单动作缺少已有的独立额度权限');
assertContains("SELECT 'grant_credit', '发放积分'", $menuSql, '菜单动作缺少积分发放权限');
assertContains("SELECT 'save_balance', '调整余额'", $menuSql, '菜单动作缺少余额调整权限');
assertContains("existing_actions.`tenant_id` = pages.`tenant_id`", $updateSql, '存量租户动作迁移缺少 tenant_id 幂等约束');
assertContains("package_actions.`perms` = 'app.ecom_design.user/save_package'", $updateSql, '存量租户新动作未按原套餐调整权限保守授权');
$legacyGrant = sourceSection(
    $updateSql,
    '-- 仅让原本已持有同页“调整套餐”权限的角色继承“调整额度”',
    ';'
);
assertContains("new_actions.`perms` = 'app.ecom_design.user/save_quota'", $legacyGrant, '历史套餐运营角色未继承独立额度权限');
assertNotContains('save_balance', $legacyGrant, '升级脚本把现金余额权限静默授予了历史套餐运营角色');
assertContains("INSERT IGNORE INTO `__PREFIX__app_menu`", $updateSql, '模板新动作缺少应用菜单映射');
assertContains('credit_log', $menus, '菜单缺少积分流水入口');

foreach ([$installSql, $updateSql] as $sql) {
    assertContains('`quota_status` varchar(16)', $sql, '任务表缺少额度结算状态字段');
    assertContains('`billing_mode` varchar(16)', $sql, '任务表缺少套餐/积分结算模式字段');
    assertContains('`entitlement_revision` int unsigned', $sql, '用户套餐缺少授予版本字段');
    assertContains('`quota_entitlement_revision` int unsigned', $sql, '任务表缺少套餐授予版本快照字段');
}

$packageReserve = sourceSection($entitlement, 'public static function reserve(', 'public static function assertConcurrency(');
assertContains('self::assertConcurrency(', $packageReserve, '套餐额度预占缺少并发权益检查');
$billingReserve = sourceSection($billing, 'public static function reserveWithSnapshot(', 'public static function reserveGenerationUnit(');
assertContains('CreditService::consume(', $billingReserve, '套餐权益不可用时未进入积分预扣');
assertContains("return ['mode' => 'credit', 'package_code' => '', 'entitlement_revision' => 0]", $billingReserve, '积分兜底没有返回纯积分计费快照');
assertNotContains("str_contains(\$e->getMessage(), '并发上限')", $billingReserve, '套餐并发已满时仍禁止积分兜底');
assertNotContains('EntitlementService::assertConcurrency', $billingReserve, '纯积分任务仍被套餐并发上限限制');

$fallbackReprice = sourceSection($billing, 'public static function repriceGenerationTaskLocked(', 'public static function settle(');
assertNotContains('EntitlementService::assertConcurrency', $fallbackReprice, '积分任务切换兜底模型时重新施加了套餐并发上限');
assertContains('CreditService::refund(', $fallbackReprice, '积分任务切换兜底模型未退回原模型预扣');
assertContains('CreditService::consume(', $fallbackReprice, '积分任务切换兜底模型未预扣新模型价格');

echo 'Package/credit contracts passed: package-only concurrency, uncapped credit fallback, per-user quota and audited balance adjustment', PHP_EOL;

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

function sourceSection(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = strpos($source, $end, $startAt === false ? 0 : $startAt);
    if ($startAt === false || $endAt === false || $endAt <= $startAt) {
        throw new RuntimeException('无法提取源码契约区段');
    }
    return substr($source, $startAt, $endAt - $startAt);
}
