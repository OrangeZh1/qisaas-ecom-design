<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AccountLogic;
use think\facade\Cache;
use think\facade\Db;

class AccountController extends BaseEcomDesignController
{
    public function overview()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $result = AccountLogic::overview($this->userId);
        return false === $result ? $this->fail(AccountLogic::getError()) : $this->data($result);
    }

    public function assetDetails()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $result = AccountLogic::assetDetails($this->userId, $this->request->get());
        return false === $result ? $this->fail(AccountLogic::getError()) : $this->data($result);
    }

    public function purchaseWithBalance()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $result = AccountLogic::purchaseWithBalance($this->userId, $this->request->post());
        return false === $result
            ? $this->fail(AccountLogic::getError())
            : $this->success('购买成功', $result);
    }

    public function redeemCard()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        if (!$this->consumeAccountAction('redeem-card', 10, 50)) {
            return $this->fail('卡密兑换尝试过于频繁，请10分钟后再试');
        }

        $result = AccountLogic::redeemCard($this->userId, $this->request->post());
        return false === $result
            ? $this->fail(AccountLogic::getError())
            : $this->success('兑换成功', $result);
    }

    public function createOnlineOrder()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        if (!$this->consumeAccountAction('create-online-order', 20, 100)) {
            return $this->fail('在线订单创建过于频繁，请10分钟后再试');
        }
        $result = AccountLogic::createOnlineOrder($this->userId, $this->request->post());
        return false === $result ? $this->fail(AccountLogic::getError()) : $this->success('订单已创建', $result);
    }

    public function onlinePayWays()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        $result = AccountLogic::onlinePayWays($this->userId, $this->request->get());
        return false === $result ? $this->fail(AccountLogic::getError()) : $this->data($result);
    }

    public function onlinePrepay()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        $result = AccountLogic::onlinePrepay($this->userId, $this->request->post());
        return false === $result ? $this->fail(AccountLogic::getError()) : $this->data($result);
    }

    public function onlinePayStatus()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        $result = AccountLogic::onlinePayStatus($this->userId, $this->request->get());
        return false === $result ? $this->fail(AccountLogic::getError()) : $this->data($result);
    }

    private function consumeAccountAction(string $action, int $userLimit, int $ipLimit): bool
    {
        $tenantId = intval($this->request->tenantId ?? $this->request->tenant_id ?? 0);
        if ($tenantId <= 0 || $this->userId <= 0) {
            return false;
        }
        $userKey = 'ecom_design:account:' . $action . ':user:' . hash('sha256', $tenantId . '|' . $this->userId);
        $ipKey = 'ecom_design:account:' . $action . ':ip:' . hash('sha256', $tenantId . '|' . (string)$this->request->ip());
        return $this->consumeRateCounter($userKey, $userLimit)
            && $this->consumeRateCounter($ipKey, $ipLimit);
    }

    /**
     * 文件缓存驱动下 Cache::inc 不保证跨进程原子，命名锁把同一窗口的计数串行化。
     */
    private function consumeRateCounter(string $key, int $limit): bool
    {
        $lockName = 'ed_account_rate_' . substr(hash('sha256', $key), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 1) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            return false;
        }
        try {
            if (!Cache::has($key)) {
                Cache::set($key, 0, 600);
            }
            $count = Cache::inc($key);
            if ($count === false) {
                $count = intval(Cache::get($key, 0)) + 1;
                Cache::set($key, $count, 600);
            }
            return intval($count) <= $limit;
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // 当前连接关闭时 MySQL 会自动释放命名锁。
            }
        }
    }
}
