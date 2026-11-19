<?php

require_once __DIR__ . '/../../app/ecom_design/service/AnalysisWatermarkService.php';

use app\ecom_design\service\AnalysisWatermarkService;

$defaults = AnalysisWatermarkService::defaults();
assertSameWatermark(0, $defaults['enabled'] ?? null, '水印默认必须关闭');
assertSameWatermark('text', $defaults['mode'] ?? null, '默认配置模式应保持可编辑的文字模式');

foreach (['text', 'image', 'both'] as $mode) {
    $normalized = AnalysisWatermarkService::normalize([
        'enabled' => 1,
        'mode' => $mode,
        'text_content' => '租户报告',
        'text_opacity' => 0,
        'text_position' => 'top-left',
        'image_url' => 'uploads/tenant/8/watermark.png',
        'image_opacity' => 100,
        'image_position' => 'bottom-right',
    ], true);
    assertSameWatermark($mode, $normalized['mode'], '三种水印模式没有原样保留：' . $mode);
    assertSameWatermark(0, $normalized['text_opacity'], '文字透明度下边界错误');
    assertSameWatermark(100, $normalized['image_opacity'], '图片透明度上边界错误');
    assertSameWatermark('uploads/tenant/8/watermark.png', $normalized['image_uri'], '图片素材地址没有进入待授权校验字段');
}

$positions = [
    'top-left', 'top-center', 'top-right',
    'middle-left', 'middle-center', 'middle-right',
    'bottom-left', 'bottom-center', 'bottom-right',
];
foreach ($positions as $position) {
    $normalized = AnalysisWatermarkService::normalize([
        'text_position' => $position,
        'image_position' => $position,
    ], false);
    assertSameWatermark($position, $normalized['text_position'], '文字九宫格位置丢失：' . $position);
    assertSameWatermark($position, $normalized['image_position'], '图片九宫格位置丢失：' . $position);
}

assertThrowsWatermark(
    fn() => AnalysisWatermarkService::normalize(['enabled' => 1, 'mode' => 'text', 'text_content' => ''], true),
    '启用文字水印时必须填写水印文字',
    '启用仅文字模式时允许空内容'
);
assertThrowsWatermark(
    fn() => AnalysisWatermarkService::normalize(['enabled' => 1, 'mode' => 'image', 'image_url' => ''], true),
    '启用图片水印时必须选择水印素材',
    '启用仅图片模式时允许空素材'
);
assertThrowsWatermark(
    fn() => AnalysisWatermarkService::normalize(['text_opacity' => 101], true),
    '文字水印透明度必须在0-100之间',
    '文字透明度上溢没有失败关闭'
);
assertThrowsWatermark(
    fn() => AnalysisWatermarkService::normalize(['image_position' => 'outside'], true),
    '图片水印位置无效',
    '非法图片位置没有失败关闭'
);

$root = dirname(__DIR__, 3);
$serviceSource = file_get_contents($root . '/server/app/ecom_design/service/AnalysisWatermarkService.php');
$appLogicSource = file_get_contents($root . '/server/app/api/logic/app/ecom_design/AppDataLogic.php');
$controllerSource = file_get_contents($root . '/server/app/tenantapi/controller/app/ecom_design/AnalysisWatermarkController.php');
$menuSource = file_get_contents($root . '/app/ecom_design/config/menus.json');
$permissionSource = file_get_contents($root . '/app/ecom_design/config/permissions.json');
$updateSql = file_get_contents($root . '/app/ecom_design/database/update.sql');

assertContainsWatermark("CONFIG_NAME = 'ecom_design_analysis_watermark'", $serviceSource, '水印没有独立租户配置键');
assertContainsWatermark("withoutGlobalScope(['tenantId'])", $serviceSource, '图片素材校验没有显式租户边界');
assertContainsWatermark("->where('tenant_id', \$tenantId)", $serviceSource, '图片素材校验没有限制当前租户');
assertContainsWatermark("FileEnum::IMAGE_TYPE", $serviceSource, '图片素材校验没有限制图片类型');
assertContainsWatermark("FileService::setFileUrl", $serviceSource, '管理端图片 URL 没有收敛为素材 URI');
assertNotContainsWatermark('public_path', $serviceSource, '水印配置向前台泄露了服务器本地路径');
assertContainsWatermark("'analysis_watermark' => AnalysisWatermarkService::publicConfig", $appLogicSource, 'PC 初始化接口没有下发安全水印配置');

$createStart = strpos($appLogicSource, 'public static function createAnalysis');
$createEnd = strpos($appLogicSource, 'public static function taskLists', $createStart);
$createSource = substr($appLogicSource, $createStart, $createEnd - $createStart);
assertNotContainsWatermark('AnalysisWatermarkService', $createSource, 'AI 分析创建链路错误读取了水印配置');
assertNotContainsWatermark('watermark', strtolower($createSource), 'AI 原图请求链路被水印字段污染');

assertContainsWatermark('AnalysisWatermarkValidate', $controllerSource, '后台保存接口没有严格验证参数');
assertContainsWatermark('app.ecom_design.analysis_watermark/detail', $menuSource, '安装菜单缺少水印查看权限');
assertContainsWatermark('app.ecom_design.analysis_watermark/save', $permissionSource, '权限清单缺少水印保存权限');
assertContainsWatermark("app/ecom_design/analysis-watermark/index", $updateSql, '升级 SQL 没有补齐水印后台页面');
assertContainsWatermark('NOT EXISTS', $updateSql, '水印菜单迁移缺少幂等保护');

echo "Analysis watermark contracts passed: default off, 3 modes, 9 positions, tenant-owned image boundary, AI source isolated\n";

function assertSameWatermark($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '，expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function assertContainsWatermark(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertNotContainsWatermark(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertThrowsWatermark(callable $callback, string $expectedMessage, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), $expectedMessage)) return;
        throw new RuntimeException($message . '，实际错误：' . $e->getMessage());
    }
    throw new RuntimeException($message);
}
