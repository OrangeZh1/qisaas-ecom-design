<?php
declare(strict_types=1);

namespace {
    final class FixtureRequest
    {
        public int $tenantId = 9;
        public int $tenant_id = 9;
    }

    final class FixtureDbQuery
    {
        public function __construct(private string $table)
        {
        }

        public function where(string $field, $value): self
        {
            return $this;
        }

        public function whereNull(string $field): self
        {
            return $this;
        }

        public function find(): ?array
        {
            return match ($this->table) {
                'tenant' => ['id' => 9],
                'app' => ['id' => 17, 'code' => 'ecom_design', 'status' => 1],
                default => ['id' => 1],
            };
        }

        public function count(): int
        {
            return $this->table === 'tenant_app' ? 1 : 0;
        }
    }

    function request(): FixtureRequest
    {
        static $request;
        return $request ??= new FixtureRequest();
    }
}

namespace app\common\logic {
    class BaseLogic
    {
        protected static string $error = '';

        protected static function setError(string $message): void
        {
            static::$error = $message;
        }

        public static function getError(): string
        {
            return static::$error;
        }
    }
}

namespace think\facade {
    final class Db
    {
        public static function name(string $table): \FixtureDbQuery
        {
            return new \FixtureDbQuery($table);
        }
    }
}

namespace app\common\service {
    final class QiAuthService
    {
        public static array $result = ['status' => true, 'data' => []];
        public static bool $throw = false;
        public static array $requestedCodes = [];

        public function verifyAppCode(string $appCode): array
        {
            self::$requestedCodes[] = $appCode;
            if (self::$throw) {
                throw new \RuntimeException('fixture transport failure');
            }
            return self::$result;
        }
    }
}

namespace {
    use app\api\logic\app\ecom_design\AppDataLogic;
    use app\common\service\QiAuthService;

    require dirname(__DIR__, 2) . '/app/api/logic/app/ecom_design/AppDataLogic.php';

    // 公共服务已验证的 24 小时 LKG 必须让电商真实门禁继续运行。
    QiAuthService::$result = [
        'status' => true,
        'offline' => true,
        'auth_source' => 'durable_last_known_good',
        'offline_expires_at' => 1785836400,
        'data' => ['product_code' => 'ecom_design'],
    ];
    assertTrue(AppDataLogic::checkAccess(), '电商门禁拒绝了有效的耐久离线授权');
    assertSameValue(['ecom_design'], QiAuthService::$requestedCodes, '电商门禁没有使用独立 ecom_design 作用域');

    // 明确过期/吊销必须保持失败关闭。
    QiAuthService::$result = [
        'status' => false,
        'message' => 'AI电商设计授权已过期',
        'prompt_type' => 'expire',
        'data' => ['prompt_type' => 'expire'],
    ];
    assertFalse(AppDataLogic::checkAccess(), '电商门禁放行了明确过期授权');
    assertSameValue('AI电商设计授权已过期', AppDataLogic::getError(), '电商门禁丢失明确拒绝原因');

    // 公共服务自身异常且没有有效 LKG 时仍失败关闭。
    QiAuthService::$throw = true;
    assertFalse(AppDataLogic::checkAccess(), '电商门禁在公共授权服务抛错时错误放行');
    assertSameValue('中央授权校验暂不可用，请联系平台管理员', AppDataLogic::getError(), '电商门禁异常提示错误');

    echo 'Ecom authorization integration passed: actual checkAccess, isolated offline LKG, explicit expiry and service exception', PHP_EOL;

    function assertTrue(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    function assertFalse(bool $condition, string $message): void
    {
        assertTrue(!$condition, $message);
    }

    function assertSameValue($expected, $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message . ': expected=' . json_encode($expected) . ', actual=' . json_encode($actual));
        }
    }
}
