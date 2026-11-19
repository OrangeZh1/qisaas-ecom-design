<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AuthLogic;
use app\common\enum\FileEnum;
use app\common\service\FileService;
use app\common\service\StorageConfigService;
use app\common\service\storage\Driver as StorageDriver;
use app\ecom_design\service\SourceAssetGuard;
use think\facade\Cache;
use think\facade\Db;
use app\ecom_design\service\AuthCaptchaService;

class AuthController extends BaseEcomDesignController
{
    private const MAX_AVATAR_DIMENSION = 8192;
    private const MAX_AVATAR_PIXELS = 16_000_000;

    public array $notNeedLogin = ['login', 'register', 'captcha', 'sendEmailCode', 'sendSmsCode', 'resetPassword'];

    public function captcha()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        try {
            $scene = trim((string)$this->request->get('scene/s', 'login'));
            AuthCaptchaService::assertScene($scene);
            if (!$this->consumeAuthAttempt($this->authGlobalIpRateKey('captcha'), 60)
                || !$this->consumeAuthAttempt($this->authRateKey('captcha', $scene), 30)) {
                throw new \RuntimeException('验证码刷新过于频繁，请稍后再试');
            }
            return $this->data(AuthCaptchaService::create(intval($this->request->tenantId ?? 0), $scene));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function login()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $params = $this->request->post();
        $identity = strtolower(trim((string)($params['identity'] ?? '')));
        $rateKey = $this->authRateKey('login', $identity);
        $identityRateKey = $this->authIdentityRateKey('login', $identity);
        if (!$this->consumeAuthAttempt($this->authGlobalIpRateKey('login'), 50)
            || !$this->consumeAuthAttempt($identityRateKey, 15)
            || !$this->consumeAuthAttempt($rateKey, 10)) {
            return $this->fail('登录尝试过于频繁，请10分钟后再试');
        }
        $result = AuthLogic::login($params);
        if (false !== $result) {
            Cache::delete($rateKey);
            Cache::delete($identityRateKey);
        }
        return false === $result ? $this->fail(AuthLogic::getError()) : $this->data($result);
    }

    public function register()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $params = $this->request->post();
        $identity = '';
        foreach (['account', 'email', 'mobile'] as $field) {
            $candidate = strtolower(trim((string)($params[$field] ?? '')));
            if ($candidate !== '') {
                $identity = $candidate;
                break;
            }
        }
        $rateKey = $this->authRateKey('register', $identity);
        $identityRateKey = $this->authIdentityRateKey('register', $identity);
        if (!$this->consumeAuthAttempt($this->authGlobalIpRateKey('register'), 20)
            || !$this->consumeAuthAttempt($identityRateKey, 8)
            || !$this->consumeAuthAttempt($rateKey, 5)) {
            return $this->fail('注册尝试过于频繁，请10分钟后再试');
        }
        $result = AuthLogic::register($params);
        if (false !== $result) {
            Cache::delete($rateKey);
            Cache::delete($identityRateKey);
        }
        return false === $result ? $this->fail(AuthLogic::getError()) : $this->data($result);
    }

    public function sendEmailCode()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $params = $this->request->post();
        $email = strtolower(trim((string)($params['email'] ?? '')));
        $scene = trim((string)($params['scene'] ?? ''));
        if (!in_array($scene, ['register', 'reset_password'], true)) {
            return $this->fail('邮箱验证码场景无效');
        }
        if (!$this->consumeAuthAttempt($this->authGlobalIpRateKey('email-code'), 30)
            || !$this->consumeAuthAttempt($this->authTenantRateKey('email-code'), 100)) {
            return $this->fail('验证码发送请求过多，请10分钟后再试');
        }
        if (!$this->consumeAuthAttempt($this->authIdentityRateKey('email-code-' . $scene, $email), 5)) {
            return $this->fail('验证码发送过于频繁，请10分钟后再试');
        }
        $result = AuthLogic::sendEmailCode($params);
        if (false === $result) {
            return $this->fail(AuthLogic::getError());
        }
        return $this->success('如果该邮箱符合当前操作条件，验证码将发送至邮箱');
    }

    public function sendSmsCode()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $params = $this->request->post();
        $mobile = trim((string)($params['mobile'] ?? ''));
        $scene = strtolower(trim((string)($params['scene'] ?? 'reset_password')));
        if (!in_array($scene, ['register', 'reset_password'], true)) {
            return $this->fail('短信验证码场景无效');
        }
        if (!$this->consumeAuthAttempt($this->authGlobalIpRateKey('sms-code'), 30)
            || !$this->consumeAuthAttempt($this->authTenantRateKey('sms-code'), 100)) {
            return $this->fail('验证码发送请求过多，请10分钟后再试');
        }
        if (!$this->consumeAuthAttempt($this->authIdentityRateKey('sms-code-' . $scene, $mobile), 5)) {
            return $this->fail('验证码发送过于频繁，请10分钟后再试');
        }
        $result = AuthLogic::sendSmsCode($params);
        if (false === $result) {
            return $this->fail(AuthLogic::getError());
        }
        return $this->success('如果该手机号符合当前操作条件，验证码将发送至手机');
    }

    public function resetPassword()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $params = $this->request->post();
        $channel = strtolower(trim((string)($params['channel'] ?? 'email')));
        if (!in_array($channel, ['email', 'sms'], true)) {
            return $this->fail('找回密码验证方式无效');
        }
        $identity = $channel === 'sms'
            ? trim((string)($params['mobile'] ?? ''))
            : strtolower(trim((string)($params['email'] ?? '')));
        $rateKey = $this->authRateKey('reset-password-' . $channel, $identity);
        $identityRateKey = $this->authIdentityRateKey('reset-password-' . $channel, $identity);
        if (!$this->consumeAuthAttempt($this->authGlobalIpRateKey('reset-password'), 20)
            || !$this->consumeAuthAttempt($identityRateKey, 8)
            || !$this->consumeAuthAttempt($rateKey, 5)) {
            return $this->fail('密码重置尝试过于频繁，请10分钟后再试');
        }
        $result = AuthLogic::resetPassword($params);
        if (false === $result) {
            return $this->fail(AuthLogic::getError());
        }
        Cache::delete($rateKey);
        Cache::delete($identityRateKey);
        return $this->success('密码已重置，请使用新密码登录');
    }

    public function changePassword()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $rateKey = $this->authRateKey('change-password', (string)$this->userId);
        if (!$this->consumeAuthAttempt($rateKey, 5)) {
            return $this->fail('密码修改尝试过于频繁，请10分钟后再试');
        }
        $result = AuthLogic::changePassword($this->request->post(), $this->userInfo);
        if (false === $result) {
            return $this->fail(AuthLogic::getError());
        }
        Cache::delete($rateKey);
        return $this->data($result);
    }

    public function logout()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $result = AuthLogic::logout($this->userInfo);
        return false === $result
            ? $this->fail(AuthLogic::getError())
            : $this->success('已安全退出登录');
    }

    public function profile()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $result = AuthLogic::profile($this->userInfo);
        return false === $result ? $this->fail(AuthLogic::getError()) : $this->data($result);
    }

    public function updateProfile()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $params = $this->request->post();
        $requestedEmail = strtolower(trim((string)($params['email'] ?? '')));
        $currentEmail = strtolower(trim((string)($this->userInfo['email'] ?? '')));
        if ($requestedEmail !== '' && $requestedEmail !== $currentEmail) {
            if (!$this->consumeAuthAttempt($this->authUserRateKey('profile-email-update'), 5)
                || !$this->consumeAuthAttempt($this->authRateKey('profile-email-update-ip', $requestedEmail), 10)) {
                return $this->fail('敏感资料验证失败次数过多，请10分钟后再试');
            }
        }
        $result = AuthLogic::updateProfile($params, $this->userInfo);
        return false === $result ? $this->fail(AuthLogic::getError()) : $this->data($result);
    }

    public function sendProfileEmailCode()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        $params = $this->request->post();
        $email = strtolower(trim((string)($params['email'] ?? '')));
        if (!$this->consumeAuthAttempt($this->authUserRateKey('profile-email-code-global'), 20)) {
            return $this->fail('验证码发送请求过多，请10分钟后再试');
        }
        $rateKey = $this->authIdentityRateKey('profile-email-code', (string)$this->userId . '|' . $email);
        if (!$this->consumeAuthAttempt($rateKey, 5)) {
            return $this->fail('验证码发送过于频繁，请10分钟后再试');
        }
        $result = AuthLogic::sendProfileEmailCode($params, $this->userInfo);
        return false === $result
            ? $this->fail(AuthLogic::getError())
            : $this->success('验证码已发送至新邮箱');
    }

    public function uploadAvatar()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }

        try {
            $file = $this->request->file('file');
            if (!$file) {
                throw new \Exception('请选择头像图片');
            }
            $size = intval($file->getSize());
            if ($size <= 0 || $size > 5 * 1024 * 1024) {
                throw new \Exception('头像图片不能超过5MB');
            }
            $path = $file->getPathname();
            $imageInfo = $path ? @getimagesize($path) : false;
            $mime = strtolower((string)($imageInfo['mime'] ?? ''));
            $extensions = [
                'image/jpeg' => ['jpg', 'jpeg'],
                'image/png' => ['png'],
                'image/gif' => ['gif'],
                'image/webp' => ['webp'],
            ];
            $extension = strtolower((string)$file->extension());
            if (!$imageInfo || !isset($extensions[$mime]) || !in_array($extension, $extensions[$mime], true)) {
                throw new \Exception('头像只支持JPG、PNG、GIF或WebP图片');
            }
            $width = intval($imageInfo[0] ?? 0);
            $height = intval($imageInfo[1] ?? 0);
            if ($width < 1
                || $height < 1
                || $width > self::MAX_AVATAR_DIMENSION
                || $height > self::MAX_AVATAR_DIMENSION
                || $width > intdiv(self::MAX_AVATAR_PIXELS, $height)) {
                throw new \Exception('头像图片尺寸超过安全上限');
            }

            $tenantId = intval($this->request->tenantId ?? $this->request->tenant_id ?? 0);
            $userId = intval($this->userId);
            $uploadGuard = SourceAssetGuard::acquireAvatarUploadGuard($tenantId, $userId, $size);
            $driver = null;
            $uploadedUri = '';
            $storageCommitted = false;
            try {
                $driver = new StorageDriver(StorageConfigService::getUploadConfig());
                // 受控临时文件已完成真实 MIME/尺寸校验；内部上传模式让本地驱动直接写入 public，
                // 不再依赖稍后从项目根目录搬运文件的危险兼容逻辑。
                $driver->setUploadFileByReal($path, bin2hex(random_bytes(16)) . '.' . $extension);
                $saveDir = StorageConfigService::formatTenantUploadDir('uploads/ecom_design/avatars') . '/' . date('Ymd');
                if (!$driver->upload($saveDir)) {
                    throw new \RuntimeException($driver->getError() ?: '头像上传失败');
                }
                $storageCommitted = true;
                $fileName = str_replace('\\', '/', (string)$driver->getFileName());
                if ($fileName === '') throw new \RuntimeException('头像存储文件名无效');
                $uploadedUri = trim($saveDir, '/') . '/' . ltrim($fileName, '/');
                $originalName = trim((string)preg_replace(
                    '/[\x00-\x1F\x7F]+/',
                    '',
                    basename(str_replace('\\', '/', (string)$file->getOriginalName()))
                ));
                if ($originalName === '') $originalName = basename($uploadedUri);
                $storedName = mb_substr($originalName, 0, 128);
                try {
                    $fileId = Db::name('tenant_file')->insertGetId([
                        'tenant_id' => $tenantId,
                        'cid' => 0,
                        'source_id' => $userId,
                        'source' => FileEnum::SOURCE_USER,
                        'type' => FileEnum::IMAGE_TYPE,
                        'name' => $storedName,
                        'uri' => $uploadedUri,
                        'create_time' => time(),
                        'update_time' => time(),
                        'delete_time' => null,
                    ]);
                    if (intval($fileId) <= 0) throw new \RuntimeException('头像记录保存失败');
                } catch (\Throwable $e) {
                    try {
                        if ($driver->delete($uploadedUri)) {
                            $uploadedUri = '';
                            $storageCommitted = false;
                        }
                    } catch (\Throwable) {
                        // 无法确认云端对象已回收时保留预算，避免绕过日存储上限。
                    }
                    throw $e;
                }
                $result = [
                    'id' => intval($fileId),
                    'cid' => 0,
                    'type' => FileEnum::IMAGE_TYPE,
                    'name' => $storedName,
                    'uri' => FileService::getFileUrl($uploadedUri),
                    'url' => $uploadedUri,
                ];
            } catch (\Throwable $e) {
                if (!$storageCommitted) {
                    SourceAssetGuard::rollbackAvatarUploadBudget($tenantId, $userId, $size);
                }
                throw $e;
            } finally {
                SourceAssetGuard::releaseAvatarUploadGuard($uploadGuard);
            }
            return $this->success('上传成功', $result);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    private function authRateKey(string $action, string $identity): string
    {
        $tenantId = intval($this->request->tenantId ?? 0);
        return 'ecom_design:auth:' . $action . ':' . hash('sha256', $tenantId . '|' . $this->request->ip() . '|' . $identity);
    }

    private function authGlobalIpRateKey(string $action): string
    {
        return 'ecom_design:auth-ip:' . $action . ':' . hash('sha256', (string)$this->request->ip());
    }

    private function authTenantRateKey(string $action): string
    {
        $tenantId = intval($this->request->tenantId ?? $this->request->tenant_id ?? 0);
        return 'ecom_design:auth-tenant:' . $action . ':' . hash('sha256', (string)$tenantId);
    }

    /**
     * 不包含 IP，防止攻击者轮换出口地址持续猜测同一租户账号或消耗同一邮箱。
     */
    private function authIdentityRateKey(string $action, string $identity): string
    {
        $tenantId = intval($this->request->tenantId ?? $this->request->tenant_id ?? 0);
        return 'ecom_design:auth-identity:' . $action . ':' . hash('sha256', $tenantId . '|' . strtolower(trim($identity)));
    }

    private function authUserRateKey(string $action): string
    {
        $tenantId = intval($this->request->tenantId ?? 0);
        return 'ecom_design:auth-user:' . $action . ':' . hash('sha256', $tenantId . '|' . intval($this->userId));
    }

    private function consumeAuthAttempt(string $key, int $limit): bool
    {
        $lockName = 'ed_auth_rate_' . substr(hash('sha256', $key), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 1) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) return false;
        try {
            if (!Cache::has($key)) Cache::set($key, 0, 600);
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
