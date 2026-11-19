<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$sceneView = (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-scene-assignment/index.vue');
$modelView = (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-model/index.vue');
$baseLists = (string)file_get_contents($projectRoot . '/server/app/tenantapi/lists/app/ecom_design/BaseEdLists.php');
$baseLogic = (string)file_get_contents($projectRoot . '/server/app/tenantapi/logic/app/ecom_design/BaseEdCrudLogic.php');
$installSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/update.sql');

assertContains('未分配 / 需配置', $sceneView, '无安全候选模型的升级场景缺少明确未分配提示');
assertContains('scene-model-mobile scene-model-mobile--warning', $sceneView, '移动端场景列表没有在可见场景列展示未分配提示');
assertContains('@media (max-width: 640px)', $sceneView, '移动端场景模型摘要缺少响应式断点');
assertContains('.scene-model-mobile { display: flex;', $sceneView, '移动端场景模型摘要仍不可见');
assertContains("'请选择已配置的 AI 接口'", $modelView, '新增模型仍可能静默绑定已移除的默认占位接口');
assertNotContains("interface_code: 'default_openai_compatible'", $modelView, '新增模型表单仍默认绑定占位接口');
assertContains("->where('delete_time', 0)", $baseLists, '列表仍会展示或复制已删除的系统占位数据');
assertContains("->where('delete_time', 0)", $baseLogic, '配置详情、选项或变更仍可能命中已删除占位数据');

if (preg_match("/const taskSceneOptions = \\[(?<options>[\\s\\S]*?)\\n\\]/", $sceneView, $matches) !== 1) {
    throw new RuntimeException('无法读取场景编辑器预设');
}
$taskSceneOptions = (string)($matches['options'] ?? '');
foreach (['default_text', 'default_vision', 'default_image', 'default_video'] as $placeholderCode) {
    assertNotContains(
        "model_code: '" . $placeholderCode . "'",
        $taskSceneOptions,
        '场景编辑器仍会重新绑定默认占位模型：' . $placeholderCode
    );
    assertNotContains(
        "fallback_model_code: '" . $placeholderCode . "'",
        $taskSceneOptions,
        '场景编辑器仍会重新绑定默认占位兜底模型：' . $placeholderCode
    );
}

foreach (['install.sql' => $installSql, 'update.sql' => $updateSql] as $label => $sql) {
    $convergenceStart = $label === 'install.sql'
        ? '-- 新安装只发布真实场景定义'
        : '-- v1.4.1 AI 配置收口';
    $convergence = sourceSection(
        $sql,
        $convergenceStart,
        'DROP TEMPORARY TABLE IF EXISTS `ecom_v141_active_tenant`;'
    );
    foreach ([
        '`status` = 0',
        "IF(system_scene.`model_code` = '', 1, system_scene.`status`)",
        'JOIN `ecom_v141_scene_model_candidate` AS candidate',
        'SET scenes.`model_code` = candidate.`model_code`',
        'WHERE scenes.`status` = 1',
        "AND BINARY scenes.`model_code` = BINARY ''",
        "AND BINARY scenes.`fallback_model_code` = BINARY ''",
    ] as $guard) {
        assertContains($guard, $convergence, $label . ' 系统占位场景收口或租户有效绑定保护不完整');
    }
    $analysisEligibility = sourceSection(
        $convergence,
        "WHEN scenes.`scene_type` = 'analysis' THEN",
        "WHEN scenes.`scene_type` = 'copywriting' THEN"
    );
    assertContains("LIKE '%\"image_analysis\"%'", $analysisEligibility, $label . ' 分析候选模型缺少 image_analysis 能力要求');
    assertContains("LIKE '%\"analysis\"%'", $analysisEligibility, $label . ' 分析候选模型缺少 analysis 能力要求');
    assertNotContains("LIKE '%\"vision\"%'", $analysisEligibility, $label . ' 仍会把仅有 vision 通用标记的模型当作可执行分析模型');
}

$analysisUpgrade = sourceSection(
    $updateSql,
    '-- 幂等校正系统默认分析场景的执行路由',
    '-- 修正早期开发快照中为直连助手场景误填的 Skill'
);
foreach ([
    "`model_code` = ''",
    "WHERE `tenant_id` = 0",
    "OR `model_code` = 'default_vision'",
    "OR `fallback_model_code` = 'default_text'",
] as $guard) {
    assertContains($guard, $analysisUpgrade, 'update.sql 系统分析场景迁移缺少占位清理或幂等范围');
}

$backgroundUpgrade = sourceSection(
    $updateSql,
    "SET `capabilities` = '[\"image_edit\",\"background_removal\"]'",
    "INSERT IGNORE INTO `__PREFIX__ed_ai_scene_assignment`"
);
assertContains('AND (', $backgroundUpgrade, 'update.sql 背景移除输入契约每次升级仍会重写');
assertContains('BINARY `default_params` <> BINARY', $backgroundUpgrade, 'update.sql 背景移除幂等保护未绑定完整参考图契约');

$verifiedImageModelUpgrade = sourceSection(
    $updateSql,
    '-- 已核验的多米 gpt-image-2',
    '-- v1.4.1 第八套前台分析协议'
);
assertNotContains('models.`update_time` = UNIX_TIMESTAMP()', $verifiedImageModelUpgrade, 'update.sql 幂等模型能力校正仍会无意义刷新修改时间');

echo 'v1.4.1 upgrade presentation contracts passed', PHP_EOL;

function sourceSection(string $source, string $startMarker, string $endMarker): string
{
    $start = strpos($source, $startMarker);
    $end = strpos($source, $endMarker, $start === false ? 0 : $start + strlen($startMarker));
    if ($start === false || $end === false || $end <= $start) {
        throw new RuntimeException('无法定位 SQL 合同区段：' . $startMarker);
    }
    return substr($source, $start, $end - $start);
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
        throw new RuntimeException($message . ' found=' . $needle);
    }
}
