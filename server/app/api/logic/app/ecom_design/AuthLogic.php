<?php
namespace app\api\logic\app\ecom_design;

use app\api\service\UserTokenService;
use app\common\cache\UserTokenCache;
use app\common\enum\FileEnum;
use app\common\enum\notice\NoticeEnum;
use app\common\enum\user\UserTerminalEnum;
use app\common\logic\BaseLogic;
use app\common\model\user\User;
use app\common\model\user\UserSession;
use app\common\service\ConfigService;
use app\common\service\FileService;
use app\common\service\sms\SmsDriver;
use app\common\service\StorageConfigService;
use app\ecom_design\model\EdCreditAccount;
use app\ecom_design\service\AuthCaptchaService;
use app\ecom_design\service\AuthEmailService;
use app\ecom_design\service\PasswordRecoveryService;
use think\facade\Config;
use think\facade\Db;

class AuthLogic extends BaseLogic
{
    public static function login(array $params)
    {
        try {
            $identity = trim((string)($params['identity'] ?? ''));
            $password = (string)($params['password'] ?? '');
            $tenantId = intval(request()->tenantId ?? 0);
            if ($tenantId <= 0) {
                throw new \Exception('缺少租户标识');
            }
            if ($identity === '') {
                throw new \Exception('请输入用户名、手机号或邮箱');
            }
            if ($password === '') {
                throw new \Exception('请输入密码');
            }
            if (boolval(ConfigService::get('login', 'login_captcha', config('project.login.login_captcha', 0)))) {
                AuthCaptchaService::assertValid($tenantId, 'login', $params);
            }

            $emailAuthEnabled = boolval(ConfigService::get('login', 'email_auth', config('project.login.email_auth', 1)));
            if (!$emailAuthEnabled && filter_var($identity, FILTER_VALIDATE_EMAIL)) {
                throw new \Exception('邮箱登录已关闭，请使用用户名或手机号');
            }

            $normalizedEmail = strtolower($identity);
            $user = (new User())->withoutGlobalScope(['tenantId'])
                ->where('tenant_id', $tenantId)
                ->where(function ($query) use ($identity, $normalizedEmail) {
                    $query->where('account', $identity)
                        ->whereOr('mobile', $identity)
                        ->whereOr('email', $normalizedEmail);
                })
                ->findOrEmpty();

            if ($user->isEmpty() || empty($user['password']) || intval($user['is_disable'] ?? 0) === 1
                || !verify_password($password, (string)$user['password'], Config::get('project.unique_identification'))) {
                // 登录失败统一返回，避免通过错误文案枚举账号或判断禁用状态。
                throw new \Exception('账号或密码错误');
            }

            $user->login_time = time();
            $user->login_ip = request()->ip();
            $user->save();
            $terminal = intval($params['terminal'] ?? UserTerminalEnum::PC);
            if (!in_array($terminal, UserTerminalEnum::ALL_TERMINAL, true)) {
                $terminal = UserTerminalEnum::PC;
            }
            $session = UserTokenService::setToken($user, $terminal);

            return self::sessionPayload($user, $session);
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function register(array $params)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            if ($tenantId <= 0) {
                throw new \Exception('缺少租户标识');
            }
            if (!boolval(ConfigService::get('login', 'register_open', config('project.login.register_open', 1)))) {
                throw new \Exception('当前站点已关闭开放注册');
            }
            $registerMode = self::registrationMode();
            $agreementRequired = boolval(ConfigService::get('login', 'login_agreement', config('project.login.login_agreement', 1)));
            if ($agreementRequired && !filter_var($params['agreement_accepted'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new \Exception('请先阅读并同意服务协议和隐私政策');
            }
            if (boolval(ConfigService::get('login', 'register_captcha', config('project.login.register_captcha', 0)))) {
                AuthCaptchaService::assertValid($tenantId, 'register', $params);
            }

            $nickname = trim((string)($params['nickname'] ?? ''));
            $password = (string)($params['password'] ?? '');
            if ($nickname === '' || mb_strlen($nickname) > 32) {
                throw new \Exception('昵称长度须为1-32位');
            }
            if (!preg_match('/^(?![0-9]+$)(?![a-z]+$)(?![A-Z]+$).{6,20}$/u', $password)) {
                throw new \Exception('密码须为6-20位，且不能是纯数字或纯字母');
            }
            $account = trim((string)($params['account'] ?? ''));
            $email = strtolower(trim((string)($params['email'] ?? '')));
            $mobile = trim((string)($params['mobile'] ?? ''));
            $verificationCode = '';
            if ($registerMode === 'direct') {
                if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $account)) {
                    throw new \Exception('登录账号须为4-32位，以字母开头，仅可包含字母、数字和下划线');
                }
                $identity = strtolower($account);
            } elseif ($registerMode === 'email') {
                if (!boolval(ConfigService::get('login', 'email_auth', config('project.login.email_auth', 1)))) {
                    throw new \Exception('邮箱登录已关闭，无法使用邮箱验证码注册');
                }
                if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                    throw new \Exception('请输入有效的邮箱');
                }
                if (!AuthEmailService::isEnabled()) {
                    throw new \Exception('邮箱验证码服务未配置，请联系管理员');
                }
                $verificationCode = (string)($params['email_code'] ?? '');
                $identity = $email;
            } else {
                if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
                    throw new \Exception('请输入有效的手机号');
                }
                $verificationCode = trim((string)($params['sms_code'] ?? $params['code'] ?? ''));
                if (!preg_match('/^\d{4}$/', $verificationCode)) {
                    throw new \Exception('请输入4位短信验证码');
                }
                $identity = $mobile;
            }

            $user = self::withRegistrationIdentityLock($tenantId, $registerMode, $identity, function () use (
                $tenantId,
                $registerMode,
                $identity,
                $account,
                $email,
                $mobile,
                $nickname,
                $password,
                $verificationCode
            ) {
                $existsQuery = Db::name('user');
                if ($registerMode === 'direct') {
                    // 登录账号按租户隔离；同一租户的软删除账号仍占用唯一键，
                    // 避免历史身份被另一用户重新注册后产生审计与恢复歧义。
                    $existsQuery->where([
                        'tenant_id' => $tenantId,
                        'account' => $identity,
                    ]);
                } else {
                    $existsQuery->whereNull('delete_time')
                        ->where('tenant_id', $tenantId)
                        ->where(function ($query) use ($identity) {
                            $query->where('account', $identity)
                                ->whereOr('mobile', $identity)
                                ->whereOr('email', $identity);
                        });
                }
                $exists = $existsQuery->find();
                if ($exists) throw new \Exception('该注册身份已被使用，请直接登录');
                if ($registerMode === 'email') {
                    AuthEmailService::assertValid($tenantId, $email, 'register', $verificationCode);
                } elseif ($registerMode === 'sms') {
                    $smsDriver = new SmsDriver();
                    if (!$smsDriver->verify($mobile, $verificationCode, NoticeEnum::REGISTER_CAPTCHA)) {
                        throw new \Exception('手机号或验证码错误');
                    }
                }

                $user = null;
                Db::transaction(function () use ($tenantId, $registerMode, $account, $email, $mobile, $nickname, $password, &$user) {
                    $sn = self::createUserSn();
                    $now = time();
                    $defaultAvatar = config('project.default_image.user_avatar');
                    $avatar = ConfigService::get('default_image', 'user_avatar', $defaultAvatar);
                    $user = User::create([
                        'tenant_id' => $tenantId,
                        'sn' => $sn,
                        'avatar' => $avatar ?: '',
                        'nickname' => $nickname,
                        'real_name' => '',
                        'account' => $registerMode === 'direct' ? $account : 'ed' . $sn,
                        'password' => create_password($password, Config::get('project.unique_identification')),
                        'mobile' => $registerMode === 'sms' ? $mobile : '',
                        'email' => $registerMode === 'email' ? $email : '',
                        'sex' => 0,
                        'channel' => UserTerminalEnum::PC,
                        'is_disable' => 0,
                        'is_new_user' => 1,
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
                });
                return $user;
            });

            $session = UserTokenService::setToken($user, UserTerminalEnum::PC);
            return self::sessionPayload($user, $session);
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function sendEmailCode(array $params)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $email = strtolower(trim((string)($params['email'] ?? '')));
            $scene = trim((string)($params['scene'] ?? ''));
            if ($tenantId <= 0) {
                throw new \Exception('缺少租户标识');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                throw new \Exception('请输入有效的邮箱');
            }
            if (!in_array($scene, ['register', 'reset_password'], true)) {
                throw new \Exception('邮箱验证码场景无效');
            }
            if ($scene === 'reset_password') {
                PasswordRecoveryService::assertEmailRecoveryEnabled();
            } else {
                if (self::registrationMode() !== 'email') {
                    throw new \Exception('当前站点未启用邮箱验证码注册');
                }
                if (!boolval(ConfigService::get('login', 'email_auth', config('project.login.email_auth', 1)))) {
                    throw new \Exception('邮箱登录已关闭，无法使用邮箱验证码注册');
                }
                if (!AuthEmailService::isEnabled()) {
                    throw new \Exception('邮箱验证码服务未配置，请联系管理员');
                }
            }

            $query = Db::name('user')
                ->where(['tenant_id' => $tenantId, 'email' => $email])
                ->whereNull('delete_time');
            $account = $query->find();
            $exists = (bool)$account;
            if ($scene === 'register') {
                if (!boolval(ConfigService::get('login', 'register_open', config('project.login.register_open', 1)))) {
                    throw new \Exception('当前站点已关闭开放注册');
                }
                if ($exists) {
                    // 注册验证码接口不公开账号是否存在，也绝不向已有账号发送注册验证码。
                    return true;
                }
            } elseif (!$exists || intval($account['is_disable'] ?? 0) === 1) {
                // 找回密码不公开邮箱是否存在或账号是否禁用。
                return true;
            }

            AuthEmailService::sendCode($tenantId, $email, $scene);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function sendSmsCode(array $params)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $mobile = trim((string)($params['mobile'] ?? ''));
            $scene = strtolower(trim((string)($params['scene'] ?? 'reset_password')));
            if ($tenantId <= 0) {
                throw new \Exception('缺少租户标识');
            }
            if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
                throw new \Exception('请输入有效的手机号');
            }
            if (!in_array($scene, ['register', 'reset_password'], true)) {
                throw new \Exception('短信验证码场景无效');
            }
            if ($scene === 'register') {
                if (!boolval(ConfigService::get('login', 'register_open', config('project.login.register_open', 1)))) {
                    throw new \Exception('当前站点已关闭开放注册');
                }
                if (self::registrationMode() !== 'sms') {
                    throw new \Exception('当前站点未启用手机验证码注册');
                }
            } else {
                PasswordRecoveryService::assertSmsRecoveryEnabled($tenantId);
            }

            $exists = Db::name('user')
                ->where(['tenant_id' => $tenantId, 'mobile' => $mobile])
                ->whereNull('delete_time')
                ->find();
            if ($scene === 'register' && $exists) {
                // 注册验证码不公开手机号是否存在，也不向已有账号发送。
                return true;
            }
            if ($scene === 'reset_password') {
                if (!$exists || intval($exists['is_disable'] ?? 0) === 1) return true;
            }

            $result = event('Notice', [
                'scene_id' => $scene === 'register'
                    ? NoticeEnum::REGISTER_CAPTCHA
                    : NoticeEnum::FIND_LOGIN_PASSWORD_CAPTCHA,
                'params' => [
                    'mobile' => $mobile,
                    'code' => random_int(1000, 9999),
                ],
            ]);
            if (($result[0] ?? false) !== true) {
                $sendError = trim((string)($result[0] ?? ''));
                throw new \Exception($sendError !== '' ? $sendError : '短信验证码发送失败');
            }
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function resetPassword(array $params)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $channel = strtolower(trim((string)($params['channel'] ?? 'email')));
            $password = (string)($params['password'] ?? '');
            $passwordConfirm = (string)($params['password_confirm'] ?? '');
            if ($tenantId <= 0) {
                throw new \Exception('缺少租户标识');
            }
            if (!in_array($channel, ['email', 'sms'], true)) {
                throw new \Exception('找回密码验证方式无效');
            }
            if ($channel === 'sms') {
                PasswordRecoveryService::assertSmsRecoveryEnabled($tenantId);
            } else {
                PasswordRecoveryService::assertEmailRecoveryEnabled();
            }
            if (!preg_match('/^(?![0-9]+$)(?![a-z]+$)(?![A-Z]+$).{6,20}$/u', $password)) {
                throw new \Exception('密码须为6-20位，且不能是纯数字或纯字母');
            }
            if ($passwordConfirm !== $password) {
                throw new \Exception('两次输入的密码不一致');
            }

            if ($channel === 'sms') {
                $mobile = trim((string)($params['mobile'] ?? ''));
                $code = trim((string)($params['sms_code'] ?? $params['code'] ?? ''));
                if (!preg_match('/^1[3-9]\d{9}$/', $mobile)) {
                    throw new \Exception('请输入有效的手机号');
                }
                if (!preg_match('/^\d{4}$/', $code)) {
                    throw new \Exception('请输入4位短信验证码');
                }
                return self::withMobileIdentityLock($tenantId, $mobile, function () use ($tenantId, $mobile, $code, $password): bool {
                    $user = (new User())->withoutGlobalScope(['tenantId'])
                        ->where(['tenant_id' => $tenantId, 'mobile' => $mobile])
                        ->whereNull('delete_time')
                        ->findOrEmpty();
                    if ($user->isEmpty() || intval($user['is_disable'] ?? 0) === 1) {
                        throw new \Exception('手机号或验证码错误');
                    }

                    $smsDriver = new SmsDriver();
                    if (!$smsDriver->verify($mobile, $code, NoticeEnum::FIND_LOGIN_PASSWORD_CAPTCHA)) {
                        throw new \Exception('手机号或验证码错误');
                    }
                    $user->password = create_password($password, Config::get('project.unique_identification'));
                    $user->update_time = time();
                    $user->save();
                    self::revokeSessions($tenantId, intval($user->id));
                    return true;
                });
            }

            $email = strtolower(trim((string)($params['email'] ?? '')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                throw new \Exception('请输入有效的邮箱');
            }
            return self::withEmailIdentityLock($tenantId, $email, function () use ($tenantId, $email, $password, $params): bool {
                // 必须在邮箱身份锁内重新读取，避免邮箱变更与密码重置交错作用于错误账号。
                $user = (new User())->withoutGlobalScope(['tenantId'])
                    ->where(['tenant_id' => $tenantId, 'email' => $email])
                    ->whereNull('delete_time')
                    ->findOrEmpty();
                if ($user->isEmpty() || intval($user['is_disable'] ?? 0) === 1) {
                    throw new \Exception('邮箱或验证码错误');
                }

                AuthEmailService::assertValid($tenantId, $email, 'reset_password', (string)($params['email_code'] ?? ''));
                $user->password = create_password($password, Config::get('project.unique_identification'));
                $user->update_time = time();
                $user->save();
                self::revokeSessions($tenantId, intval($user->id));
                return true;
            });
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function sendProfileEmailCode(array $params, array $session)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $userId = intval($session['user_id'] ?? 0);
            $sessionTenantId = intval($session['tenant_id'] ?? 0);
            $email = strtolower(trim((string)($params['email'] ?? '')));
            if ($tenantId <= 0 || $userId <= 0 || $sessionTenantId !== $tenantId) {
                throw new \Exception('登录状态已失效，请重新登录');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                throw new \Exception('请输入有效的新邮箱');
            }
            if (!AuthEmailService::isEnabled()) {
                throw new \Exception('邮箱验证码服务未配置，请联系管理员');
            }

            $user = (new User())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'id' => $userId])
                ->whereNull('delete_time')
                ->findOrEmpty();
            if ($user->isEmpty() || intval($user['is_disable'] ?? 0) === 1) {
                throw new \Exception('登录状态已失效，请重新登录');
            }
            if (strtolower(trim((string)($user['email'] ?? ''))) === $email) {
                throw new \Exception('新邮箱不能与当前邮箱相同');
            }
            $exists = Db::name('user')
                ->where(['tenant_id' => $tenantId, 'email' => $email])
                ->where('id', '<>', $userId)
                ->whereNull('delete_time')
                ->find();
            if ($exists) {
                throw new \Exception('该邮箱已被其他账号使用');
            }

            AuthEmailService::sendCode($tenantId, $email, 'change_email');
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function changePassword(array $params, array $session)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $userId = intval($session['user_id'] ?? 0);
            $sessionTenantId = intval($session['tenant_id'] ?? 0);
            $oldPassword = (string)($params['old_password'] ?? '');
            $password = (string)($params['password'] ?? '');
            $passwordConfirm = (string)($params['password_confirm'] ?? '');
            if ($tenantId <= 0 || $userId <= 0 || $sessionTenantId !== $tenantId) {
                throw new \Exception('登录状态已失效，请重新登录');
            }
            if ($oldPassword === '') {
                throw new \Exception('请输入当前密码');
            }
            if (!preg_match('/^(?![0-9]+$)(?![a-z]+$)(?![A-Z]+$).{6,20}$/u', $password)) {
                throw new \Exception('新密码须为6-20位，且不能是纯数字或纯字母');
            }
            if ($passwordConfirm !== $password) {
                throw new \Exception('两次输入的新密码不一致');
            }

            $user = (new User())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'id' => $userId])
                ->findOrEmpty();
            if ($user->isEmpty() || intval($user['is_disable'] ?? 0) === 1) {
                throw new \Exception('登录状态已失效，请重新登录');
            }
            $passwordHash = (string)($user['password'] ?? '');
            if ($passwordHash === '' || !verify_password($oldPassword, $passwordHash, Config::get('project.unique_identification'))) {
                throw new \Exception('当前密码不正确');
            }
            if (verify_password($password, $passwordHash, Config::get('project.unique_identification'))) {
                throw new \Exception('新密码不能与当前密码相同');
            }

            $user->password = create_password($password, Config::get('project.unique_identification'));
            $user->update_time = time();
            $user->save();
            self::revokeSessions($tenantId, $userId);

            $terminal = intval($session['terminal'] ?? UserTerminalEnum::PC);
            if (!in_array($terminal, UserTerminalEnum::ALL_TERMINAL, true)) {
                $terminal = UserTerminalEnum::PC;
            }
            $newSession = UserTokenService::setToken($user, $terminal);
            if (!is_array($newSession) || trim((string)($newSession['token'] ?? '')) === '') {
                throw new \Exception('密码已修改，请重新登录');
            }
            return self::sessionPayload($user, $newSession);
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function logout(array $session)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $userId = intval($session['user_id'] ?? 0);
            $sessionTenantId = intval($session['tenant_id'] ?? 0);
            $token = trim((string)($session['token'] ?? ''));
            if ($tenantId <= 0 || $userId <= 0 || $sessionTenantId !== $tenantId || $token === '') {
                throw new \Exception('登录状态已失效，请重新登录');
            }

            $userSession = (new UserSession())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'token' => $token])
                ->findOrEmpty();
            if (!$userSession->isEmpty()) {
                $userSession->expire_time = time();
                $userSession->update_time = time();
                $userSession->save();
            }
            (new UserTokenCache())->deleteUserInfo($token);
            return true;
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function profile(array $session)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $userId = intval($session['user_id'] ?? 0);
            $user = (new User())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'id' => $userId])
                ->findOrEmpty();
            if ($user->isEmpty() || intval($user['is_disable'] ?? 0) === 1) {
                throw new \Exception('登录状态已失效，请重新登录');
            }
            return self::sessionPayload($user, $session);
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function updateProfile(array $params, array $session)
    {
        try {
            $tenantId = intval(request()->tenantId ?? 0);
            $userId = intval($session['user_id'] ?? 0);
            $sessionTenantId = intval($session['tenant_id'] ?? 0);
            if ($tenantId <= 0 || $userId <= 0 || $sessionTenantId !== $tenantId) {
                throw new \Exception('登录状态已失效，请重新登录');
            }

            $nickname = trim((string)($params['nickname'] ?? ''));
            $email = strtolower(trim((string)($params['email'] ?? '')));
            if ($nickname === '' || mb_strlen($nickname) > 32) {
                throw new \Exception('昵称长度须为1-32位');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
                throw new \Exception('请输入有效的邮箱');
            }

            $user = (new User())->withoutGlobalScope(['tenantId'])
                ->where(['tenant_id' => $tenantId, 'id' => $userId])
                ->findOrEmpty();
            if ($user->isEmpty() || intval($user['is_disable'] ?? 0) === 1) {
                throw new \Exception('登录状态已失效，请重新登录');
            }

            $currentEmail = strtolower(trim((string)($user['email'] ?? '')));
            $emailChanged = $email !== $currentEmail;
            $currentPassword = '';
            if ($emailChanged) {
                $currentPassword = (string)($params['current_password'] ?? '');
                if ($currentPassword === '') throw new \Exception('当前密码不正确');
                if (!AuthEmailService::isEnabled()) {
                    throw new \Exception('邮箱验证码服务未配置，请联系管理员');
                }
            }

            $emailLockNames = $emailChanged
                ? self::acquireEmailIdentityLocks($tenantId, [$currentEmail, $email])
                : [];
            try {
            if ($emailChanged) {
                // 旧、新邮箱必须同时加锁并在锁内复读，密码重置和并发改邮箱才不会交错。
                $lockedUser = (new User())->withoutGlobalScope(['tenantId'])
                    ->where(['tenant_id' => $tenantId, 'id' => $userId])
                    ->whereNull('delete_time')
                    ->findOrEmpty();
                if ($lockedUser->isEmpty() || intval($lockedUser['is_disable'] ?? 0) === 1) {
                    throw new \Exception('登录状态已失效，请重新登录');
                }
                if (strtolower(trim((string)($lockedUser['email'] ?? ''))) !== $currentEmail) {
                    throw new \Exception('账号邮箱已发生变化，请刷新后重试');
                }
                $passwordHash = (string)($lockedUser['password'] ?? '');
                if ($passwordHash === ''
                    || !verify_password($currentPassword, $passwordHash, Config::get('project.unique_identification'))) {
                    throw new \Exception('当前密码不正确');
                }
                $user = $lockedUser;
            }
            $emailExists = Db::name('user')
                ->where('tenant_id', $tenantId)
                ->where('email', $email)
                ->where('id', '<>', $userId)
                ->whereNull('delete_time')
                ->find();
            if ($emailExists) {
                throw new \Exception('该邮箱已被其他账号使用');
            }
            if ($emailChanged) {
                AuthEmailService::assertValid(
                    $tenantId,
                    $email,
                    'change_email',
                    (string)($params['email_code'] ?? '')
                );
            }

            $data = ['nickname' => $nickname, 'email' => $email, 'update_time' => time()];
            if (array_key_exists('avatar', $params)) {
                $avatar = ltrim(str_replace('\\', '/', trim((string)$params['avatar'])), '/');
                $tenantSn = preg_replace('/[^A-Za-z0-9_-]/', '', trim((string)(request()->tenantSn ?? '')));
                $avatarPrefix = 'uploads/tenant/' . $tenantSn . '/ecom_design/avatars/';
                if ($tenantSn === '' || $avatar === '' || str_contains($avatar, '..') || !str_starts_with($avatar, $avatarPrefix)
                    || !preg_match('#^uploads/tenant/[A-Za-z0-9_-]+/ecom_design/avatars/[A-Za-z0-9_./-]+\.(?:jpg|jpeg|png|gif|webp)$#i', $avatar)) {
                    throw new \Exception('头像文件地址无效，请重新上传');
                }
                $ownedUpload = Db::name('tenant_file')
                    ->where([
                        'tenant_id' => $tenantId,
                        'source_id' => $userId,
                        'source' => FileEnum::SOURCE_USER,
                        'type' => FileEnum::IMAGE_TYPE,
                        'uri' => $avatar,
                    ])
                    ->whereNull('delete_time')
                    ->find();
                if (!$ownedUpload) {
                    throw new \Exception('头像文件不属于当前账号，请重新上传');
                }
                $data['avatar'] = $avatar;
            }

            if (isset($data['avatar'])) {
                self::ensureLocalAvatarPublicFile((string)$data['avatar'], true);
            }
            $user->save($data);
            self::clearSessionCaches($tenantId, $userId);
            if (!$emailChanged) {
                return self::sessionPayload($user, $session);
            }

            self::revokeSessions($tenantId, $userId);
            $terminal = intval($session['terminal'] ?? UserTerminalEnum::PC);
            if (!in_array($terminal, UserTerminalEnum::ALL_TERMINAL, true)) {
                $terminal = UserTerminalEnum::PC;
            }
            $newSession = UserTokenService::setToken($user, $terminal);
            if (!is_array($newSession) || trim((string)($newSession['token'] ?? '')) === '') {
                throw new \Exception('邮箱已更新，请重新登录');
            }
            return self::sessionPayload($user, $newSession);
            } finally {
                self::releaseEmailIdentityLocks($emailLockNames);
            }
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function withEmailIdentityLock(int $tenantId, string $email, callable $callback)
    {
        $lockName = self::acquireEmailIdentityLock($tenantId, $email);
        try {
            return $callback();
        } finally {
            self::releaseEmailIdentityLock($lockName);
        }
    }

    private static function registrationMode(): string
    {
        $mode = strtolower(trim((string)ConfigService::get(
            'login',
            'register_mode',
            config('project.login.register_mode', 'direct')
        )));
        return in_array($mode, ['direct', 'email', 'sms'], true) ? $mode : 'direct';
    }

    private static function withRegistrationIdentityLock(int $tenantId, string $mode, string $identity, callable $callback)
    {
        if ($mode === 'email') return self::withEmailIdentityLock($tenantId, $identity, $callback);
        if ($mode === 'sms') return self::withMobileIdentityLock($tenantId, $identity, $callback);

        $lockName = 'ed_identity_' . substr(hash('sha256', $tenantId . '|account|' . strtolower(trim($identity))), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new \Exception('该登录账号正在处理其他请求，请稍后重试');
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

    private static function withMobileIdentityLock(int $tenantId, string $mobile, callable $callback)
    {
        // 与租户后台用户编辑共用同一命名锁，避免换绑手机号与重置密码交错。
        $lockName = 'ed_identity_' . substr(hash('sha256', $tenantId . '|mobile|' . trim($mobile)), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new \Exception('该手机号正在处理其他请求，请稍后重试');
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

    private static function acquireEmailIdentityLock(int $tenantId, string $email): string
    {
        $lockName = self::emailIdentityLockName($tenantId, $email);
        $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new \Exception('该邮箱正在处理其他请求，请稍后重试');
        }
        return $lockName;
    }

    private static function acquireEmailIdentityLocks(int $tenantId, array $emails): array
    {
        $lockNames = [];
        foreach ($emails as $email) {
            $email = strtolower(trim((string)$email));
            if ($email !== '') $lockNames[] = self::emailIdentityLockName($tenantId, $email);
        }
        $lockNames = array_values(array_unique($lockNames));
        sort($lockNames, SORT_STRING);

        $acquired = [];
        try {
            foreach ($lockNames as $lockName) {
                $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$lockName]);
                if (intval($rows[0]['acquired'] ?? 0) !== 1) {
                    throw new \Exception('该邮箱正在处理其他请求，请稍后重试');
                }
                $acquired[] = $lockName;
            }
            return $acquired;
        } catch (\Throwable $e) {
            self::releaseEmailIdentityLocks($acquired);
            throw $e;
        }
    }

    private static function emailIdentityLockName(int $tenantId, string $email): string
    {
        return 'ed_email_' . substr(hash('sha256', $tenantId . '|' . strtolower(trim($email))), 0, 40);
    }

    private static function releaseEmailIdentityLock(string $lockName): void
    {
        try {
            Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
        } catch (\Throwable) {
            // 当前连接关闭时 MySQL 会自动释放命名锁。
        }
    }

    private static function releaseEmailIdentityLocks(array $lockNames): void
    {
        foreach (array_reverse($lockNames) as $lockName) {
            self::releaseEmailIdentityLock((string)$lockName);
        }
    }

    private static function sessionPayload($user, array $session): array
    {
        $rawAvatar = is_object($user) && method_exists($user, 'getData')
            ? (string)$user->getData('avatar')
            : (string)($user['avatar'] ?? '');
        $avatar = self::ensureLocalAvatarPublicFile($rawAvatar, false);
        return [
            'nickname' => (string)($user['nickname'] ?? $session['nickname'] ?? ''),
            'account' => (string)($user['account'] ?? ''),
            'mobile' => (string)($user['mobile'] ?? ''),
            'email' => (string)($user['email'] ?? ''),
            'sn' => (string)($user['sn'] ?? $session['sn'] ?? ''),
            'avatar' => FileService::getFileUrl($avatar),
            'token' => (string)($session['token'] ?? ''),
        ];
    }

    private static function ensureLocalAvatarPublicFile(string $avatar, bool $required): string
    {
        $avatar = ltrim(str_replace('\\', '/', trim($avatar)), '/');
        if ($avatar === '' || preg_match('#^https?://#i', $avatar)) {
            return $avatar;
        }
        if (str_contains($avatar, "\0")
            || str_contains($avatar, '..')
            || !preg_match('#^[A-Za-z0-9_./-]+\.(?:jpg|jpeg|png|gif|webp)$#i', $avatar)) {
            if ($required) {
                throw new \RuntimeException('头像文件地址无效，请重新上传');
            }
            return '';
        }

        $storage = StorageConfigService::getUploadConfig();
        if ((string)($storage['default'] ?? 'local') !== 'local') {
            return $avatar;
        }

        $relativePath = str_replace('/', DIRECTORY_SEPARATOR, $avatar);
        $publicRoot = realpath((string)public_path());
        $publicFile = $publicRoot === false
            ? false
            : realpath(rtrim($publicRoot, '/\\') . DIRECTORY_SEPARATOR . $relativePath);
        $prefix = $publicRoot === false ? '' : rtrim(str_replace('\\', '/', $publicRoot), '/') . '/';
        $normalizedFile = $publicFile === false ? '' : str_replace('\\', '/', $publicFile);
        if ($publicFile === false
            || !str_starts_with(strtolower($normalizedFile), strtolower($prefix))
            || !is_file($publicFile)
            || !is_readable($publicFile)) {
            if ($required) {
                throw new \RuntimeException('头像文件保存失败，请重新上传');
            }
            return '';
        }

        $size = filesize($publicFile);
        $info = @getimagesize($publicFile);
        $mime = strtolower((string)($info['mime'] ?? ''));
        $width = intval($info[0] ?? 0);
        $height = intval($info[1] ?? 0);
        if ($size === false
            || $size <= 0
            || $size > 5 * 1024 * 1024
            || !$info
            || !in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
            || $width < 1
            || $height < 1
            || $width > 8192
            || $height > 8192
            || $width > intdiv(16_000_000, $height)) {
            if ($required) {
                throw new \RuntimeException('头像文件不是受支持的安全图片，请重新上传');
            }
            return '';
        }
        return $avatar;
    }

    private static function clearSessionCaches(int $tenantId, int $userId): void
    {
        $sessions = (new UserSession())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->field('token')
            ->select()
            ->toArray();
        $cache = new UserTokenCache();
        foreach ($sessions as $session) {
            $token = trim((string)($session['token'] ?? ''));
            if ($token !== '') {
                $cache->deleteUserInfo($token);
            }
        }
    }

    private static function revokeSessions(int $tenantId, int $userId): void
    {
        $sessions = (new UserSession())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->field('token')
            ->select()
            ->toArray();
        $cache = new UserTokenCache();
        foreach ($sessions as $session) {
            $token = trim((string)($session['token'] ?? ''));
            if ($token !== '') {
                $cache->deleteUserInfo($token);
            }
        }
        (new UserSession())->withoutGlobalScope(['tenantId'])
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->delete();
    }

    private static function createUserSn(): int
    {
        do {
            $sn = mt_rand(10000000, 99999999);
        } while (Db::name('user')->where('sn', $sn)->find());
        return $sn;
    }
}
