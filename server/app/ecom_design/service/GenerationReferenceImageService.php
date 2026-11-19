<?php
namespace app\ecom_design\service;

/** 只从已落库、已通过素材归属校验的生成请求中生成安全展示地址。 */
class GenerationReferenceImageService
{
    private const MAX_IMAGES = 10;

    /** 将创建接口兼容别名收敛为唯一 source_images，避免执行与详情读取不同字段。 */
    public static function canonicalizeParams(array $params): array
    {
        if (self::isBackgroundRemoval($params)) {
            return $params;
        }
        $values = self::payloadValues($params);
        if (count($values) > self::MAX_IMAGES) {
            throw new \RuntimeException('单次生成最多允许 10 张参考图片');
        }
        if ($values) {
            $params['source_images'] = $values;
        } else {
            unset($params['source_images']);
        }
        unset($params['images'], $params['source_image'], $params['sources'], $params['file_url'], $params['source_url']);
        return $params;
    }

    public static function fromPayload($payload): array
    {
        if (is_array($payload)) {
            $params = $payload;
        } else {
            $decoded = json_decode((string)$payload, true);
            $params = is_array($decoded) ? $decoded : [];
        }
        if (self::isBackgroundRemoval($params)) {
            return [];
        }
        $values = self::payloadValues($params);
        $result = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) continue;
            $raw = trim((string)$value);
            $url = PublicAssetUrlService::normalize($raw);
            if ($url === '') continue;
            $result[$url] = true;
            if (count($result) >= self::MAX_IMAGES) break;
        }
        return array_keys($result);
    }

    private static function payloadValues(array $params): array
    {
        $values = [];
        foreach (['source_images', 'images'] as $key) {
            $items = $params[$key] ?? [];
            if (!is_array($items)) $items = is_scalar($items) ? [$items] : [];
            foreach ($items as $item) {
                if (is_scalar($item) && trim((string)$item) !== '') $values[] = trim((string)$item);
            }
        }
        foreach (['source_image', 'file_url'] as $key) {
            $item = $params[$key] ?? '';
            if (is_scalar($item) && trim((string)$item) !== '') $values[] = trim((string)$item);
        }
        foreach ((array)($params['sources'] ?? []) as $source) {
            if (!is_array($source)) continue;
            $item = trim((string)($source['file_url'] ?? $source['source_url'] ?? ''));
            if ($item !== '') $values[] = $item;
        }
        return array_keys(array_fill_keys($values, true));
    }

    private static function isBackgroundRemoval(array $params): bool
    {
        return trim((string)($params['skill_code'] ?? $params['task_type'] ?? '')) === 'background_remove';
    }
}
