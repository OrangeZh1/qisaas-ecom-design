<?php
declare(strict_types=1);

use app\ecom_design\service\NotificationService;

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . '/app/ecom_design/service/NotificationService.php';

$safeActionUrl = privateMethod(NotificationService::class, 'safeActionUrl');
$taskNotification = privateMethod(NotificationService::class, 'taskNotification');

assertSame('/works', $safeActionUrl->invoke(null, '/works'), '合法作品库路径被拒绝');
assertSame('/history', $safeActionUrl->invoke(null, '/history'), '兼容生成历史路径被拒绝');
assertSame('', $safeActionUrl->invoke(null, '/exports'), '已下线历史导出路径仍被通知接受');
assertSame('/analysis', $safeActionUrl->invoke(null, '/analysis'), '合法分析路径被拒绝');
foreach (['https://evil.test', '//evil.test', 'javascript:alert(1)', '/unknown'] as $unsafe) {
    assertSame('', $safeActionUrl->invoke(null, $unsafe), '通知接受了非白名单跳转路径');
}

$generation = $taskNotification->invoke(null, 'generation', [
    'id' => 8,
    'task_no' => 'EDG202607130001',
    'kind' => 'image',
], 'succeeded');
assertSame('generation', $generation['source_type'], '生成任务通知来源错误');
assertSame('/works', $generation['action_url'], '生成任务通知跳转错误');
assertSame('success', $generation['type'], '生成成功通知类型错误');

$videoFailed = $taskNotification->invoke(null, 'generation', [
    'id' => 9,
    'task_no' => 'EDG202607130002',
    'kind' => 'video',
], 'failed');
assertSame('error', $videoFailed['type'], '视频失败通知类型错误');
assertContains('短视频', $videoFailed['title'], '视频通知标题未区分任务类型');

$partialFailed = $taskNotification->invoke(null, 'generation', [
    'id' => 11,
    'task_no' => 'EDG202607130003',
    'kind' => 'image',
    'phase' => 'partial_failed',
    'result_count' => 2,
    'generate_count' => 4,
], 'failed');
assertSame('warning', $partialFailed['type'], '部分失败通知未降级为警告');
assertContains('已保留 2/4 张，按实际成功张数结算', $partialFailed['content'], '部分失败通知缺少逐张结算说明');

$partialCancelled = $taskNotification->invoke(null, 'generation', [
    'id' => 12,
    'task_no' => 'EDG202607130004',
    'kind' => 'image',
    'phase' => 'partial_cancelled',
    'result_count' => 1,
    'generate_count' => 3,
], 'cancelled');
assertSame('warning', $partialCancelled['type'], '部分取消通知未使用警告类型');
assertContains('已保留 1/3 张，按实际成功张数结算', $partialCancelled['content'], '部分取消通知缺少逐张结算说明');

$billingManualReview = $taskNotification->invoke(null, 'generation', [
    'id' => 14,
    'task_no' => 'EDG202607130006',
    'kind' => 'image',
    'phase' => 'billing_manual_review',
    'result_count' => 2,
    'generate_count' => 4,
], 'failed');
assertSame('warning', $billingManualReview['type'], '计费人工核对通知未使用警告类型');
assertContains('已保留 2/4 张', $billingManualReview['content'], '计费人工核对通知缺少保留结果数');
assertContains('不会自动退款或重复扣费', $billingManualReview['content'], '计费人工核对通知缺少资金安全说明');

$cancelled = $taskNotification->invoke(null, 'generation', [
    'id' => 13,
    'task_no' => 'EDG202607130005',
    'kind' => 'image',
    'phase' => 'cancelled',
], 'cancelled');
assertSame('info', $cancelled['type'], '普通取消通知不应误报为错误');
assertContains('以实际成功产出为准', $cancelled['content'], '普通取消通知仍固定承诺全部退款');

$analysis = $taskNotification->invoke(null, 'analysis', [
    'id' => 10,
    'task_no' => 'EDA202607130001',
], 'succeeded');
assertSame('analysis', $analysis['source_type'], '分析通知来源错误');
assertSame('/analysis', $analysis['action_url'], '分析通知跳转错误');
assertSame([], $taskNotification->invoke(null, 'unknown', ['id' => 1], 'succeeded'), '未知任务类型生成了通知');
assertSame('succeeded', NotificationService::taskTerminalEvent('success'), '历史成功状态未规范化为通知事件');
assertSame('cancelled', NotificationService::taskTerminalEvent('canceled'), '历史取消状态未规范化为通知事件');
assertSame('', NotificationService::taskTerminalEvent('processing'), '非终态被错误映射为通知事件');
assertTrue(!NotificationService::emit(0, 1, 'generation', 1, 'succeeded', 'success', 'x', 'y'), '无租户事件被接受');
assertTrue(!NotificationService::emit(1, 0, 'generation', 1, 'succeeded', 'success', 'x', 'y'), '无用户事件被接受');

$installSql = file_get_contents(dirname($serverRoot) . '/app/ecom_design/database/install.sql') ?: '';
$updateSql = file_get_contents(dirname($serverRoot) . '/app/ecom_design/database/update.sql') ?: '';
foreach ([$installSql, $updateSql] as $sql) {
    assertContains('CREATE TABLE IF NOT EXISTS `__PREFIX__ed_notification`', $sql, 'SQL 缺少带框架前缀的通知表');
    assertContains('UNIQUE KEY `uk_notification_event` (`tenant_id`,`user_id`,`source_type`,`source_id`,`event`)', $sql, 'SQL 缺少事件幂等唯一键');
    assertContains('KEY `idx_notification_unread` (`tenant_id`,`user_id`,`read_time`,`delete_time`)', $sql, 'SQL 缺少用户未读索引');
    assertContains('CREATE TABLE IF NOT EXISTS `__PREFIX__ed_notification_outbox`', $sql, 'SQL 缺少终态通知可靠投递箱');
    assertContains('UNIQUE KEY `uk_notification_outbox_event` (`tenant_id`,`user_id`,`source_type`,`source_id`,`event`)', $sql, '通知待办缺少业务事件幂等唯一键');
    assertContains('KEY `idx_notification_outbox_due` (`status`,`next_retry_time`,`id`)', $sql, '通知待办缺少重试扫描索引');
}

$logic = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/NotificationLogic.php') ?: '';
assertContains("->where('tenant_id', \$tenantId)", $logic, '通知查询缺少租户隔离');
assertContains("->where('user_id', \$userId)", $logic, '通知查询缺少用户隔离');
assertContains("->where('read_time', 0)", $logic, '通知查询缺少未读条件');

$aiExecution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$appDataLogic = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$exportWorker = file_get_contents($serverRoot . '/app/ecom_design/service/ExportPackageService.php') ?: '';
assertContains('NotificationService::notifyTask', $aiExecution, 'AI任务终态未接通知');
assertContains('NotificationService::reconcileTerminalTasks(100)', $aiExecution, 'AI Worker 未修复终态更新与通知待办之间的崩溃窗口');
assertContains("'notification_reconciled' => \$notificationReconciled", $aiExecution, 'AI Worker 未暴露通知补偿结果');
$billingReconcilePosition = strpos($aiExecution, 'private static function reconcileTerminalBilling');
$billingNotifyPosition = strpos($aiExecution, 'NotificationService::notifyTask', $billingReconcilePosition === false ? 0 : $billingReconcilePosition);
if ($billingReconcilePosition === false || $billingNotifyPosition === false) {
    throw new RuntimeException('账务对账完成时未同步补写终态通知待办');
}
assertContains("NotificationService::notifyExport(\$record, 'succeeded')", $exportWorker, '导出成功终态未接通知');
assertContains("NotificationService::notifyExport(\$record, 'failed')", $exportWorker, '导出失败终态未接通知');
assertContains("Db::name('ed_generation_task')->where('id', intval(\$task['id']))->find()", $appDataLogic, '生成任务入队失败通知仍使用计费结算前的旧快照');
assertContains("Db::name('ed_analysis_task')->where('id', intval(\$task['id']))->find()", $appDataLogic, '分析任务入队失败通知仍使用计费结算前的旧快照');
assertContains("NotificationService::notifyTask('generation', \$terminalTask, 'failed')", $appDataLogic, '生成任务入队失败未按最终账务状态写通知待办');
assertContains("NotificationService::notifyTask('analysis', \$terminalTask, 'failed')", $appDataLogic, '分析任务入队失败未按最终账务状态写通知待办');

$pcService = file_get_contents(dirname($serverRoot) . '/pc/src/services/ecomDesign.ts') ?: '';
$pcStore = file_get_contents(dirname($serverRoot) . '/pc/src/stores/notifications.ts') ?: '';
foreach (['.notification/lists', '.notification/unreadCount', '.notification/markRead', '.notification/markAllRead'] as $endpoint) {
    assertContains($endpoint, $pcService, 'PC 服务缺少通知接口：' . $endpoint);
}
assertTrue(!str_contains($pcStore, 'notifications as seed'), 'PC通知仍在读取演示种子数据');

$taskLogic = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$pcRouter = file_get_contents(dirname($serverRoot) . '/pc/src/router/index.ts') ?: '';
$pcNav = file_get_contents(dirname($serverRoot) . '/pc/src/data/nav.ts') ?: '';
$historyView = file_get_contents(dirname($serverRoot) . '/pc/src/views/GenerationHistoryView.vue') ?: '';
$generationStudio = file_get_contents(dirname($serverRoot) . '/pc/src/components/studio/GenerationStudio.vue') ?: '';
assertContains('return self::generationTaskLists($params, $userId);', $taskLogic, '生成任务列表未使用独立历史查询');
assertContains('/api/app.ecom_design.task/lists', $pcService, 'PC生成历史未调用任务列表接口');
assertContains("path: '/works'", $pcRouter, 'PC缺少作品库路由');
assertContains("path: '/history'", $pcRouter, 'PC缺少旧生成历史兼容跳转');
assertContains("to: '/works'", $pcNav, '侧边栏作品库未指向作品库页面');
assertContains('task.failReason', $historyView, '生成历史页未展示失败原因');
assertNotContains("path: '/exports'", $pcRouter, 'PC仍保留已下线历史导出路由');
assertNotContains('历史导出', $historyView, '生成历史页仍显示历史导出入口');
assertNotContains('createExport(', $generationStudio, '创作台多选下载仍创建历史导出记录');
assertContains('selected.some((result) => !triggerFileDownload', $generationStudio, '创作台多选结果未使用安全地址直接下载');

$notificationService = file_get_contents($serverRoot . '/app/ecom_design/service/NotificationService.php') ?: '';
foreach (['enqueueTaskNotification', 'dispatchOutbox', 'processPending', 'reconcileTerminalTasks', 'taskTerminalEvent', 'OUTBOX_RETRY_DELAYS'] as $needle) {
    assertContains($needle, $notificationService, '终态通知缺少可恢复待办、补偿扫描或幂等重试能力');
}
assertContains("->leftJoin('ed_notification_outbox notice'", $notificationService, '终态补偿未只扫描缺失通知待办的任务');
assertContains("->whereNotIn('task.quota_status', ['reserved', 'partial_reserved'])", $notificationService, '账务未决时已写入不可变的退款通知');
assertContains("->where('status', 'pending')", $notificationService, '通知 Worker 未持续重试待投递事件');

echo 'Notification contracts passed: tenant-user scope, event idempotency, terminal hooks, safe actions, real PC API', PHP_EOL;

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

function assertTrue(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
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
