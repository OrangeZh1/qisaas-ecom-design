<?php
declare(strict_types=1);

use app\ecom_design\service\ExportPackageService;

require dirname(__DIR__, 2) . '/app/ecom_design/service/ExportPackageService.php';

$serviceSource = file_get_contents(dirname(__DIR__, 2) . '/app/ecom_design/service/ExportPackageService.php') ?: '';
$logicSource = file_get_contents(dirname(__DIR__, 2) . '/app/api/logic/app/ecom_design/ExportLogic.php') ?: '';

$normalizePath = privateMethod('normalizeRelativePath');
$pathWithin = privateMethod('pathWithin');
$decodeIds = privateMethod('decodeResultIds');
$resultExtension = privateMethod('resultExtension');
$assertItemSize = privateMethod('assertItemSize');
$localPublicPath = privateMethod('localPublicPath');

assertSame('12/34/package.zip', $normalizePath->invoke(null, '12\\34/package.zip'), '安全相对路径归一化失败');
foreach (['../package.zip', '12/../../package.zip', '/absolute/package.zip', 'C:\\package.zip', "safe\0bad.zip"] as $unsafePath) {
    assertSame('', $normalizePath->invoke(null, $unsafePath), '未拒绝越界或绝对路径');
}
assertSame(
    'uploads/ecom_design/export-packages/12/package.zip',
    ExportPackageService::storagePackagePath('/uploads/ecom_design/export-packages/12/package.zip'),
    '合法远程存储导出包路径被拒绝'
);
foreach ([
    'uploads/ecom_design/export-packages/../secret.zip',
    'uploads/ecom_design/export-packages/%2e%2e/secret.zip',
    'uploads/other/package.zip',
] as $unsafeStoragePath) {
    assertSame('', ExportPackageService::storagePackagePath($unsafeStoragePath), '远程存储导出包路径可越界');
}

assertTrue($pathWithin->invoke(null, 'C:/runtime/export/1/a.zip', 'C:/runtime/export'), '子路径被误判为越界');
assertTrue(!$pathWithin->invoke(null, 'C:/runtime/export-evil/a.zip', 'C:/runtime/export'), '相似前缀路径未被拒绝');

assertSame([1, 2], $decodeIds->invoke(null, [1, '2', 2]), '结果ID去重失败');
assertThrows(fn() => $decodeIds->invoke(null, [1, 'https://example.test/a.jpg']), '结果ID快照接受了URL');
assertSame('png', $resultExtension->invoke(null, 'image', 'uploads/a.png?x=1'), '图片扩展名识别失败');
assertSame('mp4', $resultExtension->invoke(null, 'video', 'uploads/a.exe'), '视频非法扩展名未回退');
assertThrows(fn() => $assertItemSize->invoke(null, 0), '空文件未被拒绝');
assertThrows(fn() => $assertItemSize->invoke(null, 536870913), '超大单文件未被拒绝');

$fixture = 'resource/image/ecom_design/home/cases/taobao-main.webp';
$fixturePath = realpath(public_path() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $fixture));
assertTrue(is_string($fixturePath) && $fixturePath !== '', '站内素材测试文件不存在');
assertSame($fixturePath, $localPublicPath->invoke(null, $fixture), '相对站内素材路径识别失败');
assertSame($fixturePath, $localPublicPath->invoke(null, '/' . $fixture . '?v=1'), '站点根路径素材识别失败');
foreach (['//server/share.webp', '/../secret.webp', '/%2e%2e/secret.webp', 'C:\\secret.webp'] as $unsafeSource) {
    assertSame('', $localPublicPath->invoke(null, $unsafeSource), '未拒绝不安全的站内素材路径');
}
assertContains("OutboundUrlGuard::inspect(\$url, '导出源文件', true)", $serviceSource, '远程导出未默认兼容 HTTP/HTTPS');
assertContains("CURLOPT_RESOLVE => [\$resolvedTarget['resolve']]", $serviceSource, '远程导出未固定安全校验后的DNS结果');
assertContains('CURLPROTO_HTTP | CURLPROTO_HTTPS', $serviceSource, '远程导出 cURL 未同步兼容 HTTP/HTTPS');
assertContains('self::storagePackagePath($relativePath)', $serviceSource, '远程存储删除路径未复用安全归一化');

foreach ([
    'private const CREATE_WINDOW_SECONDS = 600;',
    'private const USER_ACTIVE_LIMIT = 3;',
    'private const TENANT_ACTIVE_LIMIT = 50;',
    'private const USER_DAILY_ITEM_BUDGET = 500;',
    'private const TENANT_DAILY_ITEM_BUDGET = 10000;',
    'sort($ids, SORT_NUMERIC);',
    'SELECT GET_LOCK(?, 3)',
    "->where('status', 'ready')",
    "->whereIn('status', ['queued', 'packing'])",
    "->where('expire_time', '>', time())",
    'ExportPackageService::storagePackagePath($filePath)',
    'dailyRecordedItems',
] as $marker) {
    assertContains($marker, $logicSource, '导出创建防滥用契约缺失');
}
assertAtLeastOccurrences('self::findReusableRecord(', $logicSource, 2, '新建与重打包未同时复用同结果集任务');
if (preg_match_all('/self::consumeCreateRate\(\$tenantId, \$userId\);\s+\$reusable = self::findReusableRecord\(/', $logicSource) < 2) {
    throw new RuntimeException('同结果集复用绕过了新建或重打包的十分钟请求频控');
}
assertAtLeastOccurrences('self::acquireCreateLock(', $logicSource, 2, '新建与重打包未同时进入租户原子锁');
assertAtLeastOccurrences('self::assertActiveCapacity(', $logicSource, 2, '新建与重打包未同时限制活跃任务');
assertAtLeastOccurrences('self::consumeCreateRate(', $logicSource, 2, '新建与重打包未同时执行十分钟频控');
assertAtLeastOccurrences('self::reserveDailyBudget(', $logicSource, 2, '新建与重打包未同时预留每日预算');
assertAtLeastOccurrences('self::rollbackDailyBudget($budget);', $logicSource, 2, '新建或重打包失败时未回滚每日预算');

echo 'Export package contracts passed: ids, path boundary, local source, extension, size and anti-abuse limits', PHP_EOL;

function privateMethod(string $name): ReflectionMethod
{
    $method = new ReflectionMethod(ExportPackageService::class, $name);
    $method->setAccessible(true);
    return $method;
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertTrue(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

function assertThrows(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertAtLeastOccurrences(string $needle, string $haystack, int $minimum, string $message): void
{
    if (substr_count($haystack, $needle) < $minimum) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function public_path(): string
{
    return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'public';
}
