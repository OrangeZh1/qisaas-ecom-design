<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;

$projectRoot = dirname(__DIR__, 3);
$serverRoot = $projectRoot . '/server';
require_once $serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php';

$view = (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-interface/index.vue');
$built = (string)file_get_contents($projectRoot . '/tenant/dist-app/ecom_design/ai-interface/index.js');
$controller = (string)file_get_contents($serverRoot . '/app/tenantapi/controller/app/ecom_design/AiInterfaceController.php');
$logic = (string)file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php');
$validate = (string)file_get_contents($serverRoot . '/app/tenantapi/validate/app/ecom_design/AiInterfaceValidate.php');
$resource = (string)file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php');

$wizard = sourceSection(
    $view,
    '<el-dialog v-model="showConnectionWizard"',
    '<el-dialog v-model="showEdit"'
);
foreach ([
    '连接 AI 服务商',
    '选择一个服务商账号',
    '选择要开通的能力',
    '已自动复用，无需重复填写',
    'connectionForm.template_codes',
    'selectedCredentialSource',
    'connectionForm.api_key',
    '更换 API Key',
    'connectionSubmitLabel',
] as $needle) {
    assertContains($needle, $wizard, '普通服务商连接向导缺少必要流程：' . $needle);
}
foreach (['Base URL', 'API Key 来源', '已保存连接', '接口模板', '能力分配', 'Secret Key', '扩展配置 JSON', '编码'] as $technicalLabel) {
    assertNotContains($technicalLabel, $wizard, '普通向导仍暴露高级技术字段：' . $technicalLabel);
}
assertContains('自定义接口 / 高级配置', $view, '专家配置入口未与普通向导分离');
foreach (['providerGroups', 'configuredTemplateCodes', 'providerMeta', 'wizardTemplatePriority'] as $needle) {
    assertContains($needle, $view, '前端未按服务商账号分组或过滤已开通能力');
}
foreach ([
    '!isTemplateTurnkeyReady(template)',
    '待官方文档核验',
    'selectedProviderGroup.pending_documentation_count',
    '未核验模型已暂停一键开通；已存在的客户配置不会被覆盖或删除。',
] as $needle) {
    assertContains($needle, $wizard, '连接向导未明确禁用或说明待核验模板：' . $needle);
}
foreach (['row?.template_code', 'credentialSources.value.find', 'selectProviderGroup(providerGroup)', 'showConnectionWizard.value = true'] as $needle) {
    assertContains($needle, $view, '列表中的内置服务商编辑入口未直接进入简易密钥更换流程：' . $needle);
}
$openEdit = sourceSection($view, 'const openEdit =', '    Object.assign(editForm');
assertNotContains('credentialEditing.value = true', $openEdit, '编辑已连接服务商仍强制进入新密钥模式，导致复用确认按钮被禁用');
$submitState = sourceSection($view, 'const connectionSubmitDisabled =', 'const legacyCapabilityNames');
foreach (['selectedCredentialSource.value', 'hasNewKey', "'确认开通'"] as $needle) {
    assertContains($needle, $submitState, '连接按钮状态未区分凭据复用与新密钥输入：' . $needle);
}
foreach (['template_codes', 'auth_source_code', 'api_key', 'await aiInterfaceAdd(payload)'] as $needle) {
    assertContains($needle, methodSection($view, 'const saveProviderConnection'), '向导保存请求缺少最小载荷：' . $needle);
}
$saveProviderConnection = methodSection($view, 'const saveProviderConnection');
foreach (['credentialEditing.value', 'selectedCredentialSource.value.id', 'await aiInterfaceEdit({ id:', 'API Key 已更新并同步'] as $needle) {
    assertContains($needle, $saveProviderConnection, '已连接服务商无法在普通向导内安全更换密钥：' . $needle);
}
assertContains(
    'await aiInterfaceEdit({ id: selectedCredentialSource.value.id, api_key: nextKey })',
    $saveProviderConnection,
    '密钥轮换不应要求前端回传编码或整条接口配置'
);
assertContains('autocomplete="off"', $wizard, '普通向导的 API Key 输入仍会触发浏览器密码保存');
assertContains('name="provider-api-key"', $wizard, 'API Key 输入缺少独立字段语义');
assertNotContains('type="password"', $wizard, '普通向导仍把 API Key 识别成网页登录密码');
assertContains('-webkit-text-security: disc', $view, '文本型 API Key 输入没有保持默认遮罩显示');

assertContains("array_key_exists('template_codes', \$params)", $controller, '控制器未将向导请求路由到 addConnection');
$controllerEdit = methodSection($controller, 'public function edit');
foreach ([
    "['id', 'api_key']",
    "array_key_exists('api_key', \$params)",
    "goCheck('credentialRotation')",
    'AiInterfaceLogic::rotateCredential($params)',
] as $needle) {
    assertContains($needle, $controllerEdit, '最小密钥轮换请求仍会落入要求编码的通用编辑校验：' . $needle);
}
assertContains('public function sceneCredentialRotation()', $validate, '接口验证器缺少独立密钥轮换场景');
$credentialRotationValidation = methodSection($validate, 'public function sceneCredentialRotation');
foreach (["only(['id', 'api_key'])", "append('id', 'require|integer|gt:0')", "append('api_key', 'require|length:1,512')"] as $needle) {
    assertContains($needle, $credentialRotationValidation, '密钥轮换契约未严格限制 id/API Key：' . $needle);
}
$addConnection = methodSection($logic, 'public static function addConnection');
foreach ([
    'array_unique',
    'withConfigurationLock($tenantId',
    'Db::transaction(',
    "->where('tenant_id', \$tenantId)",
    "->whereIn('template_code', \$templateCodes)",
    "->where('delete_time', 0)",
    'connectionRowsByTemplate($existingTemplateRows)',
    'parent::edit($record) : parent::add($record)',
    '一次只能配置同一个服务商账号下的能力',
    '已有账号连接会自动复用，请勿重复提交 API Key',
    'assertReusableCredentialSourceForGroup(',
    '本次操作已回滚',
    'syncDefaultModels($interface, $tenantId, true)',
    "empty(\$template['turnkey_ready'])",
    'AiInterfaceResourceService::TURNKEY_STATUS_READY',
    'AiInterfaceResourceService::DOCUMENTATION_STATUS_VERIFIED',
    'AiInterfaceResourceService::DOCUMENTATION_PENDING_NOTICE',
    'deletedKoukoutuInterfaceForReconnect(',
    '$restoringDeleted',
    'restoreDeletedInterface($record, $tenantId)',
] as $needle) {
    assertContains($needle, $addConnection, '连接向导后端缺少原子性、去重或自动资源同步保护：' . $needle);
}
assertOrdered('withConfigurationLock($tenantId', 'Db::transaction(', $addConnection, '必须先取得租户配置锁再开启事务');
assertOrdered('Db::transaction(', 'parent::edit($record) : parent::add($record)', $addConnection, '接口写入未包含在回滚事务中');
assertOrdered("empty(\$template['turnkey_ready'])", '$existingTemplateRows =', $addConnection, '未核验模板必须在读取或修改客户接口配置前被拒绝');
assertOrdered('parent::edit($record) : parent::add($record)', 'syncDefaultModels($interface, $tenantId, true)', $addConnection, '模型/场景同步未与接口写入保持同一事务');

$sourceGuard = methodSection($resource, 'public static function assertReusableCredentialSourceForGroup');
assertContains('syncImage25Models($credentialSource, $tenantId)', $addConnection, '复用已有 Image2 账号时没有补齐独立 2.5 模型');
$privateSourceGuard = methodSection($resource, 'private static function assertReusableCredentialSource');
assertContains("['credential_group' => \$credentialGroup]", $sourceGuard, '向导未将目标服务商分组交给服务端校验');
foreach ([
    "->where('tenant_id', \$tenantId)",
    "->where('status', 1)",
    "->where('delete_time', 0)",
    'lock(true)',
    "trim((string)(\$source['api_key'] ?? '')) === ''",
    "trim((string)(\$sourceExtra['auth_source_code'] ?? '')) !== ''",
    '$sourceGroup !== $targetGroup',
] as $needle) {
    assertContains($needle, $privateSourceGuard, '凭据源校验缺少租户、直接密钥、行锁或服务商隔离：' . $needle);
}
assertContains('bool $allowTemplateBootstrap = false', $resource, '普通高级保存与向导自动建模未保持行为隔离');
assertContains("'configured_template_codes' => array_values(array_unique", $logic, '配置 API 未向向导返回去重的已开通模板');
assertContains("->where('api_key', '<>', '')", $logic, '未填写 Key 的租户预置蓝图仍被误判为已连接');

assertSame('duomi', AiInterfaceResourceService::template('duomi_image2')['credential_group'] ?? '', '多米图片模板凭据组错误');
assertSame('duomi', AiInterfaceResourceService::template('duomi_veo_grok_video')['credential_group'] ?? '', '多米视频模板未与图片模板共用账号');
assertNotSame(
    AiInterfaceResourceService::template('deepseek_chat')['credential_group'] ?? '',
    AiInterfaceResourceService::template('zhipu_glm')['credential_group'] ?? '',
    '不同服务商被错误合并为同一凭据组'
);
assertContains('KOUKOUTU_INTERFACE_CODE', $addConnection, '抠抠图向导未继续锁定稳定接口编码');

$add = methodSection($logic, 'public static function add');
assertContains('deletedKoukoutuInterfaceForReconnect($params, $tenantId, true)', $add, '高级新增未恢复已删除的抠图固定连接');
assertContains('restoreDeletedInterface($params, $tenantId)', $add, '高级新增命中抠图墓碑后仍尝试插入新行');

$deletedReconnect = methodSection($logic, 'private static function deletedKoukoutuInterfaceForReconnect');
foreach ([
    "->where('tenant_id', \$tenantId)",
    'AiInterfaceResourceService::KOUKOUTU_INTERFACE_CODE',
    'AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE',
    "->where('delete_time', '>', 0)",
    'lock(true)',
] as $needle) {
    assertContains($needle, $deletedReconnect, '抠图墓碑查找缺少租户、固定编码、模板或行锁限制：' . $needle);
}

$restoreDeleted = methodSection($logic, 'private static function restoreDeletedInterface');
foreach ([
    "\$data['delete_time'] = 0",
    "\$data['update_time'] = time()",
    "->where('tenant_id', \$tenantId)",
    "->where('id', \$id)",
    'AiInterfaceResourceService::KOUKOUTU_INTERFACE_CODE',
    'AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE',
    "->where('delete_time', '>', 0)",
    'intval($updated) !== 1',
] as $needle) {
    assertContains($needle, $restoreDeleted, '抠图墓碑恢复缺少定向约束或完整性校验：' . $needle);
}

$turnkeyReadyTemplates = [
    'duomi_image2',
    'duomi_banana',
    'duomi_midjourney',
    'duomi_veo_grok_video',
    'duomi_seedance2',
    'volcengine_seedance2',
    'aliyun_wan_image',
    'volcengine_seedream_image',
    'aliyun_happyhorse_t2v',
    'koukoutu_background_removal',
    'deepseek_chat',
    'zhipu_glm',
];
foreach ($turnkeyReadyTemplates as $templateCode) {
    $template = AiInterfaceResourceService::template($templateCode);
    assertSame(true, $template['turnkey_ready'] ?? null, $templateCode . ' 应允许一键开通');
    assertSame('ready', $template['turnkey_status'] ?? '', $templateCode . ' turnkey 状态错误');
    assertSame('verified', $template['documentation_status'] ?? '', $templateCode . ' 文档状态错误');
}
$documentationPendingTemplates = [];
foreach ($documentationPendingTemplates as $templateCode) {
    $template = AiInterfaceResourceService::template($templateCode);
    assertSame(false, $template['turnkey_ready'] ?? null, $templateCode . ' 未核验却允许一键开通');
    assertSame('blocked', $template['turnkey_status'] ?? '', $templateCode . ' turnkey 状态错误');
    assertSame('pending', $template['documentation_status'] ?? '', $templateCode . ' 文档状态错误');
    assertSame('待官方文档核验', $template['documentation_notice'] ?? '', $templateCode . ' 缺少待核验说明');
}
$customTemplate = AiInterfaceResourceService::template('custom_openai');
assertSame(false, $customTemplate['turnkey_ready'] ?? null, '自定义 OpenAI 不应误入内置一键开通');
assertSame('not_applicable', $customTemplate['turnkey_status'] ?? '', '自定义 OpenAI turnkey 状态应为不适用');
assertSame('user_supplied', $customTemplate['documentation_status'] ?? '', '自定义 OpenAI 应继续由客户提供文档与地址');

$rotateCredential = methodSection($logic, 'public static function rotateCredential');
foreach ([
    "is_string(\$params['api_key'] ?? null)",
    'if ($tenantId <= 0)',
    'withConfigurationLock($tenantId',
    'Db::transaction(',
    "->where('tenant_id', \$tenantId)",
    "->where('id', intval(\$params['id'] ?? 0))",
    "->where('delete_time', 0)",
    'hasActiveAttempts(',
    'assertReusableCredentialSourceForGroup(',
    "'api_key' => \$apiKey",
    'syncSharedCredentialDependents($source, $tenantId)',
] as $needle) {
    assertContains($needle, $rotateCredential, '密钥轮换缺少租户/凭据组隔离、事务或能力同步：' . $needle);
}
assertOrdered("->where('tenant_id', \$tenantId)", "'api_key' => \$apiKey", $rotateCredential, '密钥更新必须先限定当前租户');
assertOrdered("'api_key' => \$apiKey", 'syncSharedCredentialDependents($source, $tenantId)', $rotateCredential, '必须先更新源密钥再同步同账号能力');

foreach ([$view, $built] as $content) {
    assertContains('已自动复用，无需重复填写', $content, '源码或构建产物缺少自动复用提示');
    assertContains('更换 API Key', $content, '源码或构建产物缺少服务商账号密钥更换入口');
    assertContains('保存新密钥', $content, '源码或构建产物缺少独立密钥保存状态');
    assertContains('保存并开通', $content, '源码或构建产物缺少向导保存操作');
    assertContains('待官方文档核验', $content, '源码或构建产物缺少未核验模板提示');
    assertContains('turnkey_ready', $content, '源码或构建产物未按服务端 turnkey 状态禁用模板');
}

echo 'AI provider connection wizard contracts passed: simple flow, one-key reuse and rotation, tenant/provider isolation, atomic rollback and model/scene bootstrap', PHP_EOL;

function methodSection(string $source, string $signature): string
{
    $start = strpos($source, $signature);
    if ($start === false) throw new RuntimeException('缺少方法：' . $signature);
    $nextPublic = strpos($source, "\n    public static function ", $start + strlen($signature));
    $nextPrivate = strpos($source, "\n    private static function ", $start + strlen($signature));
    $candidates = array_values(array_filter([$nextPublic, $nextPrivate], static fn($value) => $value !== false));
    $end = $candidates ? min($candidates) : strlen($source);
    return substr($source, $start, $end - $start);
}

function sourceSection(string $source, string $startNeedle, string $endNeedle): string
{
    $start = strpos($source, $startNeedle);
    $end = strpos($source, $endNeedle, $start === false ? 0 : $start + strlen($startNeedle));
    if ($start === false || $end === false || $end <= $start) throw new RuntimeException('无法提取源码段：' . $startNeedle);
    return substr($source, $start, $end - $start);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertOrdered(string $first, string $second, string $haystack, string $message): void
{
    $firstAt = strpos($haystack, $first);
    $secondAt = strpos($haystack, $second);
    if ($firstAt === false || $secondAt === false || $firstAt >= $secondAt) throw new RuntimeException($message);
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) throw new RuntimeException($message . ' actual=' . var_export($actual, true));
}

function assertNotSame($left, $right, string $message): void
{
    if ($left === $right) throw new RuntimeException($message);
}
