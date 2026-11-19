<?php

$serverRoot = dirname(__DIR__, 2);
$repoRoot = dirname($serverRoot);
$files = [
    'sceneLogic' => $serverRoot . '/app/tenantapi/logic/app/ecom_design/AiSceneAssignmentLogic.php',
    'capability' => $serverRoot . '/app/ecom_design/service/SceneModelCapabilityService.php',
    'modelLogic' => $serverRoot . '/app/tenantapi/logic/app/ecom_design/AiModelLogic.php',
    'appData' => $serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php',
    'resolver' => $serverRoot . '/app/ecom_design/service/SkillResolverService.php',
    'tenantView' => $repoRoot . '/tenant/ecom_design/views/ai-scene-assignment/index.vue',
    'installSql' => $repoRoot . '/app/ecom_design/database/install.sql',
    'updateSql' => $repoRoot . '/app/ecom_design/database/update.sql',
];

$sources = [];
foreach ($files as $key => $path) {
    $source = file_get_contents($path);
    if (!is_string($source)) {
        fwrite(STDERR, '无法读取合同文件：' . $path . PHP_EOL);
        exit(1);
    }
    // Git 在 Windows 检出时可能把 LF 转为 CRLF；合同验证业务调用结构，
    // 不应把平台换行差异误报成参数缺失。
    $sources[$key] = str_replace(["\r\n", "\r"], "\n", $source);
}

$assertContains = static function (string $source, string $needle, string $message): void {
    if (strpos($source, $needle) === false) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
};

foreach (['sceneLogic', 'modelLogic', 'appData', 'resolver'] as $key) {
    $assertContains(
        $sources[$key],
        'SceneModelCapabilityService::',
        $key . ' 未复用统一场景能力判断'
    );
}

$assertContains($sources['sceneLogic'], '$selectableCodes = $primaryCode === \'\' ? [] : [$primaryCode];', '保存端未将固定场景收敛为单一主模型');
$assertContains($sources['sceneLogic'], '$params[\'fallback_model_code\'] = \'\';', '保存端未清空固定场景兜底模型');
$assertContains($sources['sceneLogic'], 'SceneModelCapabilityService::canonicalSceneType(', '保存端未锁定内置任务的规范场景类型');
$assertContains($sources['capability'], "'competitor_compare_analyze' => 'analysis'", '竞品视觉对比分析未锁定为固定单模型分析场景');
$assertContains($sources['appData'], '$selectableCodes = $primaryCode === \'\' ? [] : [$primaryCode];', '公开场景仍可能下发固定场景的额外模型');
$assertContains($sources['appData'], '\'fallback_model_code\' => $singleModelScene ? \'\'', '公开场景仍可能下发固定场景兜底模型');
$assertContains($sources['resolver'], 'return $primaryCode === \'\' ? [] : [$primaryCode];', '执行解析仍可能接受固定场景额外模型');
$assertContains(
    $sources['resolver'],
    "\$fallbackModel,\n                (string)(\$scene['scene_type'] ?? ''),\n                (string)(\$scene['task_type'] ?? '')",
    '兜底模型能力判断未携带业务场景，运行时可能触发参数数量错误或错误放行'
);

$assertContains($sources['tenantView'], 'scene_type: editForm.scene_type', '模型选项请求未携带场景类型');
$assertContains($sources['tenantView'], 'task_type: editForm.task_type', '模型选项请求未携带业务场景');
$assertContains($sources['tenantView'], 'item.scene_compatible === false', '前端未排除能力不匹配模型');
$assertContains($sources['tenantView'], 'v-if="!isSingleModelScene" label="兜底模型"', '固定场景仍显示兜底模型');
$assertContains($sources['tenantView'], 'v-if="!isSingleModelScene" label="客户可选模型"', '固定场景仍显示客户可选模型');
$assertContains($sources['tenantView'], "editForm.task_type !== 'background_remove'", '背景移除仍被错误要求普通图片规格');
$glmCapabilities = '["multimodal","vision","analysis","image_analysis","prompt_reverse","text","copywriting"]';
$assertContains($sources['installSql'], $glmCapabilities, '新装 SQL 未声明 GLM 的文案能力');
$assertContains($sources['updateSql'], $glmCapabilities, '升级 SQL 未迁移 GLM 的文案能力');

echo 'Scene model capability integration contracts passed: option API, save, public catalog, runtime resolver and tenant UI', PHP_EOL;
