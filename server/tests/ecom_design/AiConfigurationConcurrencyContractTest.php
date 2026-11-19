<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$resource = file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php') ?: '';
$interfaceLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';
$modelLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiModelLogic.php') ?: '';
$sceneLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiSceneAssignmentLogic.php') ?: '';

$enqueue = sourceSection($execution, 'public static function enqueue', 'public static function runOnce');
assertContains('withConfigurationLock($tenantId', $enqueue, 'enqueue 未与配置变更共享租户锁');
assertContains('$model = self::model(', $enqueue, 'enqueue 未在锁内冻结并校验模型配置');
assertContains('assertModelCompatible($interface, $model)', $enqueue, 'enqueue 未在插入 attempt 前验证接口模型兼容性');
assertOrdered('withConfigurationLock($tenantId', "insertGetId([", $enqueue, 'attempt 必须在配置锁内插入');

$finishFailed = sourceSection(
    $execution,
    'private static function finishFailed(',
    'private static function context('
);
$fallbackSwitch = sourceSection(
    $finishFailed,
    '$fallback = trim((string)($task[\'fallback_model_code\'] ?? \'\'));',
    '$latestTask = self::task('
);
foreach ([
    'AiInterfaceResourceService::withConfigurationLock(',
    'Db::transaction(',
    "->where('lock_token', \$lockToken)",
    "->whereIn('status', self::ACTIVE)",
    '->lock(true)',
    '$changedAttempt',
    "Db::name('ed_ai_execution_attempt')->insert([",
    '兜底任务创建失败，本次切换已回滚',
    '任务状态已变化，兜底切换已回滚',
] as $needle) {
    assertContains($needle, $fallbackSwitch, '兜底 attempt 切换缺少配置互斥、行锁或事务回滚保护');
}
assertOrdered(
    'AiInterfaceResourceService::withConfigurationLock(',
    'Db::transaction(',
    $fallbackSwitch,
    '兜底切换锁顺序必须先取得租户配置锁再开启数据库事务'
);
assertOrdered(
    '$changedAttempt',
    "Db::name('ed_ai_execution_attempt')->insert([",
    $fallbackSwitch,
    '兜底切换必须在旧 attempt 终态化后原子插入新 attempt'
);

$lock = sourceSection($resource, 'public static function withConfigurationLock', 'public static function hasActiveAttempts');
assertContains('SELECT GET_LOCK(?, 5)', $lock, 'AI 配置锁不是跨进程命名锁');
assertContains('SELECT RELEASE_LOCK(?)', $lock, 'AI 配置锁未在 finally 释放');

$region = sourceSection($resource, 'public static function saveRegion', 'private static function cancelIncompatibleQueuedTasks');
assertContains('withConfigurationLock($tenantId', $region, '运营区域变更未与 enqueue 互斥');
assertContains('self::hasActiveAttempts($tenantId)', $region, '运营区域仍可在活动任务期间切换');
assertOrdered('self::hasActiveAttempts($tenantId)', "Db::name('tenant_config')", $region, '运营区域必须先检查活动任务再落库');

$sync = sourceSection($resource, 'public static function syncDefaultModels', 'public static function environment');
assertContains('self::hasActiveAttempts($tenantId, array_keys($plans))', $sync, '默认接口同步仍可改写活动任务使用的 default_* 模型');
assertOrdered('self::hasActiveAttempts($tenantId, array_keys($plans))', 'foreach ($plans as $code => $plan)', $sync, '默认模型活动检查必须先于模型写入');

foreach (['public static function add', 'public static function edit', 'public static function delete', 'public static function status'] as $method) {
    $section = methodSection($interfaceLogic, $method);
    assertContains('withConfigurationLock(', $section, '接口配置写入未共享租户配置锁：' . $method);
    $section = methodSection($modelLogic, $method);
    assertContains('withConfigurationLock(', $section, '模型配置写入未共享租户配置锁：' . $method);
    $section = methodSection($sceneLogic, $method);
    assertContains('withConfigurationLock(', $section, '场景配置写入未共享租户配置锁：' . $method);
    assertContains('Db::transaction(', $section, '场景配置写入未放入事务：' . $method);
}
$interfaceAdd = methodSection($interfaceLogic, 'public static function add');
$interfaceEdit = methodSection($interfaceLogic, 'public static function edit');
assertContains('Db::transaction(', $interfaceAdd, '接口新增与默认模型同步不是同一事务');
assertContains('Db::transaction(', $interfaceEdit, '接口编辑与默认模型同步不是同一事务');
assertOrdered('Db::transaction(', 'syncDefaultModels(', $interfaceAdd, '接口新增必须在事务内同步默认模型');
assertOrdered('Db::transaction(', 'syncDefaultModels(', $interfaceEdit, '接口编辑必须在事务内同步默认模型');
assertContains('try {', sourceSection($interfaceLogic, 'public static function saveOperationRegion', 'public static function options'), '运营区域锁异常未转换为逻辑错误');

$sceneAdd = methodSection($sceneLogic, 'public static function add');
$sceneEdit = methodSection($sceneLogic, 'public static function edit');
assertOrdered('withConfigurationLock(', 'normalizeAndValidate(', $sceneAdd, '场景新增必须在取得配置锁后重新验证模型');
assertOrdered('withConfigurationLock(', 'normalizeAndValidate(', $sceneEdit, '场景编辑必须在取得配置锁后重新验证模型');
foreach (['public static function edit', 'public static function delete', 'public static function status'] as $method) {
    $section = methodSection($sceneLogic, $method);
    assertContains('where(\'tenant_id\', $tenantId)', $section, '场景目标行未绑定当前租户：' . $method);
    assertContains('lock(true)', $section, '场景目标行未在写入前加行锁：' . $method);
}

echo 'AI configuration concurrency contracts passed: enqueue/mutation lock, scene lock, active region guard, default-model guard', PHP_EOL;

function methodSection(string $source, string $method): string
{
    $startAt = strpos($source, $method);
    if ($startAt === false) throw new RuntimeException('缺少方法：' . $method);
    $nextAt = strpos($source, "\n    public static function ", $startAt + strlen($method));
    return substr($source, $startAt, $nextAt === false ? null : $nextAt - $startAt);
}

function sourceSection(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = strpos($source, $end, $startAt === false ? 0 : $startAt);
    if ($startAt === false || $endAt === false || $endAt <= $startAt) {
        throw new RuntimeException('无法提取源码契约区段：' . $start);
    }
    return substr($source, $startAt, $endAt - $startAt);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertOrdered(string $first, string $second, string $haystack, string $message): void
{
    $firstAt = strpos($haystack, $first);
    $secondAt = strpos($haystack, $second);
    if ($firstAt === false || $secondAt === false || $firstAt >= $secondAt) {
        throw new RuntimeException($message);
    }
}
