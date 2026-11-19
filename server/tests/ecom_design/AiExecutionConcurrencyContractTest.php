<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$callbackController = file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/AiCallbackController.php') ?: '';

assertContains('private const WORKER_LEASE_SECONDS = ', $execution, 'Worker 租约未使用有名常量');
if (!preg_match('/private const WORKER_LEASE_SECONDS = (\d+);/', $execution, $leaseMatch)
    || intval($leaseMatch[1]) < 300) {
    throw new RuntimeException('Worker 租约未覆盖单轮 300 秒远程结果下载');
}
if (!preg_match('/private const CANCELLATION_LEASE_SECONDS = (\d+);/', $execution, $cancelLeaseMatch)
    || intval($cancelLeaseMatch[1]) < 300) {
    throw new RuntimeException('取消租约未覆盖最长 300 秒供应商请求');
}
assertContains("->where('next_action_time', '<=', \$claimTime)", $execution, 'Worker 二次领取未复核退避时间');
assertContains("->where('locked_until', '<', \$claimTime)", $execution, 'Worker 领取未同时校验过期租约');
assertContains("'cancel-' . bin2hex(random_bytes(12))", $execution, '取消操作未抢占独立互斥令牌');
assertContains("->where('locked_until', '<', \$now)", $execution, '取消操作仍可越过正在执行的 Worker 租约');
assertContains("\$safeQueuedCancellation = \$status === 'queued' && !\$providerExternalTaskIds;", $execution, '未提交 queued 任务未提供安全取消路径');
assertContains('$safeImageBatchBetweenUnitsCancellation = !$ambiguousImageBatchSubmission', $execution, '多图张间安全取消未排除提交结果未知窗口');
assertContains('ProviderAdapterFactory::make(', $execution, '已提交任务取消未等待供应商确认');
assertContains('foreach ($targets as $target)', $execution, '并发任务取消未等待全部供应商任务确认');
assertContains("if (!\$safeQueuedCancellation && !\$safeImageBatchBetweenUnitsCancellation && !\$providerConfirmed)", $execution, '供应商未确认且不在多图张间安全点时仍可能进入取消终态');
assertContains('$providerCancellationStillMatches = $providerConfirmed', $execution, '取消事务内未重新校验供应商任务');
assertContains('$batchBetweenUnitsStillSafe = $safeImageBatchBetweenUnitsCancellation', $execution, '取消事务内未复核多图张间安全点');
assertContains('if (!$queuedStillSafe && !$batchBetweenUnitsStillSafe && !$providerCancellationStillMatches)', $execution, '取消事务内未对全部安全条件做 CAS 校验');
assertContains("->where('lock_token', \$lockToken)", $execution, 'attempt 写入未绑定当前 Worker lock token');
assertContains("renewAttemptLease(\$attemptId, \$lockToken, ['persisting'])", $execution, '结果持久化前未续租并校验 Worker 所有权');
assertContains("], \$lockToken, ['persisting'])) return;", $execution, '成功或失败终态写入未以 persisting+lock token 栅栏');
assertContains('reconcileTerminalBilling', $execution, '终态计费失败缺少自动补偿扫描');
assertContains('billing_reconciled', $execution, 'Worker 未暴露计费补偿结果');
assertContains('结果持久化租约已失效', $persistence, '长耗时结果持久化缺少续租心跳');
assertContains('stream_get_contents($stream, 2 * 1024 * 1024 + 1)', $callbackController, '公开回调在读取前未设置硬长度上限');
assertContains('$storedProviderEventId = mb_substr($providerEventId, 0, 191)', $execution, '回调事件ID未按数据库列长截断');
assertContains("->where('event_key', \$eventKey)", $execution, '回调插入异常未复核真实重复键');

$handleResult = strpos($execution, 'private static function handleResult(');
$persistCall = strpos($execution, 'ResultPersistenceService::persist(', $handleResult === false ? 0 : $handleResult);
$leaseCall = strpos($execution, "renewAttemptLease(\$attemptId, \$lockToken, ['persisting'])", $handleResult === false ? 0 : $handleResult);
$successFence = strpos($execution, "'status' => 'succeeded'", $persistCall === false ? 0 : $persistCall);
if ($leaseCall === false || $persistCall === false || $successFence === false || !($leaseCall < $persistCall && $persistCall < $successFence)) {
    throw new RuntimeException('持久化前续租、持久化、成功终态栅栏的顺序不正确');
}

assertContains('private const COVER_CLAIM_SECONDS = ', $persistence, '封面重试未定义 claim 过期时间');
assertContains("->where('cover_status', 'processing')", $persistence, '封面重试未回收或校验 processing claim');
assertContains("'cover_status' => 'processing'", $persistence, '封面重试未原子占用任务');
assertContains('self::bindTenantContext($tenant);', $persistence, '封面重试未逐条绑定租户上下文');
assertContains("->where('tenant_id', intval(\$row['tenant_id']))", $persistence, '封面结果写入未限定原租户');
assertContains("->where('tenant_id', \$tenantId)", $persistence, '封面重试 claim 未绑定候选记录租户');
assertContains("->where('update_time', \$claimTime)", $persistence, '封面重试终态写入未绑定本次 claim 版本');

$retryStart = strpos($persistence, 'public static function retryFailedCovers');
$bind = strpos($persistence, 'self::bindTenantContext($tenant);', $retryStart === false ? 0 : $retryStart);
$read = strpos($persistence, "self::localPublicPath((string)\$row['file_url'])", $retryStart === false ? 0 : $retryStart);
$upload = strpos($persistence, 'self::uploadLocal($cover', $retryStart === false ? 0 : $retryStart);
if ($retryStart === false || $bind === false || $read === false || $upload === false || !($retryStart < $bind && $bind < $read && $read < $upload)) {
    throw new RuntimeException('封面重试没有在读取和上传前绑定当前记录租户');
}

echo 'AI execution concurrency contracts passed: cancellation, lease fencing, tenant cover claims', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . '，缺少：' . $needle);
    }
}
