<?php
declare(strict_types=1);

namespace app\common\logic {
    abstract class BaseLogic
    {
        protected static string $error = '';
        protected static function setError(string $error): void { self::$error = $error; }
    }
}

namespace {
    use app\tenantapi\listener\OperationLog as TenantOperationLog;
    use app\tenantapi\logic\app\ecom_design\EmailConfigLogic;

    $serverRoot = dirname(__DIR__, 2);
    $projectRoot = dirname($serverRoot);
    require_once $serverRoot . '/app/tenantapi/logic/app/ecom_design/EmailConfigLogic.php';
    require_once $serverRoot . '/app/tenantapi/listener/OperationLog.php';

    $logic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/EmailConfigLogic.php') ?: '';
    $controller = file_get_contents($serverRoot . '/app/tenantapi/controller/app/ecom_design/EmailConfigController.php') ?: '';
    $validate = file_get_contents($serverRoot . '/app/tenantapi/validate/app/ecom_design/EmailConfigValidate.php') ?: '';
    $listener = file_get_contents($serverRoot . '/app/tenantapi/listener/OperationLog.php') ?: '';
    $api = file_get_contents($projectRoot . '/tenant/ecom_design/api/ecom_design.ts') ?: '';
    $view = file_get_contents($projectRoot . '/tenant/ecom_design/views/email-config/index.vue') ?: '';

    $masked = EmailConfigLogic::maskForResponse([
        'host' => 'smtp.example.com',
        'username' => 'mailer@example.com',
        'password' => 'real-smtp-password',
    ]);
    assertSame('********', $masked['password'] ?? null, '邮箱配置详情未固定掩码 SMTP 密码');
    assertSame(1, $masked['has_password'] ?? null, '邮箱配置详情缺少 has_password');

    $identityMethod = new \ReflectionMethod(EmailConfigLogic::class, 'connectionIdentity');
    $identityMethod->setAccessible(true);
    $passwordMethod = new \ReflectionMethod(EmailConfigLogic::class, 'passwordForSave');
    $passwordMethod->setAccessible(true);
    $current = [
        'host' => 'smtp.example.com',
        'port' => 465,
        'encryption' => 'ssl',
        'username' => 'mailer@example.com',
        'password' => 'saved-smtp-password',
    ];
    $sameIdentity = $identityMethod->invoke(null, $current);
    assertSame(
        'saved-smtp-password',
        $passwordMethod->invoke(null, ['password' => '********'], $current, $sameIdentity),
        '连接身份未变化时掩码保存未保留原密码'
    );
    assertSame(
        'saved-smtp-password',
        $passwordMethod->invoke(null, [], $current, $sameIdentity),
        '连接身份未变化时省略密码未保留原值'
    );

    $changedIdentity = $identityMethod->invoke(null, array_merge($current, ['host' => 'attacker.example.com']));
    $rejected = false;
    try {
        $passwordMethod->invoke(null, ['password' => '********'], $current, $changedIdentity);
    } catch (\RuntimeException $e) {
        $rejected = str_contains($e->getMessage(), '重新输入密码');
    }
    assertTrue($rejected, 'SMTP 主机变化后仍允许盲目继承旧密码');
    assertSame(
        'new-explicit-password',
        $passwordMethod->invoke(null, ['password' => 'new-explicit-password'], $current, $changedIdentity),
        'SMTP 主机变化后显式新密码被错误拒绝'
    );

    foreach ([
        'maskForResponse(self::savedConfig())',
        "Str::camel('app.ecom_design.email_config/view_secret')",
        'assertTenantContext',
        'assertSecretRevealRateLimit',
        'SELECT GET_LOCK(?, 2)',
        'auditSecretReveal',
        "'secret_logged' => false",
        'withConfigLock',
        "in_array(\$identity['encryption'], ['ssl', 'tls'], true)",
    ] as $needle) {
        assertContains($needle, $logic, 'SMTP 凭据逻辑缺少脱敏、独立鉴权、租户绑定、并发锁、限频、审计或 TLS 白名单');
    }
    foreach (['public function viewSecret()', 'EmailConfigLogic::viewSecret()'] as $needle) {
        assertContains($needle, $controller, 'SMTP 独立 reveal 控制器缺失');
    }
    assertContains("'encryption' => 'require|in:ssl,tls'", $validate, 'SMTP 校验仍允许明文连接');
    assertFalse(str_contains($validate, 'in:none'), 'SMTP 校验仍登记 none 加密方式');
    assertFalse(str_contains($view, 'value="none"'), 'SMTP UI 仍提供不加密选项');

    $sanitizeResponse = new \ReflectionMethod(TenantOperationLog::class, 'sanitizeResponseContent');
    $sanitizeResponse->setAccessible(true);
    $logged = (string)$sanitizeResponse->invoke(null, json_encode([
        'data' => [
            'smtp_password' => 'smtp-log-secret',
            'privateKey' => 'private-key-secret',
            'signed_url' => 'http://provider.example/task?customer_value=opaque-secret&subscription-key=subscription-secret&visible=',
        ],
    ]));
    foreach (['smtp-log-secret', 'private-key-secret', 'opaque-secret', 'subscription-secret'] as $secret) {
        assertFalse(str_contains($logged, $secret), '操作日志仍记录 SMTP/嵌套/query 明文：' . $secret);
    }
    assertContains('http://provider.example/task?', $logged, '日志脱敏错误删除 HTTP 地址');
    assertContains('customer_value=******', $logged, '日志未掩码任意 query 值');
    foreach (['password|passwd|passphrase|private_?key|signing_?key', 'sanitizeUrlQuery', 'sanitizeQueryPairs'] as $needle) {
        assertContains($needle, $listener, 'OperationLog 缺少 SMTP/嵌套/query 递归脱敏');
    }

    foreach (['permissions.json', 'menus.json'] as $configFile) {
        $source = file_get_contents($projectRoot . '/app/ecom_design/config/' . $configFile) ?: '';
        assertContains('app.ecom_design.email_config/view_secret', $source, $configFile . ' 未登记 SMTP 独立凭据权限');
    }
    foreach (['menu.sql', 'install.sql', 'update.sql'] as $sqlFile) {
        $sql = file_get_contents($projectRoot . '/app/ecom_design/database/' . $sqlFile) ?: '';
        assertContains('app.ecom_design.email_config/view_secret', $sql, $sqlFile . ' 未登记 SMTP 独立凭据权限');
        if ($sqlFile !== 'menu.sql') {
            $section = migrationSection($sql);
            assertNoSensitiveCredentialRoleGrant($section, $sqlFile . ' 错误自动授予 SMTP/AI 凭据权限');
        }
    }

    foreach (['emailConfigViewSecret', '.email_config/view_secret'] as $needle) {
        assertContains($needle, $api, '租户 API 未声明 SMTP reveal 请求');
    }
    foreach ([
        "'app.ecom_design.email_config/save'",
        "'app.ecom_design.email_config/view_secret'",
        'v-perms="[\'app.ecom_design.email_config/save\', \'app.ecom_design.email_config/view_secret\']"',
        'await emailConfigViewSecret()',
        "if (isCredentialMask(payload.password)) delete payload.password",
        'passwordRevealed',
    ] as $needle) {
        assertContains($needle, $view, 'SMTP UI 未按 save+view_secret 显式 reveal 或未避免掩码回写');
    }

    echo 'Email configuration credential contracts passed: masked detail, target-bound save, TLS-only SMTP, explicit reveal, rate limit and redacted audit', PHP_EOL;

    function migrationSection(string $sql): string
    {
        $marker = '-- 敏感凭据查看必须独立显式授权；升级默认不授予任何存量角色。';
        $position = strrpos($sql, $marker);
        if ($position === false) throw new \RuntimeException('凭据权限迁移段缺失');
        return substr($sql, $position);
    }

    function assertNoSensitiveCredentialRoleGrant(string $sql, string $message): void
    {
        preg_match_all(
            '/INSERT\s+(?:IGNORE\s+)?INTO\s+`__PREFIX__tenant_system_role_menu`[\s\S]*?;/i',
            $sql,
            $matches
        );
        foreach ($matches[0] ?? [] as $statement) {
            assertFalse(
                str_contains($statement, 'app.ecom_design.ai_interface/view_credential')
                    || str_contains($statement, 'app.ecom_design.email_config/view_secret'),
                $message
            );
        }
    }

    function assertContains(string $needle, string $haystack, string $message): void
    {
        if (!str_contains($haystack, $needle)) throw new \RuntimeException($message . ': ' . $needle);
    }

    function assertSame($expected, $actual, string $message): void
    {
        if ($expected !== $actual) throw new \RuntimeException($message . ' actual=' . var_export($actual, true));
    }

    function assertTrue(bool $value, string $message): void
    {
        if (!$value) throw new \RuntimeException($message);
    }

    function assertFalse(bool $value, string $message): void
    {
        if ($value) throw new \RuntimeException($message);
    }
}
