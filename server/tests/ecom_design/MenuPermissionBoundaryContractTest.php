<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$menuSql = file_get_contents($projectRoot . '/app/ecom_design/database/menu.sql') ?: '';
$permissions = json_decode(
    file_get_contents($projectRoot . '/app/ecom_design/config/permissions.json') ?: '',
    true,
    512,
    JSON_THROW_ON_ERROR
);
$menus = json_decode(
    file_get_contents($projectRoot . '/app/ecom_design/config/menus.json') ?: '',
    true,
    512,
    JSON_THROW_ON_ERROR
);
$manifest = json_decode(
    file_get_contents($projectRoot . '/app/ecom_design/manifest.json') ?: '',
    true,
    512,
    JSON_THROW_ON_ERROR
);

assertNotMatches(
    '/DELETE\b[^;]*`__PREFIX__tenant_system_role_menu`/is',
    $menuSql,
    '菜单模板重建不得删除存量租户角色授权'
);
$cleanupSql = matchSql(
    '/DELETE\s+scoped_menu\s+FROM\s+`__PREFIX__tenant_system_menu`.+?;/is',
    $menuSql,
    '未找到模板菜单清理语句'
);
assertMatches(
    '/WHERE\s+scoped_menu\.`tenant_id`\s*=\s*0\s+AND\s*\(/is',
    $cleanupSql,
    '菜单模板删除必须显式限制 tenant_id=0'
);
assertContains(
    "COALESCE(scoped_menu.`params`, '')",
    $cleanupSql,
    'PC 装修模板删除必须安全处理空参数'
);
assertContains(
    "COALESCE(parent_menu.`params`, '')",
    $cleanupSql,
    'PC 装修动作删除必须安全处理所属页面空参数'
);
assertContains(
    "LIKE '%\"app_code\":\"ecom_design\"%'",
    $cleanupSql,
    'PC 装修模板删除必须按精确 app_code 键值隔离'
);

$permissionCodes = array_column($permissions['permissions'] ?? [], 'code');
$menuPermissions = collectMenuPermissions($menus['menus'] ?? $menus);
foreach ($menuPermissions as $permission) {
    if (!str_starts_with($permission, 'app.ecom_design.')) {
        continue;
    }
    assertTrue(
        in_array($permission, $permissionCodes, true),
        '菜单权限未登记到 permissions.json: ' . $permission
    );
}
assertTrue(
    in_array('app.ecom_design.credit_log/lists', $permissionCodes, true),
    'permissions.json 缺少积分流水列表权限'
);
assertTrue(
    ($manifest['runtime']['real_ai_enabled'] ?? false) === true,
    'manifest 未声明真实 AI 已启用'
);
assertNotContains(
    'placeholder',
    (string)($manifest['runtime']['user_api_phase'] ?? ''),
    'manifest 用户 API 阶段仍标记为占位实现'
);
assertContains(
    '真实 AI',
    implode("\n", $manifest['phase1_capabilities'] ?? []),
    'manifest 能力清单未声明真实 AI 任务能力'
);

echo 'Menu/permission boundary contracts passed: template-only rebuild, tenant grants preserved, permission catalog complete', PHP_EOL;

/**
 * @param mixed $node
 * @return list<string>
 */
function collectMenuPermissions(mixed $node): array
{
    if (!is_array($node)) {
        return [];
    }

    $permissions = [];
    if (isset($node['permission']) && is_string($node['permission']) && $node['permission'] !== '') {
        $permissions[] = $node['permission'];
    }
    foreach ($node as $value) {
        if (is_array($value)) {
            array_push($permissions, ...collectMenuPermissions($value));
        }
    }

    return array_values(array_unique($permissions));
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    assertTrue(str_contains($haystack, $needle), $message . ': ' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    assertTrue(!str_contains($haystack, $needle), $message . ': ' . $needle);
}

function assertMatches(string $pattern, string $haystack, string $message): void
{
    assertTrue(preg_match($pattern, $haystack) === 1, $message);
}

function assertNotMatches(string $pattern, string $haystack, string $message): void
{
    assertTrue(preg_match($pattern, $haystack) !== 1, $message);
}

function matchSql(string $pattern, string $haystack, string $message): string
{
    $matched = preg_match($pattern, $haystack, $matches);
    assertTrue($matched === 1, $message);

    return (string)$matches[0];
}
