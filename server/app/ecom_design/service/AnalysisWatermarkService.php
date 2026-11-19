<?php
namespace app\ecom_design\service;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\service\ConfigService;
use app\common\service\FileService;
use RuntimeException;

/**
 * 分析报告图片水印配置。
 *
 * 配置只在浏览器导出报告派生图时使用；分析任务、来源素材和供应商请求
 * 不读取本服务，避免水印污染 AI 输入或覆盖租户原始素材。
 */
class AnalysisWatermarkService
{
    private const CONFIG_TYPE = 'secret';
    private const CONFIG_NAME = 'ecom_design_analysis_watermark';
    private const MODES = ['text', 'image', 'both'];
    private const POSITIONS = [
        'top-left', 'top-center', 'top-right',
        'middle-left', 'middle-center', 'middle-right',
        'bottom-left', 'bottom-center', 'bottom-right',
    ];

    private const DEFAULTS = [
        'enabled' => 0,
        'mode' => 'text',
        'text_content' => 'AI电商设计',
        'text_opacity' => 18,
        'text_position' => 'bottom-right',
        'image_uri' => '',
        'image_opacity' => 18,
        'image_position' => 'bottom-left',
    ];

    public static function defaults(): array
    {
        return self::DEFAULTS;
    }

    /** 纯配置归一化，供管理端保存和无数据库单元测试共同使用。 */
    public static function normalize(array $value, bool $strict = false): array
    {
        $config = array_merge(self::DEFAULTS, $value);
        $enabled = intval($config['enabled'] ?? 0) === 1 ? 1 : 0;
        $mode = strtolower(trim((string)($config['mode'] ?? '')));
        if (!in_array($mode, self::MODES, true)) {
            if ($strict) {
                throw new RuntimeException('水印模式无效');
            }
            $mode = self::DEFAULTS['mode'];
        }

        $textContent = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', trim((string)($config['text_content'] ?? ''))) ?: '';
        if (mb_strlen($textContent) > 64) {
            if ($strict) {
                throw new RuntimeException('水印文字不能超过64个字符');
            }
            $textContent = mb_substr($textContent, 0, 64);
        }

        $normalized = [
            'enabled' => $enabled,
            'mode' => $mode,
            'text_content' => $textContent,
            'text_opacity' => self::opacity($config['text_opacity'] ?? null, '文字', $strict),
            'text_position' => self::position($config['text_position'] ?? '', '文字', $strict, self::DEFAULTS['text_position']),
            'image_uri' => trim((string)(trim((string)($config['image_uri'] ?? '')) !== ''
                ? $config['image_uri']
                : ($config['image_url'] ?? ''))),
            'image_opacity' => self::opacity($config['image_opacity'] ?? null, '图片', $strict),
            'image_position' => self::position($config['image_position'] ?? '', '图片', $strict, self::DEFAULTS['image_position']),
        ];

        if ($strict && $enabled === 1) {
            if (in_array($mode, ['text', 'both'], true) && $normalized['text_content'] === '') {
                throw new RuntimeException('启用文字水印时必须填写水印文字');
            }
            if (in_array($mode, ['image', 'both'], true) && $normalized['image_uri'] === '') {
                throw new RuntimeException('启用图片水印时必须选择水印素材');
            }
        }
        return $normalized;
    }

    public static function detail(int $tenantId): array
    {
        $config = self::savedConfig();
        return self::forResponse($config, $tenantId, true);
    }

    public static function publicConfig(int $tenantId): array
    {
        $config = self::savedConfig();
        return self::forResponse($config, $tenantId, false);
    }

    public static function save(array $params, int $tenantId): array
    {
        if ($tenantId <= 0) {
            throw new RuntimeException('水印配置缺少有效租户');
        }
        $config = self::normalize($params, true);
        if ($config['image_uri'] !== '') {
            $config['image_uri'] = self::ownedImageUri($config['image_uri'], $tenantId);
        }
        ConfigService::set(self::CONFIG_TYPE, self::CONFIG_NAME, $config);
        return self::forResponse($config, $tenantId, true);
    }

    private static function savedConfig(): array
    {
        $saved = ConfigService::get(self::CONFIG_TYPE, self::CONFIG_NAME, []);
        return self::normalize(is_array($saved) ? $saved : []);
    }

    private static function forResponse(array $config, int $tenantId, bool $admin): array
    {
        $response = $config;
        $response['image_url'] = '';
        $response['image_available'] = 0;
        $uri = trim((string)($config['image_uri'] ?? ''));
        if ($uri !== '' && self::imageBelongsToTenant($uri, $tenantId)) {
            $response['image_url'] = FileService::getFileUrl($uri);
            $response['image_available'] = 1;
        }
        unset($response['image_uri']);
        if (!$admin) {
            // 前台只需要安全公网 URL 和绘制参数，不下发任何后台素材标识。
            $response = array_intersect_key($response, array_flip([
                'enabled', 'mode', 'text_content', 'text_opacity', 'text_position',
                'image_url', 'image_opacity', 'image_position', 'image_available',
            ]));
        }
        return $response;
    }

    private static function ownedImageUri(string $value, int $tenantId): string
    {
        if (str_contains($value, '\\') || preg_match('/[\x00-\x20\x7f]/', $value)) {
            throw new RuntimeException('水印图片地址无效');
        }
        $candidates = [trim((string)FileService::setFileUrl($value))];
        if (preg_match('#^https?://#i', $value)) {
            $path = parse_url($value, PHP_URL_PATH);
            if (is_string($path) && $path !== '') {
                $candidates[] = ltrim(rawurldecode($path), '/');
            }
        }
        foreach (array_values(array_unique(array_filter($candidates))) as $uri) {
            if (self::imageBelongsToTenant($uri, $tenantId)) {
                return $uri;
            }
        }
        throw new RuntimeException('请选择当前租户素材库中的有效图片');
    }

    private static function imageBelongsToTenant(string $uri, int $tenantId): bool
    {
        if ($tenantId <= 0 || $uri === '') {
            return false;
        }
        return (new TenantFile())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('type', FileEnum::IMAGE_TYPE)
            ->where('uri', $uri)
            ->count() > 0;
    }

    private static function opacity($value, string $label, bool $strict): int
    {
        if ($strict && (!is_numeric($value) || (string)intval($value) !== trim((string)$value))) {
            throw new RuntimeException($label . '水印透明度必须为0-100的整数');
        }
        $opacity = intval($value ?? 18);
        if ($strict && ($opacity < 0 || $opacity > 100)) {
            throw new RuntimeException($label . '水印透明度必须在0-100之间');
        }
        return max(0, min(100, $opacity));
    }

    private static function position($value, string $label, bool $strict, string $fallback): string
    {
        $position = strtolower(trim((string)$value));
        if (!in_array($position, self::POSITIONS, true)) {
            if ($strict) {
                throw new RuntimeException($label . '水印位置无效');
            }
            return $fallback;
        }
        return $position;
    }
}
