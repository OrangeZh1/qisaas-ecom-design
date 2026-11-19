<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Cache;
use think\facade\Db;

class AuthCaptchaService
{
    private const TTL = 300;
    private const SCENES = ['login', 'register'];

    public static function assertScene(string $scene): void
    {
        if (!in_array($scene, self::SCENES, true)) {
            throw new RuntimeException('验证码场景无效');
        }
    }

    public static function create(int $tenantId, string $scene): array
    {
        self::assertScene($scene);
        if ($tenantId <= 0) throw new RuntimeException('验证码租户无效');
        if (!function_exists('imagecreatetruecolor')) {
            throw new RuntimeException('服务器未启用GD扩展，无法生成图文验证码');
        }
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $token = bin2hex(random_bytes(24));
        Cache::set(self::key($tenantId, $scene, $token), hash('sha256', $token . '|' . $code), self::TTL);

        $image = imagecreatetruecolor(128, 44);
        $background = imagecolorallocate($image, 247, 248, 250);
        imagefilledrectangle($image, 0, 0, 128, 44, $background);
        for ($i = 0; $i < 7; $i++) {
            $color = imagecolorallocate($image, random_int(150, 215), random_int(150, 215), random_int(150, 215));
            imageline($image, random_int(0, 127), random_int(0, 43), random_int(0, 127), random_int(0, 43), $color);
        }
        for ($i = 0; $i < 4; $i++) {
            $color = imagecolorallocate($image, random_int(20, 90), random_int(35, 100), random_int(60, 130));
            imagestring($image, 5, 13 + $i * 28, random_int(12, 17), $code[$i], $color);
        }
        ob_start();
        imagepng($image);
        $png = (string)ob_get_clean();
        imagedestroy($image);
        return ['token' => $token, 'image' => 'data:image/png;base64,' . base64_encode($png), 'expires_in' => self::TTL];
    }

    public static function assertValid(int $tenantId, string $scene, array $params): void
    {
        self::assertScene($scene);
        if ($tenantId <= 0) throw new RuntimeException('验证码租户无效');
        $token = trim((string)($params['captcha_token'] ?? ''));
        $code = strtoupper(trim((string)($params['captcha_code'] ?? '')));
        if (!preg_match('/^[a-f0-9]{48}$/', $token) || !preg_match('/^[2-9A-HJ-NP-Z]{4}$/', $code)) {
            throw new RuntimeException('请输入正确的图文验证码');
        }
        $key = self::key($tenantId, $scene, $token);
        $lockName = 'ed_captcha_' . substr(hash('sha256', $key), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 2) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('图文验证码正在校验，请稍后重试');
        }
        try {
            $expected = (string)Cache::get($key, '');
            Cache::delete($key);
            if ($expected === '' || !hash_equals($expected, hash('sha256', $token . '|' . $code))) {
                throw new RuntimeException('图文验证码错误或已失效，请刷新后重试');
            }
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // 当前连接关闭时 MySQL 会自动释放命名锁。
            }
        }
    }

    private static function key(int $tenantId, string $scene, string $token): string
    {
        return 'ecom_design:captcha:' . $tenantId . ':' . $scene . ':' . $token;
    }
}
