<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php';

$resource = file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php') ?: '';
$logic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';
$interfaceView = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-interface/index.vue') ?: '';
$modelView = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-model/index.vue') ?: '';
$sceneView = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-scene-assignment/index.vue') ?: '';

$duomiGroups = [];
foreach (['duomi_image2', 'duomi_banana', 'duomi_midjourney', 'duomi_veo_grok_video', 'duomi_seedance2'] as $code) {
    $template = AiInterfaceResourceService::template($code);
    $duomiGroups[] = $template['credential_group'] ?? '';
}
assertSame(['duomi'], array_values(array_unique($duomiGroups)), '多米图片、视频模板未共用同一凭据连接组');
assertSame(
    AiInterfaceResourceService::template('aliyun_wan_image')['credential_group'] ?? '',
    AiInterfaceResourceService::template('aliyun_happyhorse_t2v')['credential_group'] ?? '',
    '阿里图片、视频模板未共用同一凭据连接组'
);
assertSame(
    AiInterfaceResourceService::template('volcengine_seedream_image')['credential_group'] ?? '',
    AiInterfaceResourceService::template('volcengine_seedance2')['credential_group'] ?? '',
    '火山图片、视频模板未共用同一凭据连接组'
);

foreach ([
    "->where('tenant_id', \$tenantId)" => '凭据源查询未绑定当前租户',
    "trim((string)(\$source['api_key'] ?? '')) === ''" => '复用前未验证源连接 API Key',
    "\$sourceGroup !== \$targetGroup" => '服务端未限制跨服务商复用 API Key',
    "trim((string)(\$sourceExtra['auth_source_code'] ?? '')) !== ''" => '服务端未阻止多级凭据引用',
    'syncSharedCredentialDependents' => '源连接更新后未同步引用接口',
    'detachSharedCredentialSources' => '删除源连接前未安全解除引用',
] as $needle => $message) {
    assertContains($needle, $resource, $message);
}
foreach ([
    'credential_sources' => '接口配置 API 未返回可复用连接',
    'credentialFieldsForSave($params, [], $normalized, $tenantId)' => '接口新增未按租户解析复用凭据',
    'credentialFieldsForSave($params, $current, $normalized, $tenantId)' => '接口编辑未按租户解析复用凭据',
    'syncSharedCredentialDependents(' => '接口保存未同步共享凭据',
    'detachSharedCredentialSources($tenantId, $codes)' => '接口删除未解除共享凭据引用',
] as $needle => $message) {
    assertContains($needle, $logic, $message);
}
foreach ([
    '复用已保存连接',
    'auth_source_code',
    'reusableCredentialOptions',
    '同一服务商的 API Key 只需填写一次',
] as $needle) {
    assertContains($needle, $interfaceView, 'AI 接口页缺少连接复用配置：' . $needle);
}
foreach (['filteredInterfaceOptions', 'allow-create'] as $needle) {
    if ($needle === 'allow-create') {
        assertNotContains('filterable allow-create default-first-option class="w-full" @change="handleInterfaceChange"', $modelView, '所属接口仍允许输入不存在的连接编码');
        continue;
    }
    assertContains($needle, $modelView, '模型页未按能力筛选可复用连接');
}
assertContains('API Key 与 Base URL 统一在“AI 接口”维护一次', $sceneView, '场景页未明确复用模型和接口连接');

echo 'AI connection reuse contracts passed: tenant isolation, provider groups, credential propagation and simplified UI', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}
