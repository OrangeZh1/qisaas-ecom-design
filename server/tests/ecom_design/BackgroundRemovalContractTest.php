<?php
declare(strict_types=1);

use app\ecom_design\service\BackgroundRemovalService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/BackgroundRemovalService.php';

$clientRequestId = '6ba7b810-9dad-4e7d-80b4-00c04fd430c8';
$normalized = BackgroundRemovalService::normalizeCreateParams([
    'skill_code' => 'background_remove',
    'client_request_id' => strtoupper($clientRequestId),
    'source_image' => 'uploads/ecom_design/sources/input.png',
    'output_format' => 'PNG',
    'crop' => '1',
    'border' => 2,
    'stamp_crop' => false,
    'model_code' => 'attacker_model',
    'interface_code' => 'attacker_interface',
    'api_key' => 'must-not-survive',
    'secret_key' => 'must-not-survive',
    'base_url' => 'https://attacker.invalid/create',
    'template_code' => 'attacker_template',
    'extra_config' => ['headers' => ['X-API-Key' => 'must-not-survive']],
    'response' => 'bytes',
]);
assertSame('background_remove_model', $normalized['model_code'] ?? '', '客户端仍可覆盖背景移除模型');
assertSame('background_remove', $normalized['scene_code'] ?? '', '客户端仍可覆盖背景移除场景');
assertSame($clientRequestId, $normalized['client_request_id'] ?? '', '幂等请求标识未规范化为 UUID v4');
assertSame('png', $normalized['output_format'] ?? '', '输出格式未规范化');
assertSame(1, $normalized['crop'] ?? -1, '裁边参数未规范化');
assertSame(2, $normalized['border'] ?? -1, '边缘增强参数未规范化');
assertSame(0, $normalized['stamp_crop'] ?? -1, '印花裁切参数未规范化');
assertFalse(isset($normalized['api_key']), 'PC 请求中的 API Key 未被清理');
assertFalse(isset($normalized['secret_key']), 'PC 请求中的 Secret Key 未被清理');
assertFalse(isset($normalized['interface_code']), 'PC 请求仍可选择接口');
assertFalse(isset($normalized['base_url']), 'PC 请求仍可覆盖供应商端点');
assertFalse(isset($normalized['template_code']), 'PC 请求仍可覆盖供应商协议模板');
assertFalse(isset($normalized['extra_config']), 'PC 请求仍可注入供应商请求头');
assertFalse(isset($normalized['response']), 'PC 请求仍可选择原始响应模式');
assertFalse(isset($normalized['ratio']), '背景移除仍伪造普通生图输出比例');

foreach ([
    ['output_format' => 'jpg'],
    ['crop' => 2],
    ['border' => 3],
    ['stamp_crop' => -1],
] as $invalid) {
    assertThrows(static fn() => BackgroundRemovalService::normalizeCreateParams($invalid + [
        'skill_code' => 'background_remove',
        'client_request_id' => $clientRequestId,
        'source_image' => 'uploads/ecom_design/sources/input.png',
    ]), '背景移除参数越界未被拒绝');
}
assertThrows(static fn() => BackgroundRemovalService::normalizeCreateParams([
    'skill_code' => 'background_remove',
    'client_request_id' => $clientRequestId,
    'source_image' => 'uploads/ecom_design/sources/input.png',
    'images' => ['uploads/ecom_design/sources/extra.png'],
]), '多图输入未被拒绝');

foreach ([
    null,
    123,
    '',
    '6ba7b810-9dad-1e7d-80b4-00c04fd430c8',
    '6ba7b810-9dad-4e7d-70b4-00c04fd430c8',
    'background-remove-' . $clientRequestId,
] as $invalidRequestId) {
    assertThrows(static fn() => BackgroundRemovalService::normalizeCreateParams([
        'skill_code' => 'background_remove',
        'client_request_id' => $invalidRequestId,
        'source_image' => 'uploads/ecom_design/sources/input.png',
    ]), '非规范 UUID v4 的幂等请求标识未被拒绝');
}
assertThrows(static fn() => BackgroundRemovalService::normalizeCreateParams([
    'skill_code' => 'background_remove',
    'source_image' => 'uploads/ecom_design/sources/input.png',
]), '背景移除创建允许缺少幂等请求标识');
$previewParams = BackgroundRemovalService::normalizeCreateParams([
    'skill_code' => 'background_remove',
    'source_image' => 'uploads/ecom_design/sources/input.png',
], false);
assertFalse(isset($previewParams['client_request_id']), '仅预检请求被错误写入幂等请求标识');
assertThrows(static fn() => BackgroundRemovalService::providerPayload([
    'source_image' => 'https://cdn.example.com/input.png',
]), '未验证租户归属的素材仍可提交供应商');
assertTrue(BackgroundRemovalService::isServerOnlyCredentialInterface([
    'template_code' => 'koukoutu_background_removal',
    'provider' => 'koukoutu',
]), '抠抠图模板未被识别为服务端只写凭据');
assertTrue(BackgroundRemovalService::isServerOnlyCredentialInterface([
    'template_code' => 'legacy_koukoutu',
    'provider' => 'koukoutu',
]), '旧抠抠图接口仍可读取已保存凭据');
assertFalse(BackgroundRemovalService::isServerOnlyCredentialInterface([
    'template_code' => 'deepseek_chat',
    'provider' => 'openai_compatible',
]), '普通接口被错误禁止按独立权限读取凭据');

$payload = BackgroundRemovalService::providerPayload([
    '_source_assets_verified' => true,
    'source_image' => 'https://cdn.example.com/input.png',
    'output_format' => 'webp',
    'crop' => 0,
    'border' => 1,
    'stamp_crop' => 0,
]);
assertSame('background-removal', $payload['model_key'] ?? '', '供应商模型未由服务端固定');
assertSame('url', $payload['response'] ?? '', '供应商结果未强制使用可持久化 URL 模式');
assertSame('https://cdn.example.com/input.png', $payload['image_url'] ?? '', '已验证素材未进入供应商载荷');
assertFalse(isset($payload['api_key']), '供应商载荷意外包含 API Key');

$historyParameters = BackgroundRemovalService::historyParameters(json_encode([
    'source_image' => 'uploads/ecom_design/sources/private.png',
    'output_format' => 'PNG',
    'crop' => '1',
    'border' => 2,
    'stamp_crop' => false,
    'provider' => 'must-not-leak',
    'interface_code' => 'must-not-leak',
    'api_key' => 'must-not-leak',
], JSON_UNESCAPED_SLASHES));
assertSame([
    'output_format' => 'png',
    'crop' => 1,
    'border' => 2,
    'stamp_crop' => 0,
], $historyParameters, '生成历史参数摘要未严格收敛到抠图安全白名单');
assertFalse(isset($historyParameters['source_image']), '生成历史泄露了输入素材地址');
assertFalse(isset($historyParameters['api_key']), '生成历史泄露了供应商密钥');
BackgroundRemovalService::assertResultMime(['output_format' => 'png'], 'image/png');
BackgroundRemovalService::assertResultMime(['output_format' => 'webp'], 'image/webp');
assertThrows(
    static fn() => BackgroundRemovalService::assertResultMime(['output_format' => 'png'], 'image/jpeg'),
    '背景移除结果允许供应商把透明 PNG 静默降级为 JPEG'
);

$adapter = file_get_contents($serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php') ?: '';
$resource = file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php') ?: '';
$sourceGuard = file_get_contents($serverRoot . '/app/ecom_design/service/SourceAssetGuard.php') ?: '';
$appData = normalizeSource(file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '');
$interfaceLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';
$interfaceView = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-interface/index.vue') ?: '';
$modelView = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-model/index.vue') ?: '';
$resolver = file_get_contents($serverRoot . '/app/ecom_design/service/SkillResolverService.php') ?: '';
$parameterGuard = file_get_contents($serverRoot . '/app/ecom_design/service/ProviderParameterGuard.php') ?: '';
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$billing = file_get_contents($serverRoot . '/app/ecom_design/service/TaskBillingService.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$installSql = file_get_contents($projectRoot . '/app/ecom_design/database/install.sql') ?: '';
$updateSql = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql') ?: '';

foreach ([$installSql, $updateSql] as $sql) {
    assertContains("'background_remove_api'", $sql, '背景移除模型未绑定稳定接口编码');
    assertContains("'background_remove_model'", $sql, '数据库脚本缺少背景移除模型种子');
    assertContains("'background_remove'", $sql, '数据库脚本缺少背景移除 Skill/场景种子');
    assertContains("seed.`code` = 'background_remove'", $sql, '数据库脚本没有向已有租户补齐背景移除 Skill');
    assertContains("(0,'background_remove_api','抠抠图背景移除接口'", $sql, '数据库未预置可配置的抠抠图默认接口蓝图');
    assertContains("(0,'background_remove','背景移除场景','image','background_remove','background_remove','custom_material','','[]','background_remove_model'", $sql, '背景移除系统蓝图仍绑定虚构的普通生图规格');
    assertContains('v1.4.8：背景移除不是普通生图', $sql, '升级脚本缺少旧背景移除输出轴的安全清理');
    assertContains("AND `spec_codes` = '[\"image_1_1\"]'", $sql, '背景移除蓝图迁移未限定旧规格指纹');
    assertNotContains('INSERT_YOUR_API_KEY_HERE', $sql, '数据库脚本写入了示例密钥');
    assertContains('`client_request_id` varchar(64) NULL DEFAULT NULL', $sql, '生成任务缺少 nullable 幂等请求字段');
    assertContains("`client_request_fingerprint` char(64) NOT NULL DEFAULT ''", $sql, '生成任务缺少请求内容指纹字段');
    assertContains('UNIQUE KEY `uk_generation_client_request` (`tenant_id`,`user_id`,`client_request_id`)', $sql, '幂等唯一约束未按租户和用户隔离');
    assertContains("TABLE_NAME='__PREFIX__ed_generation_task' AND COLUMN_NAME='client_request_id'", $sql, '幂等字段迁移不能安全重复执行');
    assertContains("TABLE_NAME='__PREFIX__ed_generation_task' AND COLUMN_NAME='client_request_fingerprint'", $sql, '请求内容指纹字段迁移不能安全重复执行');
    assertContains("INDEX_NAME='uk_generation_client_request'", $sql, '幂等唯一索引迁移不能安全重复执行');
}
assertContains("https://sync.koukoutu.com/v1/create", $resource, '内置模板端点不正确');
assertContains("self::tpl('koukoutu_background_removal'", $resource, '抠抠图未保留在新增通用 AI 接口模板');
assertContains("public const KOUKOUTU_INTERFACE_CODE = 'background_remove_api'", $resource, '通用模板未固定背景移除接口编码');
assertContains("throw new RuntimeException('抠抠图背景移除接口已存在", $resource, '通用模板仍允许创建无效的重复抠图接口');
assertNotContains("DELETE FROM `__PREFIX__ed_ai_interface`\nWHERE `code` = 'background_remove_api'", normalizeSource($updateSql), '更新 SQL 会删除应展示给租户配置的抠抠图默认接口');
assertContains("'X-API-Key: ' . \$key", $adapter, '供应商密钥未放入规定请求头');
assertContains('application/x-www-form-urlencoded', $adapter, '供应商请求未使用表单编码');
assertContains('http_build_query($body', $adapter, '供应商表单载荷未安全编码');
assertContains('BackgroundRemovalService::providerPayload($params)', $adapter, '适配器未使用服务端白名单载荷');
assertContains("['image/jpeg', 'image/png', 'image/webp']", $sourceGuard, '背景移除 MIME 白名单不正确');
assertContains('SourceAssetGuard::assertBackgroundRemovalInput(', $appData, '任务创建前未执行背景移除素材专用校验');
assertContains("BackgroundRemovalService::historyParameters(\$row['request_payload'] ?? '')", $appData, '抠图任务未向生成历史返回安全参数摘要');
assertContains("EdGenerationTask::where('tenant_id', self::currentTenantId())", $appData, '生成历史任务未按租户过滤');
assertContains("->where('user_id', \$userId)", $appData, '生成历史任务未按当前用户过滤');
assertContains("EdGenerationResult::where('tenant_id', self::currentTenantId())", $appData, '生成历史结果未按租户过滤');
assertContains("->where('task_id', \$taskId)\n            ->where('delete_time', 0)", $appData, '生成历史结果未按任务并排除软删除记录');
assertContains("EdGenerationTask::where('tenant_id', self::currentTenantId())\n                ->where('delete_time', 0)", $appData, '生成任务详情未排除软删除记录');
assertContains('SourceAssetGuard::providerParams(', $execution, 'Worker 提交前未二次校验租户素材归属');
assertContains('TaskBillingService::reserveWithSnapshot(', $appData, '背景移除未复用生成任务额度预占');
assertContains("client_request_id 仅用于支持幂等的 AI 工具任务", $appData, '普通生成任务仍可占用 AI 工具幂等命名空间');
assertContains("EdGenerationTask::where('tenant_id', \$tenantId)\n            ->where('user_id', \$userId)\n            ->where('client_request_id', \$clientRequestId)", $appData, '幂等任务查询未同时隔离租户、用户和请求键');
assertContains("'client_request_id' => \$clientRequestId", $appData, '规范化请求键未写入生成任务');
assertContains("'client_request_fingerprint' => \$clientRequestFingerprint", $appData, '规范化请求内容指纹未写入生成任务');
assertContains('generationRequestFingerprint($params)', $appData, 'AI 工具参数规范化后未生成稳定请求指纹');
assertContains('array_is_list($value)', $appData, '请求指纹未区分有序列表与关联映射');
assertContains('ksort($canonical, SORT_STRING)', $appData, '请求指纹没有递归稳定关联键顺序');
assertContains("\$key === 'client_request_id' || str_starts_with(\$key, '_')", $appData, '请求指纹仍包含请求键或内部验证字段');
assertContains("hash('sha256', \$encoded)", $appData, '请求指纹未使用 SHA-256');
assertSame(2, substr_count($appData, 'assertGenerationRequestFingerprint($existingTask, $clientRequestFingerprint)'), '初次预查和唯一键异常回查没有同时验证请求内容');
assertContains('请求标识已被不同创作请求使用', $appData, '同键不同创作请求缺少明确冲突');
assertContains('该请求标识来自旧任务，无法验证创作内容', $appData, '旧空指纹任务仍可能被不安全回放');
$fingerprintAt = strpos($appData, '$clientRequestFingerprint = $clientRequestId !== null');
$assetImportAt = strpos($appData, 'SourceAssetGuard::normalizeParams($params, $tenantId, $userId)', intval($fingerprintAt));
assertTrue($fingerprintAt !== false && $assetImportAt !== false && $fingerprintAt < $assetImportAt, '请求指纹必须在素材导入前按规范化业务参数生成');
assertContains('formatIdempotentGenerationResult($existingTask)', $appData, '重复请求未直接复用既有任务');
assertContains("'idempotent_replay' => true", $appData, '重复请求响应未标记为幂等复用');
assertContains("'idempotent_replay' => false", $appData, '首次创建响应未标记为新任务');
$idempotentBranchStart = strpos($appData, "if (\$clientRequestId !== null) {\n                        \$task = EdGenerationTask::create(\$taskData);");
assertTrue($idempotentBranchStart !== false, '幂等事务未先占有唯一任务行');
$idempotentReserve = strpos($appData, 'TaskBillingService::reserveWithSnapshot(', intval($idempotentBranchStart));
assertTrue($idempotentReserve !== false && $idempotentBranchStart < $idempotentReserve, '并发请求可能在唯一键竞争前重复预占额度');
assertContains("TaskBillingService::settle('generation'", $appData, '任务入队失败未触发生成额度结算/退款');
assertContains('TaskBillingService::settle($kind, $id, $status === \'succeeded\')', $execution, 'Worker 终态未触发统一额度结算');
assertContains('CreditService::refund(', $billing, '积分任务失败没有进入统一退款路径');
assertContains('OutboundUrlGuard::inspect($url', $persistence, '供应商输出下载缺少 SSRF 防护');
assertContains('BackgroundRemovalService::assertResultMime(', $persistence, '背景移除结果未校验实际 MIME 与请求格式一致');
assertContains("'image/webp' => 'webp'", $persistence, '供应商 URL 结果没有按真实 MIME 选择存储扩展名');
assertContains("Db::name('ed_generation_result')->insertGetId", $persistence, '供应商输出未落到生成结果存储');
assertContains('BackgroundRemovalService::isServerOnlyCredentialInterface($row)', $interfaceLogic, '租户后端未阻止读取已保存抠抠图凭据');
assertContains('抠抠图凭据仅保存在服务端，不能读取', $interfaceLogic, '租户后端缺少抠抠图凭据只写边界');
assertContains('editForm.id && !isKoukoutuTemplate', $interfaceView, '租户 UI 仍向抠抠图接口显示读取凭据入口');
assertContains('if (!editForm.id || isKoukoutuTemplate.value) return', $interfaceView, '租户 UI 凭据读取处理器未阻止抠抠图模板');
assertNotContains('data-koukoutu-config', $interfaceView, '租户 UI 仍保留独立抠图快捷配置按钮');
assertNotContains('openKoukoutuConfig', $interfaceView, '租户 UI 仍保留独立抠图快捷配置处理器');
assertNotContains('koukoutuInterface', $interfaceView, '租户 UI 仍维护独立抠图快捷入口状态');
assertContains('@click="openEdit(row)">编辑</el-button>', $interfaceView, '抠图接口没有归入普通接口列表编辑');
assertContains("capabilitySummary(['background_removal', 'image_edit'])", $interfaceView, '抠图接口能力没有显示为背景移除与图片编辑');
assertContains("background_removal: { label: '背景移除'", $modelView, '背景移除模型缺少专用技术职责');
assertContains("image_edit: { label: '图片编辑'", $modelView, '背景移除模型缺少图片编辑技术职责');
assertContains('return [modelRoles.background_removal, modelRoles.image_edit]', $modelView, '背景移除模型列表没有同时展示背景移除与图片编辑');
assertContains('isBackgroundRemovalRow(editForm) ? []', $modelView, '背景移除模型仍展示普通图片生成规格表单');
assertContains('不使用普通生图比例、尺寸、清晰度或生成方式', $modelView, '背景移除模型没有解释专用输出规格边界');
assertContains("return '单图输入 / 透明背景输出'", $modelView, '背景移除模型没有显示单图输入与透明背景输出规格');
assertContains('$skillCode === BackgroundRemovalService::SKILL_CODE', $resolver, '背景移除仍受租户同名 Skill 状态影响');
assertContains("findActiveSystemRow('ed_ai_scene_assignment'", $resolver, '背景移除未固定读取系统场景蓝图');
assertContains("findActiveSystemRow('ed_ai_model'", $resolver, '背景移除未固定读取系统模型蓝图');
assertContains('$matchedSpec = $builtInBackgroundRemoval', $resolver, '背景移除仍会进入普通图片输出规格匹配');
assertContains('isBackgroundRemovalContract($params, $scene, $model, $interface)', $parameterGuard, '通用参数守卫未识别背景移除专用契约');
assertContains('groupApplies($sceneType, $key, $backgroundRemoval)', $parameterGuard, '背景移除仍会套用普通生图输出参数轴');

echo 'Background removal contracts passed: strict UUID idempotency, isolated concurrent create, queued billing and persisted output', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function normalizeSource(string $source): string
{
    return str_replace(["\r\n", "\r"], "\n", $source);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertFalse(bool $value, string $message): void
{
    if ($value) throw new RuntimeException($message);
}

function assertTrue(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function assertThrows(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
}
