<?php
namespace app\ecom_design\service;

use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\user\User as FrameworkUser;
use app\ecom_design\model\EdCardCode;
use app\ecom_design\model\EdPackage;
use app\ecom_design\model\EdPackageOrder;
use app\ecom_design\model\EdUserPackage;
use RuntimeException;
use think\facade\Db;

/**
 * PC 套餐 / 积分方案购买与卡密兑换。
 *
 * 金额只使用框架 user.user_money；AI 生成积分账户不参与人民币套餐支付。
 */
class PackageSubscriptionService
{
    public const PAY_FROM = 'ecom_design_package';
    private const MAX_ACTIVE_PROVIDER_ORDERS_PER_USER = 10;
    private const MAX_ACTIVE_PROVIDER_ORDERS_PER_TENANT = 1000;

    public static function balance(int $tenantId, int $userId): float
    {
        $value = (new FrameworkUser())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'id' => $userId, 'is_disable' => 0])
            ->whereNull('delete_time')
            ->value('user_money');
        return self::money($value);
    }

    public static function purchaseWithBalance(
        int $tenantId,
        int $userId,
        string $packageCode,
        string $requestKey
    ): array {
        $packageCode = trim($packageCode);
        $requestKey = trim($requestKey);
        if ($tenantId <= 0 || $userId <= 0) {
            throw new RuntimeException('登录状态已失效，请重新登录');
        }
        if ($packageCode === '') {
            throw new RuntimeException('请选择要购买的方案');
        }
        if (!preg_match('/^[A-Za-z0-9:_-]{8,64}$/', $requestKey)) {
            throw new RuntimeException('购买请求标识无效，请刷新页面后重试');
        }

        return Db::transaction(function () use ($tenantId, $userId, $packageCode, $requestKey): array {
            $user = self::lockedUser($tenantId, $userId);
            $existing = self::orderByRequestKey($tenantId, $userId, $requestKey, true);
            if ($existing) {
                if (intval($existing['pay_status'] ?? 0) !== 1) {
                    throw new RuntimeException('该购买请求尚未完成支付，请勿重复提交');
                }
                return self::result($existing, self::rawUserBalance($tenantId, $userId), true);
            }

            $package = self::packageByCode($tenantId, $packageCode);
            if (!$package) {
                throw new RuntimeException('方案不存在、已停用或不属于当前租户');
            }
            self::assertFulfillableProduct($package);
            $priceCents = self::cents($package['price'] ?? 0);
            if ($priceCents <= 0) {
                throw new RuntimeException('免费方案不支持余额购买，请联系管理员分配');
            }
            if (self::sameLifetimePackage($tenantId, $userId, $package)) {
                throw new RuntimeException('当前套餐已长期有效，无需重复购买');
            }

            $balanceCents = self::cents($user->getData('user_money'));
            if ($balanceCents < $priceCents) {
                throw new RuntimeException(sprintf(
                    '账户余额不足：当前可用 ¥%.2f，本次需支付 ¥%.2f',
                    $balanceCents / 100,
                    $priceCents / 100
                ));
            }

            $now = time();
            $price = number_format($priceCents / 100, 2, '.', '');
            $orderNo = self::newOrderNo($tenantId);
            $updated = Db::name('user')
                ->where(['tenant_id' => $tenantId, 'id' => $userId, 'is_disable' => 0])
                ->whereNull('delete_time')
                ->where('user_money', '>=', $price)
                ->dec('user_money', $price)
                ->update(['update_time' => $now]);
            if ($updated !== 1) {
                throw new RuntimeException('账户余额不足或余额状态已变化，请刷新后重试');
            }

            $order = EdPackageOrder::create([
                'tenant_id' => $tenantId,
                'order_no' => $orderNo,
                'user_id' => $userId,
                'request_key' => $requestKey,
                'package_code' => (string)$package['code'],
                'package_name' => (string)$package['name'],
                'product_type' => self::productType($package),
                'credit_amount' => max(0, intval($package['credit_amount'] ?? 0)),
                'fulfillment_snapshot' => self::encodeFulfillmentSnapshot($package),
                'order_amount' => $price,
                'pay_amount' => $price,
                'pay_way' => 'balance',
                'pay_status' => 1,
                'fulfillment_status' => 'fulfilled',
                'source' => 'pc',
                'pay_time' => $now,
                'refund_time' => 0,
                'remark' => self::productType($package) === 'credit' ? 'PC账户余额购买积分方案' : 'PC账户余额购买套餐',
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $log = AccountLogLogic::add(
                $userId,
                AccountLogEnum::UM_DEC_ADMIN,
                AccountLogEnum::DEC,
                $price,
                $orderNo,
                '购买AI电商设计' . (self::productType($package) === 'credit' ? '积分方案：' : '套餐：') . (string)$package['name'],
                [
                    'tenant_id' => $tenantId,
                    'business' => self::productType($package) === 'credit' ? 'ecom_design_credit_purchase' : 'ecom_design_package_purchase',
                    'package_code' => (string)$package['code'],
                    'order_id' => intval($order->id),
                ]
            );
            if (!$log) {
                throw new RuntimeException('账户流水记录失败，本次购买已回滚');
            }

            self::grantProduct($tenantId, $userId, $package, $orderNo, '余额购买');
            $row = $order->toArray();
            return self::result($row, self::rawUserBalance($tenantId, $userId), false);
        });
    }

    public static function redeemCard(int $tenantId, int $userId, string $code): array
    {
        $code = strtoupper(trim($code));
        if ($tenantId <= 0 || $userId <= 0) {
            throw new RuntimeException('登录状态已失效，请重新登录');
        }
        if (!preg_match('/^[A-Z0-9]{4,64}$/', $code)) {
            throw new RuntimeException('请输入有效卡密');
        }

        return Db::transaction(function () use ($tenantId, $userId, $code): array {
            self::lockedUser($tenantId, $userId);
            $cardModel = (new EdCardCode())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'code' => $code])
                ->where('delete_time', 0)
                ->lock(true)
                ->findOrEmpty();
            if ($cardModel->isEmpty()) {
                throw new RuntimeException('卡密不存在或不属于当前租户');
            }

            $card = $cardModel->toArray();
            $status = intval($cardModel->getData('status'));
            $maxUseCount = max(1, intval($cardModel->getData('max_use_count')));
            $useCount = max(0, intval($cardModel->getData('use_count')));
            if ($maxUseCount !== 1) {
                throw new RuntimeException('该卡密使用次数配置不受支持，请联系管理员');
            }
            if ($status === 1 || $useCount >= $maxUseCount) {
                if (intval($cardModel->getData('use_user_id')) === $userId && intval($cardModel->getData('use_order_id')) > 0) {
                    $order = self::paidOrder($tenantId, $userId, intval($cardModel->getData('use_order_id')));
                    if ($order) {
                        return self::result($order, self::rawUserBalance($tenantId, $userId), true);
                    }
                }
                throw new RuntimeException('该卡密已被使用');
            }
            if ($status === 2) {
                throw new RuntimeException('该卡密已作废');
            }
            if ($status !== 0) {
                throw new RuntimeException('卡密状态异常，请联系管理员');
            }
            $expireTime = intval($cardModel->getData('expire_time'));
            if ($expireTime > 0 && $expireTime < time()) {
                throw new RuntimeException('该卡密已过期');
            }

            $package = self::packageByCode($tenantId, (string)($card['package_code'] ?? ''));
            if (!$package) {
                throw new RuntimeException('卡密绑定的方案已停用或不存在');
            }
            self::assertFulfillableProduct($package);
            if (self::sameLifetimePackage($tenantId, $userId, $package)) {
                throw new RuntimeException('当前套餐已长期有效，无需重复兑换');
            }

            $requestKey = 'card:' . intval($card['id']);
            $existing = self::orderByRequestKey($tenantId, $userId, $requestKey, true);
            if ($existing) {
                if (intval($existing['pay_status'] ?? 0) !== 1) {
                    throw new RuntimeException('卡密兑换订单状态异常，请联系管理员');
                }
                return self::result($existing, self::rawUserBalance($tenantId, $userId), true);
            }

            $now = time();
            $orderNo = self::newOrderNo($tenantId);
            $order = EdPackageOrder::create([
                'tenant_id' => $tenantId,
                'order_no' => $orderNo,
                'user_id' => $userId,
                'request_key' => $requestKey,
                'package_code' => (string)$package['code'],
                'package_name' => (string)$package['name'],
                'product_type' => self::productType($package),
                'credit_amount' => max(0, intval($package['credit_amount'] ?? 0)),
                'fulfillment_snapshot' => self::encodeFulfillmentSnapshot($package),
                'order_amount' => number_format(self::cents($package['price'] ?? 0) / 100, 2, '.', ''),
                'pay_amount' => 0,
                'pay_way' => 'card',
                'pay_status' => 1,
                'fulfillment_status' => 'fulfilled',
                'source' => 'pc_card',
                'pay_time' => $now,
                'refund_time' => 0,
                'remark' => self::productType($package) === 'credit' ? 'PC卡密兑换积分方案' : 'PC卡密兑换套餐',
                'create_time' => $now,
                'update_time' => $now,
            ]);

            self::grantProduct($tenantId, $userId, $package, $orderNo, '卡密兑换');
            $cardModel->save([
                'status' => 1,
                'use_count' => $useCount + 1,
                'use_user_id' => $userId,
                'use_order_id' => intval($order->id),
                'use_time' => $now,
                'update_time' => $now,
            ]);

            return self::result($order->toArray(), self::rawUserBalance($tenantId, $userId), false);
        });
    }

    /**
     * 创建第三方支付待支付订单。request_key 保证用户重复点击不会产生多笔订单。
     */
    public static function createOnlineOrder(
        int $tenantId,
        int $userId,
        string $packageCode,
        string $requestKey
    ): array {
        $packageCode = trim($packageCode);
        $requestKey = trim($requestKey);
        if ($tenantId <= 0 || $userId <= 0) {
            throw new RuntimeException('登录状态已失效，请重新登录');
        }
        if ($packageCode === '') {
            throw new RuntimeException('请选择要购买的方案');
        }
        if (!preg_match('/^[A-Za-z0-9:_-]{8,64}$/', $requestKey)) {
            throw new RuntimeException('购买请求标识无效，请刷新页面后重试');
        }

        return self::withTenantOnlineOrderLock($tenantId, function () use ($tenantId, $userId, $packageCode, $requestKey): array {
          return Db::transaction(function () use ($tenantId, $userId, $packageCode, $requestKey): array {
            self::lockedUser($tenantId, $userId);
            $existing = self::orderByRequestKey($tenantId, $userId, $requestKey, true);
            if ($existing) {
                if ((string)($existing['package_code'] ?? '') !== $packageCode) {
                    throw new RuntimeException('购买请求与套餐不一致，请刷新页面后重试');
                }
                $existingSnapshot = self::decodeFulfillmentSnapshot((string)($existing['fulfillment_snapshot'] ?? ''));
                if (!$existingSnapshot) {
                    throw new RuntimeException('旧版待支付订单缺少权益快照，已禁止继续支付，请关闭窗口后重新下单');
                }
                self::assertFulfillableProduct($existingSnapshot);
                return self::onlineResult($existing, true);
            }

            $package = self::packageByCode($tenantId, $packageCode);
            if (!$package) {
                throw new RuntimeException('方案不存在、已停用或不属于当前租户');
            }
            self::assertFulfillableProduct($package);
            $priceCents = self::cents($package['price'] ?? 0);
            if ($priceCents <= 0) {
                throw new RuntimeException('免费方案不支持在线支付，请联系管理员分配');
            }
            if (self::sameLifetimePackage($tenantId, $userId, $package)) {
                throw new RuntimeException('当前套餐已长期有效，无需重复购买');
            }

            $now = time();
            // 从未提交给支付供应商的旧订单可以立即安全关闭，避免历史空订单
            // 阻止重新购买或被唯一请求键持续放大；已有 pay_sn 的订单必须保留核对。
            EdPackageOrder::withoutGlobalScope(['tenantId'])
                ->where([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'source' => 'pc_online',
                    'pay_status' => 0,
                    'pay_sn' => '',
                ])
                ->where('delete_time', 0)
                ->update([
                    'pay_status' => 3,
                    'fulfillment_status' => 'closed',
                    'remark' => '未发起支付，系统自动关闭',
                    'update_time' => $now,
                ]);
            $userActive = EdPackageOrder::withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'source' => 'pc_online', 'pay_status' => 0])
                ->where('pay_sn', '<>', '')
                ->where('delete_time', 0)
                ->count();
            if (intval($userActive) >= self::MAX_ACTIVE_PROVIDER_ORDERS_PER_USER) {
                throw new RuntimeException('待核对的在线支付订单过多，请先完成支付或联系管理员处理');
            }
            $tenantActive = EdPackageOrder::withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'source' => 'pc_online', 'pay_status' => 0])
                ->where('pay_sn', '<>', '')
                ->where('delete_time', 0)
                ->count();
            if (intval($tenantActive) >= self::MAX_ACTIVE_PROVIDER_ORDERS_PER_TENANT) {
                throw new RuntimeException('当前站点待核对的在线支付订单过多，请稍后再试');
            }
            $price = number_format($priceCents / 100, 2, '.', '');
            $order = EdPackageOrder::create([
                'tenant_id' => $tenantId,
                'order_no' => self::newOnlineOrderNo(),
                'user_id' => $userId,
                'request_key' => $requestKey,
                'package_code' => (string)$package['code'],
                'package_name' => (string)$package['name'],
                'product_type' => self::productType($package),
                'credit_amount' => max(0, intval($package['credit_amount'] ?? 0)),
                'fulfillment_snapshot' => self::encodeFulfillmentSnapshot($package),
                'order_amount' => $price,
                'pay_amount' => 0,
                'pay_way' => '',
                'pay_sn' => '',
                'transaction_id' => '',
                'prepay_payload' => '',
                'prepay_expire_time' => 0,
                'pay_status' => 0,
                'fulfillment_status' => 'pending',
                'source' => 'pc_online',
                'pay_time' => 0,
                'refund_time' => 0,
                'remark' => self::productType($package) === 'credit' ? 'PC在线支付积分方案' : 'PC在线支付套餐',
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return self::onlineResult($order->toArray(), false);
          });
        });
    }

    public static function ownedOnlineOrder(int $tenantId, int $userId, int $orderId, bool $lock = false)
    {
        $query = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'id' => $orderId,
                'source' => 'pc_online',
            ])
            ->where('delete_time', 0);
        if ($lock) {
            $query->lock(true);
        }
        $order = $query->findOrEmpty();
        if ($order->isEmpty()) {
            throw new RuntimeException('待支付订单不存在');
        }
        if (intval($order->getData('pay_status')) === 0) {
            $snapshot = self::decodeFulfillmentSnapshot((string)$order->getData('fulfillment_snapshot'));
            if (!$snapshot) {
                throw new RuntimeException('旧版待支付订单缺少权益快照，已禁止继续支付，请重新下单');
            }
            self::assertFulfillableProduct($snapshot);
            if (self::sameLifetimePackage($tenantId, $userId, $snapshot)) {
                throw new RuntimeException('当前套餐已长期有效，该待支付订单已禁止继续支付');
            }
        }
        return $order;
    }

    /** 支付回调发放入口；订单行锁和 pay_status 共同保证重复回调只发放一次。 */
    public static function completeOnlinePayment(string $orderNo, array $extra = []): void
    {
        Db::transaction(function () use ($orderNo, $extra): void {
            $order = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
                ->where(['order_no' => $orderNo, 'source' => 'pc_online'])
                ->where('delete_time', 0)
                ->lock(true)
                ->findOrEmpty();
            if ($order->isEmpty()) {
                throw new RuntimeException('支付订单不存在');
            }
            if (intval($order->getData('pay_status')) === 1) {
                return;
            }
            if (intval($order->getData('pay_status')) !== 0) {
                throw new RuntimeException('支付订单状态不可完成');
            }
            $tenantId = intval($order->getData('tenant_id'));
            $userId = intval($order->getData('user_id'));
            $user = Db::name('user')->where(['tenant_id' => $tenantId, 'id' => $userId])->lock(true)->find();
            if (!$user || intval($user['is_disable'] ?? 0) === 1 || !empty($user['delete_time'])) {
                self::markOnlinePaidManual($order, $extra, '用户已停用或删除，待人工退款或履约');
                return;
            }
            $package = self::decodeFulfillmentSnapshot((string)$order->getData('fulfillment_snapshot'));
            if (!$package
                || (string)($package['code'] ?? '') !== (string)$order->getData('package_code')
                || self::productType($package) !== (string)$order->getData('product_type')) {
                self::markOnlinePaidManual($order, $extra, '订单权益快照缺失或损坏，待人工退款或履约');
                return;
            }
            try {
                self::assertFulfillableProduct($package);
            } catch (RuntimeException $e) {
                self::markOnlinePaidManual($order, $extra, $e->getMessage());
                return;
            }
            if (self::sameLifetimePackage($tenantId, $userId, $package)) {
                self::markOnlinePaidManual($order, $extra, '长期套餐已通过其他订单生效，当前付款待人工退款或履约');
                return;
            }

            Db::execute('SAVEPOINT ecom_design_fulfillment');
            try {
                self::grantProduct($tenantId, $userId, $package, (string)$order->getData('order_no'), '在线支付');
                Db::execute('RELEASE SAVEPOINT ecom_design_fulfillment');
                $now = time();
                $order->save([
                    'pay_status' => 1,
                    'fulfillment_status' => 'fulfilled',
                    'pay_amount' => $order->getData('order_amount'),
                    'transaction_id' => mb_substr(trim((string)($extra['transaction_id'] ?? '')), 0, 128),
                    'pay_time' => $now,
                    'prepay_payload' => '',
                    'prepay_expire_time' => 0,
                    'update_time' => $now,
                ]);
            } catch (\Throwable $e) {
                try {
                    Db::execute('ROLLBACK TO SAVEPOINT ecom_design_fulfillment');
                    Db::execute('RELEASE SAVEPOINT ecom_design_fulfillment');
                } catch (\Throwable) {
                    throw $e;
                }
                self::markOnlinePaidManual($order, $extra, '自动履约失败，待人工退款或补发：' . mb_substr($e->getMessage(), 0, 200));
            }
        });
    }

    private static function lockedUser(int $tenantId, int $userId)
    {
        $user = (new FrameworkUser())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'id' => $userId, 'is_disable' => 0])
            ->whereNull('delete_time')
            ->lock(true)
            ->findOrEmpty();
        if ($user->isEmpty()) {
            throw new RuntimeException('用户不存在或已停用');
        }
        return $user;
    }

    /** 租户级命名锁保证“统计已提交供应商订单 -> 创建订单”跨用户原子。 */
    private static function withTenantOnlineOrderLock(int $tenantId, callable $callback)
    {
        $lockName = 'ed_online_order_' . substr(hash('sha256', (string)$tenantId), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 5) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('在线支付订单正在处理中，请稍后重试');
        }
        try {
            return $callback();
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // 当前连接关闭时 MySQL 会自动释放命名锁。
            }
        }
    }

    private static function packageByCode(int $tenantId, string $code): array
    {
        if ($code === '') {
            return [];
        }
        $rows = (new EdPackage())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->where(['code' => $code, 'status' => 1])
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'asc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $package = [];
        foreach ($rows as $row) {
            $package = $row;
        }
        return $package;
    }

    private static function fulfillmentSnapshot(array $package): array
    {
        $productType = self::productType($package);
        return [
            'version' => 1,
            'code' => (string)($package['code'] ?? ''),
            'name' => (string)($package['name'] ?? ''),
            'product_type' => $productType,
            'credit_amount' => $productType === 'credit' ? max(0, intval($package['credit_amount'] ?? 0)) : 0,
            'duration_days' => $productType === 'package' ? max(0, intval($package['duration_days'] ?? 0)) : 0,
            'generation_quota' => $productType === 'package' ? max(0, intval($package['generation_quota'] ?? 0)) : 0,
            'analysis_quota' => $productType === 'package' ? max(0, intval($package['analysis_quota'] ?? 0)) : 0,
            'video_quota' => $productType === 'package' ? max(0, intval($package['video_quota'] ?? 0)) : 0,
            'concurrent_limit' => $productType === 'package' ? max(1, intval($package['concurrent_limit'] ?? 1)) : 1,
        ];
    }

    private static function encodeFulfillmentSnapshot(array $package): string
    {
        return json_encode(
            self::fulfillmentSnapshot($package),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    private static function decodeFulfillmentSnapshot(string $snapshot): array
    {
        if ($snapshot === '' || strlen($snapshot) > 16384) {
            return [];
        }
        $decoded = json_decode($snapshot, true);
        if (!is_array($decoded)
            || intval($decoded['version'] ?? 0) !== 1
            || trim((string)($decoded['code'] ?? '')) === ''
            || !in_array((string)($decoded['product_type'] ?? ''), ['package', 'credit'], true)) {
            return [];
        }
        return self::fulfillmentSnapshot($decoded);
    }

    private static function grantPackage(
        int $tenantId,
        int $userId,
        array $package,
        string $orderNo,
        string $source
    ): void {
        $now = time();
        $currentModel = (new EdUserPackage())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->where('delete_time', 0)
            ->lock(true)
            ->findOrEmpty();
        $current = $currentModel->isEmpty() ? [] : $currentModel->toArray();
        $sameActive = $current
            && (string)($current['package_code'] ?? '') === (string)$package['code']
            && intval($current['status'] ?? 0) === 1
            && (intval($current['end_time'] ?? 0) === 0 || intval($current['end_time']) >= $now);
        $durationDays = max(0, intval($package['duration_days'] ?? 0));
        if ($sameActive && $durationDays === 0 && intval($current['end_time'] ?? 0) === 0) {
            throw new RuntimeException('当前套餐已长期有效，无需重复办理');
        }

        if ($sameActive) {
            $endTime = $durationDays > 0
                ? max($now, intval($current['end_time'] ?? 0)) + $durationDays * 86400
                : 0;
            $generationUsed = intval($current['generation_used'] ?? 0);
            $analysisUsed = intval($current['analysis_used'] ?? 0);
            $videoUsed = intval($current['video_used'] ?? 0);
            $generationQuota = self::addQuota($current['generation_quota'] ?? 0, $package['generation_quota'] ?? 0);
            $analysisQuota = self::addQuota($current['analysis_quota'] ?? 0, $package['analysis_quota'] ?? 0);
            $videoQuota = self::addQuota($current['video_quota'] ?? 0, $package['video_quota'] ?? 0);
            $startTime = intval($current['start_time'] ?? 0) ?: $now;
            $entitlementRevision = max(1, intval($current['entitlement_revision'] ?? 1));
        } else {
            $endTime = $durationDays > 0 ? $now + $durationDays * 86400 - 1 : 0;
            $generationUsed = 0;
            $analysisUsed = 0;
            $videoUsed = 0;
            $generationQuota = max(0, intval($package['generation_quota'] ?? 0));
            $analysisQuota = max(0, intval($package['analysis_quota'] ?? 0));
            $videoQuota = max(0, intval($package['video_quota'] ?? 0));
            $startTime = $now;
            $entitlementRevision = $current
                ? max(1, intval($current['entitlement_revision'] ?? 1)) + 1
                : 1;
        }

        $data = [
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'package_code' => (string)$package['code'],
            'entitlement_revision' => $entitlementRevision,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'generation_quota' => $generationQuota,
            'generation_used' => $generationUsed,
            'analysis_quota' => $analysisQuota,
            'analysis_used' => $analysisUsed,
            'video_quota' => $videoQuota,
            'video_used' => $videoUsed,
            'concurrent_limit' => max(1, intval($package['concurrent_limit'] ?? 1)),
            'status' => 1,
            'remark' => $source . '，订单号：' . $orderNo,
            'update_time' => $now,
        ];
        if ($currentModel->isEmpty()) {
            $data['create_time'] = $now;
            EdUserPackage::create($data);
        } else {
            $currentModel->save($data);
        }
    }

    private static function grantProduct(
        int $tenantId,
        int $userId,
        array $package,
        string $orderNo,
        string $source
    ): void {
        if (self::productType($package) === 'credit') {
            $amount = max(0, intval($package['credit_amount'] ?? 0));
            if ($amount <= 0) {
                throw new RuntimeException('积分方案未配置有效到账积分');
            }
            CreditService::grant(
                $tenantId,
                $userId,
                $amount,
                'credit_purchase',
                $orderNo,
                $source . '积分方案：' . (string)($package['name'] ?? ''),
                'purchase_grant',
                [
                    'operation' => 'purchase_grant',
                    'package_code' => (string)($package['code'] ?? ''),
                    'amount' => $amount,
                ]
            );
            return;
        }
        self::grantPackage($tenantId, $userId, $package, $orderNo, $source);
    }

    private static function assertFulfillableProduct(array $package): void
    {
        if (self::productType($package) === 'credit') {
            $amount = intval($package['credit_amount'] ?? 0);
            if ($amount <= 0) {
                throw new RuntimeException('积分方案未配置有效到账积分，禁止创建支付订单');
            }
            if ($amount > 1_000_000_000) throw new RuntimeException('积分方案单次到账积分超过安全上限');
            return;
        }
        $quotas = [
            max(0, intval($package['generation_quota'] ?? 0)),
            max(0, intval($package['analysis_quota'] ?? 0)),
            max(0, intval($package['video_quota'] ?? 0)),
        ];
        foreach ($quotas as $value) {
            if ($value > 1_000_000_000) throw new RuntimeException('套餐单项额度超过安全上限');
        }
        $quota = array_sum($quotas);
        if ($quota <= 0) {
            throw new RuntimeException('套餐未配置任何可用额度，禁止创建支付订单');
        }
    }

    private static function markOnlinePaidManual($order, array $extra, string $reason): void
    {
        $now = time();
        $remark = trim((string)$order->getData('remark') . '；' . $reason);
        $order->save([
            'pay_status' => 1,
            'fulfillment_status' => 'manual_review',
            'pay_amount' => $order->getData('order_amount'),
            'transaction_id' => mb_substr(trim((string)($extra['transaction_id'] ?? '')), 0, 128),
            'pay_time' => $now,
            'prepay_payload' => '',
            'prepay_expire_time' => 0,
            'remark' => mb_substr($remark, 0, 512),
            'update_time' => $now,
        ]);
    }

    private static function sameLifetimePackage(int $tenantId, int $userId, array $package): bool
    {
        if (self::productType($package) !== 'package') {
            return false;
        }
        if (intval($package['duration_days'] ?? 0) !== 0) {
            return false;
        }
        return (new EdUserPackage())->withoutGlobalScope(['tenantId'])
            ->where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'package_code' => (string)($package['code'] ?? ''),
                'status' => 1,
                'end_time' => 0,
            ])
            ->where('delete_time', 0)
            ->count() > 0;
    }

    private static function orderByRequestKey(int $tenantId, int $userId, string $requestKey, bool $lock): array
    {
        $query = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'request_key' => $requestKey])
            ->where('delete_time', 0);
        if ($lock) {
            $query->lock(true);
        }
        $model = $query->findOrEmpty();
        return $model->isEmpty() ? [] : $model->toArray();
    }

    private static function paidOrder(int $tenantId, int $userId, int $orderId): array
    {
        $model = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'id' => $orderId,
                'pay_status' => 1,
            ])
            ->where('delete_time', 0)
            ->findOrEmpty();
        return $model->isEmpty() ? [] : $model->toArray();
    }

    private static function rawUserBalance(int $tenantId, int $userId): float
    {
        return self::money(Db::name('user')
            ->where(['tenant_id' => $tenantId, 'id' => $userId])
            ->whereNull('delete_time')
            ->value('user_money'));
    }

    private static function newOrderNo(int $tenantId): string
    {
        do {
            $orderNo = 'EDP' . date('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
            $exists = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'order_no' => $orderNo])
                ->count();
        } while ($exists > 0);
        return $orderNo;
    }

    /** 微信回调会截取前 18 位，因此在线支付业务单号必须恰好 18 位且全库唯一。 */
    private static function newOnlineOrderNo(): string
    {
        do {
            $orderNo = 'EP' . date('ymdHis') . strtoupper(bin2hex(random_bytes(2)));
            $exists = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
                ->where('order_no', $orderNo)
                ->count();
        } while ($exists > 0);
        return $orderNo;
    }

    private static function onlineResult(array $order, bool $idempotent): array
    {
        return [
            'order_id' => intval($order['id'] ?? 0),
            'order_no' => (string)($order['order_no'] ?? ''),
            'package_code' => (string)($order['package_code'] ?? ''),
            'package_name' => (string)($order['package_name'] ?? ''),
            'product_type' => (string)($order['product_type'] ?? 'package'),
            'credit_amount' => max(0, intval($order['credit_amount'] ?? 0)),
            'order_amount' => round(floatval($order['order_amount'] ?? 0), 2),
            'pay_status' => intval($order['pay_status'] ?? 0),
            'fulfillment_status' => (string)($order['fulfillment_status'] ?? 'pending'),
            'idempotent' => $idempotent,
        ];
    }

    private static function result(array $order, float $balance, bool $idempotent): array
    {
        return [
            'order_id' => intval($order['id'] ?? 0),
            'order_no' => (string)($order['order_no'] ?? ''),
            'package_code' => (string)($order['package_code'] ?? ''),
            'package_name' => (string)($order['package_name'] ?? ''),
            'product_type' => (string)($order['product_type'] ?? 'package'),
            'credit_amount' => max(0, intval($order['credit_amount'] ?? 0)),
            'credit_balance' => CreditService::account(intval($order['tenant_id'] ?? 0), intval($order['user_id'] ?? 0))['balance'],
            'balance' => $balance,
            'idempotent' => $idempotent,
        ];
    }

    private static function addQuota($current, $grant): int
    {
        return min(4294967295, max(0, intval($current)) + max(0, intval($grant)));
    }

    private static function cents($value): int
    {
        return max(0, (int)round(floatval($value) * 100));
    }

    private static function money($value): float
    {
        return round(max(0, floatval($value)), 2);
    }

    private static function productType(array $package): string
    {
        return (string)($package['product_type'] ?? 'package') === 'credit' ? 'credit' : 'package';
    }
}
