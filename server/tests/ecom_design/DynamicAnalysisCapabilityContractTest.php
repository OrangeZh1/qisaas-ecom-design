<?php

declare(strict_types=1);

use app\ecom_design\service\AnalysisScenarioService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/AnalysisScenarioService.php';

// A tenant-created ninth capability must be constructed from the scene's
// extra_config, rather than having to exist in the eight-entry legacy catalog.
$extraConfigJson = json_encode([
    'score_rule_code' => 'package_quality_score',
    'source_policy' => [
        'types' => ['image_upload', 'public_url'],
        'min_count' => 2,
        'max_count' => 6,
        'type_limits' => ['image_upload' => 6, 'public_url' => 1],
        'ordered_roles' => ['front', 'back'],
        'exclusive_types' => true,
    ],
    'analysis_presentation' => [
        'code' => 'package_quality',
        'name' => '商品包装质量',
        'description' => '检查包装信息、层级与信任感。',
        'recommended_source_count' => 3,
        'upload_label' => '包装正反面素材',
        'report_title' => '商品包装质量诊断',
        'public_url_note' => '仅支持可公开访问的包装图片 URL',
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$decode = new ReflectionMethod(AnalysisScenarioService::class, 'decodeObject');
$scenarioFromRows = new ReflectionMethod(AnalysisScenarioService::class, 'scenarioFromRows');
$extra = $decode->invoke(null, $extraConfigJson);
$dynamicScenario = $scenarioFromRows->invoke(
    null,
    [
        'code' => 'package_quality_analyze',
        'name' => '商品包装分析场景',
        'scene_type' => 'analysis',
        'skill_code' => 'package_quality_analyze',
        'task_type' => 'package_quality_analyze',
    ],
    [
        'code' => 'package_quality_analyze',
        'name' => '商品包装 Skill',
        'task_type' => 'package_quality_analyze',
    ],
    [
        'code' => 'package_quality_score',
        'name' => '商品包装评分',
        'total_score' => 100,
    ],
    $extra,
    []
);

assertSame(false, in_array('package_quality', array_column(AnalysisScenarioService::catalog(), 'code'), true), '第 9 个租户协议不应被写死在 legacy catalog');
assertSame('package_quality', $dynamicScenario['code'] ?? '', 'extra_config 的前台协议编码未生效');
assertSame('package_quality_analyze', $dynamicScenario['skill_code'] ?? '', '动态协议未绑定租户 Skill');
assertSame('package_quality_analyze', $dynamicScenario['scene_code'] ?? '', '动态协议未绑定租户 analysis scene');
assertSame('package_quality_score', $dynamicScenario['score_rule_code'] ?? '', '动态协议未绑定租户评分规则');
assertSame(['image_upload', 'public_url'], $dynamicScenario['source_types'] ?? [], 'extra_config 素材类型未生效');
assertSame(['image_upload' => 6, 'public_url' => 1], $dynamicScenario['source_type_limits'] ?? [], 'extra_config 分来源上限未生效');
assertSame(2, $dynamicScenario['source_count_min'] ?? 0, 'extra_config 最少素材数未生效');
assertSame(6, $dynamicScenario['source_count_max'] ?? 0, 'extra_config 最多素材数未生效');
assertSame(3, $dynamicScenario['recommended_source_count'] ?? 0, 'extra_config 建议素材数未生效');
assertSame(['front', 'back'], $dynamicScenario['source_roles'] ?? [], 'extra_config 有序素材角色未生效');
assertSame('商品包装质量诊断', $dynamicScenario['report_title'] ?? '', 'extra_config 报告标题未生效');
assertSame('仅支持可公开访问的包装图片 URL', $dynamicScenario['source_type_notes']['public_url'] ?? '', 'extra_config URL 说明未生效');

$scenarioServiceSource = (string)file_get_contents($serverRoot . '/app/ecom_design/service/AnalysisScenarioService.php');
assertContains('foreach (self::activeAnalysisScenes($tenantId) as $scene)', $scenarioServiceSource, 'publicList 仍只遍历八套硬编码协议');
assertContains("self::decodeObject(\$scene['extra_config'] ?? [])", $scenarioServiceSource, 'publicList 未从 scene.extra_config 解析租户协议');
assertContains("\$extra['score_rule_code']", $scenarioServiceSource, 'publicList 未使用 extra_config 的评分规则绑定');

// ScoreRuleLogic is intentionally checked as a source-level transaction
// contract because its models and facade require the full ThinkPHP runtime.
$scoreRuleSource = (string)file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/ScoreRuleLogic.php');
$aiModelSource = (string)file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiModelLogic.php');
$add = methodSection($scoreRuleSource, 'public static function add', 'public static function edit');
$edit = methodSection($scoreRuleSource, 'public static function edit', 'public static function delete');
$delete = methodSection($scoreRuleSource, 'public static function delete', 'public static function status');
$status = methodSection($scoreRuleSource, 'public static function status', 'public static function detail');
$sync = methodSection($scoreRuleSource, 'private static function syncAnalysisCapability', 'private static function ensureCustomAnalysisSkillType');
$remove = methodSection($scoreRuleSource, 'private static function removeAnalysisCapability', 'private static function decodeObject');

assertOrdered($add, ['Db::startTrans()', 'EdScoreRule::create($data)', 'self::saveDimensions($tenantId, $code, $dimensions)', 'self::syncAnalysisCapability($tenantId, $code, $params)', 'Db::commit()'], '新建未在同一事务中保存规则、维度、Skill 和场景');
assertContains('Db::rollback()', $add, '新建能力失败时未回滚评分规则与维度');
assertOrdered($edit, ['Db::startTrans()', 'EdScoreRule::update(', 'EdScoreDimension::where(', 'self::saveDimensions($tenantId, $code, $dimensions)', 'self::syncAnalysisCapability($tenantId, $code, $params)', 'Db::commit()'], '更新未在同一事务中同步规则、维度、Skill 和场景');
assertContains('Db::rollback()', $edit, '更新能力失败时未回滚评分规则与维度');

assertContains("throw new \\RuntimeException('分析规则必须同时创建 Skill 和分析场景')", $sync, '一键配置仍允许只建评分规则');
assertOrdered($sync, ["self::upsertTenantRow('ed_skill'", "\$extra['score_rule_code'] = \$ruleCode", "\$extra['source_policy'] = \$sourcePolicy", "\$extra['analysis_presentation'] = [", "self::upsertTenantRow('ed_ai_scene_assignment'"], '一键配置未按 Skill、规则绑定与 analysis scene 的顺序完整落库');
assertContains("'scene_type' => 'analysis'", $sync, '一键配置创建的场景不是 analysis 类型');
assertContains("'task_type' => \$skillCode", $sync, 'Skill 与 analysis scene 的 task_type 未使用同一稳定路由');

assertOrdered($delete, ['Db::startTrans()', 'self::removeAnalysisCapability(', 'EdScoreRule::where(', 'EdScoreDimension::where(', 'Db::commit()'], '删除规则未在同一事务中联动场景、Skill 与维度');
assertContains('Db::rollback()', $delete, '删除联动失败时未回滚');
assertContains("Db::name('ed_ai_scene_assignment')", $remove, '删除规则未标记删除关联 analysis scene');
assertContains("Db::name('ed_skill')", $remove, '删除规则未在无其他引用时标记删除 Skill');
assertContains("->where('skill_code', \$skillCode)", $remove, '删除 Skill 前未检查其他场景引用');

assertContains("Db::name('ed_ai_scene_assignment')", $status, '规则启停未联动 analysis scene');
assertContains("Db::name('ed_skill')", $status, '规则启停未联动 Skill');
assertContains("->update(['status' => \$status", $status, '规则启停未同步子资源状态');

$detachScenes = methodSection($aiModelSource, 'public static function detachSceneAssignments', 'private static function effectiveModelUsesDeletedInterface');
assertContains("!== 'analysis'", $detachScenes, '删除 AI 模型仍会把租户动态分析入口一并停用');
assertContains("\$updates['model_code'] = ''", $detachScenes, '删除 AI 模型未清空失效的分析执行绑定');

$tenantView = (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/score-rule/index.vue');
assertContains('analysis_capability:', $tenantView, '租户保存评分规则时未一次提交分析能力配置');
assertContains('dimensions: serializeRows(dimensions.value)', $tenantView, '租户保存时未一次提交已去除前端临时标识的评分维度');

$menus = (string)file_get_contents($projectRoot . '/app/ecom_design/config/menus.json');
$menuSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/menu.sql');
$installSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/update.sql');
$dashboard = (string)file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/DashboardLogic.php');
assertContains('"title": "分析能力"', $menus, '声明式菜单仍显示为评分规则');
assertContains("'C', '分析能力', 'el-icon-DataAnalysis'", $menuSql, '新安装菜单仍显示为评分规则');
assertContains("EdScoreRule::class, '分析能力'", $dashboard, '租户工作台仍显示为评分规则');
foreach (['menu.sql' => $menuSql, 'install.sql' => $installSql, 'update.sql' => $updateSql] as $sqlName => $sql) {
    assertContains("'app/ecom_design/score-rule/index'", $sql, $sqlName . ' 未定位分析能力页面');
    assertContains("'app.ecom_design.ai_model/options'", $sql, $sqlName . ' 未给分析能力页登记模型选项只读权限');
}
assertContains('INSERT IGNORE INTO `__PREFIX__tenant_system_role_menu`', $installSql, '新安装 SQL 未声明分析能力页面只读权限继承');
assertContains('已有角色若拥有页面入口，则继承该页面渲染必需的只读选项', $updateSql, '升级 SQL 未声明存量角色只读权限继承');

echo 'Dynamic analysis capability contracts passed: ninth protocol, scene.extra_config mapping, transactional rule/Skill/scene lifecycle', PHP_EOL;

function methodSection(string $source, string $startMarker, string $endMarker): string
{
    $start = strpos($source, $startMarker);
    $end = $start === false ? false : strpos($source, $endMarker, $start + strlen($startMarker));
    if ($start === false || $end === false || $end <= $start) {
        throw new RuntimeException('无法提取方法契约: ' . $startMarker);
    }
    return substr($source, $start, $end - $start);
}

function assertOrdered(string $source, array $needles, string $message): void
{
    $cursor = -1;
    foreach ($needles as $needle) {
        $position = strpos($source, $needle, $cursor + 1);
        if ($position === false || $position <= $cursor) {
            throw new RuntimeException($message . ' missing/out-of-order=' . $needle);
        }
        $cursor = $position;
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}
