<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$manifestPath = $projectRoot . '/app/ecom_design/manifest.json';
$menuPath = $projectRoot . '/app/ecom_design/database/menu.sql';
$updatePath = $projectRoot . '/app/ecom_design/database/update.sql';

$manifest = json_decode((string)file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
$version = trim((string)($manifest['version'] ?? ''));
if ($version === '' || !preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    throw new RuntimeException('manifest.json 缺少有效的三段式版本号');
}

$quotedVersion = preg_quote($version, '/');
$menuSql = (string)file_get_contents($menuPath);
$updateSql = (string)file_get_contents($updatePath);

if (!preg_match(
    '/INSERT\s+IGNORE\s+INTO\s+`__PREFIX__app`\s*\([^;]*`version`[^;]*\)\s*VALUES\s*\([^;]*[\'\"]' . $quotedVersion . '[\'\"]/is',
    $menuSql
)) {
    throw new RuntimeException('menu.sql 新装应用记录未显式写入 manifest 版本 ' . $version);
}
if (!preg_match(
    '/UPDATE\s+`__PREFIX__app`\s+SET\s+.*?`version`\s*=\s*[\'\"]' . $quotedVersion . '[\'\"].*?WHERE\s+`code`\s*=\s*[\'\"]ecom_design[\'\"]\s*;/is',
    $menuSql
)) {
    throw new RuntimeException('menu.sql 幂等更新未回填 manifest 版本 ' . $version);
}
if (!preg_match(
    '/UPDATE\s+`__PREFIX__app`\s+SET\s+.*?`version`\s*=\s*[\'\"]' . $quotedVersion . '[\'\"].*?WHERE\s+`code`\s*=\s*[\'\"]ecom_design[\'\"].*?;/is',
    $updateSql
)) {
    throw new RuntimeException('update.sql 未幂等回填 manifest 版本 ' . $version);
}
$expectedUpdateTail = "UPDATE `__PREFIX__app`\n"
    . "SET `version` = '" . $version . "', `update_time` = UNIX_TIMESTAMP()\n"
    . "WHERE `code` = 'ecom_design' AND `version` <> '" . $version . "';";
if (!str_ends_with(str_replace("\r\n", "\n", rtrim($updateSql)), $expectedUpdateTail)) {
    throw new RuntimeException('update.sql 必须在全部迁移完成后才回填应用版本 ' . $version);
}
if (substr_count($updateSql, "SET `version` = '" . $version . "'") !== 1) {
    throw new RuntimeException('update.sql 应且只能在迁移末尾回填一次应用版本 ' . $version);
}

foreach (['menu.sql' => $menuSql, 'update.sql' => $updateSql] as $name => $sql) {
    if (preg_match('/`version`\s*=\s*[\'\"](?!' . $quotedVersion . '[\'\"])[0-9]+\.[0-9]+\.[0-9]+[\'\"]/', $sql, $match)) {
        throw new RuntimeException($name . ' 含与 manifest 不一致的 ecom_design 版本写入：' . $match[0]);
    }
}

echo 'App version consistency contracts passed: manifest, menu install seed and update backfill are ' . $version, PHP_EOL;
