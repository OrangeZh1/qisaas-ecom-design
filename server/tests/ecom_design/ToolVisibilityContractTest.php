<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);

$appData = readSource($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php');
$materialLogic = readSource($serverRoot . '/app/tenantapi/logic/app/ecom_design/MaterialTypeLogic.php');
$materialValidate = readSource($serverRoot . '/app/tenantapi/validate/app/ecom_design/MaterialTypeValidate.php');
$materialLists = readSource($serverRoot . '/app/tenantapi/lists/app/ecom_design/MaterialTypeLists.php');
$defaultService = readSource($serverRoot . '/app/ecom_design/service/TenantDefaultDataService.php');
$toolsView = readSource($projectRoot . '/pc/src/views/ToolsView.vue');
$homeView = readSource($projectRoot . '/pc/src/views/HomeView.vue');
$appView = readSource($projectRoot . '/pc/src/App.vue');
$pcService = readSource($projectRoot . '/pc/src/services/ecomDesign.ts');
$tenantView = readSource($projectRoot . '/tenant/ecom_design/views/material-type/index.vue');
$menuJson = readSource($projectRoot . '/app/ecom_design/config/menus.json');
$menuSql = readSource($projectRoot . '/app/ecom_design/database/menu.sql');
$installSql = readSource($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = readSource($projectRoot . '/app/ecom_design/database/update.sql');
$materialTarget = sourceSection($appData, 'private static function materialTarget', 'private static function specs');

foreach (['/analysis', '/tools/background-remove', '/tools/ai-fashion'] as $route) {
    assertContains("'{$route}'", $materialLogic, '工具配置后端未允许特殊工具路由');
    assertContains($route, $materialValidate, '工具配置验证器未允许特殊工具路由');
    assertContains("'{$route}'", $materialTarget, 'PC公共配置未保留特殊工具路由');
}

foreach ([$installSql, $updateSql] as $sql) {
    assertContains("(0,'page_analysis','页面分析打分'", $sql, '页面分析没有纳入租户工具开关种子');
    assertContains("(0,'background_remove','AI 智能抠图'", $sql, '智能抠图没有纳入租户工具开关种子');
}

assertContains('protected bool $seedFromSystem = true;', $materialLists, '工具列表打开时不会补齐租户默认工具');
assertContains('[EdMaterialType::class, [\'code\']]', $defaultService, '租户默认数据未包含工具配置');
assertContains('including a soft-deleted', $defaultService, '升级没有声明保留客户停用或删除决策');
assertContains('self::tenantRows(EdMaterialType::class)', $appData, 'PC工具列表未按当前租户启用状态读取');

assertContains('"title": "工具开关"', $menuJson, '应用菜单未暴露工具开关');
assertContains('"app.ecom_design.material_type/status"', $menuJson, '工具开关菜单缺少最小状态权限');
assertContains("'工具开关'", $menuSql, '升级菜单未创建工具开关入口');
assertContains("'app.ecom_design.material_type/status'", $menuSql, '升级菜单未创建工具启停权限');
assertContains('AI 工具开关', $tenantView, '租户页未明确工具开关用途');
assertContains(':loading="Boolean(statusSaving[row.id])"', $tenantView, '工具切换缺少保存中状态');
assertContains('row.status = targetStatus === 1 ? 0 : 1', $tenantView, '工具切换失败不会恢复原状态');

assertContains('const tools = ref<CreationTool[]>([])', $toolsView, '工具页仍可能在配置返回前闪现全部内置工具');
assertContains('buildCreationTools(await loadPublicContent(true))', $toolsView, '工具页未强制读取最新租户配置');
assertContains('tools.value = []', $toolsView, '工具配置失败时没有 fail-closed');
assertNotContains('aiTools', $toolsView, '工具页仍使用不受租户开关控制的内置列表');
assertNotContains('withPageAnalysis', $toolsView, '页面分析仍被绕过后台开关强制插入');

assertContains("const tools = ref<Array<Pick<CreationTool, 'code' | 'label' | 'icon' | 'to'>>>([])", $homeView, '首页仍会预先展示全部内置工具');
assertContains("widgetEnabled('pc-creation-tools') && visibleTools.length", $homeView, '全部工具停用后首页仍保留空工具区');
assertNotContains('defaultTools', $homeView, '首页配置为空时仍会回退全部内置工具');
assertNotContains("from '@/data/tools'", $homeView, '首页仍依赖不受租户控制的内置工具');

assertContains('const searchTools = ref<CreationTool[]>([])', $appView, '全局搜索仍可能预先展示全部内置工具');
assertContains('items: searchTools.value.map', $appView, '全局搜索工具未按租户启用列表生成');
assertContains("item.to !== '/analysis' || searchTools.value.some", $appView, '关闭页面分析后全局搜索仍保留快捷入口');
assertNotContains("from '@/data/tools'", $appView, '全局搜索仍依赖不受租户控制的内置工具');

assertContains("cache: 'no-store'", $pcService, 'PC公共配置可能被浏览器缓存而延迟工具开关生效');
assertNotContains('backgroundRemovalTool', $pcService, '智能抠图仍被绕过后台开关强制插入');
assertContains("item.code === 'viral_video_remix'", $pcService, '视频复刻入口参数在工具过滤后丢失');

echo "Tool visibility contracts passed: tenant switches, full tool coverage and fail-closed PC rendering\n";

function readSource(string $path): string
{
    $source = file_get_contents($path);
    if (!is_string($source) || $source === '') {
        throw new RuntimeException('源码不存在或为空：' . $path);
    }
    return $source;
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' unexpected=' . $needle);
    }
}

function sourceSection(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = strpos($source, $end, $startAt === false ? 0 : $startAt);
    if ($startAt === false || $endAt === false || $endAt <= $startAt) {
        throw new RuntimeException('无法提取源码契约区段：' . $start);
    }
    return substr($source, $startAt, $endAt - $startAt);
}
