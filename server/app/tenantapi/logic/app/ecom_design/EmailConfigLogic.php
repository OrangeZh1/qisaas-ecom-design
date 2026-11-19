<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\cache\TenantAdminAuthCache;
use app\common\logic\BaseLogic;
use app\common\model\OperationLog;
use app\common\service\ConfigService;
use app\ecom_design\service\PasswordRecoveryService;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use think\helper\Str;

class EmailConfigLogic extends BaseLogic
{
    private const CONFIG_NAME = 'ecom_design_email';
    public const CREDENTIAL_MASK = '********';

    private const DEFAULTS = [
        'enabled' => 0,
        'host' => '',
        'port' => 465,
        'encryption' => 'ssl',
        'username' => '',
        'password' => '',
        'from_address' => '',
        'from_name' => 'AI电商设计',
    ];

    public static function detail(): array
    {
        $tenantId = self::assertTenantContext();
        $config = self::maskForResponse(self::savedConfig());
        $config['password_recovery_enabled'] = PasswordRecoveryService::isAllowedByAdmin() ? 1 : 0;
        $config['email_recovery_ready'] = PasswordRecoveryService::emailChannelReady() ? 1 : 0;
        $config['sms_recovery_ready'] = PasswordRecoveryService::smsChannelReady($tenantId) ? 1 : 0;
        return $config;
    }

    public static function maskForResponse(array $config): array
    {
        $config = array_merge(self::DEFAULTS, $config);
        $hasPassword = (string)($config['password'] ?? '') !== '';
        $config['has_password'] = $hasPassword ? 1 : 0;
        $config['password'] = $hasPassword ? self::CREDENTIAL_MASK : '';
        return $config;
    }

    public static function save(array $params): bool
    {
        try {
            $tenantId = self::assertTenantContext();
            return self::withConfigLock($tenantId, function () use ($params): bool {
                $current = self::savedConfig();
                $identity = self::connectionIdentity($params);
                $password = self::passwordForSave($params, $current, $identity);
                if (!in_array($identity['encryption'], ['ssl', 'tls'], true)) {
                    throw new RuntimeException('SMTP 必须启用 SSL 或 STARTTLS 加密');
                }
                $config = [
                    'enabled' => intval($params['enabled'] ?? 0),
                    'host' => $identity['host'],
                    'port' => $identity['port'],
                    'encryption' => $identity['encryption'],
                    'username' => $identity['username'],
                    'password' => $password,
                    'from_address' => strtolower(trim((string)($params['from_address'] ?? ''))),
                    'from_name' => trim((string)($params['from_name'] ?? '')),
                ];

                if ($config['enabled'] === 1) {
                    if ($config['host'] === '') {
                        throw new RuntimeException('启用邮件服务时必须填写 SMTP 服务器');
                    }
                    if ($config['username'] === '') {
                        throw new RuntimeException('启用邮件服务时必须填写 SMTP 账号');
                    }
                    if ($config['password'] === '') {
                        throw new RuntimeException('启用邮件服务时必须填写 SMTP 密码或授权码');
                    }
                    if (!filter_var($config['from_address'], FILTER_VALIDATE_EMAIL)) {
                        throw new RuntimeException('请填写有效的发件邮箱');
                    }
                }

                Db::transaction(function () use ($config, $params) {
                    ConfigService::set('secret', self::CONFIG_NAME, $config);
                    ConfigService::set(
                        'login',
                        'password_recovery_enabled',
                        intval($params['password_recovery_enabled'] ?? 0)
                    );
                });
                return true;
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /** Explicit, permission-gated SMTP password reveal for the current tenant. */
    public static function viewSecret(): array
    {
        $tenantId = self::assertTenantContext();
        $admin = self::assertCanViewSecret();
        self::assertSecretRevealRateLimit($tenantId, intval($admin['admin_id'] ?? 0));
        $config = self::savedConfig();
        self::auditSecretReveal($tenantId, $admin);
        $password = (string)($config['password'] ?? '');
        return [
            'password' => $password,
            'has_password' => $password !== '' ? 1 : 0,
        ];
    }

    private static function savedConfig(): array
    {
        $saved = ConfigService::get('secret', self::CONFIG_NAME, []);
        return array_merge(self::DEFAULTS, is_array($saved) ? $saved : []);
    }

    private static function connectionIdentity(array $config): array
    {
        return [
            'host' => strtolower(trim((string)($config['host'] ?? ''))),
            'port' => intval($config['port'] ?? 465),
            'encryption' => strtolower(trim((string)($config['encryption'] ?? 'ssl'))),
            'username' => trim((string)($config['username'] ?? '')),
        ];
    }

    /**
     * A masked/missing password may only preserve the stored secret while the
     * complete SMTP connection identity is unchanged. This prevents a save-only
     * administrator from forwarding the old password to an attacker SMTP host.
     */
    private static function passwordForSave(array $params, array $current, array $identity): string
    {
        $hasIncoming = array_key_exists('password', $params);
        $incoming = $hasIncoming ? (string)$params['password'] : '';
        $maskedOrMissing = !$hasIncoming || self::isMaskedValue($incoming);
        $currentPassword = (string)($current['password'] ?? '');
        $identityChanged = self::connectionIdentity($current) !== $identity;

        if ($maskedOrMissing) {
            if ($identityChanged && $currentPassword !== '') {
                throw new RuntimeException('SMTP 连接信息已变更，请重新输入密码或授权码后保存');
            }
            return $currentPassword;
        }
        return $incoming;
    }

    private static function isMaskedValue($value): bool
    {
        $value = trim((string)$value);
        return $value === self::CREDENTIAL_MASK
            || preg_match('/^[*•●]{3,}$/u', $value) === 1;
    }

    private static function assertTenantContext(): int
    {
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        if ($tenantId <= 0) {
            throw new RuntimeException('邮箱配置缺少有效租户');
        }
        return $tenantId;
    }

    private static function assertCanViewSecret(): array
    {
        $admin = (array)(request()->adminInfo ?? []);
        if (intval($admin['root'] ?? 0) === 1) {
            return $admin;
        }
        $adminId = intval($admin['admin_id'] ?? 0);
        if ($adminId <= 0) {
            throw new RuntimeException('权限不足，无法查看 SMTP 密码');
        }
        $required = strtolower(Str::camel('app.ecom_design.email_config/view_secret'));
        $uris = (new TenantAdminAuthCache($adminId))->getAdminUri() ?? [];
        foreach ((array)$uris as $uri) {
            if (strtolower(Str::camel((string)$uri)) === $required) {
                return $admin;
            }
        }
        throw new RuntimeException('权限不足，无法查看 SMTP 密码');
    }

    private static function assertSecretRevealRateLimit(int $tenantId, int $adminId): void
    {
        if ($tenantId <= 0 || $adminId <= 0) {
            throw new RuntimeException('SMTP 密码查看身份无效');
        }
        $lockName = 'ed_smtp_secret_' . substr(hash('sha256', (string)$tenantId), 0, 44);
        $rows = Db::query('SELECT GET_LOCK(?, 2) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('SMTP 密码查看请求过于频繁，请稍后再试');
        }
        try {
            $window = intdiv(time(), 60);
            $ipHash = substr(hash('sha256', (string)request()->ip()), 0, 24);
            $limits = [
                ['key' => "ed_smtp_secret:admin:{$tenantId}:{$adminId}:{$window}", 'limit' => 10],
                ['key' => "ed_smtp_secret:ip:{$tenantId}:{$ipHash}:{$window}", 'limit' => 20],
                ['key' => "ed_smtp_secret:tenant:{$tenantId}:{$window}", 'limit' => 100],
            ];
            foreach ($limits as $item) {
                if (intval(Cache::get($item['key'], 0)) >= intval($item['limit'])) {
                    throw new RuntimeException('SMTP 密码查看请求过于频繁，请稍后再试');
                }
            }
            foreach ($limits as $item) {
                Cache::set($item['key'], intval(Cache::get($item['key'], 0)) + 1, 120);
            }
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // The database releases named locks automatically on disconnect.
            }
        }
    }

    private static function withConfigLock(int $tenantId, callable $callback)
    {
        $lockName = 'ed_smtp_config_' . substr(hash('sha256', (string)$tenantId), 0, 44);
        $rows = Db::query('SELECT GET_LOCK(?, 3) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('邮箱配置正在保存，请稍后再试');
        }
        try {
            return $callback();
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // The database releases named locks automatically on disconnect.
            }
        }
    }

    private static function auditSecretReveal(int $tenantId, array $admin): void
    {
        $request = request();
        $log = new OperationLog();
        $log->admin_id = intval($admin['admin_id'] ?? 0);
        $log->admin_name = mb_substr((string)($admin['name'] ?? ''), 0, 16);
        $log->account = mb_substr((string)($admin['account'] ?? ''), 0, 16);
        $log->action = 'SMTP密码查看';
        $log->url = mb_substr((string)$request->url(true), 0, 600);
        $log->type = 'POST';
        $log->params = json_encode([
            'tenant_id' => $tenantId,
            'event' => 'smtp_credential_reveal',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $log->ip = (string)$request->ip();
        $log->result = json_encode(['success' => true, 'secret_logged' => false]);
        if (!$log->save()) {
            throw new RuntimeException('安全审计日志写入失败，已拒绝查看 SMTP 密码');
        }
    }
}
