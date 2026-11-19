<?php

declare(strict_types=1);

$root = dirname(__DIR__, 3);
$resolver = file_get_contents($root . '/server/app/ecom_design/service/SkillResolverService.php');
$guard = file_get_contents($root . '/server/app/ecom_design/service/ProviderParameterGuard.php');
$billing = file_get_contents($root . '/server/app/ecom_design/service/TaskBillingService.php');
$execution = file_get_contents($root . '/server/app/ecom_design/service/AiExecutionService.php');
$sceneLogic = file_get_contents($root . '/server/app/tenantapi/logic/app/ecom_design/AiSceneAssignmentLogic.php');
$publicData = file_get_contents($root . '/server/app/api/logic/app/ecom_design/AppDataLogic.php');
$sceneEditor = file_get_contents($root . '/tenant/ecom_design/views/ai-scene-assignment/index.vue');
$studio = file_get_contents($root . '/pc/src/components/studio/GenerationStudio.vue');

foreach (compact('resolver', 'guard', 'billing', 'execution', 'sceneLogic', 'publicData', 'sceneEditor', 'studio') as $name => $source) {
    if (!is_string($source)) throw new RuntimeException('无法读取源码：' . $name);
}

require_once $root . '/server/app/ecom_design/service/SceneModelCapabilityService.php';
require_once $root . '/server/app/ecom_design/service/SkillResolverService.php';
$selectableModels = new ReflectionMethod(
    \app\ecom_design\service\SkillResolverService::class,
    'selectableModelCodes'
);
$selectableModels->setAccessible(true);
assertSameValue(
    ['primary-image', 'fallback-image'],
    $selectableModels->invoke(null, [
        'model_code' => 'primary-image',
        'fallback_model_code' => 'fallback-image',
        'extra_config' => '{}',
    ]),
    '旧场景缺少白名单时必须只兼容主模型和兜底模型'
);
assertSameValue(
    ['premium-image', 'primary-image', 'fallback-image'],
    $selectableModels->invoke(null, [
        'model_code' => 'primary-image',
        'fallback_model_code' => 'fallback-image',
        'extra_config' => json_encode(['selectable_model_codes' => ['premium-image']]),
    ]),
    '显式白名单必须保留管理员选择并补入主模型和兜底模型'
);
assertSameValue(
    ['primary-image'],
    $selectableModels->invoke(null, [
        'model_code' => 'primary-image',
        'fallback_model_code' => '',
        'extra_config' => json_encode(['selectable_model_codes' => []]),
    ]),
    '显式空白名单不得退化为任意模型'
);

assertHas("selectable_model_codes", $sceneLogic, '后台没有保存客户可选模型白名单');
assertHas("model_credit_rules", $sceneLogic, '后台没有保存逐模型积分规则');
assertHas("normalizeVideoCreditRules", $sceneLogic, '视频模型没有分别校验自己的清晰度和秒数售价');
assertHas("videoCapabilityPairs", $sceneEditor, '后台视频售价没有从逐模型能力组合生成');
assertHas("profile.video_combinations", $sceneEditor, '后台没有优先使用已核验视频组合');
assertHas("客户可选模型", $sceneEditor, '后台缺少客户可选模型编辑入口');
assertHas("兜底模型不会再继承默认模型积分", $sceneEditor, '后台缺少兜底独立积分说明');

assertHas("所选模型未被当前场景授权", $resolver, '服务端没有阻止越权模型编码');
assertNotHas("&& \$selectableModelCodes", $resolver, '空模型白名单仍被解释为允许任意模型');
assertHas("? self::normalizeStringList(\$extra['selectable_model_codes'])", $resolver, '服务端没有读取显式模型白名单');
assertHas("(string)(\$scene['model_code'] ?? '')", $resolver, '旧场景白名单没有收敛到主模型');
assertHas("(string)(\$scene['fallback_model_code'] ?? '')", $resolver, '旧场景白名单没有兼容已配置兜底模型');
assertHas("provider_policy_by_model", $resolver, '任务没有冻结逐模型参数策略');
assertHas("credits_by_model", $resolver, '任务没有冻结逐模型积分快照');
assertHas("sceneRule(\$scene, (string)(\$model['code']", $guard, '参数守卫没有按当前模型读取价格');
assertHas("creditsByModel[\$modelCode]", $guard, 'Worker 没有按实际执行模型复核积分');

assertHas("repriceGenerationTaskLocked", $billing, '整任务切换兜底时没有迁移独立积分预扣');
assertHas("repriceGenerationUnitReservation", $billing, '逐张生图切换兜底时没有迁移独立积分预扣');
assertHas("self::hasGenerationUnitBilling(\$taskId)", $billing, '逐张计费任务仍会误走整任务兜底重定价');
assertHas("reserveGenerationUnit() 会通过 repriceGenerationUnitReservation()", $billing, '逐张兜底没有明确交给图片子单迁移预扣');
assertHas("TaskBillingService::repriceGenerationTaskLocked", $execution, '自动兜底没有调用模型独立计价');
assertHas("reserveGenerationUnit(\$taskId, \$index, (string)(\$unit['model_code']", $execution, '逐张生图没有按实际模型预扣');

assertHas("'selectable_model_codes' => \$publicSelectableCodes", $publicData, '公开配置没有下发可选模型');
assertHas("'model_credit_rules' => \$publicModelRules", $publicData, '公开配置没有下发逐模型价格');
assertNotHas(": array_keys(\$models)", $publicData, '旧场景仍向前台开放全部租户模型');
assertHas("\$hasCandidateRule = is_array(\$configuredModelRules[\$code] ?? null)", $publicData, '公开价格没有区分逐模型独立配置');
assertHas("!\$hasExplicitModels && \$code === trim((string)(\$row['fallback_model_code'] ?? ''))", $publicData, '旧场景兜底模型没有受限兼容旧统一价格');
assertHas("continue;", $publicData, '缺少独立价格的显式可选模型没有失败关闭');
assertHas("model_credit_rules?.[model.value]", $studio, '客户视频选项没有跟随当前模型价格');
assertHas("model_code: model.value", $studio, '客户选择没有提交到生成接口');
assertNotHas("model !== scenePrimaryModelCode", $studio, '客户仍被限制只能使用默认模型');

echo "Selectable image/video model pricing contracts passed", PHP_EOL;

function assertHas(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertNotHas(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertSameValue(array $expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . '：' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}
