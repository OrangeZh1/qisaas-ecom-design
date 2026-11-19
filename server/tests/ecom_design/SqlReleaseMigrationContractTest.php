<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$sqlFiles = [
    'install.sql' => readSql($projectRoot . '/app/ecom_design/database/install.sql'),
    'update.sql' => readSql($projectRoot . '/app/ecom_design/database/update.sql'),
];
$manifest = json_decode((string)file_get_contents($projectRoot . '/app/ecom_design/manifest.json'), true);
$releaseVersion = trim((string)($manifest['version'] ?? ''));
assertTrue((bool)preg_match('/^\d+\.\d+\.\d+$/', $releaseVersion), 'manifest 缺少有效发布版本');

foreach ($sqlFiles as $name => $sql) {
    assertContains('FROM DUAL', $sql, $name . ' 缺少 MySQL 5.6 标量幂等插入兼容写法');
    assertMysql56ConditionalInsertCompatibility($sql, $name);
    assertPreparedStatementsAreBalanced($sql, $name);
    assertMysql57Compatible($sql, $name);

    foreach ([
        '`task_id` int unsigned NULL DEFAULT NULL',
        '`result_id` int unsigned NULL DEFAULT NULL',
        '`archived_task_id` int unsigned NULL DEFAULT NULL',
        '`archived_task_no` varchar(64) NOT NULL DEFAULT',
        '`archived_result_id` int unsigned NULL DEFAULT NULL',
        '`archive_time` int unsigned NOT NULL DEFAULT 0',
        '`estimated_credits` decimal(10,2) unsigned NOT NULL DEFAULT 0.00',
        "`status` varchar(16) NOT NULL DEFAULT 'reserved' COMMENT 'reserved/consumed/released/manual_review'",
        'UNIQUE KEY `uk_generation_unit` (`task_id`,`unit_index`)',
        'UNIQUE KEY `uk_generation_result_billing` (`task_id`,`result_id`)',
        'UNIQUE KEY `uk_generation_unit_source` (`tenant_id`,`user_id`,`source_no`)',
        'KEY `idx_generation_unit_archive` (`tenant_id`,`archived_task_id`,`archive_time`)',
    ] as $contract) {
        assertContains($contract, $sql, $name . ' 的逐张计费归档合同不完整');
    }

    assertContains(
        "reserved/partial_reserved/partial/consumed/released/manual_review",
        $sql,
        $name . ' 的生成任务账务状态不支持部分结算或人工核对'
    );

    foreach ([
        "`client_request_fingerprint` char(64) NOT NULL DEFAULT '' COMMENT '客户端幂等请求参数指纹'",
        "COLUMN_NAME='client_request_fingerprint'",
        'ADD COLUMN `client_request_fingerprint` char(64) NOT NULL DEFAULT',
    ] as $fingerprintContract) {
        assertContains($fingerprintContract, $sql, $name . ' 缺少生成请求参数指纹或幂等迁移');
    }

    foreach ([
        "TABLE_NAME='__PREFIX__user_account_log'",
        "HAVING GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX` SEPARATOR ',')='tenant_id,user_id,change_object,delete_time,id'",
        'ADD INDEX `idx_tenant_user_object_delete_id` (`tenant_id`,`user_id`,`change_object`,`delete_time`,`id`)',
    ] as $accountIndexContract) {
        assertContains($accountIndexContract, $sql, $name . ' 缺少余额流水复合索引或等价列序幂等守卫');
    }

    preg_match('~UPDATE\s+`__PREFIX__ed_skill_type`\s+AS\s+tenant_tool.*?;~is', $sql, $tenantToolMigration);
    $tenantToolSql = $tenantToolMigration[0] ?? '';
    assertContains('JOIN `ecom_v152_active_tenant` AS tenant_scope', $tenantToolSql, $name . ' 没有限定活跃授权租户的 tool 旧影子迁移');
    assertContains("tenant_tool.`code`='tool'", $tenantToolSql, $name . ' tool 旧影子迁移缺少编码边界');
    assertContains("BINARY tenant_tool.`source_types`=BINARY 'product_image'", $tenantToolSql, $name . ' tool 旧影子迁移缺少来源指纹');
    assertContains("BINARY tenant_tool.`risk_policy`=BINARY '用于背景替换、局部重绘、修图等工具型能力占位。'", $tenantToolSql, $name . ' tool 旧影子迁移缺少风险策略指纹');
    assertContains("tenant_tool.`delete_time`=0", $tenantToolSql, $name . ' tool 旧影子迁移可能触碰软删除行');
    assertNotContains('tenant_tool.`status`', $tenantToolSql, $name . ' tool 旧影子迁移不应改变停用状态');

    preg_match('~UPDATE\s+`__PREFIX__tenant_system_menu`\s+AS\s+balance_actions.*?;~is', $sql, $balanceSortMigration);
    $balanceSortSql = $balanceSortMigration[0] ?? '';
    assertContains('SELECT 0 AS `tenant_id`', $balanceSortSql, $name . ' 余额动作排序迁移未覆盖系统模板');
    assertContains('FROM `ecom_v152_active_tenant` AS tenant_scope', $balanceSortSql, $name . ' 余额动作排序迁移未限定活跃授权租户');
    assertContains("BINARY user_pages.`component`=BINARY 'app/ecom_design/user/index'", $balanceSortSql, $name . ' 余额动作排序迁移缺少用户页面边界');
    assertContains("BINARY balance_actions.`perms`=BINARY 'app.ecom_design.user/save_balance'", $balanceSortSql, $name . ' 余额动作排序迁移缺少权限边界');
    assertContains('balance_actions.`sort`=7', $balanceSortSql, $name . ' 余额动作排序迁移可能覆盖客户自定义排序');
    assertContains('SET balance_actions.`sort`=8', $balanceSortSql, $name . ' 余额动作未迁移到新装规范排序');
    assertNotContains('balance_actions.`is_disable`', $balanceSortSql, $name . ' 余额动作排序迁移不应改变停用状态');

    $competitorStart = strpos($sql, '-- v1.4.1 第八套前台分析协议：竞品视觉对比');
    assertTrue($competitorStart !== false, $name . ' 缺少第八套竞品视觉对比协议');
    $competitorSql = substr($sql, (int)$competitorStart);
    assertContains('INSERT IGNORE 保留同编码租户自定义行', $competitorSql, $name . ' 未声明保护租户自定义协议');
    foreach ([
        'CREATE TEMPORARY TABLE `ecom_v141_active_tenant`',
        "installed_app.`code` = 'ecom_design'",
        'JOIN `__PREFIX__tenant` AS active_tenant ON active_tenant.`id` = grants.`tenant_id`',
        'COALESCE(active_tenant.`delete_time`, 0) = 0',
    ] as $activeScopeMarker) {
        assertContains($activeScopeMarker, $sql, $name . ' 活跃授权租户范围不完整');
    }
    assertSame(4, substr_count($competitorSql, 'FROM `ecom_v141_active_tenant` AS tenant_scope'), $name . ' 第八套协议未完整使用活跃授权租户范围');
    assertContains('AND BINARY tenant_rule.`name` = BINARY system_rule.`name`', $competitorSql, $name . ' 未精确保护租户自定义评分规则');
    assertContains('OR NOT (BINARY customized.`criteria` <=> BINARY system_dimension.`criteria`)', $competitorSql, $name . ' 未保护租户自定义评分维度');
    assertNotContains('ON DUPLICATE KEY UPDATE', $competitorSql, $name . ' 第八套协议可能覆盖租户自定义内容');

    preg_match_all('~UPDATE\s+`__PREFIX__ed_ai_model`.*?;~is', $sql, $modelUpdates);
    foreach ($modelUpdates[0] ?? [] as $statement) {
        if (!preg_match('~\bSET\b.*?`default_params`\s*=~is', $statement)
            || !preg_match("~`model_type`\\s*=\\s*'video'~i", $statement)) continue;
        assertContains('SHA2(COALESCE(models.`default_params`, \'\'), 256)', $statement, $name . ' 视频参数迁移缺少历史指纹');
        assertContains('models.`status` = 1', $statement, $name . ' 视频参数迁移可能触碰已停用模型');
        assertContains('models.`delete_time` = 0', $statement, $name . ' 视频参数迁移可能触碰软删除模型');
    }
}

$update = $sqlFiles['update.sql'];
$orderedMigrationAnchors = [
    '@ecom_generation_unit_credit_type_sql',
    '@ecom_generation_unit_task_nullable_sql',
    '@ecom_generation_unit_archived_task_sql',
    '@ecom_generation_unit_archived_no_sql',
    '@ecom_generation_unit_archived_result_sql',
    '@ecom_generation_unit_archive_time_sql',
    '@ecom_generation_unit_archive_index_sql',
];
$previousPosition = -1;
foreach ($orderedMigrationAnchors as $anchor) {
    $position = strpos($update, $anchor);
    assertTrue($position !== false, 'update.sql 缺少逐张计费迁移步骤：' . $anchor);
    assertTrue($position > $previousPosition, 'update.sql 逐张计费迁移顺序错误：' . $anchor);
    $previousPosition = $position;
}
assertContains(
    "information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='__PREFIX__ed_generation_unit_billing' AND INDEX_NAME='idx_generation_unit_archive'",
    $update,
    'update.sql 的归档索引缺少幂等存在性守卫'
);

assertSame(1, substr_count($update, "SET `version` = '" . $releaseVersion . "'"), 'update.sql 应只回填一次 ' . $releaseVersion . ' 版本');
assertTrue(
    (bool)preg_match(
        "~UPDATE\\s+`__PREFIX__app`\\s+SET\\s+`version`\\s*=\\s*'"
            . preg_quote($releaseVersion, '~')
            . "'\\s*,\\s*`update_time`\\s*=\\s*UNIX_TIMESTAMP\\(\\)\\s+WHERE\\s+`code`\\s*=\\s*'ecom_design'\\s+AND\\s+`version`\\s*<>\\s*'"
            . preg_quote($releaseVersion, '~')
            . "'\\s*;\\s*\\z~s",
        $update
    ),
    'update.sql 的 ' . $releaseVersion . ' 版本回填不是最后一条有效语句'
);

echo 'SQL release migration contracts passed: balanced PREPARE lifecycle, MySQL 5.7 syntax, request fingerprint, ledger index, tenant tool shadow, archived per-image billing and final version backfill', PHP_EOL;

function readSql(string $path): string
{
    $sql = file_get_contents($path);
    if (!is_string($sql) || $sql === '') {
        throw new RuntimeException('SQL 不存在或为空：' . basename($path));
    }
    return $sql;
}

function assertPreparedStatementsAreBalanced(string $sql, string $name): void
{
    preg_match_all('/(?<!DEALLOCATE )\\bPREPARE\\s+([A-Za-z_][A-Za-z0-9_]*)\\s+FROM\\b/i', $sql, $prepared);
    preg_match_all('/\\bEXECUTE\\s+([A-Za-z_][A-Za-z0-9_]*)\\b/i', $sql, $executed);
    preg_match_all('/\\bDEALLOCATE\\s+PREPARE\\s+([A-Za-z_][A-Za-z0-9_]*)\\b/i', $sql, $deallocated);

    $preparedNames = $prepared[1] ?? [];
    $executedNames = $executed[1] ?? [];
    $deallocatedNames = $deallocated[1] ?? [];
    sort($preparedNames);
    sort($executedNames);
    sort($deallocatedNames);

    assertTrue($preparedNames !== [], $name . ' 没有可验证的 PREPARE 迁移');
    assertSame($preparedNames, $executedNames, $name . ' 的 PREPARE/EXECUTE 不配对');
    assertSame($preparedNames, $deallocatedNames, $name . ' 的 PREPARE/DEALLOCATE 不配对');
}

function assertMysql57Compatible(string $sql, string $name): void
{
    $forbidden = [
        '/\\bADD\\s+COLUMN\\s+IF\\s+NOT\\s+EXISTS\\b/i' => 'ADD COLUMN IF NOT EXISTS',
        '/\\bCREATE\\s+(?:UNIQUE\\s+)?INDEX\\s+IF\\s+NOT\\s+EXISTS\\b/i' => 'CREATE INDEX IF NOT EXISTS',
        '/\\bDROP\\s+COLUMN\\s+IF\\s+EXISTS\\b/i' => 'DROP COLUMN IF EXISTS',
        '/\\bRENAME\\s+COLUMN\\b/i' => 'RENAME COLUMN',
        '/\\bJSON_TABLE\\s*\\(/i' => 'JSON_TABLE',
        '/\\bROW_NUMBER\\s*\\(/i' => 'ROW_NUMBER',
        '/^\\s*WITH\\s+(?:RECURSIVE\\s+)?[`A-Za-z_]/mi' => 'CTE/WITH',
    ];
    foreach ($forbidden as $pattern => $syntax) {
        assertTrue(!preg_match($pattern, $sql), $name . ' 含 MySQL 5.7 不兼容语法：' . $syntax);
    }
}

function assertMysql56ConditionalInsertCompatibility(string $sql, string $name): void
{
    preg_match_all('/INSERT\s+(?:IGNORE\s+)?INTO\b[\s\S]*?;/i', $sql, $statements);
    foreach ($statements[0] ?? [] as $statement) {
        $select = stripos($statement, 'SELECT');
        $guard = stripos($statement, 'WHERE NOT EXISTS');
        if ($select === false || $guard === false || $guard <= $select) continue;
        $selectPrefix = substr($statement, $select, $guard - $select);
        assertTrue(
            preg_match('/\bFROM\b/i', $selectPrefix) === 1,
            $name . ' 含 MySQL 5.6 不兼容的无 FROM DUAL 条件插入'
        );
    }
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

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
