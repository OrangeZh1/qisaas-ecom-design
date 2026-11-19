<?php
namespace app\ecom_design\service;

/**
 * 输出比例的领域校验。
 *
 * 普通比例允许任意正数 a:b；slice 是详情长图的语义规格，
 * 只允许用于图片规格，实际画布比例由 PC 单独处理。
 */
class RatioService
{
    public const SLICE = 'slice';

    public static function normalize($value): string
    {
        $ratio = trim((string)$value);
        return strtolower($ratio) === self::SLICE ? self::SLICE : $ratio;
    }

    public static function isValid($value, string $kind = 'image'): bool
    {
        $ratio = self::normalize($value);
        if ($ratio === self::SLICE) {
            return $kind === 'image';
        }
        if ($ratio === '' || strlen($ratio) > 32) {
            return false;
        }
        if (!preg_match('/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/', $ratio, $matches)) {
            return false;
        }

        $width = (float)$matches[1];
        $height = (float)$matches[2];
        return is_finite($width) && is_finite($height) && $width > 0 && $height > 0;
    }
}
