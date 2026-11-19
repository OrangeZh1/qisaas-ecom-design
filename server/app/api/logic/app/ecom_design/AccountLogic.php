<?php
namespace app\api\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\common\logic\PaymentLogic;
use app\common\enum\PayEnum;
use app\common\enum\YesNoEnum;
use app\common\enum\user\AccountLogEnum;
use app\common\enum\user\UserTerminalEnum;
use app\common\model\pay\TenantPayConfig;
use app\common\model\pay\TenantPayWay;
use app\common\pay\AppPayDispatcher;
use app\common\pay\AppPayRegistry;
use app\ecom_design\pay\PackagePayHandler;
use app\ecom_design\model\EdPackage;
use app\ecom_design\model\EdPackageOrder;
use app\ecom_design\model\EdUserPackage;
use app\ecom_design\service\CreditService;
use app\ecom_design\service\OnlinePaymentRecoveryService;
use app\ecom_design\service\PackageSubscriptionService;
use think\facade\Db;
use Throwable;

class AccountLogic extends BaseLogic
{
    private const ORDER_LIMIT = 20;
    private const PREPAY_CACHE_SECONDS = 7200;
    private const PREPAY_RESERVATION_STALE_SECONDS = 120;

    public static function overview(int $userId = 0)
    {
        try {
            $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
            if ($tenantId <= 0 || $userId <= 0) {
                throw new \Exception('登录状态已失效，请重新登录');
            }

            $assignment = self::assignment($tenantId, $userId);
            $assignmentStatus = self::assignmentStatus($assignment);
            $allPackageMap = self::packageMap($tenantId, false);
            $availablePackageMap = self::packageMap($tenantId, true);
            $currentCode = trim((string)($assignment['package_code'] ?? ''));
            $balance = PackageSubscriptionService::balance($tenantId, $userId);
            $creditAccount = CreditService::account($tenantId, $userId);

            // 方案列表只用于展示当前可办理商品；已下架套餐仍通过 current_plan
            // 保留用户现有权益和用量，但不能重新混入可购买列表。
            $products = array_map([self::class, 'formatPackage'], array_values($availablePackageMap));
            usort($products, static function (array $left, array $right): int {
                $sort = intval($right['sort'] ?? 0) <=> intval($left['sort'] ?? 0);
                return $sort !== 0 ? $sort : intval($left['id'] ?? 0) <=> intval($right['id'] ?? 0);
            });
            $plans = array_values(array_filter($products, static fn(array $row): bool => ($row['product_type'] ?? 'package') === 'package'));
            $creditPlans = array_values(array_filter($products, static fn(array $row): bool => ($row['product_type'] ?? 'package') === 'credit'));

            $currentPlan = null;
            if ($assignmentStatus === 'active' && $currentCode !== '') {
                $currentPlan = self::formatCurrentPackage($allPackageMap[$currentCode] ?? [], $assignment);
                foreach ($plans as &$plan) {
                    if ((string)($plan['code'] ?? '') !== $currentCode) {
                        continue;
                    }
                    foreach (['generation_quota', 'analysis_quota', 'video_quota', 'concurrent_limit'] as $quotaField) {
                        $plan[$quotaField] = $currentPlan[$quotaField];
                    }
                    break;
                }
                unset($plan);
            }

            foreach ($plans as &$plan) {
                $isCurrentLifetime = $assignmentStatus === 'active'
                    && (string)($plan['code'] ?? '') === $currentCode
                    && intval($plan['duration_days'] ?? 0) === 0;
                $price = round(floatval($plan['price'] ?? 0), 2);
                $plan['can_purchase'] = $price > 0 && !$isCurrentLifetime;
                $plan['balance_sufficient'] = $balance >= $price;
                if ($isCurrentLifetime) {
                    $plan['purchase_text'] = '已长期有效';
                } elseif ($price <= 0) {
                    $plan['purchase_text'] = '免费套餐由管理员分配';
                } elseif ($balance < $price) {
                    $plan['purchase_text'] = '余额不足';
                } elseif ((string)($plan['code'] ?? '') === $currentCode) {
                    $plan['purchase_text'] = '余额续费';
                } else {
                    $plan['purchase_text'] = '余额购买';
                }
            }
            unset($plan);

            foreach ($creditPlans as &$plan) {
                $price = round(floatval($plan['price'] ?? 0), 2);
                $credits = max(0, intval($plan['credit_amount'] ?? 0));
                $plan['can_purchase'] = $price > 0 && $credits > 0;
                $plan['balance_sufficient'] = $balance >= $price;
                if ($credits <= 0) {
                    $plan['purchase_text'] = '积分数量未配置';
                } elseif ($price <= 0) {
                    $plan['purchase_text'] = '免费积分由管理员发放';
                } elseif ($balance < $price) {
                    $plan['purchase_text'] = '余额不足';
                } else {
                    $plan['purchase_text'] = '购买积分';
                }
            }
            unset($plan);

            $orders = self::orders($tenantId, $userId);
            $paymentWays = array_column(self::configuredPaymentWays($tenantId), 'pay_way');

            return [
                'plans' => $plans,
                'credit_plans' => $creditPlans,
                'current_plan' => $currentPlan,
                'assignment_status' => $assignmentStatus,
                'assignment_status_text' => self::assignmentStatusText($assignmentStatus),
                'usage' => self::usage($assignment),
                'renew_at' => self::renewAt($assignmentStatus, $assignment),
                'orders' => $orders['lists'],
                'order_count' => $orders['count'],
                'balance' => $balance,
                'credit_account' => $creditAccount,
                'enabled_pay_ways' => array_values($paymentWays),
                'currency' => 'CNY',
                'purchase_enabled' => true,
                'purchase_method' => 'balance',
                'purchase_notice' => '使用账户余额支付；只有后端扣款与套餐或积分发放同时成功，方案才会生效。',
                'card_redeem_enabled' => true,
                'card_redeem_notice' => '仅支持当前租户后台发放、未使用且未过期的单次卡密。',
                'change_notice' => '套餐额度优先结算；对应额度不足时自动改用积分。套餐与积分方案均可余额购买或在线支付。',
            ];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function assetDetails(int $userId, array $params)
    {
        try {
            $tenantId = self::tenantId($userId);
            $type = trim((string)($params['type'] ?? ''));
            if (!in_array($type, ['balance', 'credit'], true)) {
                throw new \InvalidArgumentException('资产明细类型无效');
            }

            $pageNo = max(1, intval($params['page_no'] ?? 1));
            $pageSize = max(1, min(50, intval($params['page_size'] ?? 20)));
            $offset = ($pageNo - 1) * $pageSize;

            if ($type === 'balance') {
                $where = [
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'change_object' => AccountLogEnum::UM,
                ];
                $count = Db::name('user_account_log')->where($where)->whereNull('delete_time')->count();
                $rows = Db::name('user_account_log')
                    ->field('id,sn,change_type,action,change_amount,left_amount,source_sn,remark,create_time')
                    ->where($where)
                    ->whereNull('delete_time')
                    ->order('id', 'desc')
                    ->limit($offset, $pageSize)
                    ->select()
                    ->toArray();
                $lists = array_map(static function (array $row): array {
                    $action = intval($row['action'] ?? 0) === AccountLogEnum::INC ? 'inc' : 'dec';
                    return [
                        'id' => intval($row['id'] ?? 0),
                        'serial_no' => (string)($row['sn'] ?? ''),
                        'action' => $action,
                        'change_type' => (string)($row['change_type'] ?? ''),
                        'change_type_text' => AccountLogEnum::getChangeTypeDesc(intval($row['change_type'] ?? 0)) ?: '余额变动',
                        'change_amount' => round(floatval($row['change_amount'] ?? 0), 2),
                        'after_amount' => round(floatval($row['left_amount'] ?? 0), 2),
                        'source_no' => (string)($row['source_sn'] ?? ''),
                        'remark' => (string)($row['remark'] ?? ''),
                        'created_at' => self::formatAssetLogTime($row['create_time'] ?? 0),
                    ];
                }, $rows);
            } else {
                $where = ['tenant_id' => $tenantId, 'user_id' => $userId];
                $count = Db::name('ed_credit_log')->where($where)->count();
                $rows = Db::name('ed_credit_log')
                    ->field('id,log_no,action,change_type,scene_code,source_no,change_amount,after_credits,remark,create_time')
                    ->where($where)
                    ->order('id', 'desc')
                    ->limit($offset, $pageSize)
                    ->select()
                    ->toArray();
                $typeTexts = [
                    'purchase_grant' => '积分购买',
                    'package_grant' => '套餐发放',
                    'admin_package_grant' => '后台积分方案发放',
                    'task_consume' => '创作消耗',
                    'task_refund' => '任务退回',
                    'admin_adjust' => '后台调整',
                    'expire' => '到期失效',
                ];
                $lists = array_map(static function (array $row) use ($typeTexts): array {
                    $changeType = (string)($row['change_type'] ?? '');
                    return [
                        'id' => intval($row['id'] ?? 0),
                        'serial_no' => (string)($row['log_no'] ?? ''),
                        'action' => (string)($row['action'] ?? '') === 'inc' ? 'inc' : 'dec',
                        'change_type' => $changeType,
                        'change_type_text' => $typeTexts[$changeType] ?? ($changeType !== '' ? $changeType : '积分变动'),
                        'change_amount' => max(0, intval($row['change_amount'] ?? 0)),
                        'after_amount' => max(0, intval($row['after_credits'] ?? 0)),
                        'scene_code' => (string)($row['scene_code'] ?? ''),
                        'source_no' => (string)($row['source_no'] ?? ''),
                        'remark' => (string)($row['remark'] ?? ''),
                        'created_at' => self::formatAssetLogTime($row['create_time'] ?? 0),
                    ];
                }, $rows);
            }

            return [
                'type' => $type,
                'balance' => PackageSubscriptionService::balance($tenantId, $userId),
                'credit_account' => CreditService::account($tenantId, $userId),
                'lists' => $lists,
                'count' => intval($count),
                'page_no' => $pageNo,
                'page_size' => $pageSize,
                'more' => $offset + count($lists) < intval($count),
            ];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function purchaseWithBalance(int $userId, array $params)
    {
        try {
            $tenantId = self::tenantId($userId);
            if (!in_array(PayEnum::BALANCE_PAY, self::configuredPaymentWayIds($tenantId), true)) {
                throw new \RuntimeException('当前站点未启用余额支付');
            }
            return PackageSubscriptionService::purchaseWithBalance(
                $tenantId,
                $userId,
                (string)($params['package_code'] ?? ''),
                (string)($params['request_key'] ?? '')
            );
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function redeemCard(int $userId, array $params)
    {
        try {
            $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
            return PackageSubscriptionService::redeemCard(
                $tenantId,
                $userId,
                (string)($params['code'] ?? '')
            );
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function createOnlineOrder(int $userId, array $params)
    {
        try {
            return PackageSubscriptionService::createOnlineOrder(
                self::tenantId($userId),
                $userId,
                (string)($params['package_code'] ?? ''),
                (string)($params['request_key'] ?? '')
            );
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function onlinePayWays(int $userId, array $params)
    {
        try {
            $orderId = max(0, intval($params['order_id'] ?? 0));
            $tenantId = self::tenantId($userId);
            $order = PackageSubscriptionService::ownedOnlineOrder($tenantId, $userId, $orderId);
            if (intval($order->getData('pay_status')) !== 0) {
                throw new \RuntimeException('订单已支付或已关闭');
            }
            $ways = array_values(array_filter(
                self::configuredPaymentWays($tenantId),
                static fn(array $item): bool => in_array(intval($item['pay_way'] ?? 0), [PayEnum::WECHAT_PAY, PayEnum::ALI_PAY], true)
            ));
            return [
                'lists' => $ways,
                'order_amount' => round(floatval($order->getData('order_amount')), 2),
            ];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function onlinePrepay(int $userId, array $params)
    {
        $connection = null;
        $lockName = '';
        try {
            $orderId = max(0, intval($params['order_id'] ?? 0));
            $payWay = intval($params['pay_way'] ?? 0);
            if (!in_array($payWay, [PayEnum::WECHAT_PAY, PayEnum::ALI_PAY], true)) {
                throw new \RuntimeException('请选择有效的在线支付方式');
            }
            $tenantId = self::tenantId($userId);

            // 与 Image2 相同，同一业务订单的查单、关单、替代订单创建和第三方
            // 预支付必须跨进程串行，避免“查询不存在”与第一笔请求仍在创建并发。
            $lockName = 'edpay:' . substr(hash('sha256', $tenantId . '|' . $userId . '|' . $orderId), 0, 56);
            $connection = Db::connect();
            $rows = $connection->query('SELECT GET_LOCK(?, 8) AS acquired', [$lockName]);
            if (intval($rows[0]['acquired'] ?? 0) !== 1) {
                throw new \RuntimeException('支付正在处理中，请稍后重试');
            }

            $replacementFrom = 0;
            $probe = PackageSubscriptionService::ownedOnlineOrder($tenantId, $userId, $orderId);
            $probeStatus = intval($probe->getData('pay_status'));
            if ($probeStatus === 1) {
                return self::decoratePrepayResult([], $probe);
            }
            if ($probeStatus !== 0) {
                throw new \RuntimeException('原支付订单已关闭，请重新选择方案发起支付');
            }
            $paySn = trim((string)$probe->getData('pay_sn'));
            $cached = json_decode((string)$probe->getData('prepay_payload'), true);
            $cacheValid = is_array($cached) && intval($probe->getData('prepay_expire_time')) >= time();
            if ($paySn !== '' && !$cacheValid) {
                if (str_starts_with($paySn, PackagePayHandler::PAY_RESERVATION_PREFIX)) {
                    $staleBefore = time() - self::PREPAY_RESERVATION_STALE_SECONDS;
                    if (intval($probe->getData('update_time')) > $staleBefore
                        || !self::resetStalePrepayReservation($probe, $staleBefore)) {
                        throw new \RuntimeException('支付请求正在创建，请稍后重试查看原支付码');
                    }
                } else {
                    $recovery = OnlinePaymentRecoveryService::recoverForPrepay($probe);
                    $action = (string)($recovery['action'] ?? 'unknown');
                    if ($action === 'paid') {
                        $paid = PackageSubscriptionService::ownedOnlineOrder($tenantId, $userId, $orderId);
                        return self::decoratePrepayResult([], $paid);
                    }
                    if ($action === 'replace') {
                        $replacementFrom = $orderId;
                        $replacement = PackageSubscriptionService::createOnlineOrder(
                            $tenantId,
                            $userId,
                            (string)$probe->getData('package_code'),
                            'recover:' . (string)$probe->getData('order_no')
                        );
                        $orderId = intval($replacement['order_id'] ?? 0);
                        if ($orderId <= 0) {
                            throw new \RuntimeException('创建替代支付订单失败');
                        }
                        $replacementOrder = PackageSubscriptionService::ownedOnlineOrder($tenantId, $userId, $orderId);
                        if (intval($replacementOrder->getData('pay_status')) === 1) {
                            return self::decoratePrepayResult([], $replacementOrder, $replacementFrom);
                        }
                        if (intval($replacementOrder->getData('pay_status')) !== 0) {
                            throw new \RuntimeException('替代支付订单已关闭，请重新选择方案发起支付');
                        }
                    } elseif ($action !== 'retry_same') {
                        $providerState = (string)($recovery['provider_state'] ?? 'UNKNOWN');
                        $message = match ($action) {
                            OnlinePaymentRecoveryService::STATE_IN_FLIGHT => '支付平台正在处理原订单，请稍后查询支付结果',
                            OnlinePaymentRecoveryService::STATE_MANUAL_REVIEW => '原支付订单存在退款或状态冲突，请联系管理员核对',
                            OnlinePaymentRecoveryService::STATE_PENDING => '原支付单尚未安全关闭，请稍后重试',
                            default => '暂时无法确认原支付结果，为避免重复扣款已停止重建',
                        };
                        throw new \RuntimeException($message . '（' . $providerState . '）');
                    }
                }
            }

            if (!in_array($payWay, self::configuredPaymentWayIds($tenantId), true)) {
                throw new \RuntimeException('当前站点未启用' . PayEnum::getPayDesc($payWay));
            }
            self::ensurePaymentHandler();
            $payName = [
                PayEnum::WECHAT_PAY => 'wechat',
                PayEnum::ALI_PAY => 'alipay',
            ][$payWay] ?? '';
            // 先在短事务中以订单行锁预占唯一支付尝试，再调用第三方支付。
            // 即使第三方返回结果未知也保留 pay_sn，避免同一业务订单产生多个可付款单号。
            $prepared = Db::transaction(function () use ($tenantId, $userId, $orderId, $payName) {
                $locked = PackageSubscriptionService::ownedOnlineOrder($tenantId, $userId, $orderId, true);
                if (intval($locked->getData('pay_status')) !== 0) {
                    throw new \RuntimeException('订单已支付或已关闭');
                }
                if (trim((string)$locked->getData('pay_sn')) !== '') {
                    if ((string)$locked->getData('pay_way') !== $payName) {
                        throw new \RuntimeException('该订单已使用其他支付方式发起，请继续原支付');
                    }
                    $cached = json_decode((string)$locked->getData('prepay_payload'), true);
                    if (is_array($cached) && intval($locked->getData('prepay_expire_time')) >= time()) {
                        return ['cached' => $cached, 'order' => $locked];
                    }
                    if (str_starts_with((string)$locked->getData('pay_sn'), PackagePayHandler::PAY_RESERVATION_PREFIX)) {
                        throw new \RuntimeException('支付请求正在创建，请稍后重试查看原支付码');
                    }
                    throw new \RuntimeException('原支付请求结果未知或支付码已过期，为避免重复扣款已禁止重建；请联系管理员核对后处理');
                }
                $reservation = PackagePayHandler::PAY_RESERVATION_PREFIX . bin2hex(random_bytes(12));
                $reserved = EdPackageOrder::withoutGlobalScope(['tenantId'])
                    ->where([
                        'id' => $orderId,
                        'tenant_id' => $tenantId,
                        'user_id' => $userId,
                        'source' => 'pc_online',
                        'pay_status' => 0,
                        'pay_sn' => '',
                    ])
                    ->where('delete_time', 0)
                    ->update([
                        'pay_way' => $payName,
                        'pay_sn' => $reservation,
                        'update_time' => time(),
                    ]);
                if (intval($reserved) !== 1) {
                    throw new \RuntimeException('支付请求已在处理中，请勿重复提交');
                }
                return ['cached' => null, 'order' => $locked];
            });
            if (is_array($prepared['cached'] ?? null)) {
                return self::decoratePrepayResult(
                    $prepared['cached'],
                    $prepared['order'],
                    $replacementFrom
                );
            }
            $order = $prepared['order'] ?? null;
            if (!$order) {
                throw new \RuntimeException('支付订单状态异常');
            }
            $result = PaymentLogic::pay(
                $payWay,
                PackageSubscriptionService::PAY_FROM,
                $order,
                UserTerminalEnum::PC,
                '/account'
            );
            if ($result === false) {
                throw new \RuntimeException(PaymentLogic::getError() ?: '发起支付失败');
            }
            $payload = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($payload) && strlen($payload) <= 65535) {
                EdPackageOrder::withoutGlobalScope(['tenantId'])
                    ->where([
                        'id' => $orderId,
                        'tenant_id' => $tenantId,
                        'user_id' => $userId,
                        'source' => 'pc_online',
                        'pay_status' => 0,
                        'pay_way' => $payName,
                    ])
                    ->where('delete_time', 0)
                    ->update([
                        'prepay_payload' => $payload,
                        'prepay_expire_time' => time() + self::PREPAY_CACHE_SECONDS,
                        'update_time' => time(),
                    ]);
            }
            return self::decoratePrepayResult($result, $order, $replacementFrom);
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        } finally {
            if ($connection && $lockName !== '') {
                try {
                    $connection->query('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
                } catch (Throwable) {
                    // MySQL 会在连接关闭时释放 named lock。
                }
            }
        }
    }

    public static function onlinePayStatus(int $userId, array $params)
    {
        try {
            $tenantId = self::tenantId($userId);
            $orderId = max(0, intval($params['order_id'] ?? 0));
            $order = PackageSubscriptionService::ownedOnlineOrder(
                $tenantId,
                $userId,
                $orderId
            );
            $providerStatus = '';
            $providerState = '';
            if (intval($order->getData('pay_status')) === 0) {
                $sync = OnlinePaymentRecoveryService::sync($order);
                $providerStatus = (string)($sync['state'] ?? '');
                $providerState = (string)($sync['provider_state'] ?? '');
                $order = PackageSubscriptionService::ownedOnlineOrder($tenantId, $userId, $orderId);
            }
            return [
                'order_id' => intval($order->getData('id')),
                'order_no' => (string)$order->getData('order_no'),
                'pay_status' => intval($order->getData('pay_status')),
                'fulfillment_status' => (string)$order->getData('fulfillment_status'),
                'pay_way' => (string)$order->getData('pay_way'),
                'pay_time' => intval($order->getData('pay_time')),
                'provider_status' => $providerStatus,
                'provider_state' => $providerState,
            ];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function resetStalePrepayReservation(EdPackageOrder $order, int $staleBefore): bool
    {
        $reservation = trim((string)$order->getData('pay_sn'));
        if (!str_starts_with($reservation, PackagePayHandler::PAY_RESERVATION_PREFIX)) {
            return false;
        }
        $affected = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where([
                'id' => intval($order->getData('id')),
                'tenant_id' => intval($order->getData('tenant_id')),
                'user_id' => intval($order->getData('user_id')),
                'source' => 'pc_online',
                'pay_status' => 0,
                'pay_sn' => $reservation,
            ])
            ->where('delete_time', 0)
            ->where('update_time', '<=', $staleBefore)
            ->update([
                'pay_way' => '',
                'pay_sn' => '',
                'prepay_payload' => '',
                'prepay_expire_time' => 0,
                'remark' => '预支付占用超时且尚未提交第三方，系统允许安全重试',
                'update_time' => time(),
            ]);
        return intval($affected) === 1;
    }

    private static function decoratePrepayResult(array $result, EdPackageOrder $order, int $replacementFrom = 0): array
    {
        $result['order_id'] = intval($order->getData('id'));
        $result['order_no'] = (string)$order->getData('order_no');
        $result['pay_status'] = intval($order->getData('pay_status'));
        $result['fulfillment_status'] = (string)$order->getData('fulfillment_status');
        if ($replacementFrom > 0 && $replacementFrom !== intval($order->getData('id'))) {
            $result['replaced_order_id'] = $replacementFrom;
        }
        return $result;
    }

    private static function tenantId(int $userId): int
    {
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        if ($tenantId <= 0 || $userId <= 0) {
            throw new \RuntimeException('登录状态已失效，请重新登录');
        }
        return $tenantId;
    }

    private static function ensurePaymentHandler(): void
    {
        if (AppPayDispatcher::getHandler(PackageSubscriptionService::PAY_FROM)) {
            return;
        }
        AppPayRegistry::register(PackageSubscriptionService::PAY_FROM, PackagePayHandler::class);
        if (!AppPayDispatcher::getHandler(PackageSubscriptionService::PAY_FROM)) {
            throw new \RuntimeException('应用支付适配器未注册');
        }
    }

    /**
     * PC 购买弹窗只展示租户后台已启用的支付方式；显式 tenant_id 查询避免跨租户串配置。
     */
    private static function configuredPaymentWays(int $tenantId): array
    {
        if ($tenantId <= 0) {
            return [];
        }

        $wayRows = (new TenantPayWay())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('scene', PayEnum::SCENE_PC)
            ->where('status', YesNoEnum::YES)
            ->order(['is_default' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        if (!$wayRows) {
            return [];
        }

        $configIds = array_values(array_unique(array_filter(array_map(
            static fn(array $row): int => max(0, intval($row['pay_config_id'] ?? 0)),
            $wayRows
        ))));
        if (!$configIds) {
            return [];
        }

        $configRows = (new TenantPayConfig())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $configIds)
            ->select()
            ->toArray();
        $configMap = [];
        foreach ($configRows as $config) {
            $configMap[intval($config['id'] ?? 0)] = $config;
        }

        $result = [];
        $seen = [];
        foreach ($wayRows as $row) {
            $config = $configMap[intval($row['pay_config_id'] ?? 0)] ?? [];
            $payWay = intval($config['pay_way'] ?? 0);
            if (!in_array($payWay, [PayEnum::BALANCE_PAY, PayEnum::WECHAT_PAY, PayEnum::ALI_PAY], true)
                || isset($seen[$payWay])) {
                continue;
            }
            $seen[$payWay] = true;
            $result[] = [
                'id' => intval($config['id'] ?? 0),
                'name' => (string)($config['name'] ?? PayEnum::getPayDesc($payWay)),
                'pay_way' => $payWay,
                'icon' => (string)($config['icon'] ?? ''),
                'extra' => $payWay === PayEnum::BALANCE_PAY ? '账户余额支付' : PayEnum::getPayDesc($payWay) . '扫码付款',
                'is_default' => intval($row['is_default'] ?? 0) === YesNoEnum::YES,
            ];
        }
        return $result;
    }

    private static function configuredPaymentWayIds(int $tenantId): array
    {
        return array_values(array_map(
            static fn(array $item): int => intval($item['pay_way'] ?? 0),
            self::configuredPaymentWays($tenantId)
        ));
    }

    private static function assignment(int $tenantId, int $userId): array
    {
        return (new EdUserPackage())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->where('delete_time', 0)
            ->findOrEmpty()
            ->toArray();
    }

    /**
     * 租户配置覆盖系统默认配置，按套餐 code 合并，避免跨租户读取其他租户的套餐。
     */
    private static function packageMap(int $tenantId, bool $enabledOnly): array
    {
        $query = (new EdPackage())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('delete_time', 0);

        $map = [];
        $rows = $query->order(['tenant_id' => 'asc', 'id' => 'asc'])->select()->toArray();
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '') {
                $map[$code] = $row;
            }
        }
        if ($enabledOnly) {
            $map = array_filter($map, static fn(array $row) => intval($row['status'] ?? 0) === 1);
        }
        return $map;
    }

    private static function formatPackage(array $row): array
    {
        return [
            'id' => intval($row['id'] ?? 0),
            'code' => (string)($row['code'] ?? ''),
            'name' => (string)($row['name'] ?? ''),
            'product_type' => (string)($row['product_type'] ?? 'package') === 'credit' ? 'credit' : 'package',
            'icon' => (string)($row['icon'] ?? ''),
            'tag' => (string)($row['tag'] ?? ''),
            'tag_color' => self::tagColor((string)($row['tag_color'] ?? '')),
            'price' => round(floatval($row['price'] ?? 0), 2),
            'credit_amount' => max(0, intval($row['credit_amount'] ?? 0)),
            'billing_cycle' => (string)($row['billing_cycle'] ?? ''),
            'generation_quota' => intval($row['generation_quota'] ?? 0),
            'analysis_quota' => intval($row['analysis_quota'] ?? 0),
            'video_quota' => intval($row['video_quota'] ?? 0),
            'concurrent_limit' => max(1, intval($row['concurrent_limit'] ?? 1)),
            'duration_days' => max(0, intval($row['duration_days'] ?? 0)),
            'features' => self::features($row['features'] ?? ''),
            'sort' => intval($row['sort'] ?? 0),
            'available' => intval($row['status'] ?? 0) === 1,
        ];
    }

    private static function formatCurrentPackage(array $package, array $assignment): array
    {
        $row = $package ?: [
            'code' => (string)($assignment['package_code'] ?? ''),
            'name' => (string)($assignment['package_code'] ?? '') === 'custom' ? '自定义额度' : (string)($assignment['package_code'] ?? '当前套餐'),
            'status' => 0,
        ];
        $formatted = self::formatPackage($row);
        // 用户套餐台账是实际生效额度的快照，优先级高于套餐模板。
        $formatted['generation_quota'] = intval($assignment['generation_quota'] ?? 0);
        $formatted['analysis_quota'] = intval($assignment['analysis_quota'] ?? 0);
        $formatted['video_quota'] = intval($assignment['video_quota'] ?? 0);
        $formatted['concurrent_limit'] = max(1, intval($assignment['concurrent_limit'] ?? 1));
        return $formatted;
    }

    private static function features($value): array
    {
        if (is_array($value)) {
            $items = $value;
        } else {
            $text = trim((string)$value);
            if ($text === '') {
                return [];
            }
            $decoded = json_decode($text, true);
            $items = is_array($decoded) ? $decoded : (preg_split('/\R|[；;]/u', $text) ?: []);
        }
        $items = array_map(static fn($item) => trim((string)$item), $items);
        return array_values(array_unique(array_filter($items, static fn($item) => $item !== '')));
    }

    private static function assignmentStatus(array $assignment): string
    {
        if (!$assignment) {
            return 'none';
        }
        if (intval($assignment['status'] ?? 0) !== 1) {
            return 'disabled';
        }
        $now = time();
        $startTime = intval($assignment['start_time'] ?? 0);
        if ($startTime > $now) {
            return 'scheduled';
        }
        $endTime = intval($assignment['end_time'] ?? 0);
        if ($endTime > 0 && $endTime < $now) {
            return 'expired';
        }
        return 'active';
    }

    private static function assignmentStatusText(string $status): string
    {
        return [
            'none' => '尚未分配套餐',
            'disabled' => '套餐已停用',
            'scheduled' => '套餐尚未生效',
            'expired' => '套餐已到期',
            'active' => '套餐使用中',
        ][$status] ?? '套餐状态未知';
    }

    private static function formatAssetLogTime($value): string
    {
        $timestamp = intval($value);
        return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '';
    }

    private static function usage(array $assignment): array
    {
        return [
            'generation_used' => intval($assignment['generation_used'] ?? 0),
            'generation_quota' => intval($assignment['generation_quota'] ?? 0),
            'analysis_used' => intval($assignment['analysis_used'] ?? 0),
            'analysis_quota' => intval($assignment['analysis_quota'] ?? 0),
            'video_used' => intval($assignment['video_used'] ?? 0),
            'video_quota' => intval($assignment['video_quota'] ?? 0),
            'concurrent_limit' => max(0, intval($assignment['concurrent_limit'] ?? 0)),
        ];
    }

    private static function renewAt(string $assignmentStatus, array $assignment): string
    {
        if ($assignmentStatus !== 'active') {
            return '';
        }
        $endTime = intval($assignment['end_time'] ?? 0);
        return $endTime > 0 ? date('Y-m-d', $endTime) : '';
    }

    private static function orders(int $tenantId, int $userId): array
    {
        $base = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->where('delete_time', 0);
        $count = intval((clone $base)->count());
        $rows = $base->order('id', 'desc')->limit(self::ORDER_LIMIT)->select()->toArray();
        $statusText = [0 => '待支付', 1 => '已支付', 2 => '已退款', 3 => '已关闭'];

        $lists = array_map(static function (array $row) use ($statusText): array {
            $status = intval($row['pay_status'] ?? 0);
            $fulfillmentStatus = (string)($row['fulfillment_status'] ?? ($status === 1 ? 'fulfilled' : 'pending'));
            $amount = floatval($row['pay_amount'] ?? 0);
            if ($amount <= 0) {
                $amount = floatval($row['order_amount'] ?? 0);
            }
            $createTime = self::timestamp($row['create_time'] ?? 0);
            return [
                'id' => intval($row['id'] ?? 0),
                'order_no' => (string)($row['order_no'] ?? ''),
                'date' => $createTime > 0 ? date('Y-m-d', $createTime) : '',
                'package_code' => (string)($row['package_code'] ?? ''),
                'package_name' => (string)($row['package_name'] ?? ''),
                'product_type' => (string)($row['product_type'] ?? 'package') === 'credit' ? 'credit' : 'package',
                'credit_amount' => max(0, intval($row['credit_amount'] ?? 0)),
                'amount' => round($amount, 2),
                'pay_status' => $status,
                'pay_status_text' => $status === 1 && $fulfillmentStatus === 'manual_review'
                    ? '已支付待人工处理'
                    : ($statusText[$status] ?? '未知'),
                'fulfillment_status' => $fulfillmentStatus,
            ];
        }, $rows);

        return ['lists' => $lists, 'count' => $count];
    }

    private static function timestamp($value): int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return intval($value);
        }
        return strtotime(trim((string)$value)) ?: 0;
    }

    private static function tagColor(string $value): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', trim($value)) ? strtoupper(trim($value)) : '#6654FF';
    }
}
