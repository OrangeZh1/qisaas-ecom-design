<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$install = file_get_contents($projectRoot . '/app/ecom_design/database/install.sql') ?: '';
$update = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql') ?: '';

$requiredInstallGuards = [
    'BINARY `skill_code` = BINARY `code`',
    'BINARY `task_type` = BINARY `code`',
    'BINARY `skill_type_code` = BINARY `code`',
    'BINARY interfaces.`code` = BINARY models.`interface_code`',
    'BINARY CONCAT(\'"\', legacy.`legacy_model_code`, \'"\')',
    'BINARY COALESCE(scenes.`extra_config`, \'\')',
    'BINARY scenes.`extra_config`',
    'BINARY \'"builtin_image"\'',
];
$requiredUpdateGuards = [
    'BINARY `skill_code` = BINARY `code`',
    'BINARY `task_type` = BINARY `code`',
    'BINARY `skill_type_code` = BINARY `code`',
    'BINARY system_scene.`code` = BINARY tenant_scene.`code`',
    'BINARY tenant_scene.`skill_code` = BINARY tenant_scene.`code`',
    'BINARY tenant_scene.`task_type` = BINARY tenant_scene.`code`',
    'BINARY `extra_config` = BINARY @ecom_main_image_analysis_legacy',
    'BINARY `extra_config` = BINARY @ecom_detail_analysis_skill_resolved_legacy',
    'BINARY tenant_scene.`extra_config` = BINARY @ecom_ecommerce_analysis_skill_resolved_legacy',
    "BINARY existing_actions.`perms` = BINARY CONCAT('app.ecom_design.user/', actions.`code`)",
    'BINARY dependencies.`component` = BINARY pages.`component`',
    'BINARY existing_dependency.`perms` = BINARY dependencies.`perms`',
    'BINARY actions.`perms` = BINARY dependencies.`perms`',
    'BINARY interfaces.`code` = BINARY models.`interface_code`',
    'BINARY CONCAT(\'"\', legacy.`legacy_model_code`, \'"\')',
    'BINARY COALESCE(scenes.`extra_config`, \'\')',
    'BINARY scenes.`extra_config`',
    'BINARY \'"builtin_image"\'',
];

foreach ($requiredInstallGuards as $guard) {
    assertContains($guard, $install, 'install.sql 缺少混合排序规则保护');
}
foreach ($requiredUpdateGuards as $guard) {
    assertContains($guard, $update, 'update.sql 缺少混合排序规则保护');
}
assertSame(2, substr_count($update, 'BINARY dependencies.`component` = BINARY pages.`component`'), 'update.sql 两组菜单依赖迁移必须全部加固');
assertSame(3, substr_count($install, 'BINARY CONCAT(\'"\', legacy.`legacy_model_code`, \'"\')'), 'install.sql 旧 Image2 路由定位、替换和筛选必须全部使用二进制模型编码');
assertSame(3, substr_count($update, 'BINARY CONCAT(\'"\', legacy.`legacy_model_code`, \'"\')'), 'update.sql 旧 Image2 路由定位、替换和筛选必须全部使用二进制模型编码');
assertSame(2, substr_count($install, 'BINARY COALESCE(scenes.`extra_config`, \'\')'), 'install.sql 两处 LOCATE 目标必须跨排序规则安全');
assertSame(2, substr_count($update, 'BINARY COALESCE(scenes.`extra_config`, \'\')'), 'update.sql 两处 LOCATE 目标必须跨排序规则安全');

$unsafeComparisons = [
    '/(?<!BINARY )interfaces\.`code`\s*=\s*(?!BINARY )models\.`interface_code`/',
    '/(?<!BINARY )dependencies\.`component`\s*=\s*(?!BINARY )pages\.`component`/',
    '/(?<!BINARY )existing_dependency\.`perms`\s*=\s*(?!BINARY )dependencies\.`perms`/',
    '/(?<!BINARY )actions\.`perms`\s*=\s*(?!BINARY )dependencies\.`perms`/',
    '/(?<!BINARY )existing_actions\.`perms`\s*=\s*CONCAT\(/',
    '/(?<!BINARY )(?:tenant_scene\.)?`extra_config`\s*=\s*@ecom_[A-Za-z0-9_]*legacy/',
    '/`(?:skill_code|task_type|skill_type_code)`\s+IN\s*\(\s*\'\'\s*,\s*(?:tenant_scene\.)?`code`\s*\)/',
    '/LOCATE\(\s*CONCAT\(\'"\',\s*legacy\.`legacy_model_code`/s',
    '/REPLACE\(\s*scenes\.`extra_config`\s*,\s*CONCAT\(\'"\',\s*legacy\.`legacy_model_code`/s',
];
foreach (['install.sql' => $install, 'update.sql' => $update] as $name => $sql) {
    foreach ($unsafeComparisons as $pattern) {
        if (preg_match($pattern, $sql, $match)) {
            throw new RuntimeException($name . ' 仍含会受数据库默认 collation 影响的文本比较：' . $match[0]);
        }
    }
}

echo 'SQL collation compatibility contracts passed: model/interface, derived menu and legacy Image2 JSON comparisons are binary-safe', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertSame(int $expected, int $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . $expected . ' actual=' . $actual);
    }
}
