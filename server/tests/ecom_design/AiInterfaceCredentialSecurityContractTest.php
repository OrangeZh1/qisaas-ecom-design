<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;
use app\tenantapi\listener\OperationLog as TenantOperationLog;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php';
require_once $serverRoot . '/app/tenantapi/listener/OperationLog.php';

$resource = file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php') ?: '';
$lists = file_get_contents($serverRoot . '/app/tenantapi/lists/app/ecom_design/AiInterfaceLists.php') ?: '';
$logic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';
$controller = file_get_contents($serverRoot . '/app/tenantapi/controller/app/ecom_design/AiInterfaceController.php') ?: '';
$listener = file_get_contents($serverRoot . '/app/tenantapi/listener/OperationLog.php') ?: '';
$api = file_get_contents($projectRoot . '/tenant/ecom_design/api/ecom_design.ts') ?: '';
$view = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-interface/index.vue') ?: '';

$masked = AiInterfaceResourceService::maskCredentialsForResponse([
    'template_code' => 'custom_openai',
    'base_url' => 'http://provider.example/submit?api_key=base-url-secret&mode=fast&customer_value=opaque-customer-secret',
    'api_key' => 'api-real-value',
    'secret_key' => 'secret-real-value',
    'extra_config' => json_encode([
        'query_api_url' => 'http://provider.example/query?X-Amz-Signature=aws-signature&X-Amz-Credential=aws-credential&mode=poll',
        'edit_api_url' => 'http://provider.example/edit?X-Goog-Signature=google-signature&subscription-key=subscription-secret',
        'headers' => ['X-Partner' => 'opaque-header-value'],
        'nested' => ['access_token' => 'nested-token-value'],
    ], JSON_UNESCAPED_SLASHES),
]);
assertSame('********', $masked['api_key'] ?? null, '列表/详情 API Key 未固定掩码');
assertSame('********', $masked['secret_key'] ?? null, '列表/详情 Secret Key 未固定掩码');
assertSame(1, $masked['has_api_key'] ?? null, 'API Key 存在标记缺失');
assertSame(1, $masked['has_secret_key'] ?? null, 'Secret Key 存在标记缺失');
assertSame(1, $masked['has_custom_headers'] ?? null, '自定义请求头存在标记缺失');
assertSame(1, $masked['has_url_secret'] ?? null, 'URL query 凭据存在标记缺失');
$maskedBaseUrl = (string)($masked['base_url'] ?? '');
assertFalse(str_contains($maskedBaseUrl, 'base-url-secret'), 'base_url query 凭据未掩码');
assertContains('api_key=********', $maskedBaseUrl, 'base_url query 未返回固定掩码');
assertContains('mode=********', $maskedBaseUrl, '自定义 base_url 任意有值 query 未默认掩码');
assertContains('customer_value=********', $maskedBaseUrl, '自定义 query 任意参数名仍泄露');
$maskedExtra = json_decode((string)$masked['extra_config'], true);
assertSame('********', $maskedExtra['headers']['X-Partner'] ?? null, '自定义请求头值未掩码');
assertSame('********', $maskedExtra['nested']['access_token'] ?? null, '扩展配置嵌套凭据未掩码');
foreach (['aws-signature', 'aws-credential', 'google-signature', 'subscription-secret'] as $urlSecret) {
    assertFalse(str_contains(json_encode($maskedExtra), $urlSecret), '签名 URL 凭据未掩码：' . $urlSecret);
}
assertContains('mode=********', (string)($maskedExtra['query_api_url'] ?? ''), '自定义扩展 URL 任意 query 未默认掩码');

$builtInMasked = AiInterfaceResourceService::maskCredentialsForResponse([
    'template_code' => 'deepseek_chat',
    'base_url' => 'http://provider.example/submit?api_key=built-in-query-secret&mode=fast',
    'extra_config' => '{}',
]);
assertContains('api_key=********', (string)$builtInMasked['base_url'], '内置端点已知敏感 query 未掩码');
assertContains('mode=fast', (string)$builtInMasked['base_url'], '内置固定模板非敏感 query 被过度掩码');

$saved = AiInterfaceResourceService::credentialFieldsForSave(
    ['api_key' => '********'],
    ['api_key' => 'saved-api-key', 'secret_key' => 'saved-secret-key']
);
assertSame('saved-api-key', $saved['api_key'] ?? null, 'API Key 掩码被回写覆盖原凭据');
assertSame('saved-secret-key', $saved['secret_key'] ?? null, '缺失 Secret Key 被编辑请求清空');
$restore = new ReflectionMethod(AiInterfaceResourceService::class, 'restoreMaskedValues');
$restore->setAccessible(true);
$restoredExtra = $restore->invoke(null,
    ['headers' => ['X-Partner' => '********']],
    ['headers' => ['X-Partner' => 'saved-header-secret']]
);
assertSame('saved-header-secret', $restoredExtra['headers']['X-Partner'] ?? null, '自定义头掩码被回写覆盖原凭据');

$restoreUrl = new ReflectionMethod(AiInterfaceResourceService::class, 'restoreMaskedUrlQuery');
$restoreUrl->setAccessible(true);
$savedUrl = 'http://provider.example/query?api_key=saved-query-secret&mode=poll';
$restoredUrl = (string)$restoreUrl->invoke(null, 'http://provider.example/query?api_key=********&mode=poll', $savedUrl);
assertSame($savedUrl, $restoredUrl, '相同端点及参数未恢复 query 凭据掩码');
$changedHost = (string)$restoreUrl->invoke(null, 'http://attacker.example/query?api_key=********&mode=poll', $savedUrl);
assertFalse(str_contains($changedHost, 'saved-query-secret'), '目标主机变化后仍继承 query 凭据');
$changedParameter = (string)$restoreUrl->invoke(null, 'http://provider.example/query?api_key=********&mode=evil', $savedUrl);
assertFalse(str_contains($changedParameter, 'saved-query-secret'), '非敏感参数变化后仍继承 query 凭据');
$opaqueSavedUrl = 'http://provider.example/query?customer_value=opaque-saved&subscription-key=sub-saved';
$opaqueRestoredUrl = (string)$restoreUrl->invoke(
    null,
    'http://provider.example/query?customer_value=********&subscription-key=********',
    $opaqueSavedUrl,
    true
);
assertSame($opaqueSavedUrl, $opaqueRestoredUrl, '自定义任意 query 名未按同端点/位置恢复');
$opaqueChangedName = (string)$restoreUrl->invoke(
    null,
    'http://provider.example/query?customer_value=********&other-key=********',
    $opaqueSavedUrl,
    true
);
assertFalse(str_contains($opaqueChangedName, 'opaque-saved'), '自定义 query 参数身份变化后仍继承旧值');

$targetCurrent = [
    'template_code' => 'custom_openai',
    'provider' => 'openai_compatible',
    'base_url' => 'http://provider.example/v1',
    'extra_config' => json_encode(['protocol' => 'openai', 'query_api_url' => 'http://provider.example/tasks']),
    'api_key' => 'saved-api-key',
    'secret_key' => 'saved-secret-key',
];
$targetChanged = $targetCurrent;
$targetChanged['base_url'] = 'http://attacker.example/v1';
$clearedCredentials = AiInterfaceResourceService::credentialFieldsForSave(
    ['api_key' => '********'],
    $targetCurrent,
    $targetChanged
);
assertSame('', $clearedCredentials['api_key'] ?? null, '执行目标变化后掩码 API Key 仍被继承');
assertSame('', $clearedCredentials['secret_key'] ?? null, '执行目标变化后缺失 Secret Key 仍被继承');

foreach (['AiInterfaceResourceService::enrich', 'parent::lists()'] as $needle) {
    assertContains($needle, $lists, 'AI 接口列表未统一走脱敏 enrich');
}
assertContains('return $row ? AiInterfaceResourceService::enrich($row, static::currentTenantId()) : [];', $logic, '普通详情未脱敏');
assertContains('maskCredentialsForResponse($row)', $resource, 'enrich 未在返回前固定脱敏');

if (!preg_match('/protected static \$optionFields\s*=\s*\'([^\']+)\'/', $logic, $optionMatch)) {
    throw new RuntimeException('无法识别 AI 接口 options 字段白名单');
}
assertFalse(str_contains($optionMatch[1], 'extra_config'), 'options 仍直接查询 extra_config');
foreach (['array_intersect_key', "'template_code'", "'operation_region'", "'capabilities'"] as $needle) {
    assertContains($needle, $logic, 'options 未采用显式非敏感字段白名单');
}

foreach ([
    'public function viewCredential()',
    'public function viewSecret()',
    'AiInterfaceLogic::viewCredential($params)',
] as $needle) {
    assertContains($needle, $controller, '独立凭据 reveal 控制器缺失');
}
foreach ([
    "Str::camel('app.ecom_design.ai_interface/view_credential')",
    "Str::camel('app.ecom_design.ai_interface/view_secret')",
    "->where('tenant_id', \$tenantId)",
    "->where('id', \$id)",
    'assertSecretRevealRateLimit',
    'Cache::set',
    'SELECT GET_LOCK(?, 2)',
    'auditSecretReveal',
    "'secret_logged' => false",
    "'base_url' => (string)(\$row['base_url'] ?? '')",
    "'has_url_secret'",
] as $needle) {
    assertContains($needle, $logic, 'reveal 缺少独立鉴权、租户绑定、限频或无密钥审计');
}

$sanitizeResponse = new ReflectionMethod(TenantOperationLog::class, 'sanitizeResponseContent');
$sanitizeResponse->setAccessible(true);
$logged = (string)$sanitizeResponse->invoke(null, json_encode([
    'data' => [
        'api_key' => 'log-api-secret',
        'secret_key' => 'log-secret-key',
        'extra_config' => json_encode(['headers' => ['X-Partner' => 'log-header-secret']]),
        'smtp_password' => 'log-smtp-password',
        'callback_url' => 'https://signed.example/a?X-Amz-Security-Token=aws-security-token&X-Goog-Signature=goog-log-signature',
    ],
]));
foreach (['log-api-secret', 'log-secret-key', 'log-header-secret', 'log-smtp-password', 'aws-security-token', 'goog-log-signature'] as $secret) {
    assertFalse(str_contains($logged, $secret), '通用操作日志仍记录 reveal 明文：' . $secret);
}
foreach (['sanitizeResponseContent', 'isSensitiveKey', "['headers', 'extra_config'", '$systemLog->result = $result'] as $needle) {
    assertContains($needle, $listener, '通用操作日志缺少响应递归脱敏');
}

foreach (['permissions.json', 'menus.json'] as $configFile) {
    $source = file_get_contents($projectRoot . '/app/ecom_design/config/' . $configFile) ?: '';
    assertContains('app.ecom_design.ai_interface/view_credential', $source, $configFile . ' 未登记不含敏感 URL 关键字的独立凭据权限');
}
foreach (['menu.sql', 'install.sql', 'update.sql'] as $sqlFile) {
    $sql = file_get_contents($projectRoot . '/app/ecom_design/database/' . $sqlFile) ?: '';
    assertContains('app.ecom_design.ai_interface/view_credential', $sql, $sqlFile . ' 未登记新的独立凭据权限');
    if ($sqlFile !== 'menu.sql') {
        $section = migrationSection($sql);
        assertNoSensitiveCredentialRoleGrant($section, $sqlFile . ' 升级脚本错误自动授予敏感凭据权限');
        assertFalse(str_contains($section, 'edit_grants'), $sqlFile . ' view_secret 仍隐式继承 edit 权限');
        assertContains(
            "WHERE `perms` = 'app.ecom_design.ai_interface/view_secret'",
            $section,
            $sqlFile . ' 未通过原位改名保留旧权限的显式角色授权'
        );
    }
}

foreach (['aiInterfaceViewCredential', '.ai_interface/view_credential'] as $needle) {
    assertContains($needle, $api, '租户 API 未声明避免敏感 URL 关键字的独立 reveal 请求');
}
foreach ([
    "'app.ecom_design.ai_interface/edit'",
    "'app.ecom_design.ai_interface/view_credential'",
    'v-perms="[\'app.ecom_design.ai_interface/edit\', \'app.ecom_design.ai_interface/view_credential\']"',
    'handleRevealCredential',
    'if (revealingCredential.value) return',
    'await aiInterfaceViewCredential({ id: editForm.id })',
    '} catch (error) {',
    'editForm.base_url = credential.base_url',
    'delete payload.api_key',
    'delete payload.secret_key',
] as $needle) {
    assertContains($needle, $view, '租户 UI 未按 edit+view_secret 最小权限 reveal 或未避免掩码回写');
}

echo 'AI interface credential security contracts passed: masked list/detail/query auth, target-bound restore, safe options, gated reveal, audit redaction and explicit grants', PHP_EOL;

function migrationSection(string $sql): string
{
    $marker = '-- 敏感凭据查看必须独立显式授权；升级默认不授予任何存量角色。';
    $position = strrpos($sql, $marker);
    if ($position === false) throw new RuntimeException('凭据权限迁移段缺失');
    return substr($sql, $position);
}

function assertNoSensitiveCredentialRoleGrant(string $sql, string $message): void
{
    preg_match_all(
        '/INSERT\s+(?:IGNORE\s+)?INTO\s+`__PREFIX__tenant_system_role_menu`[\s\S]*?;/i',
        $sql,
        $matches
    );
    foreach ($matches[0] ?? [] as $statement) {
        assertFalse(
            str_contains($statement, 'app.ecom_design.ai_interface/view_credential')
                || str_contains($statement, 'app.ecom_design.email_config/view_secret'),
            $message
        );
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) throw new RuntimeException($message . ' actual=' . var_export($actual, true));
}

function assertFalse(bool $value, string $message): void
{
    if ($value) throw new RuntimeException($message);
}
