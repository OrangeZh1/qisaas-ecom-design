<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$sqlFiles = [
    'install.sql' => $projectRoot . '/app/ecom_design/database/install.sql',
    'update.sql' => $projectRoot . '/app/ecom_design/database/update.sql',
];
$expected = [
    'main_image_predict' => ['default_main_image_prediction', ['image_upload'], 1, 1, [], false, [], ['主图', '主体', '构图']],
    'ad_creative_analyze' => ['default_ad_creative_score', ['image_upload'], 1, 10, [], false, [], ['广告', '卖点', '行动信息']],
    'detail_page_analyze' => ['default_detail_page_score', ['image_upload', 'public_url'], 1, 10, ['image_upload' => 10, 'public_url' => 1], true, [], ['详情页', '布局', '转化率']],
    'ecommerce_page_analyze' => ['default_ecommerce_page_score', ['image_upload', 'public_url'], 1, 10, ['image_upload' => 10, 'public_url' => 1], true, [], ['电商页面', '详情结构', '平台处罚']],
    'store_image_analyze' => ['default_store_visual_score', ['image_upload'], 3, 10, [], false, [], ['同一店铺', '跨图', '品牌系统']],
    'competitor_compare_analyze' => ['default_competitor_compare_score', ['image_upload'], 2, 2, [], false, ['own_material', 'competitor_material'], ['自有素材', '竞品素材', '市场份额']],
    'reference_clone_analyze' => ['default_reference_clone_score', ['image_upload'], 3, 3, [], false, ['product_image', 'reference_image', 'generated_result'], ['自有商品图', '参考图', '生成结果']],
    'video_cover_analyze' => ['default_video_cover_score', ['image_upload'], 1, 1, [], false, [], ['封面', '首帧', '完播率']],
];

$parsed = [];
foreach ($sqlFiles as $label => $file) {
    $sql = (string)file_get_contents($file);
    if ($sql === '') {
        throw new RuntimeException($label . ' 为空或不可读');
    }
    $typeRows = rowsForTable($sql, '__PREFIX__ed_skill_type', 1);
    $skillRows = rowsForTable($sql, '__PREFIX__ed_skill', 2);
    $sceneRows = rowsForTable($sql, '__PREFIX__ed_ai_scene_assignment', 1);

    foreach ($expected as $code => [$ruleCode, $sourceTypes, $sourceMin, $sourceMax, $typeLimits, $exclusiveTypes, $roles, $promptAnchors]) {
        $type = $typeRows[$code] ?? null;
        $skill = $skillRows[$code] ?? null;
        $scene = $sceneRows[$code] ?? null;
        assertTrue(is_array($type), $label . ' 缺少 Skill 类型：' . $code);
        assertTrue(is_array($skill), $label . ' 缺少 Skill：' . $code);
        assertTrue(is_array($scene), $label . ' 缺少分析场景：' . $code);

        assertSame('analysis', value($type, 3), $label . ' Skill 类型 task_kind 错误：' . $code);
        assertSame($sourceTypes, csv(value($type, 5)), $label . ' Skill 类型来源错误：' . $code);
        assertTrue(trim(value($type, 6)) !== '', $label . ' Skill 类型风险边界为空：' . $code);

        assertSame($code, value($skill, 1), $label . ' Skill 类型编码未与 Skill 一一对应：' . $code);
        assertSame($code, value($skill, 6), $label . ' Skill task_type 未锁定：' . $code);
        $prompt = value($skill, 10);
        $negative = value($skill, 11);
        assertTrue(trim($prompt) !== '', $label . ' 专业提示词为空：' . $code);
        assertTrue(trim($negative) !== '', $label . ' 负面提示词为空：' . $code);
        foreach (['评分规则维度', '权重', '可见', '不得自行决定最终总分'] as $commonAnchor) {
            assertContains($commonAnchor, $prompt, $label . ' 提示词缺少评分证据约束：' . $code);
        }
        foreach ($promptAnchors as $anchor) {
            assertContains($anchor, $prompt . $negative, $label . ' 提示词与评分协议语义不一致：' . $code);
        }

        assertSame('analysis', value($scene, 3), $label . ' scene_type 错误：' . $code);
        assertSame($code, value($scene, 4), $label . ' scene skill_code 错误：' . $code);
        assertSame($code, value($scene, 5), $label . ' scene task_type 错误：' . $code);
        assertSame('', value($scene, 9), $label . ' analysis scene 不应继续绑定默认占位模型：' . $code);
        assertSame('', value($scene, 10), $label . ' analysis scene 不应配置文本 fallback：' . $code);
        assertSame('0', value($scene, 15), $label . ' analysis scene 未分配可执行模型时必须停用：' . $code);
        $extra = json_decode(value($scene, 12), true, 512, JSON_THROW_ON_ERROR);
        assertSame($ruleCode, $extra['score_rule_code'] ?? '', $label . ' 评分协议映射错误：' . $code);
        assertSame($sourceTypes, $extra['source_policy']['types'] ?? [], $label . ' scene 来源错误：' . $code);
        assertSame($sourceMin, $extra['source_policy']['min_count'] ?? 0, $label . ' scene 最少素材数错误：' . $code);
        assertSame($sourceMax, $extra['source_policy']['max_count'] ?? 0, $label . ' scene 最大素材数错误：' . $code);
        assertSame($typeLimits, $extra['source_policy']['type_limits'] ?? [], $label . ' scene 分来源上限错误：' . $code);
        assertSame($exclusiveTypes, (bool)($extra['source_policy']['exclusive_types'] ?? false), $label . ' scene 来源互斥策略错误：' . $code);
        assertSame($roles, $extra['source_policy']['ordered_roles'] ?? [], $label . ' scene 素材角色顺序错误：' . $code);
        assertSame(in_array('public_url', $sourceTypes, true), in_array('public_url', $extra['source_policy']['types'] ?? [], true), $label . ' URL 权限错误：' . $code);

        $parsed[$label][$code] = ['type' => $type, 'skill' => $skill, 'scene' => $scene];
    }

    foreach (['__PREFIX__ed_skill_type', '__PREFIX__ed_skill', '__PREFIX__ed_ai_scene_assignment'] as $table) {
        assertTenantInsertIgnore($sql, $table, $label);
        assertCompetitorTenantInsertIgnore($sql, $table, $label);
    }
    assertContains('同编码租户自定义行由唯一键保护', $sql, $label . ' 未声明租户自定义保护');
    assertContains('INSERT IGNORE 保留同编码租户自定义行', $sql, $label . ' 第八套协议未声明同编码租户自定义保护');
    foreach ([
        'CREATE TEMPORARY TABLE `ecom_v141_active_tenant`',
        "installed_app.`code` = 'ecom_design'",
        'JOIN `__PREFIX__tenant` AS active_tenant ON active_tenant.`id` = grants.`tenant_id`',
        'COALESCE(active_tenant.`delete_time`, 0) = 0',
    ] as $activeScopeMarker) {
        assertContains($activeScopeMarker, $sql, $label . ' 活跃授权租户范围不完整');
    }
    $competitorStart = strpos($sql, '-- v1.4.1 第八套前台分析协议：竞品视觉对比');
    assertTrue($competitorStart !== false, $label . ' 缺少第八套竞品视觉对比协议');
    $competitorSql = substr($sql, (int)$competitorStart);
    assertSame(4, substr_count($competitorSql, 'FROM `ecom_v141_active_tenant` AS tenant_scope'), $label . ' 第八套规则、类型、Skill 或场景有一项未使用活跃授权租户范围');
    assertContains('AND BINARY tenant_rule.`name` = BINARY system_rule.`name`', $sql, $label . ' 竞品评分维度补齐未保护同编码自定义规则');
    assertContains('AND tenant_rule.`url_policy` <=> system_rule.`url_policy`', $sql, $label . ' 竞品评分维度补齐未精确匹配默认规则策略');
    assertContains('LEFT JOIN `__PREFIX__ed_score_dimension` AS system_dimension', $sql, $label . ' 竞品评分维度补齐未识别租户自定义维度');
    assertContains('OR NOT (BINARY customized.`criteria` <=> BINARY system_dimension.`criteria`)', $sql, $label . ' 竞品评分维度补齐会忽略空值或自定义评分标准');
    assertTrue(!str_contains($sql, "ON DUPLICATE KEY UPDATE `prompt_template`"), $label . ' 不得覆盖租户自定义提示词');
}

foreach (array_keys($expected) as $code) {
    assertSame($parsed['install.sql'][$code], $parsed['update.sql'][$code], 'install/update 分析种子漂移：' . $code);
}

$updateSql = (string)file_get_contents($sqlFiles['update.sql']);
foreach (['tenant_scene.`extra_config` IN (\'\',\'{}\',\'{"phase":"phase1_placeholder"}\')', '@ecom_main_image_analysis_legacy', '@ecom_detail_analysis_legacy', '@ecom_store_analysis_legacy', '@ecom_detail_analysis_skill_resolved_legacy', '@ecom_ecommerce_analysis_skill_resolved_legacy'] as $guard) {
    assertContains($guard, $updateSql, 'update.sql 缺少历史默认精确迁移保护');
}
assertContains("WHERE tenant_scene.`tenant_id` > 0", $updateSql, 'update.sql 未对已有租户执行幂等补齐');
assertContains("tenant_scene.`code` = 'detail_page_analyze' AND BINARY tenant_scene.`extra_config` = BINARY @ecom_detail_analysis_skill_resolved_legacy", $updateSql, 'update.sql 未以跨排序规则安全方式迁移租户详情页旧 skill_resolved 默认配置');
assertContains("tenant_scene.`code` = 'ecommerce_page_analyze' AND BINARY tenant_scene.`extra_config` = BINARY @ecom_ecommerce_analysis_skill_resolved_legacy", $updateSql, 'update.sql 未以跨排序规则安全方式迁移租户电商页面旧 skill_resolved 默认配置');
assertContains("SET tenant_scene.`extra_config` = CASE tenant_scene.`code`", $updateSql, '租户历史默认场景仍依赖可能自定义的系统 extra_config');
assertContains("WHEN 'detail_page_analyze' THEN @ecom_detail_analysis_skill_resolved_current", $updateSql, '租户详情页历史默认未迁移到最终单 URL 契约');
assertContains("WHEN 'ecommerce_page_analyze' THEN @ecom_ecommerce_analysis_skill_resolved_current", $updateSql, '租户电商页面历史默认未迁移到最终单 URL 契约');
foreach (['@ecom_detail_analysis_skill_resolved_current', '@ecom_ecommerce_analysis_skill_resolved_current'] as $currentConfig) {
    assertContains($currentConfig . ' = \'{"phase":"skill_resolved"', $updateSql, 'update.sql 缺少页面类当前规范配置变量：' . $currentConfig);
}

echo 'Analysis scenario seed contracts passed: 8 skill types, skills and scenes; source/rule/prompt parity; tenant-safe upgrade', PHP_EOL;

/** @return array<string, array<int, string>> */
function rowsForTable(string $sql, string $table, int $codeIndex): array
{
    $pattern = '~INSERT IGNORE INTO `' . preg_quote($table, '~') . '`\s*\([^;]+?\)\s*VALUES\s*(.*?);~su';
    preg_match_all($pattern, $sql, $blocks);
    $rows = [];
    foreach ($blocks[1] ?? [] as $block) {
        foreach (preg_split('/\R/u', $block) ?: [] as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '(0,')) {
                continue;
            }
            $fields = parseTuple($line);
            $code = value($fields, $codeIndex);
            if ($code !== '') {
                $rows[$code] = $fields;
            }
        }
    }
    return $rows;
}

/** @return array<int, string> */
function parseTuple(string $line): array
{
    $line = rtrim(trim($line), ',;');
    if (!str_starts_with($line, '(') || !str_ends_with($line, ')')) {
        throw new RuntimeException('非法 SQL 元组：' . $line);
    }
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
            $fields[] = decodeSqlValue($buffer);
            $buffer = '';
            continue;
        }
        $buffer .= $char;
    }
    $fields[] = decodeSqlValue($buffer);
    return $fields;
}

function decodeSqlValue(string $value): string
{
    $value = trim($value);
    if (strlen($value) >= 2 && $value[0] === "'" && $value[strlen($value) - 1] === "'") {
        return str_replace("''", "'", substr($value, 1, -1));
    }
    return $value;
}

/** @param array<int, string> $row */
function value(array $row, int $index): string
{
    return (string)($row[$index] ?? '');
}

/** @return array<int, string> */
function csv(string $value): array
{
    return $value === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $item): bool => $item !== ''));
}

function assertTenantInsertIgnore(string $sql, string $table, string $label): void
{
    $pattern = '~INSERT IGNORE INTO `' . preg_quote($table, '~') . '`[\s\S]+?SELECT tenant_scope\.`tenant_id`[\s\S]+?CROSS JOIN `' . preg_quote($table, '~') . '` AS seed[\s\S]+?seed\.`code` IN \(\'main_image_predict\'[\s\S]+?\);~';
    assertTrue((bool)preg_match($pattern, $sql), $label . ' 未用 INSERT IGNORE 为已有租户补齐：' . $table);
}

function assertCompetitorTenantInsertIgnore(string $sql, string $table, string $label): void
{
    $pattern = '~INSERT IGNORE INTO `' . preg_quote($table, '~') . '`[^;]+SELECT tenant_scope\.`tenant_id`[^;]+CROSS JOIN `' . preg_quote($table, '~') . '` AS seed[^;]+seed\.`code` = \'competitor_compare_analyze\'[^;]+;~s';
    assertTrue((bool)preg_match($pattern, $sql), $label . ' 未用 INSERT IGNORE 为已有租户补齐竞品视觉对比：' . $table);
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
