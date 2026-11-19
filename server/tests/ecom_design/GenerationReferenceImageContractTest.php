<?php
declare(strict_types=1);

namespace app\common\service {
    class FileService
    {
        public static function getFileUrl(string $value): string
        {
            if (preg_match('#^https?://#i', $value)) {
                return $value;
            }
            return 'http://localhost/' . ltrim($value, '/');
        }
    }

    class TenantDomainService
    {
        public static function getPlatformHost(): string
        {
            return 'ec.example.test';
        }
    }
}

namespace {
    use app\ecom_design\service\GenerationReferenceImageService;

    $sourceServer = dirname(__DIR__, 2);
    require_once $sourceServer . '/app/ecom_design/service/PublicAssetUrlService.php';
    require_once $sourceServer . '/app/ecom_design/service/GenerationReferenceImageService.php';

    $images = GenerationReferenceImageService::fromPayload(json_encode([
        'source_images' => [
            '/uploads/tenant/reference-a.png',
            'uploads/tenant/reference-relative.webp',
            'http://uploads/tenant/reference-cli-pseudo-host.png',
            'http://localhost/uploads/tenant/reference-localhost.png',
            'http://www.likeadmin.localhost/uploads/tenant/reference-dot-localhost.png',
            'https://cdn.example.test/reference-b.webp',
            'http://public.example.test/reference-http.jpg',
            'https://cdn.example.test/reference%20name.webp?token=ok#preview',
            '/uploads/tenant/reference-a.png',
            'javascript:alert(1)',
            '//attacker.example.test/reference.png',
            'https://user:pass@attacker.example.test/reference.png',
            'https://cdn.example.test\\@attacker.example.test/reference.png',
            'http://localhost\\uploads\\tenant\\reference.png',
            'uploads/%2e%2e/private.png',
            '/uploads/%252e%252e/private.png',
            'http://uploads/tenant/%2fetc.png',
            'http://localhost/uploads/tenant/%5csecret.png',
            'uploads/tenant/reference.png?token=leak',
            'uploads/tenant/reference.png#fragment',
            'uploads/tenant/%00reference.png',
        ],
        'image_urls' => ['https://attacker.example.test/not-saved-input.png'],
    ], JSON_UNESCAPED_SLASHES));

    assertSame([
        'https://ec.example.test/uploads/tenant/reference-a.png',
        'https://ec.example.test/uploads/tenant/reference-relative.webp',
        'https://ec.example.test/uploads/tenant/reference-cli-pseudo-host.png',
        'https://ec.example.test/uploads/tenant/reference-localhost.png',
        'https://ec.example.test/uploads/tenant/reference-dot-localhost.png',
        'https://cdn.example.test/reference-b.webp',
        'http://public.example.test/reference-http.jpg',
        'https://cdn.example.test/reference%20name.webp?token=ok#preview',
    ], $images, '任务参考图未只返回已落库 source_images 的安全去重地址');

    $limited = GenerationReferenceImageService::fromPayload([
        'source_images' => array_map(
            static fn(int $index): string => 'https://cdn.example.test/reference-' . $index . '.png',
            range(1, 12)
        ),
    ]);
    assertSame(10, count($limited), '任务详情参考图未应用平台展示安全上限');

    $canonical = GenerationReferenceImageService::canonicalizeParams([
        'skill_code' => 'main_image',
        'source_images' => ['/uploads/tenant/a.png'],
        'images' => ['/uploads/tenant/b.webp'],
        'source_image' => '/uploads/tenant/c.jpg',
        'sources' => [['file_url' => '/uploads/tenant/d.png']],
    ]);
    assertSame(
        ['/uploads/tenant/a.png', '/uploads/tenant/b.webp', '/uploads/tenant/c.jpg', '/uploads/tenant/d.png'],
        $canonical['source_images'] ?? [],
        '生成创建未把合法参考图别名收敛为 source_images'
    );
    assertSame(false, isset($canonical['images']) || isset($canonical['source_image']) || isset($canonical['sources']), '生成创建仍保留会导致详情漏图的参考图别名');
    assertThrows(
        static fn() => GenerationReferenceImageService::canonicalizeParams([
            'skill_code' => 'main_image',
            'source_images' => array_map(
                static fn(int $index): string => '/uploads/tenant/reference-' . $index . '.png',
                range(1, 11)
            ),
        ]),
        '最多允许 10 张参考图片',
        '生成预估错误地把 11 张参考图静默截断为 10 张'
    );
    assertSame([], GenerationReferenceImageService::fromPayload([
        'skill_code' => 'background_remove',
        'source_image' => '/uploads/tenant/background.png',
    ]), '背景移除输入被错误显示成生成参考图');

    $appDataSource = file_get_contents($sourceServer . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
    $tenantTaskSource = file_get_contents($sourceServer . '/app/tenantapi/logic/app/ecom_design/GenerationTaskLogic.php') ?: '';
    assertContains("'reference_images' => GenerationReferenceImageService::fromPayload", $appDataSource, 'PC 任务详情未返回参考图');
    assertContains("\$task['reference_images'] = GenerationReferenceImageService::fromPayload", $tenantTaskSource, '租户任务详情未返回参考图');

    echo 'Generation reference image contracts passed: safe persisted detail images for PC and tenant', PHP_EOL;

    function assertSame($expected, $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
        }
    }

    function assertContains(string $needle, string $haystack, string $message): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new \RuntimeException($message . ' missing=' . $needle);
        }
    }

    function assertThrows(callable $callable, string $messagePart, string $message): void
    {
        try {
            $callable();
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), $messagePart)) {
                return;
            }
            throw new \RuntimeException($message . ' unexpected=' . $e->getMessage());
        }
        throw new \RuntimeException($message . ' expected exception');
    }
}
