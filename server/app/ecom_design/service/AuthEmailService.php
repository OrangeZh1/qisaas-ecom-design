<?php
namespace app\ecom_design\service;

use app\common\service\ConfigService;
use think\facade\Cache;
use think\facade\Db;

class AuthEmailService
{
    private const CONFIG_NAME = 'ecom_design_email';
    private const TTL = 300;
    private const MAX_ATTEMPTS = 5;
    private const SEND_COOLDOWN = 60;
    private const TENANT_WINDOW_SECONDS = 600;
    private const TENANT_WINDOW_LIMIT = 120;
    private const TENANT_DAILY_LIMIT = 500;

    private const SCENES = [
        'register' => [
            'title' => '注册验证码',
            'action' => '注册 AI 电商设计账号',
        ],
        'reset_password' => [
            'title' => '找回密码验证码',
            'action' => '重置 AI 电商设计账号密码',
        ],
        'change_email' => [
            'title' => '更换邮箱验证码',
            'action' => '绑定新的 AI 电商设计账号邮箱',
        ],
    ];

    public static function isEnabled(): bool
    {
        $config = self::config();
        return intval($config['enabled'] ?? 0) === 1
            && trim((string)($config['host'] ?? '')) !== ''
            && trim((string)($config['username'] ?? '')) !== ''
            && (string)($config['password'] ?? '') !== ''
            && filter_var($config['from_address'] ?? '', FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function sendCode(int $tenantId, string $email, string $scene): void
    {
        $email = strtolower(trim($email));
        self::assertScene($scene);
        if ($tenantId <= 0 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
            throw new \RuntimeException('请输入有效的邮箱');
        }

        $config = self::config();
        if (!self::isEnabled()) {
            throw new \RuntimeException('邮箱验证码服务未配置，请联系管理员');
        }

        $cooldownKey = self::cooldownKey($tenantId, $scene, $email);
        $lockName = self::lockName('send', $cooldownKey);
        $sendNonce = bin2hex(random_bytes(16));
        if (!self::acquireNamedLock($lockName, 2)) {
            throw new \RuntimeException('验证码发送请求正在处理中，请稍后再试');
        }
        try {
            if (Cache::get($cooldownKey)) {
                throw new \RuntimeException('验证码发送过于频繁，请稍后再试');
            }
            // 先原子占位，避免多个应用节点同时发送；投递失败时再释放占位。
            Cache::set($cooldownKey, $sendNonce, self::SEND_COOLDOWN);
        } finally {
            self::releaseNamedLock($lockName);
        }
        self::reserveTenantSendBudget($tenantId);
        $code = (string)random_int(100000, 999999);
        $sceneConfig = self::SCENES[$scene];
        try {
            self::deliver($config, $email, $sceneConfig['title'], self::message($code, $sceneConfig['action']));
            $record = [
                'hash' => self::hashCode($tenantId, $scene, $email, $code),
                'attempts' => 0,
                'expires_at' => time() + self::TTL,
            ];
            if (!self::finalizeSend($cooldownKey, $lockName, $sendNonce, self::codeKey($tenantId, $scene, $email), $record)) {
                throw new \RuntimeException('已有更新的验证码发送请求，本次验证码已作废');
            }
        } catch (\Throwable $e) {
            self::finalizeSend($cooldownKey, $lockName, $sendNonce, '', null);
            throw $e;
        }
    }

    public static function assertValid(int $tenantId, string $email, string $scene, string $code): void
    {
        $email = strtolower(trim($email));
        $code = trim($code);
        self::assertScene($scene);
        if (!preg_match('/^\d{6}$/', $code)) {
            throw new \RuntimeException('请输入6位邮箱验证码');
        }

        $key = self::codeKey($tenantId, $scene, $email);
        $lockName = self::lockName('verify', $key);
        if (!self::acquireNamedLock($lockName, 2)) {
            throw new \RuntimeException('验证码正在校验，请稍后再试');
        }
        try {
            $record = Cache::get($key);
            if (!is_array($record) || intval($record['expires_at'] ?? 0) < time()) {
                Cache::delete($key);
                throw new \RuntimeException('邮箱验证码已失效，请重新获取');
            }

            $expected = (string)($record['hash'] ?? '');
            if ($expected !== '' && hash_equals($expected, self::hashCode($tenantId, $scene, $email, $code))) {
                Cache::delete($key);
                return;
            }

            $record['attempts'] = intval($record['attempts'] ?? 0) + 1;
            if ($record['attempts'] >= self::MAX_ATTEMPTS) {
                Cache::delete($key);
                throw new \RuntimeException('邮箱验证码错误次数过多，请重新获取');
            }
            Cache::set($key, $record, max(1, intval($record['expires_at']) - time()));
            throw new \RuntimeException('邮箱验证码错误');
        } finally {
            self::releaseNamedLock($lockName);
        }
    }

    private static function config(): array
    {
        $config = ConfigService::get('secret', self::CONFIG_NAME, []);
        return is_array($config) ? $config : [];
    }

    private static function assertScene(string $scene): void
    {
        if (!isset(self::SCENES[$scene])) {
            throw new \RuntimeException('邮箱验证码场景无效');
        }
    }

    private static function codeKey(int $tenantId, string $scene, string $email): string
    {
        return 'ecom_design:email_code:' . $tenantId . ':' . $scene . ':' . hash('sha256', $email);
    }

    private static function cooldownKey(int $tenantId, string $scene, string $email): string
    {
        return 'ecom_design:email_cooldown:' . $tenantId . ':' . $scene . ':' . hash('sha256', $email);
    }

    /**
     * SMTP 是租户级付费/受限资源；每邮箱冷却之外还要限制整个租户的窗口与日投递量。
     */
    private static function reserveTenantSendBudget(int $tenantId): void
    {
        $lockName = self::lockName('tenant-budget', (string)$tenantId);
        if (!self::acquireNamedLock($lockName, 2)) {
            throw new \RuntimeException('邮箱发送资源正在结算，请稍后再试');
        }
        try {
            $windowKey = 'ecom_design:email_tenant_window:' . $tenantId;
            $dailyKey = 'ecom_design:email_tenant_daily:' . $tenantId . ':' . date('Ymd');
            $window = intval(Cache::get($windowKey, 0));
            $daily = intval(Cache::get($dailyKey, 0));
            if ($window >= self::TENANT_WINDOW_LIMIT) {
                throw new \RuntimeException('当前站点验证码发送过于频繁，请10分钟后再试');
            }
            if ($daily >= self::TENANT_DAILY_LIMIT) {
                throw new \RuntimeException('当前站点今日验证码发送额度已用完，请明日再试');
            }
            Cache::set($windowKey, $window + 1, self::TENANT_WINDOW_SECONDS);
            Cache::set($dailyKey, $daily + 1, 172800);
        } finally {
            self::releaseNamedLock($lockName);
        }
    }

    private static function hashCode(int $tenantId, string $scene, string $email, string $code): string
    {
        $secret = (string)config('project.unique_identification', 'qisaas');
        return hash_hmac('sha256', $tenantId . '|' . $scene . '|' . $email . '|' . $code, $secret);
    }

    private static function lockName(string $action, string $key): string
    {
        return 'ed_auth_' . $action . '_' . substr(hash('sha256', $key), 0, 40);
    }

    private static function finalizeSend(
        string $cooldownKey,
        string $lockName,
        string $sendNonce,
        string $codeKey,
        ?array $record
    ): bool {
        if (!self::acquireNamedLock($lockName, 2)) return false;
        try {
            $current = (string)Cache::get($cooldownKey, '');
            if ($record === null) {
                if ($current === $sendNonce) Cache::delete($cooldownKey);
                return true;
            }
            if ($current !== '' && !hash_equals($current, $sendNonce)) return false;
            if ($current === '') Cache::set($cooldownKey, $sendNonce, self::SEND_COOLDOWN);
            Cache::set($codeKey, $record, self::TTL);
            return true;
        } finally {
            self::releaseNamedLock($lockName);
        }
    }

    private static function acquireNamedLock(string $name, int $timeout = 0): bool
    {
        $rows = Db::query('SELECT GET_LOCK(?, ?) AS `acquired`', [substr($name, 0, 64), max(0, $timeout)]);
        return intval($rows[0]['acquired'] ?? 0) === 1;
    }

    private static function releaseNamedLock(string $name): void
    {
        try {
            Db::query('SELECT RELEASE_LOCK(?) AS `released`', [substr($name, 0, 64)]);
        } catch (\Throwable) {
            // 连接关闭时 MySQL 也会自动释放命名锁，释放失败不覆盖原业务错误。
        }
    }

    private static function message(string $code, string $action): string
    {
        return "您好：\n\n您正在{$action}，邮箱验证码为：{$code}\n\n验证码5分钟内有效，请勿向他人泄露。若非本人操作，请忽略本邮件。";
    }

    private static function deliver(array $config, string $recipient, string $subject, string $body): void
    {
        $host = trim((string)($config['host'] ?? ''));
        $port = intval($config['port'] ?? 465);
        $encryption = strtolower(trim((string)($config['encryption'] ?? 'ssl')));
        $username = trim((string)($config['username'] ?? ''));
        $password = (string)($config['password'] ?? '');
        $fromAddress = strtolower(trim((string)($config['from_address'] ?? '')));
        $fromName = self::cleanHeader((string)($config['from_name'] ?? 'AI电商设计'));

        if (!in_array($encryption, ['ssl', 'tls'], true)) {
            throw new \RuntimeException('SMTP 必须启用 SSL 或 STARTTLS 加密');
        }
        if (!filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
            throw new \RuntimeException('SMTP 发件邮箱配置无效');
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);
        $target = OutboundUrlGuard::inspectHost($host, $port, 'SMTP 服务器');
        $socket = false;
        foreach (array_slice($target['addresses'], 0, 4) as $address) {
            $endpointHost = str_contains($address, ':') ? '[' . $address . ']' : $address;
            $endpoint = ($encryption === 'ssl' ? 'ssl://' : 'tcp://') . $endpointHost . ':' . $port;
            $socket = @stream_socket_client($endpoint, $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
            if (is_resource($socket)) break;
        }
        if (!is_resource($socket)) {
            throw new \RuntimeException('无法连接 SMTP 服务器，请检查邮箱配置');
        }

        stream_set_timeout($socket, 10);
        try {
            self::expect($socket, [220], 'SMTP 服务器连接失败');
            self::command($socket, 'EHLO localhost', [250], 'SMTP 服务握手失败');
            if ($encryption === 'tls') {
                self::command($socket, 'STARTTLS', [220], 'SMTP TLS 启用失败');
                if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new \RuntimeException('SMTP TLS 加密连接失败');
                }
                self::command($socket, 'EHLO localhost', [250], 'SMTP TLS 握手失败');
            }

            self::command($socket, 'AUTH LOGIN', [334], 'SMTP 账号认证方式不受支持');
            self::command($socket, base64_encode($username), [334], 'SMTP 账号认证失败');
            self::command($socket, base64_encode($password), [235], 'SMTP 密码或授权码错误');
            self::command($socket, 'MAIL FROM:<' . $fromAddress . '>', [250], 'SMTP 发件人校验失败');
            self::command($socket, 'RCPT TO:<' . $recipient . '>', [250, 251], 'SMTP 收件地址被拒绝');
            self::command($socket, 'DATA', [354], 'SMTP 邮件内容提交失败');

            $encodedName = mb_encode_mimeheader($fromName !== '' ? $fromName : 'AI电商设计', 'UTF-8', 'B', "\r\n");
            $encodedSubject = mb_encode_mimeheader(self::cleanHeader($subject), 'UTF-8', 'B', "\r\n");
            $headers = [
                'Date: ' . date(DATE_RFC2822),
                'From: ' . $encodedName . ' <' . $fromAddress . '>',
                'To: <' . $recipient . '>',
                'Subject: ' . $encodedSubject,
                'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $host . '>',
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];
            $payload = implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n"));
            $payload = preg_replace('/(?m)^\./', '..', $payload) ?: $payload;
            fwrite($socket, $payload . "\r\n.\r\n");
            self::expect($socket, [250], 'SMTP 邮件发送失败');
            @fwrite($socket, "QUIT\r\n");
        } finally {
            fclose($socket);
        }
    }

    private static function command($socket, string $command, array $expected, string $message): void
    {
        if (@fwrite($socket, $command . "\r\n") === false) {
            throw new \RuntimeException($message);
        }
        self::expect($socket, $expected, $message);
    }

    private static function expect($socket, array $expected, string $message): void
    {
        $response = '';
        do {
            $line = fgets($socket, 1024);
            if ($line === false) {
                throw new \RuntimeException($message);
            }
            $response .= $line;
        } while (isset($line[3]) && $line[3] === '-');

        $code = intval(substr($response, 0, 3));
        if (!in_array($code, $expected, true)) {
            throw new \RuntimeException($message . '（响应码 ' . $code . '）');
        }
    }

    private static function cleanHeader(string $value): string
    {
        return trim((string)preg_replace('/[\r\n]+/', ' ', $value));
    }
}
