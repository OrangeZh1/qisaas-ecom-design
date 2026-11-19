<?php
declare(strict_types=1);

use app\ecom_design\service\RatioService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require $serverRoot . '/app/ecom_design/service/RatioService.php';

assertTrue(RatioService::isValid('5:7', 'image'), '租户自建5:7比例未被接受');
assertTrue(RatioService::isValid('1.5:2', 'image'), '合法小数比例未被接受');
assertTrue(RatioService::isValid('slice', 'image'), '详情切片规格未被接受');
assertTrue(!RatioService::isValid('slice', 'video'), '视频错误接受了详情切片规格');
assertTrue(!RatioService::isValid('0:7', 'image'), '零宽比例未被拒绝');

$studio = file_get_contents($projectRoot . '/pc/src/components/studio/GenerationStudio.vue') ?: '';
$appData = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$resolver = file_get_contents($serverRoot . '/app/ecom_design/service/SkillResolverService.php') ?: '';
$resultStorage = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$exportStorage = file_get_contents($serverRoot . '/app/ecom_design/service/ExportPackageService.php') ?: '';

assertContains('if (sceneCodes.length) return materialSpecs', $studio, '场景明确规格仍可能被平台比例二次裁剪');
assertContains('aspectRatio: `${width} / ${height}`', $studio, 'PC没有为任意合法比例生成动态画布比例');
assertNotContains("?? 'aspect-square'", $studio, '未知租户比例仍回退成方图');
assertContains("'is_custom'", $appData, '规格API没有标记租户自建规格');
assertContains('assertSpecAllowed', $resolver, '服务端未校验场景允许规格');
assertContains('StorageConfigService::getUploadConfig()', $resultStorage, '生成结果未使用框架站点存储配置');
assertContains('StorageConfigService::formatTenantUploadDir', $resultStorage, '生成结果未使用租户隔离目录');
assertContains('CURLOPT_FOLLOWLOCATION => false', $resultStorage, '供应商结果下载仍允许未校验重定向');
assertContains('uploadPackage', $exportStorage, 'ZIP导出包未上传到站点存储');
assertContains('StorageConfigService::getUploadConfig()', $exportStorage, 'ZIP导出未继承站点云存储配置');

echo 'Ratio/storage contracts passed: custom ratio authority, dynamic canvas, tenant-aware cloud storage', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertTrue(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}
