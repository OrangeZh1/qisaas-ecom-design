<?php
declare(strict_types=1);

use app\ecom_design\service\PackageSubscriptionService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
$serviceFile = $serverRoot . '/app/ecom_design/service/PackageSubscriptionService.php';
require $serviceFile;

$service = file_get_contents($serviceFile) ?: '';
$account = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AccountLogic.php') ?: '';
$controller = file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/AccountController.php') ?: '';
$installSql = file_get_contents($projectRoot . '/app/ecom_design/database/install.sql') ?: '';
$updateSql = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql') ?: '';
$pcAccount = file_get_contents($projectRoot . '/pc/src/views/AccountView.vue') ?: '';
$pcService = file_get_contents($projectRoot . '/pc/src/services/ecomDesign.ts') ?: '';
$pcMock = file_get_contents($projectRoot . '/pc/src/data/mock.ts') ?: '';
$payHandler = file_get_contents($serverRoot . '/app/ecom_design/pay/PackagePayHandler.php') ?: '';

assertContains('Db::transaction', $service, '购买/兑换必须运行在数据库事务中');
assertContains('->lock(true)', $service, '用户、卡密和套餐台账必须使用行锁串行化');
assertContains("->where('user_money', '>=', \$price)", $service, '余额扣减缺少余额下限原子条件');
assertContains("->dec('user_money', \$price)", $service, '余额扣减未使用数据库原子递减');
assertContains('AccountLogLogic::add', $service, '余额购买未复用框架账户流水');
assertContains('CreditService::grant', $service, '积分方案支付成功后未发放积分');
assertContains("'operation' => 'purchase_grant'", $service, '购买积分方案没有写入稳定发放操作元数据');
assertContains("'package_code' => (string)(\$package['code'] ?? '')", $service, '购买积分方案没有绑定方案编码');
assertContains('grantProduct', $service, '套餐与积分方案未按类型分别发放');
assertNotContains('EdCreditAccount', $service, '人民币套餐支付误用了AI生成积分账户');
assertContains('orderByRequestKey', $service, '购买请求未做幂等订单复用');
assertContains('use_user_id', $service, '卡密重复兑换未校验原使用人');
assertContains('$useCount >= $maxUseCount', $service, '卡密兑换未校验使用次数');
assertContains("throw new RuntimeException('该卡密已被使用')", $service, '跨用户重复兑换缺少明确拒绝');
assertContains('createOnlineOrder', $service, '缺少第三方支付待支付订单创建');
assertContains('completeOnlinePayment', $service, '支付回调未接入幂等套餐发放');
assertContains('->lock(true)', sourceSection($service, 'function completeOnlinePayment', 'private static function lockedUser'), '支付回调订单未加行锁');
$onlineOrderSection = sourceSection($service, 'function createOnlineOrder', 'public static function ownedOnlineOrder');
assertContains("'fulfillment_snapshot' => self::encodeFulfillmentSnapshot(\$package)", $onlineOrderSection, '在线支付订单没有保存不可变权益快照');
assertContains('旧版待支付订单缺少权益快照', $onlineOrderSection, '旧版无快照在线订单仍可继续支付');
assertContains('decodeFulfillmentSnapshot', sourceSection($service, 'function ownedOnlineOrder', 'function completeOnlinePayment'), '支付入口未阻止旧版无快照订单');
assertContains('decodeFulfillmentSnapshot', $service, '支付回调没有按下单快照发放');
assertContains('assertFulfillableProduct', $onlineOrderSection, '在线建单未在扣款前验证权益可履约');
assertContains('markOnlinePaidManual', sourceSection($service, 'function completeOnlinePayment', 'private static function lockedUser'), '已支付但无法自动履约时未记录人工处理状态');
assertContains("'fulfillment_status' => 'manual_review'", $service, '支付事实与人工履约状态未分离记录');
assertContains('SAVEPOINT ecom_design_fulfillment', $service, '自动履约异常时缺少局部回滚保护');
assertContains('ROLLBACK TO SAVEPOINT ecom_design_fulfillment', $service, '自动履约部分写入无法回滚后转人工');
assertContains("'pay_status' => 0", $onlineOrderSection, '在线待支付订单状态缺失');
assertNotContains('$package = self::packageByCode($tenantId, (string)$order->getData(\'package_code\'))', $service, '支付回调仍会读取可变套餐配置');
assertContains("date('ymdHis')", $service, '在线支付订单号未按18位回调协议生成');
assertContains('implements AppPayHandlerInterface', $payHandler, '应用订单未适配框架支付注册表');
assertContains('PackageSubscriptionService::completeOnlinePayment', $payHandler, '框架支付回调未进入套餐发放服务');
$getOrderSection = sourceSection($payHandler, 'function getOrder(', 'function getOrderBySn');
$callbackOrderSection = sourceSection($payHandler, 'function getOrderBySn', 'function getOrderAmount');
assertContains('currentRequestScope()', $getOrderSection, '通用支付查单未绑定当前登录态');
assertContains("'tenant_id' => \$scope['tenant_id']", $getOrderSection, '通用支付查单未绑定当前租户');
assertContains("'user_id' => \$scope['user_id']", $getOrderSection, '通用支付查单未绑定当前用户');
assertNotContains('currentRequestScope()', $callbackOrderSection, '异步支付回调查单被错误绑定到浏览器登录态');
assertContains('currentRequestScope()', sourceSection($payHandler, 'function updatePayWay', 'function handlePaid'), '支付方式更新未二次绑定当前登录态');
$prepaySection = sourceSection($account, 'function onlinePrepay', 'function onlinePayStatus');
assertContains('Db::transaction', $prepaySection, '在线预支付没有在短事务中锁定并预占订单');
assertContains('ownedOnlineOrder($tenantId, $userId, $orderId, true)', $prepaySection, '在线预支付没有锁定业务订单行');
assertContains('PAY_RESERVATION_PREFIX', $prepaySection, '在线预支付没有写入唯一支付尝试占用');
assertContains("'pay_sn' => ''", $prepaySection, '支付尝试预占缺少空 pay_sn 原子条件');
assertContains('prepay_payload', $prepaySection, '已创建的支付码未持久化，页面关闭后无法安全恢复');
assertContains('prepay_expire_time', $prepaySection, '预支付响应没有明确缓存有效期');
assertContains("\$prepared['cached']", $prepaySection, '重复预支付没有返回原支付响应');
assertContains('SELECT GET_LOCK(?, 8)', $prepaySection, '同一支付订单未使用跨进程锁串行创建和恢复');
assertContains('OnlinePaymentRecoveryService::recoverForPrepay', $prepaySection, '失效付款码没有先查询第三方再决定是否重建');
assertContains("'recover:' . (string)\$probe->getData('order_no')", $prepaySection, '第三方关单后没有使用稳定恢复标识创建替代业务订单');
assertContains('resetStalePrepayReservation', $prepaySection, '第三方调用前崩溃遗留的预支付占用不会安全恢复');
assertContains('结果未知或支付码已过期', $prepaySection, '原支付不可恢复时仍可能重建第三方支付请求');
assertContains("->whereLike('pay_sn', self::PAY_RESERVATION_PREFIX . '%')", $payHandler, '支付处理器可绕过应用预支付占用直接覆盖商户单号');
assertContains('支付请求未取得唯一预支付占用', $payHandler, '支付处理器没有拒绝并发或未预占请求');
assertContains('withTenantOnlineOrderLock($tenantId', $onlineOrderSection, '在线建单缺少租户级串行保护');
assertContains('MAX_ACTIVE_PROVIDER_ORDERS_PER_USER', $service, '在线建单缺少用户级活动供应商订单上限');
assertContains('MAX_ACTIVE_PROVIDER_ORDERS_PER_TENANT', $service, '在线建单缺少租户级活动供应商订单上限');
assertContains("'pay_sn' => ''", $onlineOrderSection, '未提交供应商的空订单没有被识别');
assertContains("'pay_status' => 3", $onlineOrderSection, '未提交供应商的空订单没有主动关闭');
assertContains("'fulfillment_status' => 'closed'", $onlineOrderSection, '自动关闭订单没有同步履约状态');
assertContains("->where('pay_sn', '<>', '')", $onlineOrderSection, '活动订单统计没有排除未提交供应商的空订单');
assertContains('待核对的在线支付订单过多', $onlineOrderSection, '用户级供应商订单上限缺少明确提示');
assertContains('当前站点待核对的在线支付订单过多', $onlineOrderSection, '租户级供应商订单上限缺少明确提示');
assertContains('SELECT GET_LOCK(?, 5)', $service, '租户级活动订单统计没有跨进程命名锁');
assertContains('SELECT RELEASE_LOCK(?)', $service, '租户级活动订单命名锁没有可靠释放');
$newRequestOrderSection = sourceSection($onlineOrderSection, '$package = self::packageByCode', '$now = time();');
assertNotContains('return self::onlineResult(', $newRequestOrderSection, '旧待支付订单仍会阻止新 request_key 创建新订单');
assertContains("'prepay_payload' => ''", sourceSection($service, 'function completeOnlinePayment', 'private static function lockedUser'), '支付完成后仍保留第三方预支付敏感参数');

$payStatusSection = sourceSection($account, 'function onlinePayStatus', 'private static function resetStalePrepayReservation');
assertContains('OnlinePaymentRecoveryService::sync($order)', $payStatusSection, '本地未支付订单没有主动向第三方查单补偿丢失回调');
assertContains("'provider_state' => \$providerState", $payStatusSection, '主动查单结果缺少可审计的第三方状态');

$accountController = file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/AccountController.php') ?: '';
assertContains("consumeAccountAction('redeem-card'", $accountController, '卡密兑换缺少用户/IP原子限流');
assertContains("consumeAccountAction('create-online-order'", $accountController, '在线订单创建缺少用户/IP原子限流');
assertContains('SELECT GET_LOCK(?, 1)', $accountController, '账户敏感操作限流不是跨进程原子');

foreach ([$installSql, $updateSql] as $sql) {
    assertContains('`features` text', $sql, '套餐权益字段未写入安装/升级SQL');
    assertContains('`product_type` varchar(16)', $sql, '方案缺少套餐/积分类型字段');
    assertContains('`credit_amount` int unsigned', $sql, '积分方案缺少到账积分字段');
    assertContains('`fulfillment_snapshot` text', $sql, '套餐订单缺少不可变权益快照字段');
    assertContains('`fulfillment_status` varchar(24)', $sql, '套餐订单缺少履约状态字段');
    assertContains('uk_tenant_user_request', $sql, '订单缺少购买幂等唯一索引');
    assertContains('`pay_sn` varchar(64)', $sql, '套餐订单缺少支付商户单号');
    assertContains('`transaction_id` varchar(128)', $sql, '套餐订单缺少第三方流水号');
    assertContains('`prepay_payload` mediumtext', $sql, '套餐订单缺少可恢复预支付响应');
    assertContains('`prepay_expire_time` int unsigned', $sql, '套餐订单缺少预支付响应有效期');
    assertContains('uk_order_no', $sql, '支付回调订单号未做全库唯一约束');
    assertContains('ecom_design_package', $sql, '应用支付处理器未注册到框架');
    assertContains('max_use_count', $sql, '卡密缺少最大使用次数');
    assertContains('use_count', $sql, '卡密缺少已使用次数');
    assertContains("information_schema.COLUMNS", $sql, '新增字段缺少幂等存在性判断');
    assertContains("'credit_starter'", $sql, '缺少积分体验包演示方案');
    assertContains("'credit_standard'", $sql, '缺少积分畅享包演示方案');
    assertContains("'credit_pro'", $sql, '缺少积分加量包演示方案');
    assertContains("'#F97316'", $sql, '演示积分方案未保留独立角标颜色');
    assertContains('CROSS JOIN', $sql, '演示积分方案未覆盖已有租户范围');
    assertNotContains('多成员协作席位', $sql, '默认套餐仍声明未实现的团队席位');
    assertNotContains('API 批量接入', $sql, '默认套餐仍声明未实现的在线API能力');
    assertNotContains('局部重绘 / 换色 / 换背景', $sql, '默认套餐仍声明未完整接入的局部编辑能力');
}

assertContains("'features' => self::features(\$row['features'] ?? '')", $account, 'PC套餐权益未动态读取features字段');
assertContains("'icon' => (string)(\$row['icon'] ?? '')", $account, '账户接口未返回后台套餐图片');
assertContains("'tag_color' => self::tagColor", $account, '账户接口未返回安全角标颜色');
assertContains("'credit_plans' => \$creditPlans", $account, '账户接口未拆分积分方案');
assertNotContains('$availablePackageMap[$currentCode] = $allPackageMap[$currentCode]', $account, '后台停用套餐仍被重新混入PC可办理方案列表');
assertNotContains("self::features((string)(\$row['desc']", $account, 'PC套餐权益仍回退到说明字段');
assertContains('purchaseWithBalance', $controller, 'PC缺少真实余额购买API');
assertContains('redeemCard', $controller, 'PC缺少登录态卡密兑换API');
assertContains('onlinePrepay', $controller, 'PC缺少登录态在线预支付API');
assertContains('onlinePayStatus', $controller, 'PC缺少登录态支付状态API');
assertContains('purchasePackageWithBalance', $pcAccount, 'PC套餐按钮未调用真实余额购买API');
assertContains('redeemPackageCard', $pcAccount, 'PC缺少卡密兑换交互');
assertContains('startOnlinePrepay', $pcAccount, 'PC未调用真实框架在线支付API');
assertContains('QRCode.toDataURL', $pcAccount, 'PC未渲染微信/支付宝真实付款码');
assertContains('beginOnlinePayment(2)', $pcAccount, 'PC缺少独立微信支付入口');
assertContains('beginOnlinePayment(3)', $pcAccount, 'PC缺少独立支付宝入口');
assertContains('余额支付', $pcAccount, 'PC缺少独立余额支付入口');
assertNotContains('>微信/支付宝<', preg_replace('/\s+/', '', $pcAccount) ?: '', 'PC仍保留微信/支付宝合并按钮');
assertContains('enabled_pay_ways', $account, '账户接口未返回后台启用的PC支付方式');
assertContains('PayEnum::SCENE_PC', $account, 'PC支付方式未按后台PC场景读取');
assertContains('configuredPaymentWayIds($tenantId)', $account, '支付接口未在后端校验渠道开关');
assertNotContains('paymentConfigReady', $account, 'PC支付入口仍被商户参数完整性额外过滤');
assertContains('v-if="balancePayEnabled"', $pcAccount, '余额支付未按后台开关显示');
assertContains('v-if="wechatPayEnabled"', $pcAccount, '微信支付未按后台开关显示');
assertContains('v-if="alipayEnabled"', $pcAccount, '支付宝未按后台开关显示');
assertContains('i-lucide-wallet', $pcAccount, '余额支付未使用项目图标库');
assertContains('i-lucide-message-circle', $pcAccount, '微信支付未使用项目图标库');
assertContains('i-lucide-qr-code', $pcAccount, '支付宝未使用项目图标库');
assertContains("offerType === 'credit'", $pcAccount, 'PC套餐方案区缺少套餐/积分切换');
assertContains('planImage(plan)', $pcAccount, 'PC套餐卡未消费后台套餐图片');
assertContains('safeTagColor(plan.tagColor)', $pcAccount, 'PC套餐卡未消费后台角标颜色');
assertContains('.filter((plan) => plan.code && plan.available)', $pcService, 'PC未对停用方案执行最终展示过滤');
assertNotContains('row.desc', sourceSection($pcService, 'function normalizePlan', 'function normalizeAccountOverview'), 'PC套餐标准化仍从desc补权益');
assertNotContains('seats:', $pcMock, 'PC mock仍保留团队席位用量');

$addQuota = privateMethod('addQuota');
assertSame(120, $addQuota->invoke(null, 100, 20), '同套餐续期未追加套餐额度');
assertSame(4294967295, $addQuota->invoke(null, 4294967290, 20), '额度追加未防止无符号整型溢出');

echo 'Package subscription contracts passed: balance atomics, order idempotency, card lock/reuse, dynamic features', PHP_EOL;

function privateMethod(string $name): ReflectionMethod
{
    $method = new ReflectionMethod(PackageSubscriptionService::class, $name);
    $method->setAccessible(true);
    return $method;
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

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}
