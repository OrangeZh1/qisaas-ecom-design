<?php
declare(strict_types=1);

use app\ecom_design\service\AiExecutionService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
$executionPath = $serverRoot . '/app/ecom_design/service/AiExecutionService.php';
$execution = file_get_contents($executionPath) ?: '';
$adapter = file_get_contents($serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php') ?: '';
$guard = file_get_contents($serverRoot . '/app/ecom_design/service/ProviderParameterGuard.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$sceneLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiSceneAssignmentLogic.php') ?: '';
$sceneView = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-scene-assignment/index.vue') ?: '';
$studio = file_get_contents($projectRoot . '/pc/src/components/studio/GenerationStudio.vue') ?: '';

foreach ([
    "'orchestration_concurrency'" => '任务快照缺少图片编排并发数',
    "'orchestration_max_retries'" => '任务快照缺少单图重试次数',
    "\$extra['image_batch_concurrency'] ?? 10" => '场景并发默认值不是 10',
] as $needle => $message) {
    assertContains($needle, $guard, $message);
}
assertContains('intval($value) > 10', $guard, '场景并发上限未限制为 10');
assertContains('image_batch_concurrency', $sceneLogic, '租户后台未校验图片并发配置');
assertContains('v-model="executionConfig.image_batch_concurrency"', $sceneView, '租户后台缺少图片并发输入框');

assertContains('public function submitBatch(', $adapter, '供应商适配器缺少批量提交入口');
assertContains('public function queryBatch(', $adapter, '供应商适配器缺少批量查询入口');
assertTrue(substr_count($adapter, 'curl_multi_init()') >= 2, '批量提交或查询未使用真正并发 HTTP');
assertContains('curl_multi_add_handle', $adapter, '并发 HTTP 未把全部子请求加入 multi handle');
assertTrue(substr_count($adapter, 'curl_multi_remove_handle') >= 2, '并发 HTTP 异常路径未移除 easy handle');
assertTrue(substr_count($adapter, 'curl_multi_close($multi)') >= 2, '并发 HTTP 异常路径未关闭 multi handle');
assertTrue(substr_count($adapter, 'foreach ($prepared as $index => $request)') >= 4, '并发 HTTP 未统一清理全部已准备请求');
assertContains("'Idempotency-Key'", $adapter, '并发提交丢失子请求幂等键');

assertContains('private static function processDetailSegments(', $execution, '详情长图缺少并发编排');
assertContains('private static function processImageBatchParallel(', $execution, '普通多图缺少并发编排');
assertContains('private static function flattenLists(', $execution, '并发批次缺少 PHP 8 安全的列表展平方法');
assertNotContains('array_merge(...array_map(', $execution, '并发批次仍可能把模型编码解释成 PHP 8 命名参数');
assertContains("\$imageCountMode === 'serial_single'", $execution, '普通多图执行入口仍绑定特定供应商');
assertContains("return 'serial_single';", $guard, '新图片任务没有统一拆成可恢复的单图分片');
assertTrue(substr_count($execution, '->submitBatch($contexts)') >= 2, '详情和普通多图未同时接入并发提交');
assertTrue(substr_count($execution, '->queryBatch($queries)') >= 2, '详情和普通多图未同时接入并发查询');
assertContains('private const IMAGE_UNIT_RETRY_DELAYS = [5, 15, 45]', $execution, '单图三次退避重试策略缺失');
assertContains("'fallback_used' => false", $execution, '失败分片缺少独立兜底模型状态');
assertContains("\$unit['model_code'] = \$fallback", $execution, '失败分片未单独切换兜底模型');
assertContains('persistDetailSegment(', $execution, '详情成功分段未立即持久化');
assertContains('if (!self::parallelOrchestrationState($locked))', $execution, '共享回调可能覆盖并发分片状态');
assertContains('public static function persistDetailSegment(', $persistence, '详情分段稳定持久化接口缺失');
assertContains("'detail_attempt_public_id'", $persistence, '详情分段结果缺少执行归属标记');
assertContains("'detail_segments_partial_failed'", $execution, '详情分段重试耗尽后缺少部分失败终态');

assertContains('private const TASK_WORKER_CONCURRENCY = 4', $execution, '独立任务 Worker 未启用受控并发');
assertContains('pcntl_fork()', $execution, 'Linux Worker 没有并行消费独立任务');
assertContains('processClaimedAttemptsConcurrently', $execution, 'Worker 未使用并发任务消费入口');
assertContains("->where('lock_token', (string)(\$claim['token'] ?? ''))", $execution, '子进程异常退出后父进程未按原租约释放任务锁');
assertContains('const activeTaskIds = ref<number[]>([])', $studio, 'PC 仍只能跟踪单个任务');
assertContains('继续提交（${activeTaskIds.length} 个任务运行中）', $studio, 'PC 在任务运行时未提供继续提交入口');
assertContains('const taskTimers = new Map<number', $studio, 'PC 多任务未使用独立轮询计时器');
assertNotContains(':loading="generating"', $studio, 'PC 仍因已有任务运行而锁住提交按钮');

require_once $executionPath;
$flattenLists = new ReflectionMethod(AiExecutionService::class, 'flattenLists');
$flattenLists->setAccessible(true);
assertTrue(
    $flattenLists->invoke(null, [
        'gpt-image-2' => [0, 2],
        'fallback/model' => [1],
    ]) === [0, 2, 1],
    '模型编码作为外层键时，并发批次列表展平结果不正确'
);

echo "Parallel image generation contracts passed: 10-way batch HTTP, per-unit retry/fallback, durable detail segments and multi-task PC/Worker\n";

function assertContains(string $needle, string $source, string $message): void
{
    assertTrue(str_contains($source, $needle), $message . '，缺少：' . $needle);
}

function assertNotContains(string $needle, string $source, string $message): void
{
    assertTrue(!str_contains($source, $needle), $message . '，不应包含：' . $needle);
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
