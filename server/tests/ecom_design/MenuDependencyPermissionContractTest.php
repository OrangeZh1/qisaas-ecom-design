<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
$menu = file_get_contents($root . '/app/ecom_design/database/menu.sql') ?: '';
$update = file_get_contents($root . '/app/ecom_design/database/update.sql') ?: '';
$showcase = file_get_contents($root . '/tenant/ecom_design/views/showcase-case/index.vue') ?: '';
$videoStyle = file_get_contents($root . '/tenant/ecom_design/views/video-style/index.vue') ?: '';

$required = [
    'app.ecom_design.ai_interface/options',
    'app.ecom_design.ai_model/options',
    'app.ecom_design.spec/options',
    'app.ecom_design.package/options',
    'app.ecom_design.industry/options',
    'app.ecom_design.detail_segment/options',
    'app.ecom_design.platform/options',
    'app.ecom_design.pc_category/options',
    'app.ecom_design.skill_type/options',
    'app.ecom_design.material_type/options',
];
foreach ($required as $permission) {
    assertContains($permission, $menu, '安装菜单缺少页面依赖动作');
    assertContains($permission, $update, '升级脚本缺少页面依赖动作');
}
assertContains('existing_dependency.`tenant_id` = pages.`tenant_id`', $update, '依赖动作迁移缺少租户幂等边界');
assertContains('existing_dependency.`pid` = pages.`id`', $update, '依赖动作迁移缺少页面父级边界');
assertContains('INSERT IGNORE INTO `__PREFIX__tenant_system_role_menu`', $update, '已有页面角色未继承必需只读选项');
assertContains('BINARY actions.`perms` = BINARY dependencies.`perms`', $update, '角色继承未按页面依赖执行跨排序规则精确匹配');
assertContains("COALESCE(pages.`params`, '')", $update, 'PC 装修依赖授权未隔离空参数');
assertContains("LIKE '%\"app_code\":\"ecom_design\"%'", $update, 'PC 装修依赖授权未按精确 app_code 键值隔离应用');
assertNotContains('platformLists(', $showcase, '精选案例仍要求跨资源平台列表写域权限');
assertNotContains('platformLists(', $videoStyle, '视觉风格仍要求跨资源平台列表写域权限');
assertContains('loadPlatformOptionsApi({ status: 1 })', $showcase, '精选案例未改用最小只读平台选项');
assertContains('loadPlatformOptionsApi({ status: 1 })', $videoStyle, '视觉风格未改用最小只读平台选项');

echo 'Menu dependency permission contracts passed: option nodes, tenant-safe migration, least-privilege consumers', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}
