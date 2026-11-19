<?php
declare(strict_types=1);

use app\ecom_design\service\PromptAssistantService;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/SceneModelCapabilityService.php';
require_once $sourceServer . '/app/ecom_design/service/PromptAssistantService.php';

assertSame('deepseek-v4-flash', PromptAssistantService::DEFAULT_TEXT_MODEL, '提示词润色默认模型不正确');
assertSame('glm-4.6v', PromptAssistantService::DEFAULT_MULTIMODAL_MODEL, '爆款复刻默认模型不正确');
$promptControllerSource = file_get_contents($sourceServer . '/app/api/controller/app/ecom_design/PromptController.php') ?: '';
assertContains('function polish(', $promptControllerSource, '缺少提示词润色接口');
assertContains('function viralClone(', $promptControllerSource, '缺少爆款复刻接口');

$normalizeImages = privateMethod('normalizeImages');
$images = $normalizeImages->invoke(null, [
    'https://cdn.example.test/one.jpg',
    ['url' => 'https://cdn.example.test/two.png'],
    ['uri' => 'https://cdn.example.test/three.webp'],
    'https://cdn.example.test/four.jpg',
    'javascript:alert(1)',
]);
assertSame(3, count($images), '爆款复刻应最多接收 3 张安全图片');
assertSame('https://cdn.example.test/three.webp', $images[2] ?? '', '参考图顺序或对象格式兼容失败');
assertSame(
    ['https://cdn.example.test/safe.jpg'],
    $normalizeImages->invoke(null, [
        'data:image/png;base64,' . str_repeat('a', 64),
        'javascript:alert(1)',
        str_repeat('https://cdn.example.test/', 200),
        'https://cdn.example.test/safe.jpg',
    ]),
    '参考图必须拒绝 data URL、非 HTTP(S) 地址与超长地址'
);

$fixedModelRequest = privateMethod('assertFixedModelRequest');
$fixedModelRequest->invoke(null, '', 'prompt_deepseek');
$fixedModelRequest->invoke(null, 'prompt_deepseek', 'prompt_deepseek');
assertThrows(
    static fn() => $fixedModelRequest->invoke(null, 'deepseek_v4_pro', 'prompt_deepseek'),
    '固定使用管理员配置的主模型',
    '客户端仍可切换提示词助手的固定主模型'
);

$modelSupportsScene = privateMethod('modelSupportsScene');
$deepseek = ['model_type' => 'text', 'capabilities' => ['text', 'copywriting', 'prompt_rewrite']];
$glm = ['model_type' => 'multimodal', 'capabilities' => ['multimodal', 'vision', 'analysis', 'image_analysis', 'prompt_reverse', 'text', 'copywriting']];
$glmWithoutText = ['model_type' => 'multimodal', 'capabilities' => ['multimodal', 'vision', 'analysis', 'image_analysis', 'prompt_reverse']];
$unrelatedMultimodal = ['model_type' => 'multimodal', 'capabilities' => ['multimodal', 'image_generation']];
assertSame(true, $modelSupportsScene->invoke(null, $deepseek, PromptAssistantService::SCENE_PROMPT_POLISH), 'DeepSeek 文案模型被错误排除');
assertSame(true, $modelSupportsScene->invoke(null, $glm, PromptAssistantService::SCENE_PROMPT_POLISH), '具备明确文本能力的 GLM 被错误排除');
assertSame(false, $modelSupportsScene->invoke(null, $glmWithoutText, PromptAssistantService::SCENE_PROMPT_POLISH), '缺少明确文本能力的多模态模型进入文案场景');
assertSame(false, $modelSupportsScene->invoke(null, $unrelatedMultimodal, PromptAssistantService::SCENE_PROMPT_POLISH), '无关多模态模型进入文案场景');
assertSame(true, $modelSupportsScene->invoke(null, $glm, PromptAssistantService::SCENE_VIRAL_PROMPT_CLONE), 'GLM prompt_reverse 能力未被识别');
assertSame(false, $modelSupportsScene->invoke(null, $deepseek, PromptAssistantService::SCENE_VIRAL_PROMPT_CLONE), '普通文本模型进入提示词反推');
assertSame(false, $modelSupportsScene->invoke(null, $unrelatedMultimodal, PromptAssistantService::SCENE_VIRAL_PROMPT_CLONE), '缺少 prompt_reverse 的多模态模型进入提示词反推');

$supportsThinking = privateMethod('supportsThinkingOption');
assertSame(true, $supportsThinking->invoke(null, ['interface' => ['template_code' => 'deepseek_chat']]), 'DeepSeek 内置模板应支持 thinking 参数');
assertSame(true, $supportsThinking->invoke(null, ['interface' => ['template_code' => 'zhipu_glm']]), 'GLM 内置模板应支持 thinking 参数');
assertSame(false, $supportsThinking->invoke(null, ['interface' => ['template_code' => 'custom_openai']]), '自定义兼容接口不应被强制传入 thinking 参数');

$sceneCredits = privateMethod('sceneCredits');
assertSame(1, $sceneCredits->invoke(null, []), '未配置场景积分时应采用安全默认值');
assertSame(2, $sceneCredits->invoke(null, ['extra_config' => '{"credit_rule":{"base_credits":1.2}}']), '场景积分应向上取整');

$extract = privateMethod('extractText');
assertSame(
    '奶油色背景，柔和侧光',
    $extract->invoke(null, [['type' => 'text', 'text' => "```text\n奶油色背景，柔和侧光\n```"]]),
    '提示词结果 Markdown 围栏清理失败'
);
assertSame(
    '高留白商品主图',
    $extract->invoke(null, [['type' => 'json', 'data' => ['prompt' => '高留白商品主图']]]),
    'JSON 提示词结果提取失败'
);

$polishPrompt = privateMethod('polishSystemPrompt')->invoke(null);
$clonePrompt = privateMethod('viralCloneSystemPrompt')->invoke(null);
foreach (['不得虚构', '只输出'] as $marker) {
    if (!str_contains($polishPrompt, $marker)) throw new RuntimeException('润色系统提示词缺少约束：' . $marker);
}
foreach (['不复制', 'Logo', '只输出'] as $marker) {
    if (!str_contains($clonePrompt, $marker)) throw new RuntimeException('复刻系统提示词缺少合规约束：' . $marker);
}

$serverRoot = $sourceServer;
$projectRoot = dirname($serverRoot);
if (!is_file($projectRoot . '/app/ecom_design/database/install.sql')) {
    $projectRoot = $serverRoot;
}
$serviceSource = file_get_contents($serverRoot . '/app/ecom_design/service/PromptAssistantService.php') ?: '';
$refundQueueSource = file_get_contents($serverRoot . '/app/ecom_design/service/CreditRefundQueueService.php') ?: '';
$controllerSource = file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/PromptController.php') ?: '';
$pcAssistantSource = file_get_contents($projectRoot . '/pc/src/components/studio/PromptAssistant.vue') ?: '';
foreach (['CreditService::consume', 'CreditRefundQueueService::enqueueAndProcess', 'acquireUsageGuard', 'releaseUsageGuard', 'GET_LOCK', 'RELEASE_LOCK', 'Cache::inc'] as $marker) {
    if (!str_contains($serviceSource, $marker)) throw new RuntimeException('提示词助手缺少计费或防重保护：' . $marker);
}
foreach (['self::assertFixedModelRequest($requestedModelCode, $sceneModelCode)', "self::activeRow('ed_ai_model', 'code', \$sceneModelCode", 'SceneModelCapabilityService::supports'] as $marker) {
    if (!str_contains($serviceSource, $marker)) throw new RuntimeException('提示词助手缺少固定主模型执行约束：' . $marker);
}
foreach (['availableModels(', 'usort($models', '$models[0]'] as $forbidden) {
    if (str_contains($serviceSource, $forbidden)) throw new RuntimeException('提示词助手仍会静默回落到其他模型：' . $forbidden);
}
foreach (['CreditService::refund', 'processPending', "'status' => 'failed'", "'status' => 'succeeded'"] as $marker) {
    if (!str_contains($refundQueueSource, $marker)) throw new RuntimeException('提示词助手退款缺少持久化补偿：' . $marker);
}
if (!str_contains($controllerSource, "['_client_ip']")) throw new RuntimeException('提示词助手接口缺少客户端 IP 限流上下文');
assertContains('images: draftImages.value.map((image) => image.storagePath)', $pcAssistantSource, '爆款复刻仍向服务端提交预览 URL 而非受控存储路径');
assertContains(':src="image.previewUrl"', $pcAssistantSource, '爆款复刻没有分离展示 URL 与受控存储路径');
if (str_contains($pcAssistantSource, 'item.value.previewUrl || item.value.storagePath]')) {
    throw new RuntimeException('爆款复刻仍把预览 URL 保存为供应商输入');
}
assertContains('for (const file of selected)', $pcAssistantSource, '多选素材没有按后端用户锁顺序上传');
if (str_contains($pcAssistantSource, 'Promise.allSettled(selected.map')) {
    throw new RuntimeException('多选素材仍并发争抢同一用户上传锁');
}

foreach (['install.sql', 'update.sql'] as $sqlFile) {
    $sql = file_get_contents($projectRoot . '/app/ecom_design/database/' . $sqlFile) ?: '';
    foreach (['deepseek_prompt_api', 'glm46v_multimodal_api', 'prompt_deepseek', 'viral_glm46v', 'prompt_polish', 'viral_prompt_clone'] as $marker) {
        if (!str_contains($sql, $marker)) throw new RuntimeException($sqlFile . ' 缺少种子：' . $marker);
    }
    foreach ([
        'CREATE TEMPORARY TABLE `ecom_v141_active_tenant`',
        "installed_app.`code` = 'ecom_design'",
        'JOIN `__PREFIX__tenant` AS active_tenant ON active_tenant.`id` = grants.`tenant_id`',
        'COALESCE(active_tenant.`delete_time`, 0) = 0',
        'FROM `ecom_v141_active_tenant` AS tenant_scope',
    ] as $marker) {
        if (!str_contains($sql, $marker)) throw new RuntimeException($sqlFile . ' 缺少活跃授权租户增量范围：' . $marker);
    }
    if (!str_contains($sql, '"base_credits":1')) throw new RuntimeException($sqlFile . ' 缺少提示词助手积分规则');
    if (!str_contains($sql, 'ed_credit_refund_queue')) throw new RuntimeException($sqlFile . ' 缺少积分退款补偿队列表');
    foreach (["'copywriting','','prompt_polish','custom_material'", "'analysis','','viral_prompt_clone','custom_material'"] as $marker) {
        if (!str_contains($sql, $marker)) throw new RuntimeException($sqlFile . ' 助手场景包含不可编辑的 Skill 或生成类型引用：' . $marker);
    }
}

if (getenv('PROMPT_ASSISTANT_DB_LOCK_TEST') === '1') {
    $acquireGuard = privateMethod('acquireUsageGuard');
    $releaseGuard = privateMethod('releaseUsageGuard');
    $guard = $acquireGuard->invoke(null, 999999, random_int(100000, 999999), 'prompt_contract', '');
    if (empty($guard['lock_name'])) throw new RuntimeException('数据库互斥锁未成功取得');
    $releaseGuard->invoke(null, $guard);
}

echo 'Prompt assistant contracts passed: DeepSeek polish, GLM-4.6V multimodal clone', PHP_EOL;

function privateMethod(string $name): ReflectionMethod
{
    $method = new ReflectionMethod(PromptAssistantService::class, $name);
    $method->setAccessible(true);
    return $method;
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle);
    }
}

function assertThrows(callable $callback, string $messagePart, string $message): void
{
    try {
        $callback();
    } catch (Throwable $exception) {
        $actual = $exception instanceof ReflectionException && $exception->getPrevious()
            ? $exception->getPrevious()->getMessage()
            : $exception->getMessage();
        if (str_contains($actual, $messagePart)) return;
        throw new RuntimeException($message . ' actual=' . $actual);
    }
    throw new RuntimeException($message . ' expected exception');
}
