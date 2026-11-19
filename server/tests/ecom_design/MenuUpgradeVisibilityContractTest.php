<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$menus = json_decode(
    readSource($projectRoot . '/app/ecom_design/config/menus.json'),
    true,
    512,
    JSON_THROW_ON_ERROR
);
$menuSql = readSource($projectRoot . '/app/ecom_design/database/menu.sql');
$installSql = readSource($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = readSource($projectRoot . '/app/ecom_design/database/update.sql');

$toolMenu = findMenuByCode($menus, 'app.ecom_design.material_type');
assertSame('工具开关', $toolMenu['title'] ?? null, 'menus.json 工具菜单标题不一致');
assertSame('app/ecom_design/material-type/index', $toolMenu['path'] ?? null, 'menus.json 工具菜单组件不一致');
assertSame('app.ecom_design.material_type/lists', $toolMenu['permission'] ?? null, 'menus.json 工具菜单列表权限不一致');
assertSame(150, $toolMenu['sort'] ?? null, 'menus.json 工具菜单排序不一致');
assertSame(
    ['app.ecom_design.material_type/status'],
    array_values(array_map(static fn(array $action): string => (string)($action['code'] ?? ''), $toolMenu['actions'] ?? [])),
    '工具开关只能声明最小 status 动作'
);

$canonicalPage = "'C', '工具开关', 'el-icon-Switch', 150, 'app.ecom_design.material_type/lists', 'ecom-design-material-type', 'app/ecom_design/material-type/index'";
$canonicalAction = "'A', '工具启用或停用', '', 1, 'app.ecom_design.material_type/status'";
assertContains($canonicalPage, $menuSql, 'menu.sql 缺少规范工具页面');
assertContains($canonicalAction, $menuSql, 'menu.sql 缺少规范工具状态动作');

$upgrade = sourceSection(
    $updateSql,
    '-- 2026-08-02 存量升级补齐“内容运营 > 工具开关”。',
    '-- 为存量租户补齐页面运行所需的跨资源只读选项动作。'
);
assertContains($canonicalPage, $upgrade, 'update.sql 工具页面与 menu.sql 不一致');
assertContains($canonicalAction, $upgrade, 'update.sql 工具状态动作与 menu.sql 不一致');
assertContains("SELECT 0, @ecom_tool_template_parent_id, 'C', '工具开关'", $upgrade, '升级未补系统模板页面');
assertContains("SELECT tenant_scope.`tenant_id`, content_dirs.`id`, 'C', '工具开关'", $upgrade, '升级未补存量租户页面');
assertContains("SELECT 0, @ecom_tool_template_page_id, 'A', '工具启用或停用'", $upgrade, '升级未补系统模板状态动作');
assertContains("SELECT tenant_scope.`tenant_id`, tool_pages.`id`, 'A', '工具启用或停用'", $upgrade, '升级未补存量租户状态动作');

// 首装和升级都必须落下本次新增的两个工具种子；菜单模板则由 menu.sql 与根 update.sql 分别负责。
foreach (['install.sql' => $installSql, 'update.sql' => $updateSql] as $sqlName => $sql) {
    assertContains("(0,'page_analysis','页面分析打分'", $sql, $sqlName . ' 缺少页面分析工具种子');
    assertContains("(0,'background_remove','AI 智能抠图'", $sql, $sqlName . ' 缺少智能抠图工具种子');
}
assertContains('应用更新只执行根目录 update.sql', $upgrade, '升级脚本没有记录菜单遗漏的执行链根因');

// 幂等边界必须同时包含模板 tenant_id=0 与当前租户 tenant_id，不能只凭全局 perms/component 判断。
assertContains('existing_tool_page.`tenant_id` = 0', $upgrade, '模板页面幂等判断缺少 tenant_id=0');
assertContains('existing_tool_page.`tenant_id` = tenant_scope.`tenant_id`', $upgrade, '租户页面幂等判断缺少租户边界');
assertContains('existing_tool_action.`tenant_id` = 0', $upgrade, '模板动作幂等判断缺少 tenant_id=0');
assertContains('existing_tool_action.`tenant_id` = tenant_scope.`tenant_id`', $upgrade, '租户动作幂等判断缺少租户边界');
assertTrue(substr_count($upgrade, 'NOT EXISTS (') >= 6, '工具菜单迁移缺少可重复执行保护');

// 租户范围来自 tenant_app + app.code + 未删除租户，且本迁移只消费该白名单临时表。
$activeTenantSeed = sourceSection(
    $updateSql,
    '-- v1.4.1 只为仍存在且确实授权了电商设计应用的租户补种；软删除租户不参与任何后续回填。',
    "INSERT IGNORE INTO `__PREFIX__ed_ai_interface`"
);
assertContains('FROM `__PREFIX__tenant_app` AS grants', $activeTenantSeed, '有效租户范围未从 tenant_app 授权关系生成');
assertContains("installed_app.`code` = 'ecom_design'", $activeTenantSeed, '有效租户范围未限制 ecom_design');
assertContains('COALESCE(active_tenant.`delete_time`, 0) = 0', $activeTenantSeed, '有效租户范围包含已删除租户');
assertTrue(substr_count($upgrade, 'ecom_v141_active_tenant') >= 6, '工具菜单迁移没有持续使用已安装租户白名单');

// 模板页面与动作都进入 app_menu，否则 UpdateService 无法识别并增量同步。
$appMenuGrant = matchSql(
    '/INSERT\s+IGNORE\s+INTO\s+`__PREFIX__app_menu`\s*\(`app_id`,\s*`menu_id`\)[\s\S]*?tool_menus\.`tenant_id`\s*=\s*0[\s\S]*?;/i',
    $upgrade,
    '升级缺少工具模板 app_menu 映射'
);
assertContains("tool_menus.`component` = 'app/ecom_design/material-type/index'", $appMenuGrant, 'app_menu 未映射工具页面');
assertContains("tool_menus.`perms` = 'app.ecom_design.material_type/status'", $appMenuGrant, 'app_menu 未映射工具状态动作');
assertContains("WHERE `code` = 'ecom_design'", $upgrade, 'app_menu 映射未从 ecom_design 应用 ID 派生');

// 角色可见性：系统管理员延续全权限；普通角色只能沿用历史显式 lists/status，不能从相邻页面猜权限。
preg_match_all(
    '/INSERT\s+IGNORE\s+INTO\s+`__PREFIX__tenant_system_role_menu`\s*\(`role_id`,\s*`menu_id`\)[\s\S]*?;/i',
    $upgrade,
    $roleGrantMatches
);
$roleGrants = $roleGrantMatches[0] ?? [];
assertSame(3, count($roleGrants), '工具菜单迁移的角色授权语句数量异常');

$systemAdminGrant = $roleGrants[0];
assertContains("system_roles.`name` = '系统管理员'", $systemAdminGrant, '新页面未授予框架全权限系统管理员');
assertContains('system_roles.`tenant_id` = tenant_scope.`tenant_id`', $systemAdminGrant, '系统管理员授权未限制已安装租户');
assertContains("tool_menus.`component` = 'app/ecom_design/material-type/index'", $systemAdminGrant, '系统管理员未获得工具页面');
assertContains("tool_menus.`perms` = 'app.ecom_design.material_type/status'", $systemAdminGrant, '系统管理员未获得工具状态动作');

$explicitPageGrant = $roleGrants[1];
assertContains("granted_menus.`perms` IN (", $explicitPageGrant, '普通角色页面授权未要求历史显式权限');
assertContains("'app.ecom_design.material_type/lists'", $explicitPageGrant, '历史列表权限没有恢复页面可见性');
assertContains("'app.ecom_design.material_type/status'", $explicitPageGrant, '历史状态权限没有恢复页面可见性');
assertContains("canonical_pages.`component` = 'app/ecom_design/material-type/index'", $explicitPageGrant, '历史权限没有映射到规范页面');

$explicitActionGrant = $roleGrants[2];
assertContains("granted_actions.`perms` = 'app.ecom_design.material_type/status'", $explicitActionGrant, '普通角色状态授权未要求历史显式状态权限');
assertContains("canonical_actions.`perms` = 'app.ecom_design.material_type/status'", $explicitActionGrant, '历史状态权限没有映射到规范动作');
assertNotContains('pc_category', implode("\n", $roleGrants), '升级错误地从类目角色推断工具写权限');
assertNotContains('showcase_case', implode("\n", $roleGrants), '升级错误地从案例角色推断工具写权限');

echo "Menu upgrade visibility contracts passed: template and installed-tenant sync, app ownership, least-privilege role grants\n";

function readSource(string $path): string
{
    $source = file_get_contents($path);
    if (!is_string($source) || $source === '') {
        throw new RuntimeException('源码不存在或为空：' . $path);
    }
    return $source;
}

/** @return array<string, mixed> */
function findMenuByCode(array $node, string $code): array
{
    if (($node['code'] ?? null) === $code) {
        return $node;
    }
    foreach ($node as $value) {
        if (!is_array($value)) {
            continue;
        }
        $found = findMenuByCode($value, $code);
        if ($found !== []) {
            return $found;
        }
    }
    return [];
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

function matchSql(string $pattern, string $source, string $message): string
{
    $matched = preg_match($pattern, $source, $matches);
    assertTrue($matched === 1, $message);
    return (string)($matches[0] ?? '');
}

function assertContains(string $needle, string $haystack, string $message): void
{
    assertTrue(str_contains($haystack, $needle), $message . ' missing=' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    assertTrue(!str_contains($haystack, $needle), $message . ' unexpected=' . $needle);
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    assertTrue($expected === $actual, $message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
