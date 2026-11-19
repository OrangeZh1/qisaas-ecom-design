<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$checked = 0;
foreach (['install.sql', 'menu.sql', 'update.sql'] as $name) {
    $path = $projectRoot . '/app/ecom_design/database/' . $name;
    $sql = file_get_contents($path);
    if (!is_string($sql) || $sql === '') {
        throw new RuntimeException($name . ' 不存在或为空');
    }
    if (str_starts_with($sql, "\xEF\xBB\xBF")) {
        throw new RuntimeException($name . ' 含 UTF-8 BOM，可能导致首条 SQL 执行失败');
    }
    if (preg_match_all('/`ed_[A-Za-z0-9_]+`/', $sql, $matches) > 0) {
        throw new RuntimeException($name . ' 仍含未适配客户数据库前缀的应用表：' . implode(', ', array_slice(array_unique($matches[0]), 0, 8)));
    }
    if ($name !== 'menu.sql' && !str_contains($sql, '`__PREFIX__ed_')) {
        throw new RuntimeException($name . ' 未使用框架 __PREFIX__ 应用表占位符');
    }
    $checked++;
}

foreach (['install.sql', 'update.sql'] as $name) {
    $sql = file_get_contents($projectRoot . '/app/ecom_design/database/' . $name) ?: '';
    if (preg_match('/^\s*(?:ALTER\s+TABLE|CREATE\s+(?:UNIQUE\s+)?INDEX|DROP\s+(?:TABLE|INDEX))\b/im', $sql, $match)) {
        throw new RuntimeException($name . ' 仍含未通过 information_schema + PREPARE 守卫的原生 DDL：' . trim($match[0]));
    }
    if (!str_contains($sql, 'information_schema.COLUMNS') || !str_contains($sql, 'information_schema.STATISTICS')) {
        throw new RuntimeException($name . ' 缺少列与索引的幂等迁移守卫');
    }
}

$menuSql = file_get_contents($projectRoot . '/app/ecom_design/database/menu.sql') ?: '';
if (!str_contains($menuSql, 'WHERE @email_config_menu_id IS NOT NULL;')
    || preg_match('/VALUES\s*\(\s*0\s*,\s*@email_config_menu_id\b/is', $menuSql)) {
    throw new RuntimeException('menu.sql 在邮箱父菜单缺失时仍可能插入 pid=NULL 的权限动作');
}

foreach (['install.sql', 'update.sql'] as $name) {
    $sql = file_get_contents($projectRoot . '/app/ecom_design/database/' . $name) ?: '';
    if (!preg_match(
        "/SET `extra_config` = REPLACE\(`extra_config`, '\"unit\":\"task\"', '\"unit\":\"image\"'\)\s+WHERE `task_type` = 'detail_page'\s+AND BINARY `extra_config` = BINARY '\{\"phase\":\"phase1_placeholder\".+\"unit\":\"task\".+\}';/s",
        $sql
    )) {
        throw new RuntimeException($name . ' 的详情长图计费迁移未锁定完整旧默认指纹');
    }
}

echo 'SQL contracts passed: ' . $checked . ' files are BOM-free, tenant-prefix safe, install/update DDL is guarded and optional menu parents are safe', PHP_EOL;
