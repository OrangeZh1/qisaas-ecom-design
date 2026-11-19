<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$updateSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/update.sql');
$installSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/install.sql');
$resource = (string)file_get_contents($projectRoot . '/server/app/ecom_design/service/AiInterfaceResourceService.php');
$resolver = (string)file_get_contents($projectRoot . '/server/app/ecom_design/service/SkillResolverService.php');
$defaults = (string)file_get_contents($projectRoot . '/server/app/ecom_design/service/TenantDefaultDataService.php');
$execution = (string)file_get_contents($projectRoot . '/server/app/ecom_design/service/AiExecutionService.php');

foreach ([
    'CREATE TEMPORARY TABLE `ecom_v141_turnkey_interface`',
    "interfaces.`template_code` = 'duomi_image2'",
    "interfaces.`template_code` IN ('duomi_veo_grok_video','duomi_seedance2','volcengine_seedance2')",
    "(interfaces.`template_code` = 'duomi_veo_grok_video') DESC",
    "interfaces.`template_code` = 'deepseek_chat'",
    "interfaces.`template_code` = 'zhipu_glm'",
    "CONCAT('builtin_', choices.`model_type`)",
    "IF(interfaces.`template_code` = 'duomi_veo_grok_video', 'veo3.1-fast', 'doubao-seedance-2-0-260128')",
    "WHEN 'image' THEN 'gpt-image-2'",
    "WHEN 'text' THEN 'deepseek-v4-flash'",
    "WHEN 'vision' THEN 'glm-4.6v'",
    '已有客户模型和有效场景绑定不会被覆盖',
    'DROP TEMPORARY TABLE IF EXISTS `ecom_v141_turnkey_interface`',
    'JOIN `ecom_v141_scene_model_candidate` AS candidate',
    'SET scenes.`model_code` = candidate.`model_code`',
    'WHERE scenes.`status` = 1',
    "AND BINARY scenes.`model_code` = BINARY ''",
    "AND BINARY scenes.`fallback_model_code` = BINARY ''",
] as $needle) {
    assertContains($needle, $updateSql, '老客户升级缺少开箱修复：' . $needle);
}
assertNotContains(
    'models.`status` = 1, models.`delete_time` = 0',
    $updateSql,
    '升级会复活管理员软删除的 builtin_* 模型'
);

foreach ([$installSql, $updateSql] as $sql) {
    assertContains("seed.`code` = 'background_remove'", $sql, '安装/升级没有为租户补齐抠图 Skill');
    assertNotContains("SET interfaces.`status` = 1", $sql, '升级会重新开启管理员主动停用的接口');
    assertNotContains("SET models.`status` = 1", $sql, '升级会重新开启管理员主动停用的模型');
    assertNotContains("SET scenes.`status` = 1", $sql, '升级会重新开启管理员主动停用的场景');
    assertContains('JOIN `ecom_v141_scene_model_candidate` AS candidate', $sql, '安装/升级没有为仍启用的空场景选择安全模型');
    assertContains('WHERE scenes.`status` = 1', $sql, '空场景补绑定没有保护管理员停用状态');
    assertContains("AND BINARY scenes.`model_code` = BINARY ''", $sql, '空场景补绑定会覆盖客户主模型');
    assertContains("AND BINARY scenes.`fallback_model_code` = BINARY ''", $sql, '空场景补绑定会覆盖客户兜底模型');
    assertContains(
        "(BINARY LEFT(models.`code`, 8) = BINARY 'default_') ASC",
        $sql,
        '安装/升级没有把已核验的历史 default_* 模型作为安全兜底'
    );
}

foreach ([
    "'duomi_image2', 'duomi_veo_grok_video', 'duomi_seedance2', 'volcengine_seedance2'",
    "'deepseek_chat', 'zhipu_glm'",
    "'text' => 'builtin_text'",
    "'vision' => 'builtin_vision'",
    "'video' => 'builtin_video'",
    'defaultModelCodeForTemplate($template, $modelType)',
    "if (\$modelType === 'image')",
    'FashionToolService::TEMPLATE_CODE',
    'FashionToolService::MODEL_CODE',
    "if (\$sceneCode === 'viral_video_remix' && !\$supportsReferenceVideo) continue;",
] as $needle) {
    assertContains($needle, $resource, '新配置接口缺少安全自动绑定：' . $needle);
}
assertNotContains("'image' => 'builtin_image'", $resource, '普通图片供应商仍会覆盖 Image2 程序固定模型');
assertNotContains('reactivateProgramManagedScene', $resource, '运行时会覆盖管理员主动停用的场景');
assertContains("intval(\$current['delete_time'] ?? 0) > 0", $resource, '接口保存后会复活管理员软删除的场景');
if (substr_count($resource, "if (\$current && intval(\$current['delete_time'] ?? 0) > 0)") < 2) {
    throw new RuntimeException('接口保存后的模型与场景同步未同时保护软删除行');
}
assertContains('if ($current) {', $resource, '接口保存后仍会覆盖或重启已有空绑定场景');
assertContains("=== self::KOUKOUTU_TEMPLATE_CODE", $resource, '抠图接口可能误占通用图片模型');
assertContains('findActiveSystemRow', $resolver, '抠图仍会被租户停用配置遮挡');

assertNotContains('activateBuiltInResources', $defaults, '运行时仍会强制复活客户主动停用的接口或模型');
$capabilityRepair = methodBodyTurnkey($defaults, 'private static function repairVerifiedAiModelCapabilities');
if (substr_count($capabilityRepair, "->where('status', 1)") < 2) {
    throw new RuntimeException('运行时能力修复会覆盖客户主动停用的接口或模型');
}
assertContains("->where('delete_time', 0)", $capabilityRepair, '运行时能力修复会命中软删除资源');

$sceneActivation = methodBodyTurnkey($defaults, 'private static function activateUnassignedDefaultScenes');
assertContains("->where('delete_time', 0)", $sceneActivation, '运行时恢复场景会复活软删除行');
assertContains("->where('status', 1)", $sceneActivation, '运行时空场景补绑定会修改客户主动停用场景');
assertNotContains("'status' => 1", $sceneActivation, '运行时仍会重新开启客户主动停用场景');
assertContains(
    "->update(['model_code' => \$modelCode, 'update_time' => \$now])",
    $sceneActivation,
    '运行时空场景修复包含模型绑定之外的客户状态改写'
);

assertContains(
    "if (trim((string)(\$row['api_key'] ?? '')) === '')",
    $resource,
    '接口未配置 API Key 时没有明确的执行拦截'
);
assertContains(
    "AiInterfaceResourceService::assertConfigured(\$interface, intval(\$attempt['tenant_id']));",
    $execution,
    'AI 任务执行前没有校验接口凭据'
);

echo 'Turnkey AI upgrade contracts passed: safe missing blueprints, enabled-only empty-scene binding, execution credential guard and customer disable preservation', PHP_EOL;

function methodBodyTurnkey(string $source, string $signature): string
{
    $start = strpos($source, $signature);
    if ($start === false) {
        throw new RuntimeException('找不到方法：' . $signature);
    }
    $brace = strpos($source, '{', $start);
    if ($brace === false) {
        throw new RuntimeException('方法缺少左花括号：' . $signature);
    }
    $depth = 0;
    $length = strlen($source);
    for ($i = $brace; $i < $length; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($source, $brace + 1, $i - $brace - 1);
            }
        }
    }
    throw new RuntimeException('方法花括号不平衡：' . $signature);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}
