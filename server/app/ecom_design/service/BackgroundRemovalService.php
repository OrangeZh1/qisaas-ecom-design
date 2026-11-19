<?php
namespace app\ecom_design\service;

use RuntimeException;

/**
 * Server-owned contract for the background-removal tool.
 *
 * Provider identity, endpoint and credentials are never accepted from the PC
 * request. The ordinary generation queue still owns billing, retries and
 * result persistence; this service only narrows the tool-specific inputs.
 */
class BackgroundRemovalService
{
    public const SKILL_CODE = 'background_remove';
    public const SCENE_CODE = 'background_remove';
    public const MODEL_CODE = 'background_remove_model';
    public const TEMPLATE_CODE = 'koukoutu_background_removal';
    public const MODEL_KEY = 'background-removal';

    /**
     * Normalize the browser-generated idempotency key used by this tool.
     *
     * A canonical UUID v4 keeps the key opaque, bounded and safe to index.
     * It is deliberately required only for background-removal creation; other
     * generation scenes must not share this idempotency namespace.
     */
    public static function normalizeClientRequestId($value): string
    {
        if (!is_string($value)) {
            throw new RuntimeException('背景移除请求标识无效，请刷新页面后重试');
        }
        $value = strtolower(trim($value));
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $value)) {
            throw new RuntimeException('背景移除请求标识无效，请刷新页面后重试');
        }
        return $value;
    }

    public static function isRequest(array $params): bool
    {
        $skillCode = trim((string)($params['skill_code'] ?? $params['task_type'] ?? ''));
        return $skillCode === self::SKILL_CODE;
    }

    /** Existing Koukoutu credentials are write-only once persisted. */
    public static function isServerOnlyCredentialInterface(array $interface): bool
    {
        return trim((string)($interface['template_code'] ?? '')) === self::TEMPLATE_CODE
            || trim((string)($interface['provider'] ?? '')) === 'koukoutu';
    }

    public static function normalizeCreateParams(array $params, bool $requireClientRequestId = true): array
    {
        $sourceImage = $params['source_image'] ?? '';
        if (!is_scalar($sourceImage) || trim((string)$sourceImage) === '') {
            throw new RuntimeException('背景移除必须上传一张图片');
        }
        foreach (['sources', 'source_images', 'images', 'source_url', 'file_url'] as $field) {
            $value = $params[$field] ?? null;
            $present = is_array($value)
                ? array_filter($value, static fn($item): bool => is_scalar($item) && trim((string)$item) !== '') !== []
                : is_scalar($value) && trim((string)$value) !== '';
            if ($present) {
                throw new RuntimeException('背景移除仅允许 source_image 提交一张受控素材');
            }
        }

        $clientRequestId = null;
        if ($requireClientRequestId || array_key_exists('client_request_id', $params)) {
            $clientRequestId = self::normalizeClientRequestId($params['client_request_id'] ?? null);
        }

        // Rebuild from an explicit allowlist instead of carrying arbitrary PC
        // fields into the queued request snapshot. Provider routing, endpoint,
        // model identity, headers and credentials remain server-owned.
        $normalized = [
            'skill_code' => self::SKILL_CODE,
            'task_type' => self::SKILL_CODE,
            'scene_code' => self::SCENE_CODE,
            'model_code' => self::MODEL_CODE,
            'source_image' => trim((string)$sourceImage),
            'output_format' => self::enum(
                $params['output_format'] ?? 'webp',
                ['webp', 'png'],
                '输出格式仅支持 webp 或 png'
            ),
            'crop' => self::integerEnum($params['crop'] ?? 0, [0, 1], '自动裁边参数无效'),
            'border' => self::integerEnum($params['border'] ?? 0, [0, 1, 2], '边缘增强参数无效'),
            'stamp_crop' => self::integerEnum($params['stamp_crop'] ?? 0, [0, 1], '印花裁切参数无效'),
            'generate_count' => 1,
            'count' => 1,
        ];
        if ($clientRequestId !== null) {
            $normalized['client_request_id'] = $clientRequestId;
        }
        return $normalized;
    }

    /** Build the only payload that may be sent to Koukoutu. */
    public static function providerPayload(array $params): array
    {
        if (empty($params['_source_assets_verified'])) {
            throw new RuntimeException('[nonretryable]背景移除素材未通过租户与文件归属校验');
        }
        $sourceImage = trim((string)($params['source_image'] ?? ''));
        if ($sourceImage === '' || !preg_match('#^https?://#i', $sourceImage)) {
            throw new RuntimeException('[nonretryable]背景移除素材缺少可访问的 HTTP(S) 地址');
        }
        foreach (['source_images', 'images', 'sources', 'file_url'] as $field) {
            if (!empty($params[$field])) {
                throw new RuntimeException('[nonretryable]背景移除只允许提交一张已验证图片');
            }
        }

        return [
            'model_key' => self::MODEL_KEY,
            'image_url' => $sourceImage,
            'output_format' => self::enum(
                $params['output_format'] ?? 'webp',
                ['webp', 'png'],
                '[nonretryable]背景移除输出格式无效'
            ),
            'crop' => self::integerEnum($params['crop'] ?? 0, [0, 1], '[nonretryable]背景移除裁边参数无效'),
            'border' => self::integerEnum($params['border'] ?? 0, [0, 1, 2], '[nonretryable]背景移除边缘增强参数无效'),
            'stamp_crop' => self::integerEnum($params['stamp_crop'] ?? 0, [0, 1], '[nonretryable]背景移除印花裁切参数无效'),
            // URL results are materialized by ResultPersistenceService into
            // tenant storage before the task becomes visible as succeeded.
            'response' => 'url',
        ];
    }

    /**
     * Return the non-sensitive option summary shown in generation history.
     * Source URLs, provider routing and credentials are intentionally omitted.
     */
    public static function historyParameters($requestPayload): array
    {
        $params = is_array($requestPayload)
            ? $requestPayload
            : json_decode((string)$requestPayload, true);
        if (!is_array($params)) {
            $params = [];
        }

        $outputFormat = is_scalar($params['output_format'] ?? null)
            ? strtolower(trim((string)$params['output_format']))
            : '';
        if (!in_array($outputFormat, ['webp', 'png'], true)) {
            $outputFormat = 'webp';
        }

        return [
            'output_format' => $outputFormat,
            'crop' => self::historyInteger($params['crop'] ?? 0, [0, 1], 0),
            'border' => self::historyInteger($params['border'] ?? 0, [0, 1, 2], 0),
            'stamp_crop' => self::historyInteger($params['stamp_crop'] ?? 0, [0, 1], 0),
        ];
    }

    /** Ensure the persisted bytes honor the transparent output contract. */
    public static function assertResultMime($requestPayload, string $mime): void
    {
        $params = is_array($requestPayload)
            ? $requestPayload
            : json_decode((string)$requestPayload, true);
        if (!is_array($params)) {
            throw new RuntimeException('背景移除任务缺少有效的输出格式快照');
        }
        $format = is_scalar($params['output_format'] ?? null)
            ? strtolower(trim((string)$params['output_format']))
            : '';
        $expected = ['png' => 'image/png', 'webp' => 'image/webp'][$format] ?? '';
        if ($expected === '' || strtolower(trim($mime)) !== $expected) {
            throw new RuntimeException('背景移除供应商返回格式与任务要求不一致');
        }
    }

    private static function enum($value, array $allowed, string $message): string
    {
        if (!is_scalar($value)) throw new RuntimeException($message);
        $value = strtolower(trim((string)$value));
        if (!in_array($value, $allowed, true)) throw new RuntimeException($message);
        return $value;
    }

    private static function integerEnum($value, array $allowed, string $message): int
    {
        if (is_bool($value)) $value = $value ? 1 : 0;
        if (!is_scalar($value) || !preg_match('/^-?\d+$/', trim((string)$value))) {
            throw new RuntimeException($message);
        }
        $value = intval($value);
        if (!in_array($value, $allowed, true)) throw new RuntimeException($message);
        return $value;
    }

    private static function historyInteger($value, array $allowed, int $default): int
    {
        if (is_bool($value)) {
            $value = $value ? 1 : 0;
        }
        if (!is_scalar($value) || !preg_match('/^-?\d+$/', trim((string)$value))) {
            return $default;
        }
        $value = intval($value);
        return in_array($value, $allowed, true) ? $value : $default;
    }
}
