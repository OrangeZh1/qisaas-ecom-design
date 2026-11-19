<?php
declare(strict_types=1);

use app\ecom_design\service\StorageCleanupService;

$serverRoot = dirname(__DIR__, 2);
$service = file_get_contents($serverRoot . '/app/ecom_design/service/TaskDeletionService.php') ?: '';
$storageCleanup = file_get_contents($serverRoot . '/app/ecom_design/service/StorageCleanupService.php') ?: '';
$generation = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/GenerationTaskLogic.php') ?: '';
$analysis = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AnalysisTaskLogic.php') ?: '';
$interface = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';
$model = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiModelLogic.php') ?: '';
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$installSql = file_get_contents(dirname($serverRoot) . '/app/ecom_design/database/install.sql') ?: '';
$updateSql = file_get_contents(dirname($serverRoot) . '/app/ecom_design/database/update.sql') ?: '';
require_once $serverRoot . '/app/ecom_design/service/StorageCleanupService.php';

foreach (['TASK_TERMINAL', 'ATTEMPT_TERMINAL', 'TaskBillingService::settle', 'legacyUntracked', 'quota_entitlement_revision', 'ed_ai_callback_event', 'ed_ai_execution_attempt', 'ed_generation_result', 'ed_analysis_result', 'ed_analysis_source'] as $needle) {
    assertContains($needle, $service, '安全删除服务缺少终态、结算或聚合清理边界');
}
foreach (["['released', 'partial']", 'ed_generation_unit_billing', 'archived_task_id', 'archived_task_no', 'archived_result_id', "'task_id' => null", "'result_id' => null", 'archive_time'] as $needle) {
    assertContains($needle, $service, '逐张部分成功任务缺少明确结算边界或计费审计归档');
}
if (preg_match("/Db::name\\('ed_generation_unit_billing'\\)[\\s\\S]{0,240}?->delete\\(\\)/", $service) === 1) {
    throw new RuntimeException('删除任务仍在硬删除逐张计费审计证据');
}
assertContains('NotificationService::notifyTask', $service, '物理删除任务前未确保终态通知待办已持久化');
assertContains('任务终态通知待办尚未持久化', $service, '通知待办故障时任务仍可能被删除并永久漏发');
assertContains('TaskDeletionService::deleteGeneration', $generation, '生成任务仍可绕过安全删除服务');
assertContains('TaskDeletionService::deleteAnalysis', $analysis, '分析任务仍继承通用直接删除');

foreach (['enqueueGenerationResults', 'processPending'] as $needle) {
    assertContains($needle, $service, '生成任务删除未在同一事务持久化存储清理任务');
}
$enqueuePosition = strpos($service, 'StorageCleanupService::enqueueGenerationResults');
$unitBillingArchivePosition = strpos($service, "Db::name('ed_generation_unit_billing')", $enqueuePosition === false ? 0 : $enqueuePosition);
$deletePosition = strpos($service, "Db::name('ed_generation_result')->where('tenant_id', \$tenantId)->whereIn('task_id', \$ids)->delete()", $enqueuePosition === false ? 0 : $enqueuePosition);
if ($enqueuePosition === false || $unitBillingArchivePosition === false || $deletePosition === false
    || $enqueuePosition >= $unitBillingArchivePosition || $unitBillingArchivePosition >= $deletePosition) {
    throw new RuntimeException('生成结果必须先持久化清理队列，再归档逐张计费证据并删除结果数据库记录');
}

foreach ([
    'normalizeControlledUri',
    'withTenantResultMutationLock',
    'SELECT GET_LOCK(?, ?)',
    'SELECT RELEASE_LOCK(?)',
    'processClaimUnderLock',
    "preg_match('#^https?://#i', \$uri)",
    "str_contains(\$uri, '..')",
    "'unsafe:' . \$hash",
    "->whereIn('file_url', \$aliases)->whereOr('thumb_url', 'in', \$aliases)",
    "->where('tenant_id', \$tenantId)",
    'new StorageDriver(StorageConfigService::getUploadConfig())',
    'private const RETRY_DELAYS',
    "'status' => \$manual ? 'manual_review' : 'pending'",
    "'outcome' => \$outcome",
    '} finally {',
    '$request->tenantId = $previousTenantId',
    '$request->source = $previousSource',
    'AdminTerminalEnum::TENANT',
    'AdminTerminalEnum::PLATFORM',
    "in_array(\$extension, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'mp4'], true)",
    'isAlreadyAbsentError',
] as $needle) {
    assertContains($needle, $storageCleanup, '存储清理缺少 URI 边界、共享引用保护、幂等或重试机制');
}
$referencePosition = strpos($storageCleanup, 'self::hasLiveReference($tenantId, $uri)');
$driverPosition = strpos($storageCleanup, 'new StorageDriver(', $referencePosition === false ? 0 : $referencePosition);
if ($referencePosition === false || $driverPosition === false || $referencePosition >= $driverPosition) {
    throw new RuntimeException('存储删除前未先检查生成结果共享引用');
}
assertContains('StorageCleanupService::processPending(20)', $execution, 'AI Worker 未持续消费存储清理队列');
assertContains("'storage_cleanup' => \$storageCleanup", $execution, 'AI Worker 未暴露存储清理结果');
assertContains('StorageCleanupService::withTenantResultMutationLock', $execution, '生成结果持久化未与对象删除共用租户互斥锁');
assertContains('StorageCleanupService::withTenantResultMutationLock', $persistence, '视频封面补偿写入未与对象删除共用租户互斥锁');
assertContains("(string)(\$resultRow['cover_status'] ?? '') === 'processing'", $service, '任务删除未阻止正在生成的封面产生删除后孤儿文件');
$resultLockPosition = strpos($execution, 'StorageCleanupService::withTenantResultMutationLock');
$persistPosition = strpos($execution, 'ResultPersistenceService::persist');
if ($resultLockPosition === false || $persistPosition === false) {
    throw new RuntimeException('生成结果写入与存储清理互斥契约缺失');
}
foreach ([$installSql, $updateSql] as $sql) {
    foreach (['ed_storage_cleanup_queue', 'uk_tenant_uri_hash', 'idx_storage_cleanup_due', 'manual_review'] as $needle) {
        assertContains($needle, $sql, '安装或更新 SQL 缺少持久化存储清理队列');
    }
    foreach (['`task_id` int unsigned NULL DEFAULT NULL', '`archived_task_id`', '`archived_task_no`', '`archived_result_id`', '`archive_time`', 'idx_generation_unit_archive'] as $needle) {
        assertContains($needle, $sql, '安装或更新 SQL 缺少可追溯且已解除活动引用的逐张计费归档字段');
    }
}

$normalize = new ReflectionMethod(StorageCleanupService::class, 'normalizeControlledUri');
$normalize->setAccessible(true);
assertSame(
    'uploads/tenant/demo-1/ecom_design/202607/results/result_1.jpg',
    (string)$normalize->invoke(null, 'uploads/tenant/demo-1/ecom_design/202607/results/result_1.jpg', 'demo-1'),
    '合法租户结果 URI 被错误拒绝'
);
assertSame(
    'uploads/ecom_design/202607/video-covers/cover.jpg',
    (string)$normalize->invoke(null, 'uploads/ecom_design/202607/video-covers/cover.jpg', 'demo-1'),
    '合法共享存储封面 URI 被错误拒绝'
);
assertSame(
    'uploads/tenant/demo-1/ecom_design/202607/results/legacy.JPG',
    (string)$normalize->invoke(null, 'uploads/tenant/demo-1/ecom_design/202607/results/legacy.JPG', 'demo-1'),
    '旧数据中的大写合法图片后缀被错误拒绝'
);
foreach ([
    'http://example.com/result.jpg',
    'https://example.com/result.jpg',
    '/uploads/tenant/demo-1/ecom_design/202607/results/result.jpg',
    'uploads/tenant/demo-1/ecom_design/202607/results/../secret',
    'uploads/tenant/other/ecom_design/202607/results/result.jpg',
    'uploads/tenant/demo-1/ecom_design/202607/results/nested/result.jpg',
    'uploads/tenant/demo-1/ecom_design/202607/results/result.php',
    'uploads/tenant/demo-1/ecom_design/202607/results/.env',
] as $unsafeUri) {
    assertSame('', (string)$normalize->invoke(null, $unsafeUri, 'demo-1'), '危险或跨租户 URI 未被拒绝');
}

$alreadyAbsent = new ReflectionMethod(StorageCleanupService::class, 'isAlreadyAbsentError');
$alreadyAbsent->setAccessible(true);
assertTrue((bool)$alreadyAbsent->invoke(null, 'no such file or directory'), '云存储对象已不存在未按幂等成功识别');
assertFalse((bool)$alreadyAbsent->invoke(null, 'bucket not found'), '存储桶配置错误被错误吞并为对象已不存在');
foreach (["['queued', 'submitting', 'processing', 'persisting']", '接口仍被进行中的任务使用'] as $needle) {
    assertContains($needle, $interface, 'AI 接口删除缺少活动任务保护');
}
if (str_contains($interface, '接口仍被模型配置引用')) {
    throw new RuntimeException('AI 接口删除仍被普通模型引用永久阻断');
}
$interfaceDeleteStart = strpos($interface, 'public static function delete(array $params): bool');
$interfaceDeleteEnd = strpos($interface, 'public static function status(array $params): bool', $interfaceDeleteStart === false ? 0 : $interfaceDeleteStart);
$interfaceDeleteBody = $interfaceDeleteStart === false || $interfaceDeleteEnd === false
    ? ''
    : substr($interface, $interfaceDeleteStart, $interfaceDeleteEnd - $interfaceDeleteStart);
if ($interfaceDeleteBody === '' || str_contains($interfaceDeleteBody, "->whereIn('tenant_id', [0, \$tenantId])")) {
    throw new RuntimeException('AI 接口删除仍会读取或修改系统级模型，不符合租户隔离');
}
foreach ([
    "->where('tenant_id', \$tenantId)",
    "->whereIn('id', \$ids)",
    'detachSharedCredentialSources($tenantId, $codes)',
    "intval(\$deletedInterfaces) !== count(\$ids)",
] as $needle) {
    assertContains($needle, $interfaceDeleteBody, 'AI 接口删除未在同租户事务内安全移除连接：' . $needle);
}
foreach (["Db::name('ed_ai_model')", 'detachSceneAssignments('] as $needle) {
    if (str_contains($interfaceDeleteBody, $needle)) {
        throw new RuntimeException('删除服务商连接仍会级联删除模型或场景：' . $needle);
    }
}
foreach (['等待任务结束后再修改执行配置', '请先取消任务再停用', 'function hasActiveAttempts'] as $needle) {
    assertContains($needle, $interface, 'AI 接口活动期间仍可修改或停用执行配置');
}
foreach (["['queued', 'submitting', 'processing', 'persisting']", '模型仍被进行中的任务使用'] as $needle) {
    assertContains($needle, $model, 'AI 模型删除缺少活动任务保护');
}
$modelDeleteStart = strpos($model, 'public static function delete(array $params): bool');
$modelDeleteEnd = strpos($model, 'public static function status(array $params): bool', $modelDeleteStart === false ? 0 : $modelDeleteStart);
$modelDeleteBody = $modelDeleteStart === false || $modelDeleteEnd === false
    ? ''
    : substr($model, $modelDeleteStart, $modelDeleteEnd - $modelDeleteStart);
if ($modelDeleteBody === '' || str_contains($modelDeleteBody, "->whereIn('tenant_id', [0, \$tenantId])")) {
    throw new RuntimeException('AI 模型删除仍会读取或修改系统级模型，不符合租户隔离');
}
foreach ([
    'detachSceneAssignments($tenantId, $codes)',
    'effectiveModelUsesDeletedInterface',
    '$deletedInterfaceCodes',
    '$excludedInterfaceCodes',
    '$updates[\'model_code\'] = \'\'',
    '$updates[\'fallback_model_code\'] = \'\'',
    '$updates[\'status\'] = 0',
    'isUsableModelForScene',
    '(string)($assignment[\'task_type\'] ?? \'\')',
    'SceneModelCapabilityService::supports($model, $sceneType, $taskType)',
    "intval(\$deleted) !== count(\$ids)",
] as $needle) {
    assertContains($needle, $model, 'AI 模型删除未安全提升兜底或停用无兜底场景');
}
assertContains('public static function detachSceneAssignments', $model, 'AI 接口级联删除无法复用模型场景解绑逻辑');
assertContains("->whereIn('tenant_id', [0, \$tenantId])", $model, '接口删除未按租户优先、系统兜底解析场景中的有效模型');
assertContains("trim((string)(\$model['interface_code'] ?? ''))", $model, '接口删除未识别有效模型所属接口');
foreach (['use app\\ecom_design\\service\\SceneModelCapabilityService;', 'string $taskType'] as $needle) {
    assertContains($needle, $model, '兜底模型提升缺少与运行时一致的场景类型校验');
}
assertContains("Db::name('ed_ai_interface')", $interfaceDeleteBody, '接口删除没有显式物理移除当前租户配置');
assertContains("Db::name('ed_ai_model')", $modelDeleteBody, '模型删除没有显式物理移除当前租户配置');
foreach ([$interfaceDeleteBody, $modelDeleteBody] as $deleteLogic) {
    assertContains("->where('delete_time', 0)", $deleteLogic, 'AI 配置删除可能重复命中历史软删除记录');
    assertContains("Db::name('ed_ai_execution_attempt')", $deleteLogic, 'AI 配置删除缺少执行尝试历史边界');
    if (preg_match("/Db::name\\('ed_ai_execution_attempt'\\)[^;]*->delete\\(\\)/s", $deleteLogic) === 1) {
        throw new RuntimeException('AI 配置删除仍会级联删除执行尝试历史');
    }
    foreach (['succeeded', 'failed', 'cancelled'] as $terminalStatus) {
        if (preg_match(
            "/whereIn\\('status',\\s*\\[[^\\]]*'{$terminalStatus}'/s",
            $deleteLogic
        ) === 1) {
            throw new RuntimeException('AI 配置删除错误地被终态执行历史阻断：' . $terminalStatus);
        }
    }
}
foreach (['等待任务结束后再修改执行配置', '请先取消任务再停用', 'function hasActiveAttempts'] as $needle) {
    assertContains($needle, $model, 'AI 模型活动期间仍可修改或停用执行配置');
}
foreach (['任务使用的接口配置已不存在', '$maxRetries = 0', "'error_code' => 'task_missing'", 'redactSnapshotText'] as $needle) {
    assertContains($needle, $execution, 'Worker 缺少删除竞态终止或快照脱敏保护');
}

echo 'Task deletion safety contracts passed: terminal-only cleanup, durable storage queue, safe URI and shared-reference guards', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertSame(string $expected, string $actual, string $message): void
{
    if ($expected !== $actual) throw new RuntimeException($message . ' actual=' . $actual);
}

function assertTrue(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}

function assertFalse(bool $value, string $message): void
{
    if ($value) throw new RuntimeException($message);
}
