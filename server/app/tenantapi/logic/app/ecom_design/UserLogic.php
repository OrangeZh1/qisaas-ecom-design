<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\cache\UserTokenCache;
use app\common\enum\user\AccountLogEnum;
use app\common\enum\user\UserTerminalEnum;
use app\common\logic\AccountLogLogic;
use app\common\logic\BaseLogic;
use app\common\model\user\User as FrameworkUser;
use app\common\model\user\UserSession;
use app\common\service\ConfigService;
use app\ecom_design\model\EdAnalysisTask;
use app\ecom_design\model\EdCreditAccount;
use app\ecom_design\model\EdGenerationTask;
use app\ecom_design\model\EdPackage;
use app\ecom_design\model\EdUserPackage;
use app\ecom_design\service\CreditService;
use think\facade\Config;
use think\facade\Db;

class UserLogic extends BaseLogic
{
    private const DETAIL_FIELDS = [
        'id', 'sn', 'nickname', 'real_name', 'account', 'mobile', 'email', 'avatar',
        'sex', 'channel', 'is_disable', 'user_money', 'create_time', 'update_time', 'login_time',
    ];

    public static function detail(array $params): array
    {
        $tenantId = self::currentTenantId();
        $userId = intval($params['id'] ?? 0);
        $userModel = self::userModel($tenantId, $userId);

        if ($userModel->isEmpty()) {
            return [];
        }

        $sexCode = intval($userModel->getData('sex'));
        $modelData = $userModel->toArray();
        $user = [];
        foreach (self::DETAIL_FIELDS as $field) {
            if (array_key_exists($field, $modelData)) {
                $user[$field] = $modelData[$field];
            }
        }
        $user['sex'] = $sexCode;
        $user['sex_text'] = [0 => '未知', 1 => '男', 2 => '女'][$sexCode] ?? '未知';
        $user['channel_text'] = UserTerminalEnum::getTermInalDesc(intval($user['channel'] ?? 0));

        $assignment = self::assignment($tenantId, $userId);
        $package = $assignment ? self::packageByCode($tenantId, (string)$assignment['package_code']) : [];
        $user['package'] = $assignment;
        $user['package_detail'] = $package;
        $user['credit_account'] = self::creditAccount($tenantId, $userId);
        $user['stats'] = [
            'generation' => self::taskStats(EdGenerationTask::class, $tenantId, $userId),
            'analysis' => self::taskStats(EdAnalysisTask::class, $tenantId, $userId),
        ];
        return $user;
    }

    public static function add(array $params): bool
    {
        $identityLocks = [];
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $account = trim((string)($params['account'] ?? ''));
            $mobile = trim((string)($params['mobile'] ?? ''));
            $email = strtolower(trim((string)($params['email'] ?? '')));
            $identityLocks = self::acquireIdentityLocks($tenantId, $account, $mobile, $email);
            self::assertUniqueUser($tenantId, $account, $mobile, $email);

            $sn = self::createUserSn();
            $passwordSalt = Config::get('project.unique_identification');
            $defaultAvatar = config('project.default_image.user_avatar');
            $avatar = ConfigService::get('default_image', 'user_avatar', $defaultAvatar);
            $now = time();
            $user = FrameworkUser::create([
                'tenant_id' => $tenantId,
                'sn' => $sn,
                'avatar' => $avatar ?: '',
                'nickname' => trim((string)($params['nickname'] ?? '')) ?: '用户' . $sn,
                'real_name' => trim((string)($params['real_name'] ?? '')),
                'account' => $account,
                'password' => create_password((string)$params['password'], $passwordSalt),
                'mobile' => $mobile,
                'email' => $email,
                'sex' => intval($params['sex'] ?? 0),
                'channel' => UserTerminalEnum::PC,
                'is_disable' => intval($params['is_disable'] ?? 0),
                'is_new_user' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            EdCreditAccount::create([
                'tenant_id' => $tenantId,
                'user_id' => intval($user->id),
                'balance' => 0,
                'total_granted' => 0,
                'total_consumed' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        } finally {
            self::releaseIdentityLocks($identityLocks);
        }
    }

    public static function edit(array $params): bool
    {
        $identityLocks = [];
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $userId = intval($params['id'] ?? 0);
            $user = self::userModel($tenantId, $userId);
            if ($user->isEmpty()) {
                throw new \Exception('用户不存在');
            }

            $account = trim((string)($params['account'] ?? ''));
            $mobile = trim((string)($params['mobile'] ?? ''));
            $email = strtolower(trim((string)($params['email'] ?? '')));
            $originalIdentity = [
                'account' => trim((string)($user['account'] ?? '')),
                'mobile' => trim((string)($user['mobile'] ?? '')),
                'email' => strtolower(trim((string)($user['email'] ?? ''))),
            ];
            $identityLocks = self::acquireIdentityLocks($tenantId, $account, $mobile, $email, $originalIdentity);
            $lockedUser = self::userModel($tenantId, $userId, true);
            if ($lockedUser->isEmpty()) {
                throw new \Exception('用户不存在');
            }
            if (trim((string)($lockedUser['account'] ?? '')) !== $originalIdentity['account']
                || trim((string)($lockedUser['mobile'] ?? '')) !== $originalIdentity['mobile']
                || strtolower(trim((string)($lockedUser['email'] ?? ''))) !== $originalIdentity['email']) {
                throw new \Exception('用户身份信息已发生变化，请刷新后重试');
            }
            $user = $lockedUser;
            self::assertUniqueUser($tenantId, $account, $mobile, $email, $userId);
            $identityChanged = trim((string)($user['account'] ?? '')) !== $account
                || trim((string)($user['mobile'] ?? '')) !== $mobile
                || strtolower(trim((string)($user['email'] ?? ''))) !== $email;
            $statusChanged = intval($user['is_disable'] ?? 0) !== intval($params['is_disable'] ?? 0);
            $data = [
                'account' => $account,
                'nickname' => trim((string)($params['nickname'] ?? '')),
                'real_name' => trim((string)($params['real_name'] ?? '')),
                'mobile' => $mobile,
                'email' => $email,
                'sex' => intval($params['sex'] ?? 0),
                'is_disable' => intval($params['is_disable'] ?? 0),
                'update_time' => time(),
            ];
            $passwordChanged = trim((string)($params['password'] ?? '')) !== '';
            if ($passwordChanged) {
                $data['password'] = create_password((string)$params['password'], Config::get('project.unique_identification'));
            }
            $user->save($data);
            if ($identityChanged || $passwordChanged || $statusChanged) {
                self::expireSessions($tenantId, $userId);
            }
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        } finally {
            self::releaseIdentityLocks($identityLocks);
        }
    }

    public static function delete(array $params): bool
    {
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $userId = intval($params['id'] ?? 0);
            $user = self::userModel($tenantId, $userId);
            if ($user->isEmpty()) {
                throw new \Exception('用户不存在');
            }

            self::expireSessions($tenantId, $userId);
            $user->delete();
            EdUserPackage::where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->update(['status' => 0, 'update_time' => time()]);
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function savePackage(array $params): bool
    {
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $userId = intval($params['user_id'] ?? 0);
            $user = self::userModel($tenantId, $userId)->toArray();
            if (!$user) {
                throw new \RuntimeException('用户不存在');
            }

            $packageCode = trim((string)($params['package_code'] ?? ''));
            $package = self::packageByCode($tenantId, $packageCode, true);
            if (!$package) {
                throw new \RuntimeException('套餐不存在或已停用');
            }

            $now = time();
            $startTime = self::parseTime($params['start_time'] ?? '', false);
            if (!$startTime) {
                $startTime = $now;
            }
            $endTime = self::parseTime($params['end_time'] ?? '', true);
            $durationDays = intval($package['duration_days'] ?? 0);
            if (!$endTime && $durationDays > 0) {
                $endTime = $startTime + $durationDays * 86400 - 1;
            }

            $recordModel = (new EdUserPackage())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->where('delete_time', 0)
                ->lock(true)
                ->findOrEmpty();
            $record = $recordModel->isEmpty() ? [] : $recordModel->toArray();
            $generationUsed = self::reconcileUsedValue($params, 'generation_used', $record);
            $analysisUsed = self::reconcileUsedValue($params, 'analysis_used', $record);
            $videoUsed = self::reconcileUsedValue($params, 'video_used', $record);
            $revisionChanged = $record && (
                (string)($record['package_code'] ?? '') !== $packageCode
                || intval($record['generation_used'] ?? 0) !== $generationUsed
                || intval($record['analysis_used'] ?? 0) !== $analysisUsed
                || intval($record['video_used'] ?? 0) !== $videoUsed
            );
            $data = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'package_code' => $packageCode,
                'entitlement_revision' => $record
                    ? max(1, intval($record['entitlement_revision'] ?? 1)) + ($revisionChanged ? 1 : 0)
                    : 1,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'generation_quota' => self::intParam($params, 'generation_quota', intval($package['generation_quota'] ?? 0)),
                'generation_used' => $generationUsed,
                'analysis_quota' => self::intParam($params, 'analysis_quota', intval($package['analysis_quota'] ?? 0)),
                'analysis_used' => $analysisUsed,
                'video_quota' => self::intParam($params, 'video_quota', intval($package['video_quota'] ?? 0)),
                'video_used' => $videoUsed,
                'concurrent_limit' => self::intParam($params, 'concurrent_limit', intval($package['concurrent_limit'] ?? 1)),
                'status' => intval($params['status'] ?? 1),
                'remark' => trim((string)($params['remark'] ?? '')),
                'update_time' => $now,
            ];

            if ($record) {
                if ($recordModel->save($data) === false) {
                    throw new \RuntimeException('套餐保存失败，本次调整已回滚');
                }
            } else {
                $data['create_time'] = $now;
                EdUserPackage::create($data);
            }
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function saveQuota(array $params): bool
    {
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $userId = intval($params['user_id'] ?? 0);
            if (self::userModel($tenantId, $userId)->isEmpty()) {
                throw new \RuntimeException('用户不存在');
            }
            $now = time();
            $record = (new EdUserPackage())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->where('delete_time', 0)
                ->lock(true)
                ->findOrEmpty();
            $data = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'generation_quota' => max(0, intval($params['generation_quota'] ?? 0)),
                'analysis_quota' => max(0, intval($params['analysis_quota'] ?? 0)),
                'video_quota' => max(0, intval($params['video_quota'] ?? 0)),
                'concurrent_limit' => max(1, intval($params['concurrent_limit'] ?? 1)),
                'update_time' => $now,
            ];
            if ($record->isEmpty()) {
                $data += [
                    'package_code' => 'custom',
                    'entitlement_revision' => 1,
                    'start_time' => $now,
                    'end_time' => 0,
                    'generation_used' => 0,
                    'analysis_used' => 0,
                    'video_used' => 0,
                    'status' => 1,
                    'remark' => '租户后台单独设置客户额度',
                    'create_time' => $now,
                ];
                EdUserPackage::create($data);
            } else {
                $record->save($data);
            }
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function grantCredit(array $params): bool
    {
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $userId = intval($params['user_id'] ?? 0);
            $packageCode = trim((string)($params['package_code'] ?? ''));
            $requestKey = trim((string)($params['request_key'] ?? ''));
            $remark = trim((string)($params['remark'] ?? ''));
            if ($tenantId <= 0 || $userId <= 0 || $packageCode === '' || $remark === ''
                || !preg_match('/^[A-Za-z0-9:_-]{8,64}$/', $requestKey)) {
                throw new \RuntimeException('积分发放参数无效');
            }

            // 锁定当前租户用户，避免用户删除与积分发放交错。
            $user = self::userModel($tenantId, $userId, true);
            if ($user->isEmpty()) {
                throw new \RuntimeException('用户不存在');
            }
            $package = self::creditPackageByCode($tenantId, $packageCode, true);
            if (!$package) {
                throw new \RuntimeException('积分方案不存在、已停用或不属于当前租户');
            }
            $amount = intval($package['credit_amount'] ?? 0);
            if ($amount <= 0) {
                throw new \RuntimeException('积分方案到账积分无效');
            }

            $packageName = trim((string)($package['name'] ?? '')) ?: $packageCode;
            CreditService::grant(
                $tenantId,
                $userId,
                $amount,
                'admin_credit_package',
                $requestKey,
                '租户后台发放积分方案“' . $packageName . '”（' . $packageCode . '）：' . $remark,
                'admin_package_grant',
                [
                    'operation' => 'admin_package_grant',
                    'package_code' => $packageCode,
                    'amount' => $amount,
                ]
            );
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function adjustCredit(array $params): bool
    {
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $userId = intval($params['user_id'] ?? 0);
            $action = intval($params['action'] ?? 0);
            $amount = intval($params['credit_amount'] ?? 0);
            $requestKey = trim((string)($params['request_key'] ?? ''));
            $remark = trim((string)($params['remark'] ?? ''));
            if ($tenantId <= 0 || $userId <= 0
                || !in_array($action, [AccountLogEnum::INC, AccountLogEnum::DEC], true)
                || $amount <= 0 || $amount > 1_000_000_000 || $remark === ''
                || !preg_match('/^[A-Za-z0-9:_-]{8,64}$/', $requestKey)) {
                throw new \RuntimeException('自定义积分调整参数无效');
            }

            $user = self::userModel($tenantId, $userId, true);
            if ($user->isEmpty()) {
                throw new \RuntimeException('用户不存在');
            }
            CreditService::adjust(
                $tenantId,
                $userId,
                $action === AccountLogEnum::INC ? 'inc' : 'dec',
                $amount,
                $requestKey,
                '租户后台自定义积分调整：' . $remark
            );
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function saveBalance(array $params): bool
    {
        Db::startTrans();
        try {
            $tenantId = self::currentTenantId();
            $userId = intval($params['user_id'] ?? 0);
            $action = intval($params['action'] ?? 0);
            $changeCents = self::moneyCents($params['num'] ?? 0);
            $requestKey = trim((string)($params['request_key'] ?? ''));
            if ($tenantId <= 0 || $userId <= 0 || !in_array($action, [AccountLogEnum::INC, AccountLogEnum::DEC], true) || $changeCents <= 0 || !preg_match('/^[A-Za-z0-9:_-]{8,64}$/', $requestKey)) {
                throw new \RuntimeException('余额调整参数无效');
            }

            $user = (new FrameworkUser())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'id' => $userId])
                ->whereNull('delete_time')
                ->lock(true)
                ->findOrEmpty();
            if ($user->isEmpty()) {
                throw new \RuntimeException('用户不存在');
            }

            $sourceSn = 'EBA-' . strtoupper(substr(hash('sha256', implode('|', [$tenantId, $userId, $requestKey])), 0, 28));
            $existingLog = Db::name('user_account_log')
                ->where(['user_id' => $userId, 'source_sn' => $sourceSn])
                ->lock(true)
                ->find();
            if ($existingLog) {
                Db::commit();
                return true;
            }

            $beforeCents = self::moneyCents($user->getData('user_money'));
            if ($action === AccountLogEnum::DEC && $beforeCents < $changeCents) {
                throw new \RuntimeException('账户余额不足，当前可用 ¥' . number_format($beforeCents / 100, 2, '.', ''));
            }
            $afterCents = $action === AccountLogEnum::INC
                ? $beforeCents + $changeCents
                : $beforeCents - $changeCents;
            if ($afterCents > 9999999999) {
                throw new \RuntimeException('调整后余额超过系统上限 ¥99,999,999.99');
            }

            $saved = $user->save([
                'user_money' => number_format($afterCents / 100, 2, '.', ''),
                'update_time' => time(),
            ]);
            if ($saved === false) {
                throw new \RuntimeException('账户余额更新失败，本次调整已回滚');
            }
            $changeType = $action === AccountLogEnum::INC
                ? AccountLogEnum::UM_INC_ADMIN
                : AccountLogEnum::UM_DEC_ADMIN;
            $log = AccountLogLogic::add(
                $userId,
                $changeType,
                $action,
                number_format($changeCents / 100, 2, '.', ''),
                $sourceSn,
                trim((string)($params['remark'] ?? '')),
                [
                    'tenant_id' => $tenantId,
                    'business' => 'ecom_design_balance_adjust',
                    'before_balance' => number_format($beforeCents / 100, 2, '.', ''),
                    'after_balance' => number_format($afterCents / 100, 2, '.', ''),
                    'request_key' => $requestKey,
                ]
            );
            if (!$log) {
                throw new \RuntimeException('账户流水记录失败，本次余额调整已回滚');
            }

            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }

    private static function moneyCents($value): int
    {
        $money = trim((string)$value);
        if (!preg_match('/^\d+(?:\.\d+)?$/', $money)) {
            return 0;
        }
        [$integer, $decimal] = array_pad(explode('.', $money, 2), 2, '');
        $decimal = substr(str_pad($decimal, 2, '0'), 0, 2);
        return max(0, ((int)$integer * 100) + (int)$decimal);
    }

    private static function userModel(int $tenantId, int $userId, bool $forUpdate = false)
    {
        $query = (new FrameworkUser())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'id' => $userId])
            ->field('id,tenant_id,sn,nickname,account,mobile,email,avatar,real_name,sex,channel,create_time,login_time,is_disable,user_money,total_recharge_amount');
        if ($forUpdate) $query->lock(true);
        return $query->findOrEmpty();
    }

    private static function acquireIdentityLocks(
        int $tenantId,
        string $account,
        string $mobile,
        string $email,
        array $previous = []
    ): array
    {
        $names = [];
        foreach ([$account, (string)($previous['account'] ?? '')] as $value) {
            $value = trim($value);
            if ($value !== '') $names[] = 'ed_identity_' . substr(hash('sha256', $tenantId . '|account|' . strtolower($value)), 0, 40);
        }
        foreach ([$mobile, (string)($previous['mobile'] ?? '')] as $value) {
            $value = trim($value);
            if ($value !== '') $names[] = 'ed_identity_' . substr(hash('sha256', $tenantId . '|mobile|' . $value), 0, 40);
        }
        foreach ([$email, (string)($previous['email'] ?? '')] as $value) {
            $value = strtolower(trim($value));
            if ($value !== '') $names[] = 'ed_email_' . substr(hash('sha256', $tenantId . '|' . $value), 0, 40);
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);
        $acquired = [];
        try {
            foreach ($names as $name) {
                $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$name]);
                if (intval($rows[0]['acquired'] ?? 0) !== 1) {
                    throw new \Exception('账号身份信息正在处理其他请求，请稍后重试');
                }
                $acquired[] = $name;
            }
            return $acquired;
        } catch (\Throwable $e) {
            self::releaseIdentityLocks($acquired);
            throw $e;
        }
    }

    private static function releaseIdentityLocks(array $names): void
    {
        foreach (array_reverse($names) as $name) {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [(string)$name]);
            } catch (\Throwable) {
                // 当前连接关闭时 MySQL 会自动释放命名锁。
            }
        }
    }

    private static function assertUniqueUser(int $tenantId, string $account, string $mobile, string $email, int $excludeId = 0): void
    {
        $accountQuery = Db::name('user')->where([
            'tenant_id' => $tenantId,
            'account' => $account,
        ]);
        if ($excludeId > 0) {
            $accountQuery->where('id', '<>', $excludeId);
        }
        if ($accountQuery->find()) {
            throw new \Exception('登录账号已被当前租户使用，包含历史删除记录中的账号');
        }

        if ($mobile !== '') {
            $mobileQuery = Db::name('user')
                ->where(['tenant_id' => $tenantId, 'mobile' => $mobile])
                ->whereNull('delete_time');
            if ($excludeId > 0) {
                $mobileQuery->where('id', '<>', $excludeId);
            }
            if ($mobileQuery->find()) {
                throw new \Exception('手机号码已被当前租户使用');
            }
        }

        if ($email !== '') {
            $emailQuery = Db::name('user')
                ->where(['tenant_id' => $tenantId, 'email' => $email])
                ->whereNull('delete_time');
            if ($excludeId > 0) {
                $emailQuery->where('id', '<>', $excludeId);
            }
            if ($emailQuery->find()) {
                throw new \Exception('邮箱已被当前租户使用');
            }
        }
    }

    private static function createUserSn(): int
    {
        do {
            $sn = mt_rand(10000000, 99999999);
        } while (Db::name('user')->where('sn', $sn)->find());
        return $sn;
    }

    private static function expireSessions(int $tenantId, int $userId): void
    {
        $sessions = (new UserSession())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->select()
            ->toArray();
        $cache = new UserTokenCache();
        foreach ($sessions as $session) {
            if (!empty($session['token'])) {
                $cache->deleteUserInfo($session['token']);
            }
        }
        (new UserSession())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->update(['expire_time' => time(), 'update_time' => time()]);
    }

    private static function assignment(int $tenantId, int $userId): array
    {
        return (new EdUserPackage())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->findOrEmpty()
            ->toArray();
    }

    /**
     * Preserve reservations made after the tenant opened the edit form.
     * A deliberate used-value reset is accepted only when the locked row still
     * matches the original value rendered into that form.
     */
    private static function reconcileUsedValue(array $params, string $field, array $record): int
    {
        $current = max(0, intval($record[$field] ?? 0));
        $requested = self::intParam($params, $field, $current);
        if (!$record) {
            return $requested;
        }

        $originalField = 'original_' . $field;
        if (!array_key_exists($originalField, $params)) {
            // Older clients cannot prove whether a stale value was edited.
            return $current;
        }
        $original = max(0, intval($params[$originalField]));
        if ($requested === $original) {
            return $current;
        }
        if ($current !== $original) {
            throw new \RuntimeException('已用额度在编辑期间发生变化，请刷新用户列表后重新调整');
        }
        return $requested;
    }

    private static function packageByCode(int $tenantId, string $code, bool $forUpdate = false): array
    {
        return self::activeProductByCode($tenantId, $code, 'package', $forUpdate);
    }

    private static function creditPackageByCode(int $tenantId, string $code, bool $forUpdate = false): array
    {
        return self::activeProductByCode($tenantId, $code, 'credit', $forUpdate);
    }

    private static function activeProductByCode(int $tenantId, string $code, string $expectedType, bool $forUpdate): array
    {
        if ($code === '') {
            return [];
        }
        $query = (new EdPackage())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('code', $code)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'asc']);
        if ($forUpdate) {
            $query->lock(true);
        }
        $product = [];
        $rows = $query->select()->toArray();
        foreach ($rows as $row) {
            // 当前租户同编码配置覆盖系统默认；即使租户将其停用，也不能回退到系统启用项。
            $product = $row;
        }
        $productType = trim((string)($product['product_type'] ?? ''));
        $productType = $productType !== '' ? $productType : 'package';
        if (!$product || intval($product['status'] ?? 0) !== 1 || $productType !== $expectedType) {
            return [];
        }
        return $product;
    }

    private static function creditAccount(int $tenantId, int $userId): array
    {
        $account = (new EdCreditAccount())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->findOrEmpty()
            ->toArray();
        return $account ?: [
            'balance' => 0,
            'total_granted' => 0,
            'total_consumed' => 0,
        ];
    }

    private static function taskStats(string $modelClass, int $tenantId, int $userId): array
    {
        $rows = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->field('status,COUNT(*) AS total')
            ->group('status')
            ->select()
            ->toArray();
        $stats = ['total' => 0, 'pending' => 0, 'running' => 0, 'succeeded' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $count = intval($row['total'] ?? 0);
            $status = trim((string)($row['status'] ?? ''));
            $stats['total'] += $count;
            if (array_key_exists($status, $stats)) {
                $stats[$status] = $count;
            }
        }
        return $stats;
    }

    private static function parseTime($value, bool $endOfDay): int
    {
        if ($value === '' || $value === null) {
            return 0;
        }
        if (is_numeric($value)) {
            return intval($value);
        }
        $timestamp = strtotime((string)$value);
        if (!$timestamp) {
            return 0;
        }
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$value)) {
            $timestamp += 86399;
        }
        return $timestamp;
    }

    private static function intParam(array $params, string $key, int $default): int
    {
        if (!array_key_exists($key, $params) || $params[$key] === '') {
            return $default;
        }
        return max(0, intval($params[$key]));
    }
}
