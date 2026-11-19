<?php
namespace app\ecom_design\service;

use app\common\enum\notice\NoticeEnum;
use app\common\service\ConfigService;
use app\common\service\sms\SmsDriver;
use think\facade\Db;

class PasswordRecoveryService
{
    private const CONFIG_TYPE = 'login';
    private const CONFIG_NAME = 'password_recovery_enabled';

    public static function isAllowedByAdmin(): bool
    {
        return intval(ConfigService::get(self::CONFIG_TYPE, self::CONFIG_NAME, 0)) === 1;
    }

    /** Whether the tenant has a usable email recovery channel, independent of the master switch. */
    public static function emailChannelReady(): bool
    {
        try {
            $emailAuthEnabled = intval(ConfigService::get(
                'login',
                'email_auth',
                config('project.login.email_auth', 1)
            )) === 1;
            return $emailAuthEnabled && AuthEmailService::isEnabled();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Read-only readiness probe. It deliberately does not call
     * ensureTenantSmsScenes(), so a public config request cannot mutate data.
     */
    public static function smsChannelReady(?int $tenantId = null): bool
    {
        try {
            $tenantId = $tenantId ?? self::currentTenantId();
            if ($tenantId <= 0
                || !class_exists(NoticeEnum::class)
                || !class_exists(SmsDriver::class)) {
                return false;
            }

            $driver = new SmsDriver();
            if ($driver->getError() !== null) {
                return false;
            }

            $row = Db::name('tenant_notice_setting')
                ->where([
                    'tenant_id' => $tenantId,
                    'scene_id' => NoticeEnum::FIND_LOGIN_PASSWORD_CAPTCHA,
                ])
                ->field('sms_notice')
                ->find();
            $smsNotice = json_decode((string)($row['sms_notice'] ?? ''), true);
            return is_array($smsNotice)
                && intval($smsNotice['status'] ?? 0) === 1
                && trim((string)($smsNotice['template_id'] ?? '')) !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function emailRecoveryEnabled(): bool
    {
        return self::isAllowedByAdmin() && self::emailChannelReady();
    }

    public static function smsRecoveryEnabled(?int $tenantId = null): bool
    {
        return self::isAllowedByAdmin() && self::smsChannelReady($tenantId);
    }

    public static function capabilities(?int $tenantId = null): array
    {
        $allowed = self::isAllowedByAdmin();
        $emailEnabled = $allowed && self::emailChannelReady();
        $smsEnabled = $allowed && self::smsChannelReady($tenantId);
        return [
            'password_recovery_enabled' => $emailEnabled || $smsEnabled,
            'password_recovery_email_enabled' => $emailEnabled,
            'password_recovery_sms_enabled' => $smsEnabled,
        ];
    }

    public static function assertEmailRecoveryEnabled(): void
    {
        if (!self::isAllowedByAdmin()) {
            throw new \RuntimeException('找回密码功能已关闭');
        }
        if (!self::emailChannelReady()) {
            throw new \RuntimeException('邮箱找回密码通道未配置，请联系管理员');
        }
    }

    public static function assertSmsRecoveryEnabled(?int $tenantId = null): void
    {
        if (!self::isAllowedByAdmin()) {
            throw new \RuntimeException('找回密码功能已关闭');
        }
        if (!self::smsChannelReady($tenantId)) {
            throw new \RuntimeException('短信找回密码通道未配置，请联系管理员');
        }
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }
}
