<?php
namespace app\ecom_design\service;

use app\common\enum\user\UserTerminalEnum;
use app\common\service\wechat\WeChatConfigService;
use app\ecom_design\model\EdPackageOrder;
use app\ecom_design\pay\PackagePayHandler;
use think\facade\Log;

/**
 * PC 套餐在线支付的第三方查单与安全恢复。
 *
 * 本服务绝不依据本地二维码过期时间直接清空商户单号。只有第三方明确返回
 * SUCCESS、ORDER_NOT_EXIST、CLOSED，或关单成功后，才推进本地状态。
 */
class OnlinePaymentRecoveryService
{
    public const STATE_PAID = 'paid';
    public const STATE_PENDING = 'pending';
    public const STATE_IN_FLIGHT = 'in_flight';
    public const STATE_CLOSED = 'closed';
    public const STATE_MISSING = 'missing';
    public const STATE_MANUAL_REVIEW = 'manual_review';
    public const STATE_UNKNOWN = 'unknown';

    private const RECOVERY_QUERY_FAILED = 'RECOVERY_QUERY_FAILED';
    private const RECOVERY_FINALIZE_FAILED = 'RECOVERY_FINALIZE_FAILED';
    private const RECOVERY_RETIRE_FAILED = 'RECOVERY_RETIRE_FAILED';
    private const RECOVERY_CLOSE_FAILED = 'RECOVERY_CLOSE_FAILED';
    private const RECOVERY_REQUERY_FAILED = 'RECOVERY_REQUERY_FAILED';

    /**
     * 用户轮询支付状态时主动向第三方查单，补偿丢失的异步回调。
     *
     * @return array{state:string,provider_state:string,transaction_id:string}
     */
    public static function sync(EdPackageOrder $order): array
    {
        if (intval($order->getData('pay_status')) === 1) {
            return self::result(self::STATE_PAID, 'LOCAL_PAID');
        }
        if (intval($order->getData('pay_status')) !== 0) {
            return self::result(self::STATE_CLOSED, 'LOCAL_CLOSED');
        }

        $paySn = trim((string)$order->getData('pay_sn'));
        if ($paySn === '' || str_starts_with($paySn, PackagePayHandler::PAY_RESERVATION_PREFIX)) {
            return self::result(self::STATE_PENDING, 'LOCAL_PREPARING');
        }

        try {
            $result = self::query($order);
            if ($result['state'] === self::STATE_PAID) {
                self::completePaid($order, $result['transaction_id']);
            } elseif ($result['state'] === self::STATE_CLOSED) {
                self::markOrderClosed($order, $result['provider_state']);
            }
            return $result;
        } catch (\Throwable $e) {
            self::logWarning('status_query_failed', $order, $e->getMessage());
            return self::result(self::STATE_UNKNOWN, 'QUERY_FAILED');
        }
    }

    /**
     * 原支付响应无法恢复时进行安全退役。调用方只可在本地缓存确已失效后调用。
     *
     * retry_same：第三方明确不存在该订单，可在原业务单上重新预支付。
     * replace：第三方订单已关闭，必须创建新的业务订单和第三方单号。
     * paid：第三方已支付并完成幂等补单。
     * pending/unknown/manual_review：不得重建。
     *
     * @return array{action:string,state:string,provider_state:string,transaction_id:string}
     */
    public static function recoverForPrepay(EdPackageOrder $order): array
    {
        $failureState = self::RECOVERY_QUERY_FAILED;
        try {
            $result = self::query($order);
            if ($result['state'] === self::STATE_PAID) {
                $failureState = self::RECOVERY_FINALIZE_FAILED;
                self::completePaid($order, $result['transaction_id']);
                return self::action('paid', $result);
            }
            if ($result['state'] === self::STATE_MISSING) {
                $failureState = self::RECOVERY_RETIRE_FAILED;
                return self::resetMissingAttempt($order)
                    ? self::action('retry_same', $result)
                    : self::refreshAction($order, $result);
            }
            if ($result['state'] === self::STATE_CLOSED) {
                $failureState = self::RECOVERY_RETIRE_FAILED;
                return self::markOrderClosed($order, $result['provider_state'])
                    ? self::action('replace', $result)
                    : self::refreshAction($order, $result);
            }
            if ($result['state'] === self::STATE_IN_FLIGHT
                || $result['state'] === self::STATE_MANUAL_REVIEW
                || $result['state'] === self::STATE_UNKNOWN) {
                return self::action($result['state'], $result);
            }

            // NOTPAY / WAIT_BUYER_PAY 仅说明尚未付款。必须先让第三方确认关单，
            // 才能关闭本地订单并创建新的商户订单号。
            $failureState = self::RECOVERY_CLOSE_FAILED;
            $closed = self::close($order);
            if ($closed) {
                $closedResult = self::result(self::STATE_CLOSED, 'CLOSE_CONFIRMED');
                $failureState = self::RECOVERY_RETIRE_FAILED;
                return self::markOrderClosed($order, $closedResult['provider_state'])
                    ? self::action('replace', $closedResult)
                    : self::refreshAction($order, $closedResult);
            }

            // 关单与用户付款可能并发。关单未确认时必须立即复查一次，绝不能
            // 把失败的关单请求当作“可以重建”。
            $failureState = self::RECOVERY_REQUERY_FAILED;
            $after = self::query($order);
            if ($after['state'] === self::STATE_PAID) {
                $failureState = self::RECOVERY_FINALIZE_FAILED;
                self::completePaid($order, $after['transaction_id']);
                return self::action('paid', $after);
            }
            if ($after['state'] === self::STATE_CLOSED) {
                $failureState = self::RECOVERY_RETIRE_FAILED;
                return self::markOrderClosed($order, $after['provider_state'])
                    ? self::action('replace', $after)
                    : self::refreshAction($order, $after);
            }
            return self::action($after['state'], $after);
        } catch (\Throwable $e) {
            self::logWarning('expired_payment_recovery_failed', $order, $failureState . ': ' . $e->getMessage());
            return self::action('unknown', self::result(self::STATE_UNKNOWN, $failureState));
        }
    }

    /** @return array{state:string,provider_state:string,transaction_id:string} */
    private static function query(EdPackageOrder $order): array
    {
        self::bindTenantContext($order);
        return match (strtolower(trim((string)$order->getData('pay_way')))) {
            'wechat' => self::queryWechat($order),
            'alipay' => self::queryAlipay($order),
            default => self::result(self::STATE_UNKNOWN, 'PAY_WAY_INVALID'),
        };
    }

    /** @return array{state:string,provider_state:string,transaction_id:string} */
    private static function queryWechat(EdPackageOrder $order): array
    {
        $paySn = trim((string)$order->getData('pay_sn'));
        $config = WeChatConfigService::getPayConfigByTerminal(UserTerminalEnum::PC);
        $app = new \EasyWeChat\Pay\Application($config);
        $response = $app->getClient()->get(
            'v3/pay/transactions/out-trade-no/' . rawurlencode($paySn),
            ['query' => ['mchid' => $config['mch_id']]]
        );
        $data = $response->toArray(false);
        $result = self::normalizeWechatState(is_array($data) ? $data : []);
        if ($result['state'] !== self::STATE_PAID) {
            return $result;
        }

        $returnedSn = trim((string)($data['out_trade_no'] ?? ''));
        $returnedMch = trim((string)($data['mchid'] ?? ''));
        $returnedCents = $data['amount']['total'] ?? null;
        if ($returnedSn === '' || !hash_equals($paySn, $returnedSn)
            || ($returnedMch !== '' && !hash_equals((string)$config['mch_id'], $returnedMch))
            || !is_numeric($returnedCents)
            || intval($returnedCents) !== self::orderAmountCents($order)) {
            self::logWarning('wechat_paid_identity_mismatch', $order, '微信成功订单的商户号、单号或金额不一致');
            return self::result(self::STATE_MANUAL_REVIEW, 'SUCCESS_IDENTITY_MISMATCH');
        }
        return $result;
    }

    /** @return array{state:string,provider_state:string,transaction_id:string} */
    private static function queryAlipay(EdPackageOrder $order): array
    {
        $orderNo = trim((string)$order->getData('order_no'));
        try {
            $response = (new OnlinePaymentAliPayService(UserTerminalEnum::PC))->checkPay($orderNo);
        } catch (\Throwable $e) {
            $message = strtoupper($e->getMessage());
            if (str_contains($message, 'TRADE_NOT_EXIST')) {
                return self::result(self::STATE_MISSING, 'ACQ.TRADE_NOT_EXIST');
            }
            throw $e;
        }
        $data = is_object($response) && method_exists($response, 'toMap')
            ? $response->toMap()
            : (array)$response;
        $result = self::normalizeAlipayState($data);
        if ($result['state'] !== self::STATE_PAID) {
            return $result;
        }

        $returnedNo = trim((string)($data['outTradeNo'] ?? $data['out_trade_no'] ?? ''));
        $returnedAmount = $data['totalAmount'] ?? $data['total_amount'] ?? null;
        $returnedCents = self::decimalAmountCents($returnedAmount);
        if ($returnedNo === '' || !hash_equals($orderNo, $returnedNo)
            || $returnedCents === null
            || $returnedCents !== self::orderAmountCents($order)) {
            self::logWarning('alipay_paid_identity_mismatch', $order, '支付宝成功订单的商户单号或金额不一致');
            return self::result(self::STATE_MANUAL_REVIEW, 'SUCCESS_IDENTITY_MISMATCH');
        }
        return $result;
    }

    private static function close(EdPackageOrder $order): bool
    {
        self::bindTenantContext($order);
        $payWay = strtolower(trim((string)$order->getData('pay_way')));
        if ($payWay === 'wechat') {
            return self::closeWechat($order);
        }
        if ($payWay === 'alipay') {
            return self::closeAlipay($order);
        }
        return false;
    }

    private static function closeWechat(EdPackageOrder $order): bool
    {
        $paySn = trim((string)$order->getData('pay_sn'));
        $config = WeChatConfigService::getPayConfigByTerminal(UserTerminalEnum::PC);
        $app = new \EasyWeChat\Pay\Application($config);
        $response = $app->getClient()->postJson(
            'v3/pay/transactions/out-trade-no/' . rawurlencode($paySn) . '/close',
            ['mchid' => $config['mch_id']]
        );
        $statusCode = method_exists($response, 'getStatusCode') ? intval($response->getStatusCode()) : 0;
        if (in_array($statusCode, [200, 204], true)) {
            return true;
        }
        $data = $response->toArray(false);
        return in_array(strtoupper(trim((string)($data['code'] ?? ''))), ['ORDER_CLOSED'], true);
    }

    private static function closeAlipay(EdPackageOrder $order): bool
    {
        $orderNo = trim((string)$order->getData('order_no'));
        $response = (new OnlinePaymentAliPayService(UserTerminalEnum::PC))->closePay($orderNo);
        $data = is_object($response) && method_exists($response, 'toMap')
            ? $response->toMap()
            : (array)$response;
        return trim((string)($data['code'] ?? '')) === '10000';
    }

    /** @return array{state:string,provider_state:string,transaction_id:string} */
    private static function normalizeWechatState(array $data): array
    {
        $tradeState = strtoupper(trim((string)($data['trade_state'] ?? '')));
        $errorCode = strtoupper(trim((string)($data['code'] ?? '')));
        if ($tradeState === 'SUCCESS') {
            return self::result(self::STATE_PAID, $tradeState, (string)($data['transaction_id'] ?? ''));
        }
        if (in_array($tradeState, ['CLOSED', 'REVOKED', 'PAYERROR'], true)) {
            return self::result(self::STATE_CLOSED, $tradeState);
        }
        if ($tradeState === 'NOTPAY') {
            return self::result(self::STATE_PENDING, $tradeState);
        }
        if ($tradeState === 'USERPAYING') {
            return self::result(self::STATE_IN_FLIGHT, $tradeState);
        }
        if ($tradeState === 'REFUND') {
            return self::result(self::STATE_MANUAL_REVIEW, $tradeState);
        }
        if (in_array($errorCode, ['ORDER_NOT_EXIST', 'ORDERNOTEXIST'], true)) {
            return self::result(self::STATE_MISSING, $errorCode);
        }
        return self::result(self::STATE_UNKNOWN, $tradeState ?: ($errorCode ?: 'UNKNOWN'));
    }

    /** @return array{state:string,provider_state:string,transaction_id:string} */
    private static function normalizeAlipayState(array $data): array
    {
        $tradeStatus = strtoupper(trim((string)($data['tradeStatus'] ?? $data['trade_status'] ?? '')));
        $code = strtoupper(trim((string)($data['code'] ?? '')));
        $subCode = strtoupper(trim((string)($data['subCode'] ?? $data['sub_code'] ?? '')));
        if (in_array($tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            return self::result(
                self::STATE_PAID,
                $tradeStatus,
                (string)($data['tradeNo'] ?? $data['trade_no'] ?? '')
            );
        }
        if ($tradeStatus === 'TRADE_CLOSED') {
            return self::result(self::STATE_CLOSED, $tradeStatus);
        }
        if ($tradeStatus === 'WAIT_BUYER_PAY') {
            return self::result(self::STATE_PENDING, $tradeStatus);
        }
        if (str_contains($subCode, 'TRADE_NOT_EXIST')
            || ($code === '40004' && $tradeStatus === '')) {
            return self::result(self::STATE_MISSING, $subCode ?: $code);
        }
        return self::result(self::STATE_UNKNOWN, $tradeStatus ?: ($subCode ?: ($code ?: 'UNKNOWN')));
    }

    private static function completePaid(EdPackageOrder $order, string $transactionId): void
    {
        (new PackagePayHandler())->handlePaid((string)$order->getData('order_no'), [
            'transaction_id' => $transactionId,
        ]);
    }

    private static function resetMissingAttempt(EdPackageOrder $order): bool
    {
        $paySn = trim((string)$order->getData('pay_sn'));
        $affected = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where([
                'id' => intval($order->getData('id')),
                'tenant_id' => intval($order->getData('tenant_id')),
                'user_id' => intval($order->getData('user_id')),
                'source' => 'pc_online',
                'pay_status' => 0,
                'pay_sn' => $paySn,
            ])
            ->where('delete_time', 0)
            ->update([
                'pay_way' => '',
                'pay_sn' => '',
                'prepay_payload' => '',
                'prepay_expire_time' => 0,
                'remark' => '第三方未找到原支付请求，系统允许安全重建',
                'update_time' => time(),
            ]);
        return intval($affected) === 1;
    }

    private static function markOrderClosed(EdPackageOrder $order, string $providerState): bool
    {
        $paySn = trim((string)$order->getData('pay_sn'));
        $remark = '原第三方支付已关闭（' . mb_substr($providerState, 0, 64) . '），可创建新支付订单';
        $affected = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where([
                'id' => intval($order->getData('id')),
                'tenant_id' => intval($order->getData('tenant_id')),
                'user_id' => intval($order->getData('user_id')),
                'source' => 'pc_online',
                'pay_status' => 0,
                'pay_sn' => $paySn,
            ])
            ->where('delete_time', 0)
            ->update([
                'pay_status' => 3,
                'fulfillment_status' => 'closed',
                'prepay_payload' => '',
                'prepay_expire_time' => 0,
                'remark' => mb_substr($remark, 0, 512),
                'update_time' => time(),
            ]);
        if (intval($affected) === 1) {
            return true;
        }
        $fresh = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('id', intval($order->getData('id')))
            ->where('tenant_id', intval($order->getData('tenant_id')))
            ->where('user_id', intval($order->getData('user_id')))
            ->where('delete_time', 0)
            ->findOrEmpty();
        return !$fresh->isEmpty() && intval($fresh->getData('pay_status')) === 3;
    }

    /** @return array{action:string,state:string,provider_state:string,transaction_id:string} */
    private static function refreshAction(EdPackageOrder $order, array $fallback): array
    {
        $fresh = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('id', intval($order->getData('id')))
            ->where('tenant_id', intval($order->getData('tenant_id')))
            ->where('user_id', intval($order->getData('user_id')))
            ->where('delete_time', 0)
            ->findOrEmpty();
        if (!$fresh->isEmpty() && intval($fresh->getData('pay_status')) === 1) {
            return self::action('paid', self::result(self::STATE_PAID, 'LOCAL_PAID'));
        }
        if (!$fresh->isEmpty() && intval($fresh->getData('pay_status')) === 3) {
            return self::action('replace', self::result(self::STATE_CLOSED, 'LOCAL_CLOSED'));
        }
        return self::action('unknown', $fallback);
    }

    private static function bindTenantContext(EdPackageOrder $order): void
    {
        $tenantId = intval($order->getData('tenant_id'));
        $request = request();
        $requestTenantId = intval($request->tenantId ?? $request->tenant_id ?? 0);
        if ($tenantId <= 0 || ($requestTenantId > 0 && $requestTenantId !== $tenantId)) {
            throw new \RuntimeException('支付订单租户上下文不一致');
        }
        $request->tenantId = $tenantId;
        $request->tenant_id = $tenantId;
    }

    private static function orderAmountCents(EdPackageOrder $order): int
    {
        $cents = self::decimalAmountCents($order->getData('order_amount'));
        if ($cents === null) {
            throw new \RuntimeException('支付订单金额格式无效');
        }
        return $cents;
    }

    private static function decimalAmountCents($value): ?int
    {
        $amount = trim((string)$value);
        if (!preg_match('/^(0|[1-9]\d*)(?:\.(\d{1,2}))?$/D', $amount, $matches)) {
            return null;
        }
        $whole = explode('.', $amount, 2)[0];
        $maxWhole = (string)intdiv(PHP_INT_MAX - 99, 100);
        if (strlen($whole) > strlen($maxWhole)
            || (strlen($whole) === strlen($maxWhole) && strcmp($whole, $maxWhole) > 0)) {
            return null;
        }
        $fraction = str_pad((string)($matches[2] ?? ''), 2, '0');
        return intval($whole) * 100 + intval($fraction);
    }

    /** @return array{state:string,provider_state:string,transaction_id:string} */
    private static function result(string $state, string $providerState, string $transactionId = ''): array
    {
        return [
            'state' => $state,
            'provider_state' => $providerState,
            'transaction_id' => trim($transactionId),
        ];
    }

    /** @return array{action:string,state:string,provider_state:string,transaction_id:string} */
    private static function action(string $action, array $result): array
    {
        return ['action' => $action] + $result;
    }

    private static function logWarning(string $event, EdPackageOrder $order, string $message): void
    {
        Log::warning(sprintf(
            'Ecom online payment recovery %s: tenant_id=%d order_id=%d order_no=%s pay_way=%s pay_sn=%s message=%s',
            $event,
            intval($order->getData('tenant_id')),
            intval($order->getData('id')),
            (string)$order->getData('order_no'),
            (string)$order->getData('pay_way'),
            (string)$order->getData('pay_sn'),
            mb_substr($message, 0, 300)
        ));
    }
}
