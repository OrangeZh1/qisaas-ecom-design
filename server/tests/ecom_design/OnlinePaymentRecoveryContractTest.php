<?php
declare(strict_types=1);

use app\ecom_design\service\OnlinePaymentRecoveryService;

$serverRoot = dirname(__DIR__, 2);
$serviceFile = $serverRoot . '/app/ecom_design/service/OnlinePaymentRecoveryService.php';
require_once $serviceFile;

$service = file_get_contents($serviceFile) ?: '';
$account = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AccountLogic.php') ?: '';
$pcAccount = file_get_contents(dirname($serverRoot) . '/pc/src/views/AccountView.vue') ?: '';
$pcPaymentCoordinator = file_get_contents(dirname($serverRoot) . '/pc/src/lib/onlinePaymentCoordinator.ts') ?: '';
$aliAdapter = file_get_contents($serverRoot . '/app/ecom_design/service/OnlinePaymentAliPayService.php') ?: '';

$wechat = privateMethod('normalizeWechatState');
assertState('paid', 'SUCCESS', $wechat->invoke(null, [
    'trade_state' => 'SUCCESS',
    'transaction_id' => 'wx_tx_1',
]), '微信 SUCCESS 未映射为已支付');
assertState('pending', 'NOTPAY', $wechat->invoke(null, ['trade_state' => 'NOTPAY']), '微信 NOTPAY 被错误当作可重建');
assertState('in_flight', 'USERPAYING', $wechat->invoke(null, ['trade_state' => 'USERPAYING']), '微信 USERPAYING 未保持锁定');
assertState('closed', 'CLOSED', $wechat->invoke(null, ['trade_state' => 'CLOSED']), '微信 CLOSED 未映射为已关闭');
assertState('missing', 'ORDER_NOT_EXIST', $wechat->invoke(null, ['code' => 'ORDER_NOT_EXIST']), '微信明确不存在时不能安全恢复原单');
assertState('manual_review', 'REFUND', $wechat->invoke(null, ['trade_state' => 'REFUND']), '微信退款状态可被错误重建');

$alipay = privateMethod('normalizeAlipayState');
assertState('paid', 'TRADE_SUCCESS', $alipay->invoke(null, [
    'tradeStatus' => 'TRADE_SUCCESS',
    'tradeNo' => 'ali_tx_1',
]), '支付宝成功状态未映射为已支付');
assertState('pending', 'WAIT_BUYER_PAY', $alipay->invoke(null, ['tradeStatus' => 'WAIT_BUYER_PAY']), '支付宝待支付状态被错误当作关闭');
assertState('closed', 'TRADE_CLOSED', $alipay->invoke(null, ['tradeStatus' => 'TRADE_CLOSED']), '支付宝关闭状态未映射为已关闭');
assertState('missing', 'ACQ.TRADE_NOT_EXIST', $alipay->invoke(null, [
    'code' => '40004',
    'subCode' => 'ACQ.TRADE_NOT_EXIST',
]), '支付宝明确不存在时不能安全恢复原单');
$amount = privateMethod('decimalAmountCents');
assertSameValue(29, $amount->invoke(null, '0.29'), '小数金额未精确转换为分');
assertSameValue(120, $amount->invoke(null, '1.2'), '一位小数金额未精确补齐为分');
assertSameValue(null, $amount->invoke(null, '1.001'), '超过两位小数的第三方金额未失败关闭');
assertSameValue(null, $amount->invoke(null, '1e2'), '科学计数法金额不应进入支付身份比对');

assertContains('v3/pay/transactions/out-trade-no/', $service, '微信主动查单接口缺失');
assertContains(". '/close'", $service, '微信失效订单关单接口缺失');
assertContains('OnlinePaymentAliPayService(UserTerminalEnum::PC)', $service, '支付宝查单/关单未固定使用订单创建时的 PC 终端');
assertContains('handlePaid', $service, '第三方成功状态没有进入统一幂等履约处理器');
assertContains('SUCCESS_IDENTITY_MISMATCH', $service, '主动查单未校验商户单号与金额');
assertContains('resetMissingAttempt', $service, '第三方明确不存在的支付尝试不能安全重置');
assertContains('markOrderClosed', $service, '第三方明确关闭后没有关闭本地旧订单');
$recoverySection = sourceSection($service, 'public static function recoverForPrepay', '/** @return array{state:string,provider_state:string,transaction_id:string} */');
foreach (['RECOVERY_QUERY_FAILED', 'RECOVERY_FINALIZE_FAILED', 'RECOVERY_RETIRE_FAILED', 'RECOVERY_CLOSE_FAILED', 'RECOVERY_REQUERY_FAILED'] as $failureState) {
    assertContains($failureState, $service, '支付恢复失败没有标记可审计阶段');
}
assertContains("self::action('unknown', self::result(self::STATE_UNKNOWN, \$failureState))", $recoverySection, '恢复阶段异常未保持 unknown 禁止重建语义');
assertNotContains("self::result(self::STATE_UNKNOWN, 'RECOVERY_FAILED')", $recoverySection, '恢复失败仍被折叠为无法定位阶段的模糊状态');
assertContains("'pay_sn' => \$paySn", sourceSection($service, 'private static function resetMissingAttempt', 'private static function markOrderClosed'), '重置缺少原 pay_sn CAS，可能覆盖并发新支付');
assertNotContains("'pay_sn' => ''", sourceSection($service, 'private static function markOrderClosed', 'private static function refreshAction'), '已提交第三方的支付单号被删除，失去审计和迟到回调依据');
assertContains('SELECT GET_LOCK(?, 8)', $account, '预支付恢复未使用跨进程互斥锁');
assertContains('SELECT RELEASE_LOCK(?)', $account, '预支付恢复锁未可靠释放');
assertContains('payment.payStatus === 3', $pcAccount, '前端未停止轮询已关闭的付款码');
assertContains('result.orderId !== order.orderId', $pcAccount, '前端未切换到安全创建的替代订单');
assertContains('purchaseRequestKey.value = newPurchaseRequestKey()', sourceSection($pcAccount, 'if (payment.payStatus === 3)', "if (payment.providerStatus === 'manual_review')"), '旧付款码关闭后未更换购买幂等键，无法创建安全新订单');
assertContains("payment.providerStatus === 'manual_review'", $pcAccount, '第三方退款或身份冲突仍会让前端无限轮询');
assertContains('payPollInFlight', $pcAccount, '前端主动查单缺少请求内互斥，可能并发压垮支付接口');
assertContains('createOnlinePaymentCoordinator({', $pcAccount, '前端未接入在线支付选择协调器');
assertContains('prepare: prepareOnlinePayment', $pcAccount, '在线支付公共准备流程未交给协调器复用');
assertSameValue(1, substr_count($pcPaymentCoordinator, 'options.prepare()'), '协调器可能为连续渠道选择重复执行公共准备请求');
assertContains('sharedStart?.epoch === requestEpoch', $pcPaymentCoordinator, '协调器未按支付轮次复用进行中的公共准备请求');
assertContains('await sharedStart.promise', $pcPaymentCoordinator, '同轮后续渠道选择未等待同一个公共准备请求');
assertContains('requestedPayWay = payWay', $pcPaymentCoordinator, '协调器未记录用户最后一次渠道选择');
assertContains('const latestPayWay = requestedPayWay', $pcPaymentCoordinator, '公共准备完成后未读取最后一次渠道选择');
assertContains('await options.start(latestPayWay)', $pcPaymentCoordinator, '预支付未仅为最后一次选择的渠道发起');
assertContains('if (requestEpoch !== epoch) return', $pcPaymentCoordinator, 'reset 前的旧准备结果仍可能在新弹窗轮次发起 provider prepay');
assertContains('epoch += 1', $pcPaymentCoordinator, 'reset 未使旧支付轮次失效');
assertNotContains('if (onlinePaymentStart) return onlinePaymentStart', $pcAccount, '旧共享 Promise 早退仍会吞掉支付渠道切换');
$startQrSection = sourceSection($pcAccount, 'async function startQrPayment', 'async function beginOnlinePayment');
assertContains('onlineProviderLocked.value = true', $startQrSection, 'provider prepay 发出前未锁定支付渠道');
assertBefore('onlineProviderLocked.value = true', 'startOnlinePrepay(', $startQrSection, '支付渠道锁必须先于 provider prepay 请求生效');
assertContains('recoverFailedProviderSelection', $startQrSection, '普通 prepay/二维码生成失败后没有恢复可重试的渠道选择');
$recoveryFailureSection = sourceSection($pcAccount, 'function reportQrPaymentFailure', 'async function prepareOnlinePayment');
assertContains('releaseCurrentOnlineOrderForNewAttempt', $recoveryFailureSection, '原单恢复失败后没有释放当前订单上下文');
assertContains('onlineOrder.value = null', $recoveryFailureSection, '原单恢复失败后仍会复用旧订单');
assertContains('purchaseRequestKey.value = newPurchaseRequestKey()', $recoveryFailureSection, '新订单没有使用新的购买幂等键');
assertContains('旧订单已保留供核对，可重新选择支付方式创建新订单', $recoveryFailureSection, '恢复失败提示没有明确旧单保留且可新建订单');
assertNotContains('paymentRequiresReview', $pcAccount, '原单恢复失败仍会锁住整个购买入口');
assertContains('if (recoveryFailureToastShown) return', $pcAccount, '原单恢复失败会重复弹出相同提示');
assertContains("id: 'ecom-design-payment-recovery-failed'", $pcAccount, '支付恢复提示缺少稳定去重标识');
assertContains('RECOVERY(?:_[A-Z0-9]+)*_FAILED', $pcAccount, '前端未识别分阶段支付恢复失败码');
assertContains("'provider_status' => \$providerStatus", $account, '支付状态接口未返回规范化第三方状态');
assertContains('function closePay', $aliAdapter, '支付宝框架适配器缺少关单能力');

echo 'Online payment recovery contracts passed: active query, identity checks, old-order isolation and independent retry', PHP_EOL;

function privateMethod(string $name): ReflectionMethod
{
    $method = new ReflectionMethod(OnlinePaymentRecoveryService::class, $name);
    $method->setAccessible(true);
    return $method;
}

function assertState(string $state, string $providerState, array $actual, string $message): void
{
    if (($actual['state'] ?? '') !== $state || ($actual['provider_state'] ?? '') !== $providerState) {
        throw new RuntimeException($message . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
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

function assertContains(string $needle, string $source, string $message): void
{
    if (!str_contains($source, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle);
    }
}

function assertNotContains(string $needle, string $source, string $message): void
{
    if (str_contains($source, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle);
    }
}

function assertBefore(string $first, string $second, string $source, string $message): void
{
    $firstAt = strpos($source, $first);
    $secondAt = strpos($source, $second);
    if ($firstAt === false || $secondAt === false || $firstAt >= $secondAt) {
        throw new RuntimeException($message . ' first=' . $first . ' second=' . $second);
    }
}

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}
