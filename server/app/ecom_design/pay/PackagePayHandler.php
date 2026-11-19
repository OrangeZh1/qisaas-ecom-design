<?php
namespace app\ecom_design\pay;

use app\common\enum\PayEnum;
use app\common\pay\AppPayHandlerInterface;
use app\ecom_design\model\EdPackageOrder;
use app\ecom_design\service\PackageSubscriptionService;

class PackagePayHandler implements AppPayHandlerInterface
{
    public const PAY_RESERVATION_PREFIX = 'ed_reserve_';

    public function getFrom(): string
    {
        return PackageSubscriptionService::PAY_FROM;
    }

    public function getPayDesc(): string
    {
        return 'AI电商设计套餐/积分';
    }

    public function getOrder($orderId)
    {
        $scope = $this->currentRequestScope();
        return (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where([
                'id' => intval($orderId),
                'tenant_id' => $scope['tenant_id'],
                'user_id' => $scope['user_id'],
                'source' => 'pc_online',
            ])
            ->where('delete_time', 0)
            ->findOrEmpty();
    }

    public function getOrderBySn(string $sn)
    {
        return (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where(['order_no' => $sn, 'source' => 'pc_online'])
            ->where('delete_time', 0)
            ->findOrEmpty();
    }

    public function getOrderAmount($order): float
    {
        return round(floatval($order['order_amount'] ?? 0), 2);
    }

    public function getOrderSn($order): string
    {
        return (string)($order['order_no'] ?? '');
    }

    public function getUserId($order): int
    {
        return intval($order['user_id'] ?? 0);
    }

    public function isPaid($order): bool
    {
        return intval($order['pay_status'] ?? 0) === 1;
    }

    public function updatePayWay(int $orderId, int $payWay, string $paySn): void
    {
        $scope = $this->currentRequestScope();
        $name = [PayEnum::WECHAT_PAY => 'wechat', PayEnum::ALI_PAY => 'alipay'][$payWay] ?? '';
        if ($name === '') {
            throw new \RuntimeException('不支持的在线支付方式');
        }
        $updated = EdPackageOrder::withoutGlobalScope(['tenantId'])
            ->where([
                'id' => $orderId,
                'tenant_id' => $scope['tenant_id'],
                'user_id' => $scope['user_id'],
                'source' => 'pc_online',
                'pay_status' => 0,
            ])
            ->where('pay_way', $name)
            ->whereLike('pay_sn', self::PAY_RESERVATION_PREFIX . '%')
            ->update(['pay_way' => $name, 'pay_sn' => $paySn, 'update_time' => time()]);
        if (intval($updated) !== 1) {
            throw new \RuntimeException('支付请求未取得唯一预支付占用');
        }
    }

    public function handlePaid(string $orderSn, array $extra): void
    {
        PackageSubscriptionService::completeOnlinePayment($orderSn, $extra);
    }

    /**
     * 通用支付控制器不会把当前用户传给处理器，应用订单必须在处理器内部绑定登录态。
     * 异步支付回调只调用 getOrderBySn()，因此不会被请求态校验误拦。
     */
    private function currentRequestScope(): array
    {
        $request = request();
        $userInfo = (array)($request->userInfo ?? []);
        $tenantId = intval($request->tenantId ?? $request->tenant_id ?? 0);
        $userId = intval($userInfo['user_id'] ?? $userInfo['id'] ?? 0);
        if ($tenantId <= 0 || $userId <= 0) {
            throw new \RuntimeException('登录状态已失效，请重新登录');
        }
        return ['tenant_id' => $tenantId, 'user_id' => $userId];
    }
}
