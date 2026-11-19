<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$sqlFiles = [
    'install.sql' => $projectRoot . '/app/ecom_design/database/install.sql',
    'update.sql' => $projectRoot . '/app/ecom_design/database/update.sql',
];

foreach ($sqlFiles as $label => $file) {
    $sql = (string)file_get_contents($file);
    assertTrue141($sql !== '', $label . ' 为空或不可读');

    $systemScenes = systemSceneRows141($sql);
    assertSame141(29, count($systemScenes), $label . ' 系统场景必须包含 AI 换装套件且保持唯一');
    assertSame141(
        9,
        count(array_filter($systemScenes, static fn(array $row): bool => value141($row, 3) === 'analysis')),
        $label . ' 分析场景数量不完整'
    );
    foreach ($systemScenes as $code => $scene) {
        $modelCode = value141($scene, 9);
        $fallbackCode = value141($scene, 10);
        assertTrue141(!str_starts_with($modelCode, 'default_'), $label . ' 系统场景仍绑定占位主模型：' . $code);
        assertTrue141(!str_starts_with($fallbackCode, 'default_'), $label . ' 系统场景仍绑定占位兜底模型：' . $code);
        if ($modelCode === '') {
            assertSame141('0', value141($scene, 15), $label . ' 未分配系统场景不得启用：' . $code);
        }
    }

    foreach ([
        'CREATE TEMPORARY TABLE `ecom_v141_active_tenant`',
        'FROM `__PREFIX__tenant_app` AS grants',
        'JOIN `__PREFIX__app` AS installed_app ON installed_app.`id` = grants.`app_id`',
        "installed_app.`code` = 'ecom_design'",
        'JOIN `__PREFIX__tenant` AS active_tenant ON active_tenant.`id` = grants.`tenant_id`',
        'COALESCE(active_tenant.`delete_time`, 0) = 0',
    ] as $marker) {
        assertContains141($marker, $sql, $label . ' 未以有效应用授权和未删除租户界定回填范围');
    }

    $systemCleanup = section141($sql, 'UPDATE `__PREFIX__ed_ai_scene_assignment`', '-- 26 个系统场景是唯一来源');
    foreach ([
        "IF(LEFT(`model_code`, 8) = 'default_', '', `model_code`)",
        "IF(LEFT(`fallback_model_code`, 8) = 'default_', '', `fallback_model_code`)",
        '`status` = 0',
        'WHERE `tenant_id` = 0',
    ] as $marker) {
        assertContains141($marker, $systemCleanup, $label . ' 系统场景占位绑定清理不完整');
    }

    $backfill = section141($sql, '-- 26 个系统场景是唯一来源', 'DROP TEMPORARY TABLE IF EXISTS `ecom_v141_scene_model_eligible`');
    foreach ([
        'INSERT IGNORE INTO `__PREFIX__ed_ai_scene_assignment`',
        "system_scene.`spec_codes`, '', '', system_scene.`priority`",
        'FROM `ecom_v141_active_tenant` AS active_tenant',
        'CROSS JOIN `__PREFIX__ed_ai_scene_assignment` AS system_scene',
        'WHERE system_scene.`tenant_id` = 0',
        'AND system_scene.`delete_time` = 0',
    ] as $marker) {
        assertContains141($marker, $backfill, $label . ' 未从完整系统场景权威集合幂等回填租户');
    }
    assertNotContains141('system_scene.`code` IN', $backfill, $label . ' 场景回填仍限制在历史子集');
    foreach ([
        'CREATE TEMPORARY TABLE `ecom_v143_auto_scene`',
        'INSERT IGNORE INTO `ecom_v143_auto_scene`',
        'AND NOT EXISTS (',
        'existing_scene.`tenant_id` = active_tenant.`tenant_id`',
    ] as $marker) {
        assertContains141($marker, $sql, $label . ' 未精确记录本轮真正缺失的场景');
    }

    $eligibility = section141(
        $sql,
        'INSERT IGNORE INTO `ecom_v141_scene_model_eligible`',
        'DROP TEMPORARY TABLE IF EXISTS `ecom_v141_scene_model_candidate`'
    );
    foreach ([
        'models.`tenant_id` = scenes.`tenant_id` AND models.`status` = 1 AND models.`delete_time` = 0',
        'interfaces.`tenant_id` = models.`tenant_id`',
        "TRIM(COALESCE(interfaces.`base_url`, '')) <> ''",
        "TRIM(COALESCE(interfaces.`api_key`, '')) <> ''",
        "WHEN scenes.`code` = 'background_remove' THEN",
        "models.`capabilities` LIKE '%\"background_removal\"%'",
        "WHEN scenes.`code` = 'viral_video_remix' THEN",
        "models.`capabilities` LIKE '%\"video_generation\"%'",
    ] as $marker) {
        assertContains141($marker, $eligibility, $label . ' 场景模型资格判断不完整');
    }
    $referenceVideoMarker = $label === 'update.sql'
        ? 'REGEXP \'"reference_videos"[[:space:]]*:[[:space:]]*[{][^}]*"supported"'
        : '"reference_videos":{"supported":true';
    assertContains141($referenceVideoMarker, $eligibility, $label . ' 参考视频能力判断不完整');

    $analysisEligibility = section141(
        $eligibility,
        "WHEN scenes.`scene_type` = 'analysis' THEN",
        "WHEN scenes.`scene_type` = 'copywriting' THEN"
    );
    assertContains141("LIKE '%\"image_analysis\"%'", $analysisEligibility, $label . ' 分析场景未接受 image_analysis 能力');
    assertContains141("LIKE '%\"analysis\"%'", $analysisEligibility, $label . ' 分析场景未接受 analysis 能力');
    assertNotContains141("LIKE '%\"vision\"%'", $analysisEligibility, $label . ' 分析场景不得把单独 vision 能力当作可执行分析模型');

    $candidate = section141(
        $sql,
        'INSERT IGNORE INTO `ecom_v141_scene_model_candidate`',
        'DROP TEMPORARY TABLE IF EXISTS `ecom_v141_scene_model_candidate`;'
    );
    assertContains141(
        '`was_unassigned` tinyint unsigned NOT NULL DEFAULT 0',
        $sql,
        $label . ' 候选表没有保存更新前的未分配状态'
    );
    foreach ([
        "(BINARY LEFT(models.`code`, 8) = BINARY 'default_') ASC",
        "IF(auto_scene.`scene_code` IS NULL, 0, 1)",
        'JOIN `ecom_v141_scene_model_candidate` AS candidate',
        'SET scenes.`model_code` = candidate.`model_code`',
        'WHERE scenes.`status` = 1',
        "AND BINARY scenes.`model_code` = BINARY ''",
        "AND BINARY scenes.`fallback_model_code` = BINARY ''",
        "AND BINARY candidate.`model_code` <> BINARY ''",
    ] as $marker) {
        assertContains141($marker, $candidate, $label . ' 候选分配没有保护客户停用状态或已有绑定');
    }
    assertNotContains141(
        "WHERE BINARY LEFT(models.`code`, 8) <> BINARY 'default_'",
        $candidate,
        $label . ' 仍会排除已经通过接口、Key 和能力校验的历史 default_* 模型'
    );
    assertNotContains141(
        'SET scenes.`status` =',
        $candidate,
        $label . ' 会覆盖管理员主动停用或启用的场景状态'
    );
    assertContains141(
        'JOIN `ecom_v143_auto_scene` AS auto_scene',
        $candidate,
        $label . ' 候选分配未区分自动恢复模板与客户定制行'
    );
}

$updateSql = (string)file_get_contents($sqlFiles['update.sql']);
$placeholderCleanup = section141(
    $updateSql,
    'CREATE TEMPORARY TABLE `ecom_v141_placeholder_model`',
    '-- 建立“租户场景 × 可执行模型”快照'
);
foreach ([
    "models.`code` = 'default_image'",
    "BINARY models.`name` = BINARY '默认图片模型'",
    "models.`interface_code` = 'default_openai_compatible'",
    "SHA2(COALESCE(models.`default_params`, ''), 256) IN (",
    "'7aa8ae84b457f373dfc36e7d47ba5fb9d9ab99368c3d76fe918e209f56228374'",
    "'a2829978c874dcc3adb0fcb97fbfbab5161091be0e9a1639fbb0e179d88adbac'",
    'placeholders.`tenant_id` = scenes.`tenant_id`',
    'placeholders.`tenant_id` = 0',
    'NOT EXISTS (',
    'tenant_model.`tenant_id` = scenes.`tenant_id`',
    'tenant_model.`code` = scenes.`model_code`',
] as $marker) {
    assertContains141($marker, $placeholderCleanup, 'update.sql 未以严格指纹识别占位图片模型，或会伤及同编码租户自定义模型');
}

echo 'Scene assignment contracts passed: 29 scenes, 9 analysis, active-tenant full backfill, capability-safe idempotent assignment', PHP_EOL;

/** @return array<string, array<int, string>> */
function systemSceneRows141(string $sql): array
{
    $pattern = '~INSERT IGNORE INTO `__PREFIX__ed_ai_scene_assignment`\s*\([^;]+?\)\s*VALUES\s*(.*?);~su';
    preg_match_all($pattern, $sql, $blocks);
    $rows = [];
    foreach ($blocks[1] ?? [] as $block) {
        foreach (preg_split('/\R/u', $block) ?: [] as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '(0,')) {
                continue;
            }
            $fields = parseTuple141($line);
            $code = value141($fields, 1);
            if ($code !== '') {
                $rows[$code] = $fields;
            }
        }
    }
    return $rows;
}

/** @return array<int, string> */
function parseTuple141(string $line): array
{
    $line = rtrim(trim($line), ',;');
    assertTrue141(str_starts_with($line, '(') && str_ends_with($line, ')'), '非法 SQL 元组：' . $line);
    $body = substr($line, 1, -1);
    $fields = [];
    $buffer = '';
    $quoted = false;
    $length = strlen($body);
    for ($i = 0; $i < $length; $i++) {
        $char = $body[$i];
        if ($char === "'") {
            if ($quoted && $i + 1 < $length && $body[$i + 1] === "'") {
                $buffer .= "''";
                $i++;
                continue;
            }
            $quoted = !$quoted;
            $buffer .= $char;
            continue;
        }
        if ($char === ',' && !$quoted) {
            $fields[] = decodeSqlValue141($buffer);
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }
    $fields[] = decodeSqlValue141($buffer);
    return $fields;
}

function decodeSqlValue141(string $value): string
{
    $value = trim($value);
    if (strlen($value) >= 2 && $value[0] === "'" && $value[strlen($value) - 1] === "'") {
        return str_replace("''", "'", substr($value, 1, -1));
    }
    return $value;
}

/** @param array<int, string> $row */
function value141(array $row, int $index): string
{
    return (string)($row[$index] ?? '');
}

function section141(string $sql, string $startMarker, string $endMarker): string
{
    $start = strpos($sql, $startMarker);
    assertTrue141($start !== false, '缺少 SQL 段起点：' . $startMarker);
    $end = strpos($sql, $endMarker, (int)$start + strlen($startMarker));
    assertTrue141($end !== false, '缺少 SQL 段终点：' . $endMarker);
    return substr($sql, (int)$start, (int)$end - (int)$start);
}

function assertSame141(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

function assertContains141(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertNotContains141(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' unexpected=' . $needle);
    }
}

function assertTrue141(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
