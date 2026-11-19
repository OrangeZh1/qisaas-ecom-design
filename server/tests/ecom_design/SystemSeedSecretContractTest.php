<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;

$root = dirname(__DIR__, 3);
require_once $root . '/server/app/ecom_design/service/AiInterfaceResourceService.php';

$seed = AiInterfaceResourceService::sanitizeTenantSeed([
    'api_key' => 'global-api-key',
    'secret_key' => 'global-secret',
    'extra_config' => json_encode([
        'query_api_url' => 'http://api.example.com/tasks/{task_id}',
        'callback_secret' => 'callback-secret',
        'headers' => ['X-Custom-Credential' => 'header-secret'],
        'nested' => [
            'password' => 'password-secret',
            'safe_option' => 'preserved',
        ],
    ], JSON_UNESCAPED_SLASHES),
]);

assertSame('', $seed['api_key'] ?? null, '系统 API Key 被复制到租户');
assertSame('', $seed['secret_key'] ?? null, '系统 Secret Key 被复制到租户');
$extra = json_decode((string)($seed['extra_config'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
assertSame('', $extra['callback_secret'] ?? null, '系统回调密钥被复制到租户');
assertSame([], $extra['headers'] ?? null, '系统自定义请求头凭据被复制到租户');
assertSame('', $extra['nested']['password'] ?? null, '系统嵌套密码被复制到租户');
assertSame('preserved', $extra['nested']['safe_option'] ?? null, '非敏感模板配置被错误清除');
assertSame('http://api.example.com/tasks/{task_id}', $extra['query_api_url'] ?? null, 'HTTP/HTTPS 模板地址兼容被错误清除');

$defaultService = file_get_contents($root . '/server/app/ecom_design/service/TenantDefaultDataService.php') ?: '';
$interfaceLists = file_get_contents($root . '/server/app/tenantapi/lists/app/ecom_design/AiInterfaceLists.php') ?: '';
assertContains('AiInterfaceResourceService::sanitizeTenantSeed($row)', $defaultService, '全量默认数据补齐未清除系统接口凭据');
assertContains('AiInterfaceResourceService::sanitizeTenantSeed($row)', $interfaceLists, 'AI 接口播种未清除系统凭据');

$configurationMethod = new ReflectionMethod(AiInterfaceResourceService::class, 'configurationMessage');
$configurationMethod->setAccessible(true);
$message = (string)$configurationMethod->invoke(null, [
    'tenant_id' => 0,
    'name' => '系统接口',
    'status' => 1,
    'operation_region' => 'domestic',
    'template_code' => 'openai_chat',
    'base_url' => 'http://api.example.com',
    'api_key' => 'global-api-key',
], 30);
assertContains('租户尚未配置独立 AI 接口', $message, '系统接口凭据仍可被业务租户直接使用');

$executionSource = normalizeSource(file_get_contents($root . '/server/app/ecom_design/service/AiExecutionService.php') ?: '');
$resourceSource = normalizeSource(file_get_contents($root . '/server/app/ecom_design/service/AiInterfaceResourceService.php') ?: '');
$resolverSource = normalizeSource(file_get_contents($root . '/server/app/ecom_design/service/SkillResolverService.php') ?: '');
$assistantSource = normalizeSource(file_get_contents($root . '/server/app/ecom_design/service/PromptAssistantService.php') ?: '');
$modelLogicSource = normalizeSource(file_get_contents($root . '/server/app/tenantapi/logic/app/ecom_design/AiModelLogic.php') ?: '');
assertContains("Db::name('ed_ai_interface')->where('tenant_id', \$tenantId)", $executionSource, '任务执行仍会回退系统接口凭据');
assertContains("->where('tenant_id', \$tenantId)\n            ->where('code', \$interfaceCode)\n            ->where('delete_time', 0)", $resourceSource, '模型可用性未严格限定当前租户的有效接口');
assertContains("\$tenantId, false", $resolverSource, 'Skill 解析未强制租户私有接口');
assertContains("\$tenantId,\n            false", $assistantSource, '提示词助手未强制租户私有接口');
assertContains("where('tenant_id', \$tenantId)", $modelLogicSource, '租户后台模型校验仍会回退系统接口凭据');

echo "System seed and tenant credential isolation contracts passed.\n";

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function normalizeSource(string $source): string
{
    return str_replace(["\r\n", "\r"], "\n", $source);
}
