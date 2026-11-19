<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$logic = (string)file_get_contents($projectRoot . '/server/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php');
$defaults = str_replace(["\r\n", "\r"], "\n", (string)file_get_contents($projectRoot . '/server/app/ecom_design/service/TenantDefaultDataService.php'));
$resource = (string)file_get_contents($projectRoot . '/server/app/ecom_design/service/AiInterfaceResourceService.php');
$modelView = (string)file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-model/index.vue');

$delete = methodSection($logic, 'public static function delete');
foreach ([
    'detachSharedCredentialSources($tenantId, $codes)',
    "Db::name('ed_ai_interface')",
    "'status' => 0",
    "'delete_time' => \$now",
    "'update_time' => \$now",
    'intval($deletedInterfaces) !== count($ids)',
] as $needle) {
    assertContains($needle, $delete, 'AI 接口删除缺少凭据解绑、软删除墓碑或完整性回滚：' . $needle);
}
assertNotContains('->delete();', $delete, 'AI 接口仍在物理删除，下一次请求会被默认数据重新补种');
assertNotContains("Db::name('ed_ai_model')", $delete, '删除服务商连接仍会删除模型能力库');
assertNotContains('detachSceneAssignments(', $delete, '删除服务商连接仍会解绑或停用场景');

$restore = methodSection($resource, 'private static function restoreBuiltInTemplateModels');
foreach ([
    "->where('tenant_id', 0)",
    "->where('template_code', \$templateCode)",
    "->whereIn('interface_code', \$systemInterfaceCodes)",
    "'interface_code' => \$interfaceCode",
    "'delete_time' => 0",
] as $needle) {
    assertContains($needle, $restore, '重新连接服务商时未恢复完整内置模型库：' . $needle);
}
assertContains('restoreBuiltInTemplateModels($interface, $tenantId, $template)', $resource, '接口保存后未恢复并重绑内置模型');
assertContains('待连接服务商', $modelView, '模型所属接口失效时未显示待连接状态');

$seed = methodSection($defaults, 'private static function seedModel');
assertContains("->where('tenant_id', \$tenantId)\n            ->select()", $seed, '租户默认数据补种未读取软删除墓碑');
assertNotContains("->where('tenant_id', \$tenantId)\n            ->where('delete_time', 0)", $seed, '租户默认数据补种仍忽略管理员删除墓碑');

echo 'AI interface deletion contracts passed: connection tombstone stays deleted while models/scenes remain and reconnect restores built-ins', PHP_EOL;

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

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message);
}
