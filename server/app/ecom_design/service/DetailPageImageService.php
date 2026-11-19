<?php
namespace app\ecom_design\service;

use RuntimeException;

class DetailPageImageService
{
    private const MAX_SOURCE_BYTES = 25 * 1024 * 1024;
    private const MAX_SOURCE_DIMENSION = 8192;
    private const MAX_SOURCE_PIXELS = 16_000_000;
    private const MAX_CANVAS_PIXELS = 24_000_000;
    private const SEGMENT_NAMES = [
        'hero' => '首屏图',
        'scene' => '产品场景',
        'advantage' => '结构展示',
        'params' => '参数规格',
        'material' => '材质工艺',
        'size' => '尺寸说明',
        'sku' => 'SKU 展示',
        'steps' => '步骤示意',
        'package' => '包装展示',
        'service' => '信息说明',
    ];

    public static function isDetailRequest(array $params): bool
    {
        return trim((string)($params['material_type'] ?? '')) === 'detail_page'
            || in_array(trim((string)($params['skill_code'] ?? $params['task_type'] ?? '')), ['detail_seg', 'detail_page'], true)
            || trim((string)($params['scene_code'] ?? '')) === 'detail_page';
    }

    public static function isDetailTask(array $task): bool
    {
        return self::isDetailRequest($task);
    }

    public static function segments($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : preg_split('/[,，、]/u', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map(static function ($item) {
            return trim((string)$item);
        }, $value), static function ($item) {
            return $item !== '';
        })));
    }

    public static function segmentName(string $code): string
    {
        return self::SEGMENT_NAMES[$code] ?? $code;
    }

    public static function effectiveCount(array $params): int
    {
        if (!self::isDetailRequest($params)) {
            return max(1, intval($params['generate_count'] ?? $params['count'] ?? 1));
        }
        return count(self::segments($params['detail_segments'] ?? []));
    }

    public static function assertSegments(array $params): array
    {
        $segments = self::segments($params['detail_segments'] ?? []);
        if (count($segments) < 2) {
            throw new RuntimeException('详情长图至少选择 2 个详情段落，系统会逐段生成后纵向拼接');
        }
        if (count($segments) > 20) {
            throw new RuntimeException('详情长图一次最多生成 20 个详情段落');
        }
        return $segments;
    }

    public static function appendSegmentPlan(string $prompt, array $segments): string
    {
        $segments = self::segments($segments);
        if (!$segments) {
            return $prompt;
        }
        $ordered = [];
        foreach ($segments as $index => $code) {
            $ordered[] = ($index + 1) . '. ' . self::segmentName($code) . '（' . $code . '）';
        }
        $instruction = '本次必须输出 ' . count($segments) . " 张相互独立的详情页分段图，并严格按以下顺序一一对应：\n"
            . implode("\n", $ordered)
            . "\n每张图片只表现对应段落，不要在单张图片内合并整页。所有分段必须保持同一商品外观、品牌风格、画布宽度、配色、光线与版式网格。"
            . "\n每段顶部和底部至少 8% 画布只保留整套统一的背景色或柔和渐变，不放文字、边框、商品主体、台面、横线或封口式阴影；相邻段落的背景颜色、明暗与纹理方向必须连续。不要输出额外封面或重复段落。";
        return trim($prompt . "\n\n" . $instruction);
    }

    /** 为逐段多请求生成构造单段提示词，确保每次供应商调用只返回一张独立图片。 */
    public static function segmentPrompt(string $prompt, string $code, int $index, int $total): string
    {
        $index = max(1, $index);
        $total = max($index, $total);
        $name = self::segmentName($code);
        $instruction = '当前只生成详情长图的第 ' . $index . '/' . $total . ' 段：' . $name . '（' . $code . '）。'
            . "\n只输出 1 张独立分段图，不要把多个段落、整张详情页或上下多屏内容画进同一张图。"
            . "\n画布宽度、商品外观、品牌风格、配色、光线、字体与版式网格必须和其余段落统一。"
            . "\n顶部和底部至少 8% 画布只保留整套统一的背景色或柔和渐变，不放文字、边框、商品主体、台面、横线或封口式阴影；背景颜色、明暗与纹理方向要能和前后段连续衔接。"
            . "\n该图片只承担“" . $name . '”的沟通目标，不要重复其他段落。';
        return trim($prompt . "\n\n" . $instruction);
    }

    public static function targetWidth(array $params): int
    {
        $size = strtolower(trim((string)($params['size'] ?? '')));
        if (preg_match('/(\d{3,4})\s*(?:w|宽|x)/u', $size, $match)) {
            return max(320, min(1080, intval($match[1])));
        }
        return 750;
    }

    /** 按目标宽度给相邻分段保留短距离羽化区，避免长图出现生硬横向切口。 */
    public static function transitionHeight(int $targetWidth): int
    {
        $targetWidth = max(320, min(1080, $targetWidth));
        return max(24, min(72, intval(round($targetWidth * 0.08))));
    }

    public static function stitch(array $paths, int $targetWidth = 750): string
    {
        if (count($paths) < 2) {
            throw new RuntimeException('详情长图至少需要 2 张有效分段图才能拼接');
        }
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagecreatefromstring')) {
            throw new RuntimeException('服务器未启用 GD 图片扩展，无法拼接详情长图');
        }

        $targetWidth = max(320, min(1080, $targetWidth));
        $dimensions = [];
        $scaledHeight = 0;
        foreach ($paths as $path) {
            $info = is_file((string)$path) ? @getimagesize((string)$path) : false;
            if (!$info || intval($info[0] ?? 0) < 1 || intval($info[1] ?? 0) < 1) {
                throw new RuntimeException('详情分段图无法通过尺寸校验，停止拼接');
            }
            $sourceWidth = intval($info[0]);
            $sourceHeight = intval($info[1]);
            $sourceBytes = @filesize((string)$path);
            if ($sourceWidth > self::MAX_SOURCE_DIMENSION
                || $sourceHeight > self::MAX_SOURCE_DIMENSION
                || $sourceWidth * $sourceHeight > self::MAX_SOURCE_PIXELS
                || $sourceBytes === false
                || $sourceBytes > self::MAX_SOURCE_BYTES) {
                throw new RuntimeException('详情分段图尺寸或文件体积超过安全上限');
            }
            $height = max(1, intval(round($sourceHeight * $targetWidth / $sourceWidth)));
            $scaledHeight += $height;
            $dimensions[] = ['width' => $sourceWidth, 'height' => $sourceHeight, 'target_height' => $height];
        }

        $shortestHeight = min(array_column($dimensions, 'target_height'));
        $transitionHeight = min(self::transitionHeight($targetWidth), max(1, intval(floor($shortestHeight / 4))));
        $totalHeight = $scaledHeight - ($transitionHeight * (count($dimensions) - 1));
        if ($totalHeight > 30000 || $targetWidth * $totalHeight > self::MAX_CANVAS_PIXELS) {
            throw new RuntimeException('详情长图拼接后的画布超过安全上限，请减少详情段落');
        }

        $canvas = @imagecreatetruecolor($targetWidth, $totalHeight);
        if (!$canvas) {
            throw new RuntimeException('详情长图画布创建失败，请检查服务器图片内存限制');
        }
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefill($canvas, 0, 0, $white);
        $offsetY = 0;
        try {
            foreach ($paths as $index => $path) {
                $raw = @file_get_contents((string)$path);
                $source = $raw === false ? false : @imagecreatefromstring($raw);
                if (!$source) {
                    throw new RuntimeException('详情分段图解码失败，停止拼接');
                }
                $dimension = $dimensions[$index];
                $scaled = @imagecreatetruecolor($targetWidth, $dimension['target_height']);
                if (!$scaled) {
                    imagedestroy($source);
                    throw new RuntimeException('详情分段图缩放画布创建失败');
                }
                $scaledWhite = imagecolorallocate($scaled, 255, 255, 255);
                imagefill($scaled, 0, 0, $scaledWhite);
                $resampled = imagecopyresampled(
                    $scaled,
                    $source,
                    0,
                    0,
                    0,
                    0,
                    $targetWidth,
                    $dimension['target_height'],
                    $dimension['width'],
                    $dimension['height']
                );
                imagedestroy($source);
                if (!$resampled) {
                    imagedestroy($scaled);
                    throw new RuntimeException('详情分段图缩放失败');
                }

                if ($index === 0) {
                    $copied = imagecopy($canvas, $scaled, 0, 0, 0, 0, $targetWidth, $dimension['target_height']);
                    $offsetY = $dimension['target_height'];
                } else {
                    $destinationY = $offsetY - $transitionHeight;
                    $copied = true;
                    for ($row = 0; $row < $transitionHeight; $row++) {
                        $position = ($row + 1) / ($transitionHeight + 1);
                        $smoothPosition = $position * $position * (3 - (2 * $position));
                        $copied = imagecopymerge(
                            $canvas,
                            $scaled,
                            0,
                            $destinationY + $row,
                            0,
                            $row,
                            $targetWidth,
                            1,
                            intval(round($smoothPosition * 100))
                        ) && $copied;
                    }
                    $remainingHeight = $dimension['target_height'] - $transitionHeight;
                    if ($remainingHeight > 0) {
                        $copied = imagecopy(
                            $canvas,
                            $scaled,
                            0,
                            $destinationY + $transitionHeight,
                            0,
                            $transitionHeight,
                            $targetWidth,
                            $remainingHeight
                        ) && $copied;
                    }
                    $offsetY = $destinationY + $dimension['target_height'];
                }
                imagedestroy($scaled);
                if (!$copied) {
                    throw new RuntimeException('详情分段图羽化拼接失败');
                }
            }
            $base = tempnam(sys_get_temp_dir(), 'ecom_detail_');
            if ($base === false) {
                throw new RuntimeException('无法创建详情长图临时文件');
            }
            @unlink($base);
            $target = $base . '.jpg';
            if (!imagejpeg($canvas, $target, 92)) {
                @unlink($target);
                throw new RuntimeException('详情长图文件写入失败');
            }
            return $target;
        } finally {
            imagedestroy($canvas);
        }
    }
}
