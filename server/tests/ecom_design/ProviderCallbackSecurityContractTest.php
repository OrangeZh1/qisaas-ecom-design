<?php
declare(strict_types=1);

use app\ecom_design\service\AiExecutionService;
use app\ecom_design\service\provider\GenericProviderAdapter;

$serverRoot = dirname(__DIR__, 2);
$contractPublicRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ecom-design-provider-security-public';
if (!function_exists('public_path')) {
    function public_path(string $path = ''): string
    {
        global $contractPublicRoot;
        return rtrim($contractPublicRoot, '/\\') . ($path !== '' ? DIRECTORY_SEPARATOR . ltrim($path, '/\\') : '');
    }
}

require_once $serverRoot . '/app/ecom_design/service/provider/ProviderAdapterInterface.php';
require_once $serverRoot . '/app/ecom_design/service/OutboundUrlGuard.php';
require_once $serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php';
require_once $serverRoot . '/app/ecom_design/service/AiExecutionService.php';

$adapter = new GenericProviderAdapter([
    'template_code' => 'custom_openai',
    'base_url' => 'http://provider.example.test/v1/images/generations',
    'api_key' => 'contract-key',
    'extra_config' => json_encode([
        'protocol' => 'openai',
        'query_api_url' => 'http://provider.example.test/v1/tasks/{task_id}',
        'headers' => ['X-Partner' => 'opaque-header-secret'],
    ], JSON_UNESCAPED_SLASHES),
]);
$normalize = privateMethod(GenericProviderAdapter::class, 'normalize');
$inputUrl = 'http://input.example.test/reference.png?version=1';
$callbackUrl = 'http://callback.example.test/notify?token=secret';
$outputUrl = 'http://cdn.example.test/generated.png';
$providerPayload = [
    'status' => 'succeeded',
    'request' => [
        'image_url' => $inputUrl,
        'callback_url' => $callbackUrl,
    ],
    'data' => [
        ['url' => 'HTTP://INPUT.EXAMPLE.TEST:80/reference.png?version=1'],
        ['callback_url' => $callbackUrl],
        ['image_url' => $outputUrl],
    ],
    'metadata' => [
        'password' => 'one',
        'passwd_hash' => 'two',
        'credential' => 'three',
        'set_cookie' => 'four',
        'session_id' => 'five',
    ],
];
$requestContext = [
    'params' => [
        'source_images' => [$inputUrl],
        '_source_assets_verified' => true,
    ],
    'callback_url' => $callbackUrl,
];
$normalized = $normalize->invoke($adapter, $providerPayload, $requestContext);

assertSame(1, count($normalized['outputs'] ?? []), '供应商回显输入 URL 被误判为生成结果');
assertSame($outputUrl, $normalized['outputs'][0]['url'] ?? '', '真实供应商输出 URL 未被保留');
$callbackNormalized = $adapter->parseCallback($providerPayload, [], $requestContext);
assertSame(1, count($callbackNormalized['outputs'] ?? []), '供应商回调回显输入 URL 被误判为生成结果');
assertSame($outputUrl, $callbackNormalized['outputs'][0]['url'] ?? '', '供应商回调真实输出 URL 未被保留');
foreach (['password', 'passwd_hash', 'credential', 'set_cookie', 'session_id'] as $field) {
    assertSame('***', $normalized['raw']['metadata'][$field] ?? null, '供应商响应快照未脱敏：' . $field);
}

$reflectedSnapshot = $normalize->invoke($adapter, [
    'status' => 'failed',
    'message' => 'provider rejected api_key=contract-key Bearer reflected-secret opaque-header-secret',
], ['params' => ['generate_count' => 1]]);
foreach (['contract-key', 'reflected-secret', 'opaque-header-secret'] as $secret) {
    assertNotContains($secret, (string)($reflectedSnapshot['raw']['message'] ?? ''), '供应商普通字段快照仍包含反射密钥');
}

$maliciousMessage = "Authorization: Bearer reflected-secret\r\napi_key=contract-key password=hunter2";
$safeProviderMessage = privateMethod(GenericProviderAdapter::class, 'safeProviderMessage');
$providerMessage = (string)$safeProviderMessage->invoke($adapter, $maliciousMessage, 'fallback');
foreach (["\r", "\n", 'reflected-secret', 'contract-key', 'hunter2'] as $secret) {
    assertNotContains($secret, $providerMessage, '供应商错误消息仍可向日志或数据库注入敏感内容');
}
$failedNormalized = $normalize->invoke($adapter, [
    'status' => 'failed',
    'code' => "bad\r\ncode",
    'message' => $maliciousMessage,
], ['params' => ['generate_count' => 1]]);
assertSame('bad_code', $failedNormalized['error']['code'] ?? '', '供应商错误码未限制为安全字符');
assertSame($providerMessage, $failedNormalized['error']['message'] ?? '', '失败响应未使用统一安全错误消息');

$executionRedact = privateMethod(AiExecutionService::class, 'redact');
$redactedSnapshot = $executionRedact->invoke(null, [
    'message' => 'callback reflected Bearer reflected-secret api_key=contract-key',
    'nested' => [
        'password' => 'one',
        'passwd' => 'two',
        'credential_json' => 'three',
        'cookie' => 'four',
        'session' => 'five',
    ],
]);
foreach (['password', 'passwd', 'credential_json', 'cookie', 'session'] as $field) {
    assertSame('***', $redactedSnapshot['nested'][$field] ?? null, '任务请求快照未脱敏：' . $field);
}
foreach (['reflected-secret', 'contract-key'] as $secret) {
    assertNotContains($secret, (string)($redactedSnapshot['message'] ?? ''), '任务普通字符串快照仍包含认证信息');
}
$exactRedactedSnapshot = $executionRedact->invoke(null, ['message' => 'provider reflected opaque-value'], ['opaque-value']);
assertNotContains('opaque-value', (string)($exactRedactedSnapshot['message'] ?? ''), '回调普通字段裸回显接口密钥时未做精确替换');
$executionFailureMessage = privateMethod(AiExecutionService::class, 'safeFailureMessage');
$safeFailure = (string)$executionFailureMessage->invoke(null, $maliciousMessage, 'fallback');
foreach (["\r", "\n", 'reflected-secret', 'contract-key', 'hunter2'] as $secret) {
    assertNotContains($secret, $safeFailure, '任务失败消息仍可向日志或数据库注入敏感内容');
}

$adapterSource = (string)file_get_contents($serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php');
assertNotContains(
    'https://dashscope.aliyuncs.com/api/v1/services/aigc/text2image/image-synthesis',
    $adapterSource,
    'wan2.5 仍强制覆盖租户配置的接口协议和地址'
);

$callbackSource = (string)file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/AiCallbackController.php');
foreach (['GET_LOCK(?, 1)', 'Cache::inc($key)', 'RELEASE_LOCK(?)', "'callback rejected'", 'Log::warning('] as $needle) {
    assertContains($needle, $callbackSource, '回调安全实现缺少契约：' . $needle);
}
$executionSource = (string)file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php');
foreach (['interfaceSecrets($interface)', "->where('public_id', \$publicId)", '->lock(true)', '回调凭证无效或任务已清理'] as $needle) {
    assertContains($needle, $executionSource, '回调入库缺少精确密钥脱敏或 attempt 行锁复核');
}
assertNotContains(
    "json(['code' => 0, 'msg' => \$e->getMessage()]",
    $callbackSource,
    '回调接口仍向外部返回内部异常详情'
);

echo 'Provider/callback security contracts passed: echoed inputs, HTTP compatibility, redaction, atomic rate limit and generic errors', PHP_EOL;

function privateMethod(string $class, string $name): ReflectionMethod
{
    $method = new ReflectionMethod($class, $name);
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
        throw new RuntimeException($message);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}
