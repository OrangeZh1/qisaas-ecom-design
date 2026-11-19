<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$worker = file_get_contents($serverRoot . '/app/ecom_design/command/AiWorker.php') ?: '';
$logic = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';

assertContains('private const WORKER_HEARTBEAT_SECONDS = 180', $execution, 'Worker 健康窗口不是 180 秒');
assertContains('public static function assertWorkerAvailable()', $execution, '缺少任务创建前 Worker 健康检查');
assertContains("where('command', 'ecom_design:ai-worker')", $execution, '健康检查未读取应用调度记录');
assertContains("where('locked_until', '>=', \$now)", $execution, '长任务执行期间未以有效租约证明 Worker 存活');
assertContains('请联系管理员检查框架定时任务最近执行时间', $execution, 'Worker 停止时缺少可执行错误提示');
assertNotContains('任务已进入真实 AI 执行队列。', $execution, '入队阶段仍错误宣称已进入真实供应商队列');

$healthCallCount = substr_count($logic, 'AiExecutionService::assertWorkerAvailable();');
if ($healthCallCount < 3) {
    throw new RuntimeException('生成预检、生成创建与分析创建未全部接入 Worker 健康检查');
}
assertContains('AiExecutionTraceService::decorateDetail', $logic, 'PC 任务详情未读取供应商任务 ID');
assertContains("\$task['external_task_id']", $logic, 'PC 任务详情未返回供应商任务 ID');

$heartbeatPosition = strpos($worker, '$lastHeartbeat = self::heartbeat();');
$runPosition = strpos($worker, 'AiExecutionService::runOnce($limit)');
if ($heartbeatPosition === false || $runPosition === false || $heartbeatPosition >= $runPosition) {
    throw new RuntimeException('Worker 未在消费任务前先写入真实心跳');
}

echo 'Generation worker health contracts passed: pre-billing health, long-job lease, truthful queue and PC trace', PHP_EOL;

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
