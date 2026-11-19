<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$serverRoot = dirname(__DIR__, 2);
$manifest = json_decode(file_get_contents($projectRoot . '/app/ecom_design/manifest.json') ?: '', true);
$worker = file_get_contents($serverRoot . '/app/ecom_design/command/AiWorker.php') ?: '';
$resource = file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php') ?: '';
$tenantView = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-interface/index.vue') ?: '';
$installSql = file_get_contents($projectRoot . '/app/ecom_design/database/install.sql') ?: '';
$updateSql = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql') ?: '';

assertSame(
    'app\\ecom_design\\command\\AiWorker',
    $manifest['console_commands']['ecom_design:ai-worker'] ?? null,
    '应用 manifest 未注册 AI Worker 命令'
);
assertContains("->addOption('daemon'", $worker, 'Worker 缺少守护模式');
assertContains("->addOption('once'", $worker, 'Worker 缺少定时兜底模式');
assertContains('time() - $lastHeartbeat >= 30', $worker, 'Worker 心跳周期不是 30 秒');
assertContains("where('command', 'ecom_design:ai-worker')", $worker, 'Worker 未更新自己的调度心跳');
assertContains('$schedulerLastTime >= time() - 180', $resource, '运行状态没有按 180 秒新鲜度判断');
assertContains("'worker_ready' => class_exists", $resource, '命令注册状态缺失');
assertContains("'scheduler_ready' => \$schedulerReady", $resource, '真实运行状态缺失');
foreach ([$installSql, $updateSql] as $sql) {
    assertContains("'ecom_design:ai-worker','--once --limit 20',1,'* * * * *'", $sql, '安装或更新 SQL 未写入启用的每分钟 Worker 任务');
    assertContains("`status` = 1, `expression` = '* * * * *'", $sql, '安装或更新 SQL 未幂等纠正已有 Worker 调度状态');
}
assertNotContains('Worker 命令', $tenantView, 'AI 接口配置页不应展示 Worker 诊断信息');
assertNotContains('任务执行器：', $tenantView, 'AI 接口配置页不应展示调度器诊断信息');
assertNotContains('FFmpeg：', $tenantView, 'AI 接口配置页不应展示 FFmpeg 诊断信息');
assertNotContains('ffprobe：', $tenantView, 'AI 接口配置页不应展示 ffprobe 诊断信息');

echo 'Worker deployment contracts passed: command registration, enabled minute schedule, 30s heartbeat, 180s health and hidden UI diagnostics', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}
