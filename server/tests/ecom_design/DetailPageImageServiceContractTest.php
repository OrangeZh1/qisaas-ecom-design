<?php
declare(strict_types=1);

use app\ecom_design\service\DetailPageImageService;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/DetailPageImageService.php';

$serviceSource = file_get_contents($sourceServer . '/app/ecom_design/service/DetailPageImageService.php') ?: '';
foreach (['MAX_SOURCE_BYTES', 'MAX_SOURCE_DIMENSION', 'MAX_SOURCE_PIXELS', 'MAX_CANVAS_PIXELS'] as $guard) {
    if (!str_contains($serviceSource, $guard)) throw new RuntimeException('详情图缺少解码内存边界：' . $guard);
}

$params = [
    'skill_code' => 'detail_seg',
    'material_type' => 'detail_page',
    'detail_segments' => ['hero', 'scene', 'params'],
    'generate_count' => 1,
];
assertSame(3, DetailPageImageService::effectiveCount($params), '详情任务必须按详情段落数生成图片');
assertSame(['hero', 'scene', 'params'], DetailPageImageService::assertSegments($params), '详情段落顺序不得丢失');

$prompt = DetailPageImageService::appendSegmentPlan('为测试商品制作详情页。', ['hero', 'scene']);
assertContains('输出 2 张相互独立的详情页分段图', $prompt, '提示词缺少多图输出数量');
assertContains('1. 首屏图（hero）', $prompt, '提示词缺少第一段顺序');
assertContains('2. 产品场景（scene）', $prompt, '提示词缺少第二段顺序');
assertContains('不要在单张图片内合并整页', $prompt, '提示词未禁止模型直接生成伪长图');

$singlePrompt = DetailPageImageService::segmentPrompt('为测试商品制作详情页。', 'scene', 2, 10);
assertContains('第 2/10 段：产品场景（scene）', $singlePrompt, '逐段请求提示词缺少当前位置');
assertContains('只输出 1 张独立分段图', $singlePrompt, '逐段请求未限制单次只生成一张图片');
assertContains('不要把多个段落、整张详情页或上下多屏内容画进同一张图', $singlePrompt, '逐段请求未禁止单图伪长图');
assertContains('顶部和底部至少 8% 画布', $singlePrompt, '逐段请求缺少上下安全区约束');
assertContains('背景颜色、明暗与纹理方向', $singlePrompt, '逐段请求缺少相邻段背景连续性约束');

if (!extension_loaded('gd')) {
    throw new RuntimeException('DetailPageImageService 合同测试需要 GD 扩展');
}
$first = makeImage(240, 100, [220, 50, 47]);
$second = makeImage(120, 200, [37, 99, 235]);
$stitched = '';
try {
    $stitched = DetailPageImageService::stitch([$first, $second], 320);
    $info = getimagesize($stitched);
    assertSame(320, intval($info[0] ?? 0), '长图宽度未统一为目标宽度');
    $transitionHeight = DetailPageImageService::transitionHeight(320);
    assertSame(640, intval($info[1] ?? 0), '长图高度未扣除相邻分段的羽化重叠区');
    assertSame(26, $transitionHeight, '羽化高度未按目标宽度自适应');

    $resultImage = imagecreatefromjpeg($stitched);
    $seamColor = imagecolorsforindex($resultImage, imagecolorat($resultImage, 160, 120));
    imagedestroy($resultImage);
    assertTrue($seamColor['red'] < 205 && $seamColor['red'] > 50, '羽化中点没有混合上一段颜色');
    assertTrue($seamColor['blue'] > 55 && $seamColor['blue'] < 220, '羽化中点没有混合下一段颜色');
} finally {
    @unlink($first);
    @unlink($second);
    if ($stitched !== '') {
        @unlink($stitched);
    }
}

$panels = [];
$stitched = '';
try {
    foreach ([30, 70, 110, 150, 190] as $red) {
        $panels[] = makeImage(90, 120, [$red, 40, 40]);
    }
    $width = DetailPageImageService::targetWidth(['ratio' => 'slice', 'size' => '750w']);
    $stitched = DetailPageImageService::stitch($panels, $width);
    $canvas = imagecreatefromjpeg($stitched);
    assertSame(750, imagesx($canvas), '切片宽度错误');
    assertSame(4760, imagesy($canvas), '五段 3:4 竖图应扣除四处 60px 接缝');
    for ($i = 0; $i < 5; $i++) {
        $color = imagecolorsforindex($canvas, imagecolorat($canvas, 375, 500 + $i * 940));
        assertTrue(abs($color['red'] - (30 + 40 * $i)) < 5, '拼接后段落顺序错误');
    }
    imagedestroy($canvas);
} finally {
    foreach ($panels as $path) @unlink($path);
    if ($stitched !== '') @unlink($stitched);
}

echo 'Detail page image contracts passed: ordered multi-image plan and feathered vertical stitching', PHP_EOL;

function makeImage(int $width, int $height, array $rgb): string
{
    $image = imagecreatetruecolor($width, $height);
    $color = imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]);
    imagefill($image, 0, 0, $color);
    $base = tempnam(sys_get_temp_dir(), 'ecom_detail_test_');
    if ($base === false) {
        throw new RuntimeException('无法创建测试图片');
    }
    @unlink($base);
    $path = $base . '.png';
    imagepng($image, $path);
    imagedestroy($image);
    return $path;
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle . ' actual=' . $haystack);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function assertTrue(bool $actual, string $message): void
{
    if (!$actual) {
        throw new RuntimeException($message);
    }
}
