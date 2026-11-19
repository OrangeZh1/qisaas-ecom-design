<?php
declare(strict_types=1);

use app\ecom_design\service\provider\GenericProviderAdapter;
use app\ecom_design\service\ResultPersistenceService;

$serverRoot = dirname(__DIR__, 2);
require_once $serverRoot . '/app/ecom_design/service/OutboundUrlGuard.php';
require_once $serverRoot . '/app/ecom_design/service/provider/ProviderAdapterInterface.php';
require_once $serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php';
require_once $serverRoot . '/app/ecom_design/service/ResultPersistenceService.php';

$appData = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$adapterSource = file_get_contents($serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$coverService = file_get_contents($serverRoot . '/app/ecom_design/service/FfmpegCoverService.php') ?: '';
$pcStudio = file_get_contents(dirname($serverRoot) . '/pc/src/components/studio/GenerationStudio.vue') ?: '';

foreach ([
    "if (\$count > 10)" => '普通生成数量缺少服务端硬上限',
    "'prompt' => 8000" => '提示词缺少服务端长度上限',
    "'selling_points' => [30, 200]" => '卖点列表缺少数量与单项长度上限',
    '256 * 1024' => '任务请求参数缺少总大小上限',
] as $needle => $message) {
    assertContains($needle, $appData, $message);
}
assertContains("props.kind === 'video' ? 4 : 10", $pcStudio, 'PC 普通图片数量上限仍高于服务端 10 张硬上限');
assertContains('currentScene.value?.max_count', $pcStudio, 'PC 数量滑杆未读取场景下发上限');
assertContains("'max_count' => \$maxCount", $appData, '公共配置未下发场景生成数量上限');
assertContains('ProviderParameterGuard::generationCountMax($row, $interface)', $appData, '公共配置数量上限未按场景主模型接口能力收紧');
assertContains('min(10, intval(', $adapterSource, 'Provider 请求数量缺少防御性上限');
assertContains('array_slice(array_values($this->uniqueOutputs($outputs)), 0, $outputLimit)', $adapterSource, 'Provider 响应输出数量缺少上限');
assertContains('array_slice((array)($normalized[\'outputs\'] ?? []), 0, $outputLimit)', $persistence, '持久化入口未二次限制输出数量');
assertContains("\$expectedType = (string)(\$task['kind'] ?? '') === 'video' ? 'video' : 'image'", $persistence, '持久化结果未按任务类型限制图片或视频');
assertContains('MAX_IMAGE_DIMENSION = 8192', $persistence, '普通图片持久化缺少尺寸上限');
assertContains('MAX_IMAGE_PIXELS = 16_000_000', $persistence, '普通图片持久化缺少像素上限');
assertContains('self::assertSafeImageDimensions($imageInfo', $persistence, '图片结果未在持久化前统一校验尺寸');
assertContains('FfmpegCoverService::inspect($temp)', $persistence, '视频结果在上传租户存储前未校验真实容器与视频流');
assertContains("!empty(\$env['ffmpeg_ready']) && !empty(\$env['ffprobe_ready'])", $coverService, '视频任务没有同时要求 FFmpeg 与 FFprobe');
assertContains('MAX_VIDEO_PIXELS = 33_177_600', $coverService, '视频内容校验缺少解码像素上限');

$dimensions = new ReflectionMethod(ResultPersistenceService::class, 'assertSafeImageDimensions');
$dimensions->setAccessible(true);
assertSame([8000, 2000], $dimensions->invoke(null, [0 => 8000, 1 => 2000], 'invalid'), '安全边界内的供应商图片被错误拒绝');
assertThrows(
    fn() => $dimensions->invoke(null, [0 => 8193, 1 => 1], 'dimension rejected'),
    'dimension rejected',
    '供应商图片超长单边未被拒绝'
);
assertThrows(
    fn() => $dimensions->invoke(null, [0 => 8001, 1 => 2000], 'pixels rejected'),
    'pixels rejected',
    '供应商图片超总像素未被拒绝'
);

$adapter = new GenericProviderAdapter([]);
$normalize = new ReflectionMethod(GenericProviderAdapter::class, 'normalize');
$normalize->setAccessible(true);
$providerOutputs = [];
for ($i = 0; $i < 100; $i++) $providerOutputs[] = ['url' => 'https://example.com/output-' . $i . '.png'];
$normalized = $normalize->invoke($adapter, ['data' => $providerOutputs], ['params' => ['generate_count' => 1]]);
if (count((array)($normalized['outputs'] ?? [])) !== 1) {
    throw new RuntimeException('requested=1 时 Provider 的 100 个输出未被收敛为 1 个');
}

echo 'Generation safety contracts passed: bounded inputs, image dimensions, requested count and provider outputs', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertThrows(callable $callback, string $expectedMessage, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), $expectedMessage)) {
            throw new RuntimeException($message . ' actual=' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException($message);
}
