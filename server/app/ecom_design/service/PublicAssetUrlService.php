<?php
namespace app\ecom_design\service;

use app\common\service\FileService;
use app\common\service\TenantDomainService;

/** 将已验证的素材路径转换为浏览器与 CLI Worker 都可访问的安全公网地址。 */
class PublicAssetUrlService
{
    public static function normalize(string $value): string
    {
        $raw = trim($value);
        if (!self::hasSafeSyntax($raw)) {
            return '';
        }

        $rawParts = self::httpParts($raw);
        if ($rawParts && !self::isNonPublicHost((string)$rawParts['host'])) {
            return $raw;
        }

        $resolved = trim((string)FileService::getFileUrl($raw));
        if (!self::hasSafeSyntax($resolved)) {
            return '';
        }
        $resolvedParts = self::httpParts($resolved);
        if ($resolvedParts && !self::isNonPublicHost((string)$resolvedParts['host'])) {
            return $resolved;
        }

        $path = self::localAssetPath($raw, $rawParts ?: $resolvedParts);
        if ($path === '') {
            return '';
        }
        $platformHost = trim((string)TenantDomainService::getPlatformHost());
        $platformParts = self::httpParts('https://' . ltrim($platformHost, '/'));
        if (!$platformParts || self::isNonPublicHost((string)$platformParts['host'])) {
            return '';
        }
        return 'https://' . $platformHost . '/' . $path;
    }

    private static function hasSafeSyntax(string $value): bool
    {
        if ($value === '' || str_starts_with($value, '//') || str_contains($value, '\\')) {
            return false;
        }
        if (preg_match('/[\x00-\x20\x7f]/', $value)) {
            return false;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) && !preg_match('#^https?://#i', $value)) {
            return false;
        }
        if (!preg_match('#^https?://#i', $value)) {
            return true;
        }
        return self::httpParts($value) !== null;
    }

    private static function httpParts(string $value): ?array
    {
        if (!preg_match('#^https?://#i', $value)) {
            return null;
        }
        $parts = parse_url($value);
        if (!is_array($parts)
            || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string)($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return null;
        }
        return $parts;
    }

    private static function localAssetPath(string $raw, ?array $parts): string
    {
        if (preg_match('#^https?://#i', $raw)) {
            if (!$parts) {
                return '';
            }
            if (isset($parts['query']) || isset($parts['fragment'])) {
                return '';
            }
            $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
            $path = ltrim((string)($parts['path'] ?? ''), '/');
            // CLI 的空 domain 可能被 FileService 格式化成 http://uploads/tenant/...。
            if ($host === 'uploads') {
                $path = 'uploads/' . $path;
            }
        } else {
            if (str_contains($raw, '?') || str_contains($raw, '#')) {
                return '';
            }
            $path = ltrim($raw, '/');
        }
        $path = preg_replace('#/+#', '/', $path) ?: '';
        $segments = explode('/', $path);
        $normalized = [];
        foreach ($segments as $segment) {
            if ($segment === '' || preg_match('/%(?![0-9a-f]{2})/i', $segment)) {
                return '';
            }
            $decoded = $segment;
            while (true) {
                $next = rawurldecode($decoded);
                if ($next === $decoded) break;
                $decoded = $next;
            }
            if ($decoded === '.' || $decoded === '..'
                || preg_match('~[\\\\/\x00-\x1f\x7f?#]~', $decoded)) {
                return '';
            }
            $normalized[] = rawurlencode($decoded);
        }
        if (!in_array(strtolower(rawurldecode($normalized[0] ?? '')), ['uploads', 'resource'], true)) {
            return '';
        }
        return implode('/', $normalized);
    }

    private static function isNonPublicHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || $host === 'localhost' || $host === '::1' || str_ends_with($host, '.localhost')) {
            return true;
        }
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            // 无点单标签不是可公开访问域名，其中包括 CLI 伪主机 uploads。
            return !str_contains($host, '.');
        }
        return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
}
