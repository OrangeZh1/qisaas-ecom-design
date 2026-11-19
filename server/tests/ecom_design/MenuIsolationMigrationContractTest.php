<?php

declare(strict_types=1);

$root = dirname(__DIR__, 3);
$sql = readFileStrict($root . '/app/ecom_design/database/update.sql');

assertContains("menus.`perms` LIKE 'app.ecom_design%'", $sql, '升级 SQL 未按权限命名空间补应用归属');
assertContains("menus.`component` LIKE 'app/ecom_design/%'", $sql, '升级 SQL 未按组件命名空间补应用归属');
assertContains("COALESCE(menus.`params`, '')", $sql, '升级 SQL 未安全处理空菜单参数');
assertContains("LIKE '%\"app_code\":\"ecom_design\"%'", $sql, '升级 SQL 未按精确 app_code 键值补应用归属');
assertContains('`__PREFIX__tmp_ecom_orphan_menu`', $sql, '升级 SQL 未隔离收集残留菜单');
assertContains('grants.`id` IS NULL', $sql, '升级 SQL 未限定只清理未安装电商应用的租户');
assertContains('DELETE role_menus', $sql, '升级 SQL 未先清理残留角色菜单关系');

echo "Ecom menu isolation migration contracts passed\n";

function readFileStrict(string $path): string
{
    $content = file_get_contents($path);
    if (!is_string($content)) {
        throw new RuntimeException('无法读取文件：' . $path);
    }
    return $content;
}

function assertContains(string $needle, string $actual, string $message): void
{
    if (!str_contains($actual, $needle)) {
        throw new RuntimeException($message);
    }
}
