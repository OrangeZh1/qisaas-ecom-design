<?php
namespace app\ecom_design\service;

use app\ecom_design\service\provider\ProviderAdapterFactory;
use RuntimeException;
use think\facade\Db;
use think\facade\Log;

class AiExecutionService
{
    private const ACTIVE = ['queued', 'submitting', 'processing', 'persisting'];
    private const POLL_DELAYS = [5, 10, 15, 30];
    private const IMAGE_UNIT_RETRY_DELAYS = [5, 15, 45];
    private const TASK_WORKER_CONCURRENCY = 4;
    // 单轮结果下载最长 300 秒；预留供应商请求、存储上传和 FFmpeg 处理余量。
    private const WORKER_LEASE_SECONDS = 900;
    // 取消接口与供应商普通请求共享最长 300 秒超时，互斥租约需覆盖整个调用与落库余量。
    private const CANCELLATION_LEASE_SECONDS = 360;
    private const WORKER_HEARTBEAT_SECONDS = 180;
    // ed_ai_execution_attempt 的快照字段为 MEDIUMTEXT；保留数据库字符集与行开销余量。
    private const MAX_SNAPSHOT_BYTES = 16_000_000;

    /**
     * 任务额度预占前校验框架总调度是否真的运行，避免只写入 queued 却误报已进入真实队列。
     * 长任务执行期间心跳可能暂时未刷新，此时有效的 attempt 租约可证明 Worker 仍存活。
     */
    public static function assertWorkerAvailable(): void
    {
        $now = time();
        try {
            $scheduler = Db::name('dev_crontab')
                ->where('command', 'ecom_design:ai-worker')
                ->whereNull('delete_time')
                ->find();
            $configured = is_array($scheduler) && !empty($scheduler) && intval($scheduler['status'] ?? 0) === 1;
            $heartbeat = intval($scheduler['last_time'] ?? 0);
            $busy = intval(Db::name('ed_ai_execution_attempt')
                ->whereIn('status', self::ACTIVE)
                ->where('locked_until', '>=', $now)
                ->count()) > 0;
        } catch (\Throwable $e) {
            throw new RuntimeException('AI 执行服务状态检查失败，请稍后重试');
        }

        if ($configured && ($heartbeat >= $now - self::WORKER_HEARTBEAT_SECONDS || $busy)) {
            return;
        }
        if (!$configured) {
            throw new RuntimeException('AI 执行服务尚未启用，请联系管理员开启框架定时任务');
        }
        throw new RuntimeException('AI 执行服务暂不可用，请联系管理员检查框架定时任务最近执行时间');
    }

    public static function enqueue(string $taskKind, int $taskId): array
    {
        $task = self::task($taskKind, $taskId);
        if (!$task) throw new RuntimeException('任务不存在');
        $tenantId = intval($task['tenant_id']);
        return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($task, $taskKind, $taskId, $tenantId): array {
            $publicId = bin2hex(random_bytes(16));
            $interface = self::interface($tenantId, (string)$task['interface_code'], true);
            $model = self::model($tenantId, (string)$task['model_code']);
            if ((string)($model['interface_code'] ?? '') !== (string)$task['interface_code']) {
                throw new RuntimeException('任务模型与 AI 接口不匹配');
            }
            AiInterfaceResourceService::assertModelCompatible($interface, $model);
            ProviderParameterGuard::sanitizeForExecution(
                self::decode($task['request_payload'] ?? ''),
                self::decode($task['execution_snapshot'] ?? ''),
                $model,
                $interface
            );
            $extra = self::decode($interface['extra_config'] ?? '');
            $timeout = max(60, intval($extra['task_timeout'] ?? ($taskKind === 'generation' && ($task['kind'] ?? '') === 'video' ? 3600 : 900)));
            if ($taskKind === 'generation' && DetailPageImageService::isDetailTask($task)) {
                $timeout = max($timeout, max(2, count(DetailPageImageService::segments($task['detail_segments'] ?? []))) * 300);
            }
            if ($taskKind === 'generation'
                && (string)($task['kind'] ?? '') === 'image'
                && (string)(self::decode($task['execution_snapshot'] ?? '')['provider_policy']['image_count_mode'] ?? '') === 'serial_single'
                && intval($task['generate_count'] ?? 1) > 1) {
                $timeout = max($timeout, intval($task['generate_count']) * 300);
            }
            $now = time();
            $token = self::callbackToken($publicId);
            $id = Db::name('ed_ai_execution_attempt')->insertGetId([
                'tenant_id' => $tenantId, 'public_id' => $publicId,
                'task_kind' => $taskKind, 'task_id' => $taskId, 'attempt_no' => 1,
                'model_code' => (string)$task['model_code'], 'interface_code' => (string)$task['interface_code'],
                'template_code' => (string)($interface['template_code'] ?? ''), 'operation_region' => (string)($interface['operation_region'] ?? ''),
                'external_task_id' => '', 'callback_token_hash' => hash('sha256', $token), 'status' => 'queued', 'progress' => 0,
                'retry_count' => 0, 'poll_count' => 0, 'next_action_time' => $now, 'deadline_time' => $now + $timeout,
                'lock_token' => '', 'locked_until' => 0, 'request_snapshot' => '{}', 'response_snapshot' => '{}', 'normalized_result' => '{}',
                'error_code' => '', 'error_message' => '', 'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
            ]);
            self::updateTask($taskKind, $taskId, ['status' => 'queued', 'progress' => 0, 'phase' => 'queued', 'result_summary' => '任务已进入 AI 执行队列，等待 Worker 提交供应商。']);
            return ['attempt_id' => $id, 'public_id' => $publicId, 'status' => 'queued'];
        });
    }

    public static function runOnce(int $limit = 20): array
    {
        try {
            $storageCleanup = StorageCleanupService::processPending(20);
        } catch (\Throwable $e) {
            Log::error('ecom_design storage cleanup worker error=' . self::safeFailureMessage($e->getMessage()));
            $storageCleanup = ['selected' => 0, 'processed' => 0, 'deleted' => 0, 'shared_references' => 0, 'retried' => 0, 'manual_review' => 0, 'error' => true];
        }
        $creditRefunds = CreditRefundQueueService::processPending(20);
        $billingReconciled = self::reconcileTerminalBilling(50);
        $notificationReconciled = NotificationService::reconcileTerminalTasks(100);
        $now = time();
        $ids = Db::name('ed_ai_execution_attempt')->whereIn('status', self::ACTIVE)
            ->where('next_action_time', '<=', $now)->where('locked_until', '<', $now)
            ->order('next_action_time', 'asc')->limit(max(1, min(100, $limit)))->column('id');
        $processed = $failed = 0;
        foreach (array_chunk($ids, self::TASK_WORKER_CONCURRENCY) as $idBatch) {
            $claimedBatch = [];
            foreach ($idBatch as $id) {
                $token = bin2hex(random_bytes(12));
                $claimTime = time();
                $claimed = Db::name('ed_ai_execution_attempt')->where('id', intval($id))->whereIn('status', self::ACTIVE)
                    ->where('next_action_time', '<=', $claimTime)->where('locked_until', '<', $claimTime)
                    ->update(['lock_token' => $token, 'locked_until' => $claimTime + self::WORKER_LEASE_SECONDS, 'update_time' => $claimTime]);
                if ($claimed) $claimedBatch[] = ['id' => intval($id), 'token' => $token];
            }
            if (!$claimedBatch) continue;
            if (count($claimedBatch) > 1 && self::forkWorkersAvailable()) {
                [$batchProcessed, $batchFailed] = self::processClaimedAttemptsConcurrently($claimedBatch);
                $processed += $batchProcessed;
                $failed += $batchFailed;
                continue;
            }
            foreach ($claimedBatch as $claim) {
                if (self::processClaimedAttempt(intval($claim['id']), (string)$claim['token'])) {
                    $processed++;
                } else {
                    $failed++;
                }
            }
        }
        $covers = ResultPersistenceService::retryFailedCovers(5);
        return ['selected' => count($ids), 'processed' => $processed, 'failed' => $failed, 'covers' => $covers, 'billing_reconciled' => $billingReconciled, 'notification_reconciled' => $notificationReconciled, 'credit_refunds' => $creditRefunds, 'storage_cleanup' => $storageCleanup];
    }

    private static function forkWorkersAvailable(): bool
    {
        return PHP_OS_FAMILY !== 'Windows'
            && function_exists('pcntl_fork')
            && function_exists('pcntl_waitpid')
            && function_exists('pcntl_wifexited')
            && function_exists('pcntl_wexitstatus');
    }

    /** @return array{0:int,1:int} */
    private static function processClaimedAttemptsConcurrently(array $claims): array
    {
        try {
            Db::connect()->close();
        } catch (\Throwable) {
            // 连接会在子进程第一次查询时重新建立；部分驱动没有显式 close 也不阻断降级。
        }
        $children = [];
        $processed = $failed = 0;
        foreach ($claims as $claim) {
            $id = intval($claim['id'] ?? 0);
            $token = (string)($claim['token'] ?? '');
            $pid = pcntl_fork();
            if ($pid === -1) {
                if (self::processClaimedAttempt($id, $token)) $processed++;
                else $failed++;
                continue;
            }
            if ($pid === 0) {
                try {
                    Db::connect()->close();
                } catch (\Throwable) {
                }
                exit(self::processClaimedAttempt($id, $token) ? 0 : 1);
            }
            $children[$pid] = ['id' => $id, 'token' => $token];
        }
        foreach ($children as $pid => $claim) {
            $status = 0;
            do {
                $waited = pcntl_waitpid(intval($pid), $status);
                $waitInterrupted = $waited === -1
                    && function_exists('pcntl_get_last_error')
                    && defined('PCNTL_EINTR')
                    && pcntl_get_last_error() === constant('PCNTL_EINTR');
            } while ($waitInterrupted);
            if ($waited > 0 && pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0) $processed++;
            else {
                $failed++;
                // A fatal error or signal can bypass the child's finally block.
                // Release only the exact lease owned by this child so another
                // worker can recover the persisted orchestration state now,
                // instead of leaving the task stalled for the full 15 minutes.
                if ($waited > 0) {
                    Db::name('ed_ai_execution_attempt')
                        ->where('id', intval($claim['id'] ?? 0))
                        ->where('lock_token', (string)($claim['token'] ?? ''))
                        ->update([
                            'lock_token' => '',
                            'locked_until' => 0,
                            'next_action_time' => time(),
                            'update_time' => time(),
                        ]);
                }
            }
        }
        return [$processed, $failed];
    }

    private static function processClaimedAttempt(int $id, string $token): bool
    {
        try {
            self::process($id, $token);
            return true;
        } catch (\Throwable $e) {
            Log::error('ecom_design ai worker attempt=' . $id . ' error=' . self::safeFailureMessage($e->getMessage()));
            self::unexpectedFailure($id, $token, $e);
            return false;
        } finally {
            Db::name('ed_ai_execution_attempt')->where('id', $id)->where('lock_token', $token)->update([
                'lock_token' => '',
                'locked_until' => 0,
                'update_time' => time(),
            ]);
        }
    }

    public static function receiveCallback(string $publicId, string $token, string $rawBody, array $payload, array $headers, string $contentType): array
    {
        $attempt = Db::name('ed_ai_execution_attempt')->where('public_id', $publicId)->find();
        if (!$attempt || !hash_equals((string)$attempt['callback_token_hash'], hash('sha256', $token))) {
            throw new RuntimeException('回调凭证无效');
        }
        $interface = self::interface(intval($attempt['tenant_id']), (string)$attempt['interface_code'], false);
        $adapter = ProviderAdapterFactory::make($interface);
        $extra = self::decode($interface['extra_config'] ?? '');
        $normalizedHeaders = [];
        foreach ($headers as $key => $value) $normalizedHeaders[strtolower((string)$key)] = is_array($value) ? implode(',', $value) : (string)$value;
        if (!$adapter->verifyCallback($rawBody, $normalizedHeaders)) throw new RuntimeException('供应商回调签名无效');
        $providerEventId = trim((string)($payload['id'] ?? $payload['event_id'] ?? $payload['data']['id'] ?? ''));
        $eventKey = hash('sha256', $providerEventId !== '' ? $providerEventId : self::canonicalJson($payload));
        $storedProviderEventId = mb_substr($providerEventId, 0, 191);
        $safePayload = self::redact($payload, self::interfaceSecrets($interface));
        $eventPayload = json_encode($safePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (strlen($eventPayload) > 65536) {
            $eventPayload = self::json(['truncated' => true, 'sha256' => hash('sha256', self::canonicalJson($payload))]);
        }
        return Db::transaction(function () use (
            $attempt,
            $publicId,
            $token,
            $eventKey,
            $storedProviderEventId,
            $contentType,
            $eventPayload,
            $extra,
            $interface,
            $adapter,
            $payload,
            $normalizedHeaders
        ): array {
            // 删除任务同样锁 attempt；回调在写事件前复锁可消除晚到回调孤儿竞态。
            $locked = Db::name('ed_ai_execution_attempt')
                ->where('id', intval($attempt['id']))
                ->where('public_id', $publicId)
                ->lock(true)
                ->find();
            if (!$locked || !hash_equals((string)$locked['callback_token_hash'], hash('sha256', $token))) {
                throw new RuntimeException('回调凭证无效或任务已清理');
            }
            try {
                Db::name('ed_ai_callback_event')->insert([
                    'tenant_id' => intval($locked['tenant_id']), 'attempt_id' => intval($locked['id']),
                    'event_key' => $eventKey, 'provider_event_id' => $storedProviderEventId,
                    'content_type' => substr($contentType, 0, 128), 'payload' => $eventPayload,
                    'status' => 'received', 'message' => '', 'create_time' => time(), 'update_time' => time(),
                ]);
            } catch (\Throwable $e) {
                $duplicate = Db::name('ed_ai_callback_event')
                    ->where('attempt_id', intval($locked['id']))
                    ->where('event_key', $eventKey)
                    ->count();
                if ($duplicate) return ['duplicate' => true, 'accepted' => true];
                throw $e;
            }
            if (in_array((string)$locked['status'], self::ACTIVE, true)) {
                $wakeData = ['next_action_time' => time(), 'update_time' => time()];
                if (($extra['callback_strategy'] ?? '') === 'signed_full' && trim((string)($extra['callback_secret'] ?? '')) !== '' && trim((string)($extra['query_api_url'] ?? '')) === '') {
                    $parsed = $adapter->parseCallback($payload, $normalizedHeaders, self::callbackContext($locked));
                    $parsed = self::sanitizeProviderResult(
                        $parsed,
                        self::interfaceSecrets($interface),
                        false
                    );
                    // Parallel orchestration owns a durable per-unit state map.
                    // A callback addressed to the shared attempt must never
                    // replace that map with one global provider result; the
                    // worker will query/correlate the individual external IDs.
                    if (!self::parallelOrchestrationState($locked)) {
                        $wakeData['normalized_result'] = self::json([
                            'callback_provider' => array_diff_key($parsed, ['raw' => true]),
                        ]);
                    }
                }
                Db::name('ed_ai_execution_attempt')->where('id', intval($locked['id']))->update($wakeData);
            } else {
                Db::name('ed_ai_callback_event')->where('attempt_id', intval($locked['id']))->where('event_key', $eventKey)->update(['status' => 'ignored', 'message' => '任务已处于终态', 'update_time' => time()]);
            }
            return ['duplicate' => false, 'accepted' => true];
        });
    }

    public static function cancel(int $tenantId, int $userId, array $params, bool $allowTenantWide = false): bool
    {
        if ($tenantId <= 0 || ($userId <= 0 && !$allowTenantWide)) {
            return false;
        }
        $kind = ($params['type'] ?? 'generation') === 'analysis' ? 'analysis' : 'generation';
        $table = self::taskTable($kind);
        $query = Db::name($table)->where('tenant_id', $tenantId)->where('id', intval($params['id'] ?? 0));
        if ($userId > 0) $query->where('user_id', $userId);
        $task = $query->find();
        if (!$task || !in_array((string)$task['status'], self::ACTIVE, true)) return false;
        $attempt = Db::name('ed_ai_execution_attempt')->where(['tenant_id' => $tenantId, 'task_kind' => $kind, 'task_id' => intval($task['id'])])->order('attempt_no', 'desc')->find();
        if (!$attempt || !in_array((string)$attempt['status'], self::ACTIVE, true)) return false;

        $cancelToken = 'cancel-' . bin2hex(random_bytes(12));
        $now = time();
        $claimed = Db::name('ed_ai_execution_attempt')
            ->where('id', intval($attempt['id']))
            ->whereIn('status', self::ACTIVE)
            ->where('locked_until', '<', $now)
            ->update([
                'lock_token' => $cancelToken,
                'locked_until' => $now + self::CANCELLATION_LEASE_SECONDS,
                'update_time' => $now,
            ]);
        if (!$claimed) return false;

        $attempt = Db::name('ed_ai_execution_attempt')->where('id', intval($attempt['id']))->where('lock_token', $cancelToken)->find();
        if (!$attempt) return false;
        $status = (string)$attempt['status'];
        $externalTaskId = trim((string)($attempt['external_task_id'] ?? ''));
        $parallelTargets = self::parallelCancellationTargets($attempt);
        $providerExternalTaskIds = array_values(array_unique(array_filter(array_map(
            static fn(array $target): string => trim((string)($target['external_task_id'] ?? '')),
            $parallelTargets
        ))));
        if (!$providerExternalTaskIds && $externalTaskId !== '') $providerExternalTaskIds[] = $externalTaskId;
        $parallelOrchestration = self::parallelOrchestrationState($attempt) !== [];
        $ambiguousImageBatchSubmission = $parallelOrchestration
            ? self::parallelHasAmbiguousSubmission($attempt)
            : ($status === 'submitting' && $externalTaskId === '');
        $safeQueuedCancellation = $status === 'queued' && !$providerExternalTaskIds;
        $safeImageBatchBetweenUnitsCancellation = !$ambiguousImageBatchSubmission
            && self::isSafeImageBatchBetweenUnitsCancellation($attempt, $task);
        $partialCount = 0;
        if ($safeImageBatchBetweenUnitsCancellation || ($status === 'processing' && $providerExternalTaskIds)) {
            try {
                $partialCount = count(ResultPersistenceService::persistedBatchImages(
                    $task,
                    (string)($attempt['public_id'] ?? '')
                ));
            } catch (\Throwable) {
                self::releaseCancellationLease(intval($attempt['id']), $cancelToken);
                return false;
            }
        }
        $providerConfirmed = false;
        if (!$safeQueuedCancellation && !$safeImageBatchBetweenUnitsCancellation && $status === 'processing' && $providerExternalTaskIds) {
            $providerConfirmed = true;
            $targets = $parallelTargets ?: [[
                'external_task_id' => $externalTaskId,
                'interface_code' => (string)$attempt['interface_code'],
            ]];
            foreach ($targets as $target) {
                try {
                    $interfaceCode = trim((string)($target['interface_code'] ?? $attempt['interface_code'] ?? ''));
                    $cancelled = ProviderAdapterFactory::make(
                        self::interface($tenantId, $interfaceCode, false)
                    )->cancel((string)$target['external_task_id']) === true;
                    if (!$cancelled) $providerConfirmed = false;
                } catch (\Throwable) {
                    $providerConfirmed = false;
                }
            }
        }
        if (!$safeQueuedCancellation && !$safeImageBatchBetweenUnitsCancellation && !$providerConfirmed) {
            self::releaseCancellationLease(intval($attempt['id']), $cancelToken);
            return false;
        }

        try {
            $cancelled = Db::transaction(function () use (
                $attempt,
                $cancelToken,
                $table,
                $tenantId,
                $userId,
                $safeQueuedCancellation,
                $safeImageBatchBetweenUnitsCancellation,
                $providerConfirmed,
                $externalTaskId,
                $providerExternalTaskIds,
                $partialCount
            ): bool {
                $lockedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', intval($attempt['id']))
                    ->where('lock_token', $cancelToken)
                    ->lock(true)
                    ->find();
                if (!$lockedAttempt || !in_array((string)$lockedAttempt['status'], self::ACTIVE, true)) {
                    throw new RuntimeException('任务执行状态已变化');
                }
                $lockedStatus = (string)$lockedAttempt['status'];
                $lockedExternalTaskId = trim((string)($lockedAttempt['external_task_id'] ?? ''));
                $lockedProviderExternalTaskIds = array_values(array_unique(array_filter(array_map(
                    static fn(array $target): string => trim((string)($target['external_task_id'] ?? '')),
                    self::parallelCancellationTargets($lockedAttempt)
                ))));
                if (!$lockedProviderExternalTaskIds && $lockedExternalTaskId !== '') {
                    $lockedProviderExternalTaskIds[] = $lockedExternalTaskId;
                }
                sort($lockedProviderExternalTaskIds, SORT_STRING);
                $expectedProviderExternalTaskIds = $providerExternalTaskIds;
                sort($expectedProviderExternalTaskIds, SORT_STRING);
                $queuedStillSafe = $safeQueuedCancellation
                    && $lockedStatus === 'queued'
                    && !$lockedProviderExternalTaskIds;
                $batchBetweenUnitsStillSafe = $safeImageBatchBetweenUnitsCancellation
                    && $lockedStatus === 'processing'
                    && !$lockedProviderExternalTaskIds;
                $providerCancellationStillMatches = $providerConfirmed
                    && $lockedStatus === 'processing'
                    && $lockedProviderExternalTaskIds
                    && $lockedProviderExternalTaskIds === $expectedProviderExternalTaskIds;
                if (!$queuedStillSafe && !$batchBetweenUnitsStillSafe && !$providerCancellationStillMatches) {
                    throw new RuntimeException('取消条件已变化');
                }

                $taskQuery = Db::name($table)->where('tenant_id', $tenantId)->where('id', intval($lockedAttempt['task_id']));
                if ($userId > 0) $taskQuery->where('user_id', $userId);
                $lockedTask = $taskQuery->lock(true)->find();
                if (!$lockedTask || !in_array((string)$lockedTask['status'], self::ACTIVE, true)) {
                    throw new RuntimeException('任务状态已变化');
                }
                if ($batchBetweenUnitsStillSafe
                    && !self::isSafeImageBatchBetweenUnitsCancellation($lockedAttempt, $lockedTask)) {
                    throw new RuntimeException('多图任务已不处于张间安全取消点');
                }

                $expected = max(1, intval($lockedTask['generate_count'] ?? 1));
                $partialCancelled = $partialCount > 0;

                $changedTask = Db::name($table)
                    ->where('id', intval($lockedTask['id']))
                    ->whereIn('status', self::ACTIVE)
                    ->update([
                        'status' => 'cancelled',
                        'phase' => $partialCancelled ? 'partial_cancelled' : 'cancelled',
                        'result_summary' => $partialCancelled
                            ? '已保留 ' . $partialCount . '/' . $expected . ' 张图片，按 ' . $partialCount . ' 张计费；后续图片已取消。'
                            : '任务已取消。',
                        'update_time' => time(),
                    ]);
                if (!$changedTask) throw new RuntimeException('任务状态已变化');

                $changedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', intval($lockedAttempt['id']))
                    ->where('lock_token', $cancelToken)
                    ->where('status', (string)$lockedAttempt['status'])
                    ->update([
                        'status' => 'cancelled',
                        'lock_token' => '',
                        'locked_until' => 0,
                        'finish_time' => time(),
                        'update_time' => time(),
                    ]);
                if (!$changedAttempt) throw new RuntimeException('任务执行锁已变化');
                return true;
            });
        } catch (\Throwable) {
            $cancelled = false;
        }
        if (!$cancelled) {
            self::releaseCancellationLease(intval($attempt['id']), $cancelToken);
            return false;
        }
        self::settleTerminalTask($kind, intval($task['id']), 'cancelled');
        return true;
    }

    private static function process(int $attemptId, string $lockToken): void
    {
        $attempt = Db::name('ed_ai_execution_attempt')->where('id', $attemptId)->find();
        if (!$attempt || $attempt['lock_token'] !== $lockToken || !in_array((string)$attempt['status'], self::ACTIVE, true)) return;
        $task = self::task((string)$attempt['task_kind'], intval($attempt['task_id']));
        if (!$task) throw new RuntimeException('执行任务不存在');
        self::bindTenant(intval($attempt['tenant_id']));
        if ((string)$attempt['status'] === 'queued') {
            try {
                self::ensureBillingReserved((string)$attempt['task_kind'], $task);
                $task = self::task((string)$attempt['task_kind'], intval($attempt['task_id']));
            } catch (\Throwable $e) {
                self::finishFailed($attempt, $task, 'billing_reservation_failed', $e->getMessage(), false, $lockToken);
                return;
            }
        }
        $billingCompensationPending = (string)($attempt['error_code'] ?? '') === 'image_unit_billing_pending';
        $storedOrchestration = self::decode($attempt['normalized_result'] ?? '');
        $parallelOrchestration = (
            is_array($storedOrchestration['detail_parallel_orchestration'] ?? null)
            || is_array($storedOrchestration['image_batch_parallel_orchestration'] ?? null)
        );
        $overdueUnitImageBatch = time() > intval($attempt['deadline_time'])
            && (string)($attempt['task_kind'] ?? '') === 'generation'
            && (string)($task['kind'] ?? '') === 'image'
            && max(1, intval($task['generate_count'] ?? 1)) > 1
            && TaskBillingService::hasGenerationUnitBilling(intval($task['id'] ?? 0));
        if (!$parallelOrchestration && ($billingCompensationPending || $overdueUnitImageBatch)) {
            if (!self::reconcilePendingImageBatchBilling($attempt, $task, $lockToken, $billingCompensationPending)) return;
            $attempt = Db::name('ed_ai_execution_attempt')->where('id', $attemptId)->find() ?: $attempt;
        }
        if (!$parallelOrchestration && time() > intval($attempt['deadline_time'])) {
            self::finishFailed($attempt, $task, 'task_timeout', 'AI 任务超过执行时限', false, $lockToken);
            return;
        }
        try {
            $interface = self::interface(intval($attempt['tenant_id']), (string)$attempt['interface_code'], (string)$attempt['status'] === 'queued');
            $model = self::model(intval($attempt['tenant_id']), (string)$attempt['model_code']);
            AiInterfaceResourceService::assertConfigured($interface, intval($attempt['tenant_id']));
            AiInterfaceResourceService::assertModelCompatible($interface, $model);
            ProviderParameterGuard::sanitizeForExecution(
                self::decode($task['request_payload'] ?? ''),
                self::decode($task['execution_snapshot'] ?? ''),
                $model,
                $interface
            );
        } catch (\Throwable $e) {
            self::finishFailed($attempt, $task, 'provider_configuration_invalid', $e->getMessage(), false, $lockToken);
            return;
        }
        $adapter = ProviderAdapterFactory::make($interface);

        if ((string)$attempt['task_kind'] === 'generation'
            && DetailPageImageService::isDetailTask($task)
            && (string)$attempt['status'] !== 'persisting') {
            self::processDetailSegments($attempt, $task, $adapter, $model, $interface, $lockToken);
            return;
        }

        $executionSnapshot = self::decode($task['execution_snapshot'] ?? '');
        $imageCountMode = (string)($executionSnapshot['provider_policy']['image_count_mode'] ?? 'provider_multi');
        $unitOrchestratedImageBatch = (string)$attempt['task_kind'] === 'generation'
            && (string)($task['kind'] ?? '') === 'image'
            && intval($task['generate_count'] ?? 1) > 1
            && $imageCountMode === 'serial_single';
        if ($unitOrchestratedImageBatch && (string)$attempt['status'] !== 'persisting') {
            if (TaskBillingService::hasGenerationUnitBilling(intval($task['id'] ?? 0))) {
                self::processImageBatch($attempt, $task, $adapter, $model, $interface, $lockToken);
                return;
            }
            self::finishFailed(
                $attempt,
                $task,
                'image_batch_unit_billing_missing',
                '该多图任务缺少逐张计费记录，未提交供应商；额度将按原预占安全退回，请重新创建任务',
                false,
                $lockToken
            );
            return;
        }

        $duomiImageBatch = (string)$attempt['task_kind'] === 'generation'
            && (string)($task['kind'] ?? '') === 'image'
            && intval($task['generate_count'] ?? 1) > 1
            && self::attemptTemplateCode($attempt, $interface) === 'duomi_image2';
        if ($duomiImageBatch && (string)$attempt['status'] !== 'persisting') {
            $legacyStatus = (string)($attempt['status'] ?? '');
            $legacyExternalId = trim((string)($attempt['external_task_id'] ?? ''));
            if ($legacyStatus === 'queued' || ($legacyStatus === 'submitting' && $legacyExternalId === '')) {
                // Tasks queued before 1.4.1 reserved the whole batch and have no
                // per-image ledger. Fail before a new supplier submission so a
                // partial result can never be kept while the full legacy charge is refunded.
                self::finishFailed(
                    $attempt,
                    $task,
                    'legacy_image_batch_requires_retry',
                    '该多图任务创建于逐张计费升级前，未提交供应商；额度已退回，请重新创建任务',
                    false,
                    $lockToken
                );
                return;
            }
            // A legacy task that already owns an external provider task must stay
            // on the original all-or-nothing handler and task-level reservation.
            // If generic persistence ever leaves only k/N durable rows, the final
            // persistence guard below freezes that reservation for manual review.
        }

        if ((string)$attempt['status'] === 'queued') {
            if (($task['kind'] ?? '') === 'video' && !FfmpegCoverService::ready()) {
                $environmentError = FfmpegCoverService::readinessError();
                self::finishFailed(
                    $attempt,
                    $task,
                    'ffmpeg_unavailable',
                    ($environmentError !== '' ? $environmentError : '服务器未配置 FFmpeg/FFprobe') . '，视频任务未提交供应商',
                    false,
                    $lockToken
                );
                return;
            }
            $context = self::context($task, $model, $attempt, [], $interface);
            $requestSnapshot = $context;
            unset($requestSnapshot['callback_url']);
            if (!self::updateAttempt($attemptId, [
                'status' => 'submitting',
                'request_snapshot' => self::json(self::redact($requestSnapshot, self::interfaceSecrets($interface))),
            ], $lockToken, ['queued'])) return;
            self::updateTask((string)$attempt['task_kind'], intval($task['id']), ['status' => 'submitting', 'phase' => 'submitting', 'progress' => 1, 'result_summary' => '正在提交 AI 任务。'], ['queued']);
            $result = $adapter->submit($context);
        } elseif ((string)$attempt['status'] === 'persisting') {
            $stored = self::decode($attempt['normalized_result'] ?? '');
            $result = is_array($stored['provider'] ?? null) ? $stored['provider'] : $stored;
            if (($result['status'] ?? '') !== 'succeeded') {
                self::finishFailed($attempt, $task, 'result_snapshot_invalid', '待持久化结果快照无效', false, $lockToken);
                return;
            }
        } else {
            $events = Db::name('ed_ai_callback_event')->where('attempt_id', $attemptId)->where('status', 'received')->select()->toArray();
            $extra = self::decode($interface['extra_config'] ?? '');
            $queryUrl = (string)($extra['query_api_url'] ?? '');
            $directPush = $events && $queryUrl === '' && ($extra['callback_strategy'] ?? '') === 'signed_full' && trim((string)($extra['callback_secret'] ?? '')) !== '';
            if ($directPush) {
                $stored = self::decode($attempt['normalized_result'] ?? '');
                $result = is_array($stored['callback_provider'] ?? null)
                    ? $stored['callback_provider']
                    : $adapter->parseCallback(self::decode($events[0]['payload'] ?? ''), [], self::callbackContext($attempt, $task));
            } else {
                $result = $adapter->query((string)$attempt['external_task_id'], self::context($task, $model, $attempt, [], $interface));
            }
            if ($events) Db::name('ed_ai_callback_event')->where('attempt_id', $attemptId)->where('status', 'received')->update(['status' => 'processed', 'update_time' => time()]);
        }
        self::handleResult($attempt, $task, $interface, $result, $lockToken);
    }

    /**
     * 详情长图必须逐段调用供应商：每次请求固定 n=1，成功后再推进下一段，
     * 最终把有序的 N 张图片交给持久化服务统一拼接。
     */
    private static function processDetailSegments(
        array $attempt,
        array $task,
        object $adapter,
        array $model,
        array $interface,
        string $lockToken
    ): void
    {
        $snapshot = self::decode($task['execution_snapshot'] ?? '');
        $policy = is_array($snapshot['provider_policy'] ?? null) ? $snapshot['provider_policy'] : [];
        if (!array_key_exists('orchestration_concurrency', $policy)
            || !TaskBillingService::hasGenerationUnitBilling(intval($task['id'] ?? 0))) {
            self::processDetailSegmentsLegacy($attempt, $task, $adapter, $model, $interface, $lockToken);
            return;
        }

        $attemptId = intval($attempt['id']);
        $taskId = intval($task['id']);
        $segments = DetailPageImageService::assertSegments([
            'material_type' => 'detail_page',
            'detail_segments' => $task['detail_segments'] ?? [],
        ]);
        $expected = count($segments);
        $concurrency = max(1, min(10, intval($policy['orchestration_concurrency'] ?? 10)));
        $maxRetries = max(0, min(3, intval($policy['orchestration_max_retries'] ?? 3)));
        $stored = self::decode($attempt['normalized_result'] ?? '');
        $state = is_array($stored['detail_parallel_orchestration'] ?? null)
            ? $stored['detail_parallel_orchestration']
            : [];
        if (($state['segments'] ?? []) !== $segments || intval($state['version'] ?? 0) !== 2) {
            $units = [];
            foreach ($segments as $index => $code) {
                $units[$index] = [
                    'index' => $index,
                    'code' => (string)$code,
                    'status' => 'pending',
                    'model_code' => (string)($model['code'] ?? ''),
                    'interface_code' => (string)($attempt['interface_code'] ?? ''),
                    'fallback_used' => false,
                    'external_task_id' => '',
                    'submission_key' => '',
                    'submit_count' => 0,
                    'retry_count' => 0,
                    'poll_count' => 0,
                    'next_action_time' => time(),
                    'result_id' => 0,
                    'file_url' => '',
                    'error_code' => '',
                    'error_message' => '',
                ];
            }
            $state = [
                'version' => 2,
                'segments' => $segments,
                'concurrency' => $concurrency,
                'max_retries' => $maxRetries,
                'units' => $units,
                'external_task_ids' => [],
            ];
        }
        $units = is_array($state['units'] ?? null) ? $state['units'] : [];

        try {
            $persisted = ResultPersistenceService::persistedDetailSegments(
                $task,
                (string)($attempt['public_id'] ?? '')
            );
            foreach ($persisted as $index => $saved) {
                if (!isset($units[$index])) continue;
                TaskBillingService::settleGenerationUnit($taskId, intval($index), intval($saved['id'] ?? 0));
                $units[$index]['status'] = 'succeeded';
                $units[$index]['result_id'] = intval($saved['id'] ?? 0);
                $units[$index]['file_url'] = (string)($saved['file_url'] ?? '');
                $units[$index]['external_task_id'] = '';
                $units[$index]['next_action_time'] = 0;
                $units[$index]['error_code'] = '';
                $units[$index]['error_message'] = '';
            }
        } catch (\Throwable $e) {
            self::deferParallelImageBilling($attempt, $task, 'detail_parallel_orchestration', $state, $units, $e, $lockToken);
            return;
        }

        if (time() > intval($attempt['deadline_time'] ?? 0)
            && self::parallelUnitCount($units, 'succeeded') < $expected) {
            foreach ($units as &$unit) {
                if ((string)($unit['status'] ?? '') === 'succeeded') continue;
                $unit['status'] = 'failed';
                $unit['external_task_id'] = '';
                $unit['next_action_time'] = 0;
                $unit['error_code'] = 'task_timeout';
                $unit['error_message'] = '详情分段超过执行时限';
            }
            unset($unit);
            $state['units'] = $units;
            $state['external_task_ids'] = [];
            if (!self::updateAttempt($attemptId, [
                'normalized_result' => self::json(['detail_parallel_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::finishFailed($attempt, $task, 'task_timeout', '详情长图超过执行时限，成功分段已保留', false, $lockToken);
            return;
        }

        // Worker 若在供应商已受理、任务号尚未落库之间退出，只隔离该分段；
        // 不能自动重提，否则会产生不可追踪的重复图片和供应商成本。
        foreach ($units as $index => &$unit) {
            if ((string)($unit['status'] ?? '') === 'submitting'
                && trim((string)($unit['external_task_id'] ?? '')) === '') {
                $unit['status'] = 'failed';
                $unit['error_code'] = 'detail_segment_submission_ambiguous';
                $unit['error_message'] = '供应商受理结果未知，已停止自动重提该分段';
                $unit['next_action_time'] = 0;
            }
        }
        unset($unit);

        $targets = [];
        $target = static function (string $modelCode) use (
            &$targets,
            $attempt,
            $task,
            $model,
            $interface,
            $adapter
        ): array {
            if (isset($targets[$modelCode])) return $targets[$modelCode];
            if ($modelCode === (string)($model['code'] ?? '')) {
                return $targets[$modelCode] = [$model, $interface, $adapter];
            }
            $targetModel = self::model(intval($attempt['tenant_id']), $modelCode);
            $targetInterface = self::interface(
                intval($attempt['tenant_id']),
                (string)($targetModel['interface_code'] ?? ''),
                true
            );
            AiInterfaceResourceService::assertConfigured($targetInterface, intval($attempt['tenant_id']));
            AiInterfaceResourceService::assertModelCompatible($targetInterface, $targetModel);
            ProviderParameterGuard::sanitizeForExecution(
                self::decode($task['request_payload'] ?? ''),
                self::decode($task['execution_snapshot'] ?? ''),
                $targetModel,
                $targetInterface
            );
            return $targets[$modelCode] = [
                $targetModel,
                $targetInterface,
                ProviderAdapterFactory::make($targetInterface),
            ];
        };

        $queryBatches = [];
        foreach ($units as $index => &$unit) {
            if ((string)($unit['status'] ?? '') !== 'processing'
                || trim((string)($unit['external_task_id'] ?? '')) === ''
                || intval($unit['next_action_time'] ?? 0) > time()) continue;
            try {
                [$unitModel, $unitInterface, $unitAdapter] = $target((string)($unit['model_code'] ?? $model['code']));
                $unit['interface_code'] = (string)($unitModel['interface_code'] ?? $unitInterface['code'] ?? '');
                $context = self::context($task, $unitModel, $attempt, [
                    'code' => (string)$segments[$index],
                    'index' => $index + 1,
                    'total' => $expected,
                ], $unitInterface);
                $group = (string)($unit['model_code'] ?? $model['code']);
                if (!isset($queryBatches[$group])) {
                    $queryBatches[$group] = [
                        'adapter' => $unitAdapter,
                        'interface' => $unitInterface,
                        'queries' => [],
                    ];
                }
                $queryBatches[$group]['queries'][$index] = [
                    'external_task_id' => (string)$unit['external_task_id'],
                    'context' => $context,
                ];
            } catch (\Throwable $e) {
                self::scheduleDetailUnitFailure($task, $unit, 'detail_segment_query_failed', $e->getMessage(), true, $maxRetries);
            }
        }
        unset($unit);
        foreach ($queryBatches as $batch) {
            $batchAdapter = $batch['adapter'];
            $queries = $batch['queries'];
            $results = method_exists($batchAdapter, 'queryBatch')
                ? $batchAdapter->queryBatch($queries)
                : array_map(
                    static fn(array $query): array => $batchAdapter->query($query['external_task_id'], $query['context']),
                    $queries
                );
            if (!self::renewAttemptLease($attemptId, $lockToken)) return;
            foreach ($queries as $index => $_query) {
                $unit = &$units[$index];
                $result = is_array($results[$index] ?? null)
                    ? $results[$index]
                    : ['status' => 'failed', 'error' => [
                        'code' => 'detail_parallel_query_missing',
                        'message' => '并发查询未返回当前分段状态',
                        'retryable' => true,
                    ]];
                try {
                    self::applyDetailUnitResult(
                        $attempt,
                        $task,
                        $batch['interface'],
                        $result,
                        $unit,
                        $segments,
                        $maxRetries,
                        $lockToken
                    );
                } catch (\Throwable $e) {
                    self::scheduleDetailUnitFailure($task, $unit, 'detail_segment_query_failed', $e->getMessage(), true, $maxRetries);
                }
                unset($unit);
            }
        }

        $availableSlots = max(0, $concurrency - self::parallelActiveUnitCount($units));
        $submissionBatches = [];
        $requestSnapshot = [];
        while ($availableSlots > 0) {
            $index = self::nextParallelUnitIndex($units, time());
            if ($index < 0) break;
            $unit = &$units[$index];
            try {
                TaskBillingService::reserveGenerationUnit($taskId, $index, (string)($unit['model_code'] ?? $model['code']));
                [$unitModel, $unitInterface, $unitAdapter] = $target((string)($unit['model_code'] ?? $model['code']));
                $unit['interface_code'] = (string)($unitModel['interface_code'] ?? $unitInterface['code'] ?? '');
                $context = self::context($task, $unitModel, $attempt, [
                    'code' => (string)$segments[$index],
                    'index' => $index + 1,
                    'total' => $expected,
                ], $unitInterface);
                $unit['submit_count'] = intval($unit['submit_count'] ?? 0) + 1;
                $unit['submission_key'] = hash(
                    'sha256',
                    (string)($attempt['public_id'] ?? $attemptId) . '|detail|' . $index . '|' . $unit['submit_count']
                );
                $context['idempotency_key'] = (string)$unit['submission_key'];
                $unit['status'] = 'submitting';
                $unit['external_task_id'] = '';
                $unit['next_action_time'] = 0;
                $unit['error_code'] = '';
                $unit['error_message'] = '';
                $group = (string)($unit['model_code'] ?? $model['code']);
                if (!isset($submissionBatches[$group])) {
                    $submissionBatches[$group] = [
                        'adapter' => $unitAdapter,
                        'interface' => $unitInterface,
                        'contexts' => [],
                    ];
                }
                $submissionBatches[$group]['contexts'][$index] = $context;
                if (!$requestSnapshot) {
                    $requestSnapshot = $context;
                    unset($requestSnapshot['callback_url']);
                }
                $availableSlots--;
            } catch (\Throwable $e) {
                $unit['status'] = 'failed';
                $unit['external_task_id'] = '';
                $unit['next_action_time'] = 0;
                $unit['error_code'] = 'image_unit_billing_reservation_failed';
                $unit['error_message'] = self::safeFailureMessage($e->getMessage(), '当前图片计费预占失败');
            }
            unset($unit);
        }
        if ($submissionBatches) {
            $state['units'] = $units;
            $state['submitting_indexes'] = array_values(array_map(
                'intval',
                self::flattenLists(array_map(
                    static fn(array $batch): array => array_keys($batch['contexts']),
                    $submissionBatches
                ))
            ));
            $firstInterface = (array)reset($submissionBatches)['interface'];
            if (!self::updateAttempt($attemptId, [
                'status' => 'submitting',
                'external_task_id' => '',
                'request_snapshot' => self::json([
                    'parallel_count' => count($state['submitting_indexes']),
                    'batch_indexes' => $state['submitting_indexes'],
                    'sample' => self::redact($requestSnapshot, self::interfaceSecrets($firstInterface)),
                ]),
                'normalized_result' => self::json(['detail_parallel_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            foreach ($submissionBatches as $batch) {
                $batchAdapter = $batch['adapter'];
                $contexts = $batch['contexts'];
                $results = method_exists($batchAdapter, 'submitBatch')
                    ? $batchAdapter->submitBatch($contexts)
                    : array_map(static fn(array $context): array => $batchAdapter->submit($context), $contexts);
                if (!self::renewAttemptLease($attemptId, $lockToken)) return;
                foreach ($contexts as $index => $_context) {
                    $acceptedId = trim((string)($results[$index]['external_task_id'] ?? ''));
                    if ($acceptedId === '') continue;
                    $units[$index]['status'] = 'processing';
                    $units[$index]['external_task_id'] = $acceptedId;
                    $history = (array)($units[$index]['external_task_history'] ?? []);
                    if (!in_array($acceptedId, $history, true)) $history[] = $acceptedId;
                    $units[$index]['external_task_history'] = $history;
                }
                $state['units'] = $units;
                $state['external_task_ids'] = self::parallelExternalTaskIds($units);
                if (!self::updateAttempt($attemptId, [
                    'status' => 'processing',
                    'external_task_id' => self::parallelPrimaryExternalTaskId($units),
                    'normalized_result' => self::json(['detail_parallel_orchestration' => $state]),
                ], $lockToken, self::ACTIVE)) return;
                foreach ($contexts as $index => $_context) {
                    $unit = &$units[$index];
                    $result = is_array($results[$index] ?? null)
                        ? $results[$index]
                        : ['status' => 'failed', 'error' => [
                            'code' => 'detail_parallel_response_missing',
                            'message' => '并发提交未返回当前分段结果',
                            'retryable' => true,
                        ]];
                    try {
                        self::applyDetailUnitResult(
                            $attempt,
                            $task,
                            $batch['interface'],
                            $result,
                            $unit,
                            $segments,
                            $maxRetries,
                            $lockToken
                        );
                    } catch (\Throwable $e) {
                        self::scheduleDetailUnitFailure($task, $unit, 'detail_segment_submit_failed', $e->getMessage(), true, $maxRetries);
                    }
                    unset($unit);
                }
            }
            $state['submitting_indexes'] = [];
        }

        $state['units'] = $units;
        $state['external_task_ids'] = self::parallelExternalTaskIds($units);
        $succeeded = self::parallelUnitCount($units, 'succeeded');
        $failed = self::parallelUnitCount($units, 'failed');
        if ($succeeded === $expected) {
            self::handleResult($attempt, $task, [], [
                'status' => 'succeeded',
                'progress' => 100,
                'outputs' => [],
                'raw' => ['segment_requests' => array_sum(array_map(
                    static fn(array $unit): int => intval($unit['submit_count'] ?? 0),
                    $units
                ))],
            ], $lockToken);
            return;
        }
        if ($failed > 0 && !self::parallelHasPendingWork($units)) {
            if (!self::updateAttempt($attemptId, [
                'normalized_result' => self::json(['detail_parallel_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::finishFailed(
                $attempt,
                $task,
                'detail_segments_partial_failed',
                '详情长图已完成 ' . $succeeded . '/' . $expected . ' 个分段；其余分段自动重试后仍失败，成功图片已保留',
                false,
                $lockToken
            );
            return;
        }

        $active = self::parallelActiveUnitCount($units);
        $retryWait = self::parallelUnitCount($units, 'retry_wait');
        $nextAction = self::parallelNextActionTime($units, $concurrency);
        $progress = intval(floor($succeeded / $expected * 90));
        if (!self::updateAttempt($attemptId, [
            'status' => 'processing',
            'external_task_id' => self::parallelPrimaryExternalTaskId($units),
            'progress' => $progress,
            'poll_count' => 0,
            'next_action_time' => $nextAction,
            'error_code' => '',
            'error_message' => '',
            'normalized_result' => self::json(['detail_parallel_orchestration' => $state]),
        ], $lockToken, self::ACTIVE)) return;
        self::updateTask('generation', $taskId, [
            'status' => 'processing',
            'phase' => 'segment_parallel_processing',
            'progress' => $progress,
            'result_summary' => '已完成 ' . $succeeded . '/' . $expected . ' 个详情分段；并行生成中 ' . $active . ' 个'
                . ($retryWait > 0 ? '，等待重试 ' . $retryWait . ' 个' : '') . '。',
        ], self::ACTIVE);
    }

    private static function applyDetailUnitResult(
        array $attempt,
        array $task,
        array $interface,
        array $result,
        array &$unit,
        array $segments,
        int $maxRetries,
        string $lockToken
    ): void {
        $attemptId = intval($attempt['id'] ?? 0);
        $index = intval($unit['index'] ?? -1);
        if ($index < 0 || !isset($segments[$index])) {
            throw new RuntimeException('详情分段并发状态序号无效');
        }
        $result = self::sanitizeProviderResult($result, self::interfaceSecrets($interface), false);
        $status = strtolower(trim((string)($result['status'] ?? 'failed')));
        $externalId = trim((string)($result['external_task_id'] ?? $unit['external_task_id'] ?? ''));
        if ($externalId !== '') {
            $unit['external_task_id'] = $externalId;
            $history = array_values(array_unique(array_filter(array_map(
                static fn($value): string => trim((string)$value),
                (array)($unit['external_task_history'] ?? [])
            ))));
            if (!in_array($externalId, $history, true)) $history[] = $externalId;
            $unit['external_task_history'] = $history;
        }

        if ($status === 'succeeded') {
            $images = array_values(array_filter((array)($result['outputs'] ?? []), static function ($output): bool {
                return is_array($output) && (string)($output['type'] ?? '') === 'image';
            }));
            if (!$images) {
                self::scheduleDetailUnitFailure(
                    $task,
                    $unit,
                    'detail_segment_output_missing',
                    '供应商成功响应未返回可保存图片',
                    true,
                    $maxRetries
                );
                return;
            }
            $persist = static fn(): array => ResultPersistenceService::persistDetailSegment(
                $task,
                $images[0],
                (string)($attempt['public_id'] ?? ''),
                $index,
                (string)$segments[$index],
                static fn(): bool => self::renewAttemptLease($attemptId, $lockToken)
            );
            $saved = StorageCleanupService::withTenantResultMutationLock(
                intval($task['tenant_id'] ?? 0),
                $persist,
                5
            );
            $savedId = intval($saved['id'] ?? 0);
            $savedUrl = trim((string)($saved['file_url'] ?? ''));
            if ($savedId <= 0 || $savedUrl === '') {
                throw new RuntimeException('详情分段未形成有效的持久化记录');
            }
            TaskBillingService::settleGenerationUnit(intval($task['id'] ?? 0), $index, $savedId);
            $unit['status'] = 'succeeded';
            $unit['result_id'] = $savedId;
            $unit['file_url'] = $savedUrl;
            $unit['external_task_id'] = '';
            $unit['next_action_time'] = 0;
            $unit['poll_count'] = 0;
            $unit['error_code'] = '';
            $unit['error_message'] = '';
            return;
        }

        if (in_array($status, ['queued', 'submitting', 'processing'], true)) {
            if ($externalId === '') {
                self::scheduleDetailUnitFailure(
                    $task,
                    $unit,
                    'detail_segment_task_id_missing',
                    '异步任务未返回供应商任务编号',
                    true,
                    $maxRetries
                );
                return;
            }
            $poll = intval($unit['poll_count'] ?? 0) + 1;
            $unit['status'] = 'processing';
            $unit['poll_count'] = $poll;
            $unit['next_action_time'] = time() + self::POLL_DELAYS[min($poll - 1, count(self::POLL_DELAYS) - 1)];
            return;
        }

        $error = is_array($result['error'] ?? null) ? $result['error'] : [];
        self::scheduleDetailUnitFailure(
            $task,
            $unit,
            (string)($error['code'] ?? 'detail_segment_failed'),
            (string)($error['message'] ?? '供应商任务失败'),
            true,
            $maxRetries
        );
    }

    private static function scheduleDetailUnitFailure(
        array $task,
        array &$unit,
        string $code,
        string $message,
        bool $retryable,
        int $maxRetries
    ): void {
        $unit['error_code'] = self::safeFailureCode($code);
        $unit['error_message'] = self::safeFailureMessage($message, '图片生成失败');
        $unit['external_task_id'] = '';
        $unit['poll_count'] = 0;
        $retryCount = max(0, intval($unit['retry_count'] ?? 0));
        if ($retryable && $retryCount < $maxRetries) {
            $retryCount++;
            $unit['retry_count'] = $retryCount;
            $unit['status'] = 'retry_wait';
            $unit['next_action_time'] = time() + self::IMAGE_UNIT_RETRY_DELAYS[
                min($retryCount - 1, count(self::IMAGE_UNIT_RETRY_DELAYS) - 1)
            ];
            return;
        }

        $fallback = trim((string)($task['fallback_model_code'] ?? ''));
        $currentModel = trim((string)($unit['model_code'] ?? ''));
        if (empty($unit['fallback_used']) && $fallback !== '' && $fallback !== $currentModel) {
            $unit['fallback_used'] = true;
            $unit['model_code'] = $fallback;
            $unit['retry_count'] = 0;
            $unit['status'] = 'retry_wait';
            $unit['next_action_time'] = time() + self::IMAGE_UNIT_RETRY_DELAYS[0];
            return;
        }

        $unit['status'] = 'failed';
        $unit['next_action_time'] = 0;
    }

    private static function parallelActiveUnitCount(array $units): int
    {
        return count(array_filter($units, static fn($unit): bool => is_array($unit)
            && in_array((string)($unit['status'] ?? ''), ['submitting', 'processing'], true)));
    }

    /**
     * Flatten list-like values without argument unpacking. The outer batch map is
     * keyed by model code, so `array_merge(...$map)` is interpreted as named
     * arguments on PHP 8 and fails before any supplier request is made.
     */
    private static function flattenLists(array $lists): array
    {
        $flattened = [];
        foreach ($lists as $list) {
            foreach ((array)$list as $value) {
                $flattened[] = $value;
            }
        }
        return $flattened;
    }

    private static function nextParallelUnitIndex(array $units, int $now): int
    {
        foreach ($units as $index => $unit) {
            if (!is_array($unit)) continue;
            $status = (string)($unit['status'] ?? '');
            if ($status === 'pending'
                || ($status === 'retry_wait' && intval($unit['next_action_time'] ?? 0) <= $now)) {
                return intval($index);
            }
        }
        return -1;
    }

    private static function parallelExternalTaskIds(array $units): array
    {
        $ids = [];
        foreach ($units as $unit) {
            if (!is_array($unit)) continue;
            $id = trim((string)($unit['external_task_id'] ?? ''));
            if ($id !== '' && in_array((string)($unit['status'] ?? ''), ['submitting', 'processing'], true)) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    private static function parallelUnitCount(array $units, string $status): int
    {
        return count(array_filter($units, static fn($unit): bool => is_array($unit)
            && (string)($unit['status'] ?? '') === $status));
    }

    private static function parallelHasPendingWork(array $units): bool
    {
        foreach ($units as $unit) {
            if (is_array($unit)
                && in_array((string)($unit['status'] ?? ''), ['pending', 'retry_wait', 'submitting', 'processing'], true)) {
                return true;
            }
        }
        return false;
    }

    private static function parallelNextActionTime(array $units, int $concurrency = 10): int
    {
        $times = [];
        $hasSubmissionSlot = self::parallelActiveUnitCount($units) < max(1, $concurrency);
        foreach ($units as $unit) {
            if (!is_array($unit)) continue;
            $status = (string)($unit['status'] ?? '');
            if ($status === 'pending' && $hasSubmissionSlot) {
                $times[] = time();
            } elseif (in_array($status, ['retry_wait', 'processing'], true)) {
                $due = max(time(), intval($unit['next_action_time'] ?? 0));
                if ($status === 'processing' || $hasSubmissionSlot || $due > time()) $times[] = $due;
            }
        }
        return $times ? min($times) : time() + 5;
    }

    private static function parallelPrimaryExternalTaskId(array $units): string
    {
        $ids = self::parallelExternalTaskIds($units);
        return (string)($ids[0] ?? '');
    }

    private static function deferParallelImageBilling(
        array $attempt,
        array $task,
        string $stateKey,
        array $state,
        array $units,
        \Throwable $error,
        string $lockToken
    ): void {
        $state['units'] = $units;
        $state['external_task_ids'] = self::parallelExternalTaskIds($units);
        $message = self::safeFailureMessage($error->getMessage(), '逐张计费结算暂时失败');
        $current = Db::name('ed_ai_execution_attempt')
            ->where('id', intval($attempt['id'] ?? 0))
            ->where('lock_token', $lockToken)
            ->find();
        if (!$current || !in_array((string)($current['status'] ?? ''), self::ACTIVE, true)) return;
        $retryCount = intval($current['persist_retry_count'] ?? 0) + 1;
        if ($retryCount >= 12 || time() > intval($current['deadline_time'] ?? 0)) {
            self::finishImageBatchBillingManualReview($current, $task, $message, $lockToken);
            return;
        }
        if (!self::updateAttempt(intval($attempt['id'] ?? 0), [
            'status' => 'processing',
            'external_task_id' => self::parallelPrimaryExternalTaskId($units),
            'next_action_time' => time() + 5,
            'persist_retry_count' => $retryCount,
            'error_code' => 'image_unit_billing_pending',
            'error_message' => $message,
            'normalized_result' => self::json([$stateKey => $state]),
        ], $lockToken, self::ACTIVE)) return;
        self::updateTask('generation', intval($task['id'] ?? 0), [
            'status' => 'processing',
            'phase' => 'image_unit_billing_pending',
            'result_summary' => '图片已保存，正在补偿逐张计费结算。',
            'fail_reason' => $message,
        ], self::ACTIVE);
    }

    private static function processDetailSegmentsLegacy(
        array $attempt,
        array $task,
        object $adapter,
        array $model,
        array $interface,
        string $lockToken
    ): void
    {
        $attemptId = intval($attempt['id']);
        $segments = DetailPageImageService::assertSegments([
            'material_type' => 'detail_page',
            'detail_segments' => $task['detail_segments'] ?? [],
        ]);
        $stored = self::decode($attempt['normalized_result'] ?? '');
        $state = is_array($stored['detail_orchestration'] ?? null) ? $stored['detail_orchestration'] : [];
        if (($state['segments'] ?? []) !== $segments) {
            $state = ['segments' => $segments, 'outputs' => [], 'next_index' => 0, 'current_external_task_id' => ''];
        }
        $outputs = array_values(array_filter((array)($state['outputs'] ?? []), static fn($item) => is_array($item)));
        $index = max(count($outputs), intval($state['next_index'] ?? 0));
        if ($index >= count($segments)) {
            self::handleResult($attempt, $task, [], [
                'status' => 'succeeded',
                'progress' => 100,
                'outputs' => array_slice($outputs, 0, count($segments)),
                'raw' => ['segment_requests' => count($segments)],
            ], $lockToken);
            return;
        }

        $segmentCode = (string)$segments[$index];
        $context = self::context($task, $model, $attempt, [
            'code' => $segmentCode,
            'index' => $index + 1,
            'total' => count($segments),
        ], $interface);
        $externalId = trim((string)($state['current_external_task_id'] ?? $attempt['external_task_id'] ?? ''));
        if (in_array((string)$attempt['status'], ['processing', 'submitting'], true) && $externalId !== '') {
            $result = $adapter->query($externalId, $context);
        } else {
            $requestSnapshot = $context;
            unset($requestSnapshot['callback_url']);
            if (!self::updateAttempt($attemptId, [
                'status' => 'submitting',
                'request_snapshot' => self::json(self::redact($requestSnapshot, self::interfaceSecrets($interface))),
            ], $lockToken, self::ACTIVE)) return;
            self::updateTask('generation', intval($task['id']), [
                'status' => 'submitting',
                'phase' => 'segment_submitting',
                'progress' => intval(floor($index / count($segments) * 90)),
                'result_summary' => '正在生成详情分段 ' . ($index + 1) . '/' . count($segments) . '：' . DetailPageImageService::segmentName($segmentCode) . '。',
            ], self::ACTIVE);
            $result = $adapter->submit($context);
        }

        $status = (string)($result['status'] ?? 'failed');
        $externalId = trim((string)($result['external_task_id'] ?? $externalId));
        if (!self::renewAttemptLease($attemptId, $lockToken)) return;
        if (!self::updateAttempt($attemptId, [
            'external_task_id' => $externalId,
            'response_snapshot' => self::json(self::redact(
                is_array($result['raw'] ?? null) ? $result['raw'] : [],
                self::interfaceSecrets($interface)
            )),
        ], $lockToken, self::ACTIVE)) return;

        if ($status === 'succeeded') {
            $images = array_values(array_filter((array)($result['outputs'] ?? []), static function ($output) {
                return is_array($output) && (string)($output['type'] ?? '') === 'image';
            }));
            if (!$images) {
                self::finishFailed($attempt, $task, 'detail_segment_output_missing', '第 ' . ($index + 1) . ' 个详情段落未返回可保存图片', false, $lockToken);
                return;
            }
            $output = $images[0];
            $output['segment_code'] = $segmentCode;
            $output['segment_index'] = $index + 1;
            $outputs[] = $output;
            $state = [
                'segments' => $segments,
                'outputs' => $outputs,
                'next_index' => $index + 1,
                'current_external_task_id' => '',
            ];
            if (count($outputs) >= count($segments)) {
                self::handleResult($attempt, $task, [], [
                    'status' => 'succeeded',
                    'progress' => 100,
                    'outputs' => $outputs,
                    'raw' => ['segment_requests' => count($segments)],
                ], $lockToken);
                return;
            }
            $progress = intval(floor(count($outputs) / count($segments) * 90));
            if (!self::updateAttempt($attemptId, [
                'status' => 'submitting',
                'external_task_id' => '',
                'progress' => $progress,
                'retry_count' => 0,
                'poll_count' => 0,
                'next_action_time' => time(),
                'normalized_result' => self::json(['detail_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::updateTask('generation', intval($task['id']), [
                'status' => 'processing',
                'phase' => 'segment_processing',
                'progress' => $progress,
                'result_summary' => '已完成 ' . count($outputs) . '/' . count($segments) . ' 个详情分段，继续生成下一段。',
            ], self::ACTIVE);
            return;
        }

        if (in_array($status, ['queued', 'processing', 'submitting'], true)) {
            if ($externalId === '') {
                self::finishFailed($attempt, $task, 'detail_segment_task_id_missing', '详情分段异步任务未返回任务编号', false, $lockToken);
                return;
            }
            $state['current_external_task_id'] = $externalId;
            $poll = intval($attempt['poll_count'] ?? 0) + 1;
            $delay = self::POLL_DELAYS[min($poll - 1, count(self::POLL_DELAYS) - 1)];
            $progress = intval(floor($index / count($segments) * 90));
            if (!self::updateAttempt($attemptId, [
                'status' => 'processing',
                'poll_count' => $poll,
                'progress' => $progress,
                'next_action_time' => time() + $delay,
                'normalized_result' => self::json(['detail_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::updateTask('generation', intval($task['id']), [
                'status' => 'processing',
                'phase' => 'segment_processing',
                'progress' => $progress,
                'result_summary' => '正在生成详情分段 ' . ($index + 1) . '/' . count($segments) . '：' . DetailPageImageService::segmentName($segmentCode) . '。',
            ], self::ACTIVE);
            return;
        }

        if (!self::updateAttempt($attemptId, ['normalized_result' => self::json(['detail_orchestration' => $state])], $lockToken, self::ACTIVE)) return;
        $error = is_array($result['error'] ?? null) ? $result['error'] : [];
        $failureAttempt = array_merge($attempt, ['external_task_id' => $externalId]);
        self::finishFailed(
            $failureAttempt,
            $task,
            (string)($error['code'] ?? 'detail_segment_failed'),
            '详情分段 ' . ($index + 1) . '/' . count($segments) . ' 生成失败：' . (string)($error['message'] ?? '供应商任务失败'),
            !empty($error['retryable']),
            $lockToken
        );
    }

    private static function processImageBatch(
        array $attempt,
        array $task,
        object $adapter,
        array $model,
        array $interface,
        string $lockToken
    ): void
    {
        $snapshot = self::decode($task['execution_snapshot'] ?? '');
        $policy = is_array($snapshot['provider_policy'] ?? null) ? $snapshot['provider_policy'] : [];
        if (!array_key_exists('orchestration_concurrency', $policy)) {
            self::processImageBatchLegacy($attempt, $task, $adapter, $model, $interface, $lockToken);
            return;
        }
        self::processImageBatchParallel($attempt, $task, $adapter, $model, $interface, $lockToken);
    }

    /** 单图供应商协议的业务多图任务：最多 10 个子请求同时在途。 */
    private static function processImageBatchParallel(
        array $attempt,
        array $task,
        object $adapter,
        array $model,
        array $interface,
        string $lockToken
    ): void {
        $attemptId = intval($attempt['id'] ?? 0);
        $taskId = intval($task['id'] ?? 0);
        $expected = max(2, min(10, intval($task['generate_count'] ?? 1)));
        $snapshot = self::decode($task['execution_snapshot'] ?? '');
        $policy = is_array($snapshot['provider_policy'] ?? null) ? $snapshot['provider_policy'] : [];
        $concurrency = max(1, min(10, intval($policy['orchestration_concurrency'] ?? 10)));
        $maxRetries = max(0, min(3, intval($policy['orchestration_max_retries'] ?? 3)));
        $stored = self::decode($attempt['normalized_result'] ?? '');
        $state = is_array($stored['image_batch_parallel_orchestration'] ?? null)
            ? $stored['image_batch_parallel_orchestration']
            : [];
        if (intval($state['version'] ?? 0) !== 2 || intval($state['expected_count'] ?? 0) !== $expected) {
            $units = [];
            for ($index = 0; $index < $expected; $index++) {
                $units[$index] = [
                    'index' => $index,
                    'status' => 'pending',
                    'model_code' => (string)($model['code'] ?? ''),
                    'interface_code' => (string)($attempt['interface_code'] ?? ''),
                    'fallback_used' => false,
                    'external_task_id' => '',
                    'external_task_history' => [],
                    'submission_key' => '',
                    'submit_count' => 0,
                    'retry_count' => 0,
                    'poll_count' => 0,
                    'next_action_time' => time(),
                    'result_id' => 0,
                    'file_url' => '',
                    'content_hash' => '',
                    'error_code' => '',
                    'error_message' => '',
                ];
            }
            $state = [
                'version' => 2,
                'expected_count' => $expected,
                'concurrency' => $concurrency,
                'max_retries' => $maxRetries,
                'units' => $units,
                'external_task_ids' => [],
            ];
        }
        $units = is_array($state['units'] ?? null) ? $state['units'] : [];

        try {
            $persisted = ResultPersistenceService::persistedBatchImages(
                $task,
                (string)($attempt['public_id'] ?? '')
            );
            foreach ($persisted as $saved) {
                $index = intval($saved['batch_index'] ?? -1);
                if ($index < 0 || $index >= $expected || !isset($units[$index])) {
                    throw new RuntimeException('多图结果批次序号无效');
                }
                $savedId = intval($saved['id'] ?? 0);
                $savedUrl = trim((string)($saved['file_url'] ?? ''));
                if ($savedId <= 0 || $savedUrl === '') throw new RuntimeException('多图持久化结果无效');
                TaskBillingService::settleGenerationUnit($taskId, $index, $savedId);
                $units[$index]['status'] = 'succeeded';
                $units[$index]['result_id'] = $savedId;
                $units[$index]['file_url'] = $savedUrl;
                $units[$index]['content_hash'] = (string)($saved['content_hash'] ?? '');
                $units[$index]['external_task_id'] = '';
                $units[$index]['next_action_time'] = 0;
                $units[$index]['error_code'] = '';
                $units[$index]['error_message'] = '';
            }
        } catch (\Throwable $e) {
            self::deferParallelImageBilling(
                $attempt,
                $task,
                'image_batch_parallel_orchestration',
                $state,
                $units,
                $e,
                $lockToken
            );
            return;
        }

        if (time() > intval($attempt['deadline_time'] ?? 0)
            && self::parallelUnitCount($units, 'succeeded') < $expected) {
            foreach ($units as &$unit) {
                if ((string)($unit['status'] ?? '') === 'succeeded') continue;
                $unit['status'] = 'failed';
                $unit['external_task_id'] = '';
                $unit['next_action_time'] = 0;
                $unit['error_code'] = 'task_timeout';
                $unit['error_message'] = '图片生成超过执行时限';
            }
            unset($unit);
            $state['units'] = $units;
            $state['external_task_ids'] = [];
            if (!self::updateAttempt($attemptId, [
                'normalized_result' => self::json(['image_batch_parallel_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::finishFailed($attempt, $task, 'task_timeout', '多图任务超过执行时限，成功图片已保留', false, $lockToken);
            return;
        }

        foreach ($units as &$unit) {
            if ((string)($unit['status'] ?? '') === 'submitting'
                && trim((string)($unit['external_task_id'] ?? '')) === '') {
                $unit['status'] = 'failed';
                $unit['error_code'] = 'image_batch_submission_ambiguous';
                $unit['error_message'] = '供应商受理结果未知，已停止自动重提该图片';
                $unit['next_action_time'] = 0;
            }
        }
        unset($unit);

        $targets = [];
        $target = static function (string $modelCode) use (
            &$targets,
            $attempt,
            $task,
            $model,
            $interface,
            $adapter
        ): array {
            if (isset($targets[$modelCode])) return $targets[$modelCode];
            if ($modelCode === (string)($model['code'] ?? '')) {
                return $targets[$modelCode] = [$model, $interface, $adapter];
            }
            $targetModel = self::model(intval($attempt['tenant_id'] ?? 0), $modelCode);
            $targetInterface = self::interface(
                intval($attempt['tenant_id'] ?? 0),
                (string)($targetModel['interface_code'] ?? ''),
                true
            );
            AiInterfaceResourceService::assertConfigured($targetInterface, intval($attempt['tenant_id'] ?? 0));
            AiInterfaceResourceService::assertModelCompatible($targetInterface, $targetModel);
            ProviderParameterGuard::sanitizeForExecution(
                self::decode($task['request_payload'] ?? ''),
                self::decode($task['execution_snapshot'] ?? ''),
                $targetModel,
                $targetInterface
            );
            return $targets[$modelCode] = [
                $targetModel,
                $targetInterface,
                ProviderAdapterFactory::make($targetInterface),
            ];
        };

        $queryBatches = [];
        foreach ($units as $index => &$unit) {
            if ((string)($unit['status'] ?? '') !== 'processing'
                || trim((string)($unit['external_task_id'] ?? '')) === ''
                || intval($unit['next_action_time'] ?? 0) > time()) continue;
            try {
                [$unitModel, $unitInterface, $unitAdapter] = $target((string)($unit['model_code'] ?? $model['code']));
                $unit['interface_code'] = (string)($unitModel['interface_code'] ?? $unitInterface['code'] ?? '');
                $context = self::context($task, $unitModel, $attempt, [], $unitInterface);
                $context['params']['generate_count'] = 1;
                $context['params']['count'] = 1;
                $group = (string)($unit['model_code'] ?? $model['code']);
                if (!isset($queryBatches[$group])) {
                    $queryBatches[$group] = [
                        'adapter' => $unitAdapter,
                        'interface' => $unitInterface,
                        'queries' => [],
                    ];
                }
                $queryBatches[$group]['queries'][$index] = [
                    'external_task_id' => (string)$unit['external_task_id'],
                    'context' => $context,
                ];
            } catch (\Throwable $e) {
                self::scheduleDetailUnitFailure($task, $unit, 'image_batch_query_failed', $e->getMessage(), true, $maxRetries);
            }
        }
        unset($unit);
        foreach ($queryBatches as $batch) {
            $batchAdapter = $batch['adapter'];
            $queries = $batch['queries'];
            $results = method_exists($batchAdapter, 'queryBatch')
                ? $batchAdapter->queryBatch($queries)
                : array_map(
                    static fn(array $query): array => $batchAdapter->query($query['external_task_id'], $query['context']),
                    $queries
                );
            if (!self::renewAttemptLease($attemptId, $lockToken)) return;
            foreach ($queries as $index => $_query) {
                $unit = &$units[$index];
                $result = is_array($results[$index] ?? null)
                    ? $results[$index]
                    : ['status' => 'failed', 'error' => [
                        'code' => 'image_batch_parallel_query_missing',
                        'message' => '并发查询未返回当前图片状态',
                        'retryable' => true,
                    ]];
                try {
                    self::applyImageBatchUnitResult(
                        $attempt,
                        $task,
                        $batch['interface'],
                        $result,
                        $unit,
                        $maxRetries,
                        $lockToken
                    );
                } catch (\Throwable $e) {
                    self::scheduleDetailUnitFailure($task, $unit, 'image_batch_query_failed', $e->getMessage(), true, $maxRetries);
                }
                unset($unit);
            }
        }

        $availableSlots = max(0, $concurrency - self::parallelActiveUnitCount($units));
        $submissionBatches = [];
        $requestSnapshot = [];
        while ($availableSlots > 0) {
            $index = self::nextParallelUnitIndex($units, time());
            if ($index < 0) break;
            $unit = &$units[$index];
            try {
                TaskBillingService::reserveGenerationUnit($taskId, $index, (string)($unit['model_code'] ?? $model['code']));
                [$unitModel, $unitInterface, $unitAdapter] = $target((string)($unit['model_code'] ?? $model['code']));
                $unit['interface_code'] = (string)($unitModel['interface_code'] ?? $unitInterface['code'] ?? '');
                $context = self::context($task, $unitModel, $attempt, [], $unitInterface);
                $context['params']['generate_count'] = 1;
                $context['params']['count'] = 1;
                $unit['submit_count'] = intval($unit['submit_count'] ?? 0) + 1;
                $unit['submission_key'] = hash(
                    'sha256',
                    (string)($attempt['public_id'] ?? $attemptId) . '|image|' . $index . '|' . $unit['submit_count']
                );
                $context['idempotency_key'] = (string)$unit['submission_key'];
                $unit['status'] = 'submitting';
                $unit['external_task_id'] = '';
                $unit['next_action_time'] = 0;
                $unit['error_code'] = '';
                $unit['error_message'] = '';
                $group = (string)($unit['model_code'] ?? $model['code']);
                if (!isset($submissionBatches[$group])) {
                    $submissionBatches[$group] = [
                        'adapter' => $unitAdapter,
                        'interface' => $unitInterface,
                        'contexts' => [],
                    ];
                }
                $submissionBatches[$group]['contexts'][$index] = $context;
                if (!$requestSnapshot) {
                    $requestSnapshot = $context;
                    unset($requestSnapshot['callback_url']);
                }
                $availableSlots--;
            } catch (\Throwable $e) {
                $unit['status'] = 'failed';
                $unit['external_task_id'] = '';
                $unit['next_action_time'] = 0;
                $unit['error_code'] = 'image_unit_billing_reservation_failed';
                $unit['error_message'] = self::safeFailureMessage($e->getMessage(), '当前图片计费预占失败');
            }
            unset($unit);
        }
        if ($submissionBatches) {
            $state['units'] = $units;
            $state['submitting_indexes'] = array_values(array_map(
                'intval',
                self::flattenLists(array_map(
                    static fn(array $batch): array => array_keys($batch['contexts']),
                    $submissionBatches
                ))
            ));
            $firstInterface = (array)reset($submissionBatches)['interface'];
            if (!self::updateAttempt($attemptId, [
                'status' => 'submitting',
                'external_task_id' => '',
                'request_snapshot' => self::json([
                    'parallel_count' => count($state['submitting_indexes']),
                    'batch_indexes' => $state['submitting_indexes'],
                    'sample' => self::redact($requestSnapshot, self::interfaceSecrets($firstInterface)),
                ]),
                'normalized_result' => self::json(['image_batch_parallel_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            foreach ($submissionBatches as $batch) {
                $batchAdapter = $batch['adapter'];
                $contexts = $batch['contexts'];
                $results = method_exists($batchAdapter, 'submitBatch')
                    ? $batchAdapter->submitBatch($contexts)
                    : array_map(static fn(array $context): array => $batchAdapter->submit($context), $contexts);
                if (!self::renewAttemptLease($attemptId, $lockToken)) return;
                foreach ($contexts as $index => $_context) {
                    $acceptedId = trim((string)($results[$index]['external_task_id'] ?? ''));
                    if ($acceptedId === '') continue;
                    $units[$index]['status'] = 'processing';
                    $units[$index]['external_task_id'] = $acceptedId;
                    $history = (array)($units[$index]['external_task_history'] ?? []);
                    if (!in_array($acceptedId, $history, true)) $history[] = $acceptedId;
                    $units[$index]['external_task_history'] = $history;
                }
                $state['units'] = $units;
                $state['external_task_ids'] = self::parallelExternalTaskIds($units);
                if (!self::updateAttempt($attemptId, [
                    'status' => 'processing',
                    'external_task_id' => self::parallelPrimaryExternalTaskId($units),
                    'normalized_result' => self::json(['image_batch_parallel_orchestration' => $state]),
                ], $lockToken, self::ACTIVE)) return;
                foreach ($contexts as $index => $_context) {
                    $unit = &$units[$index];
                    $result = is_array($results[$index] ?? null)
                        ? $results[$index]
                        : ['status' => 'failed', 'error' => [
                            'code' => 'image_batch_parallel_response_missing',
                            'message' => '并发提交未返回当前图片结果',
                            'retryable' => true,
                        ]];
                    try {
                        self::applyImageBatchUnitResult(
                            $attempt,
                            $task,
                            $batch['interface'],
                            $result,
                            $unit,
                            $maxRetries,
                            $lockToken
                        );
                    } catch (\Throwable $e) {
                        self::scheduleDetailUnitFailure($task, $unit, 'image_batch_submit_failed', $e->getMessage(), true, $maxRetries);
                    }
                    unset($unit);
                }
            }
            $state['submitting_indexes'] = [];
        }

        $state['units'] = $units;
        $state['external_task_ids'] = self::parallelExternalTaskIds($units);
        $outputsByIndex = [];
        foreach ($units as $index => $unit) {
            if ((string)($unit['status'] ?? '') !== 'succeeded') continue;
            $outputsByIndex[intval($index)] = [
                'type' => 'image',
                'url' => (string)($unit['file_url'] ?? ''),
                'result_id' => intval($unit['result_id'] ?? 0),
                'content_hash' => (string)($unit['content_hash'] ?? ''),
                'batch_index' => intval($index),
            ];
        }
        $succeeded = count($outputsByIndex);
        $failed = self::parallelUnitCount($units, 'failed');
        if ($succeeded === $expected) {
            self::finishImageBatchSucceeded(
                $attempt,
                $task,
                $outputsByIndex,
                $state,
                self::flattenLists(array_map(
                    static fn(array $unit): array => (array)($unit['external_task_history'] ?? []),
                    $units
                )),
                $lockToken
            );
            return;
        }
        if ($failed > 0 && !self::parallelHasPendingWork($units)) {
            if (!self::updateAttempt($attemptId, [
                'normalized_result' => self::json(['image_batch_parallel_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::finishFailed(
                $attempt,
                $task,
                'image_batch_partial_failed',
                '多图任务已完成 ' . $succeeded . '/' . $expected . ' 张；其余图片自动重试后仍失败，成功图片已保留',
                false,
                $lockToken
            );
            return;
        }

        $active = self::parallelActiveUnitCount($units);
        $retryWait = self::parallelUnitCount($units, 'retry_wait');
        $nextAction = self::parallelNextActionTime($units, $concurrency);
        $progress = intval(floor($succeeded / $expected * 90));
        if (!self::updateAttempt($attemptId, [
            'status' => 'processing',
            'external_task_id' => self::parallelPrimaryExternalTaskId($units),
            'progress' => $progress,
            'poll_count' => 0,
            'next_action_time' => $nextAction,
            'error_code' => '',
            'error_message' => '',
            'normalized_result' => self::json(['image_batch_parallel_orchestration' => $state]),
        ], $lockToken, self::ACTIVE)) return;
        self::updateTask('generation', $taskId, [
            'status' => 'processing',
            'phase' => 'image_batch_parallel_processing',
            'progress' => $progress,
            'result_summary' => '已生成 ' . $succeeded . '/' . $expected . ' 张；并行生成中 ' . $active . ' 张'
                . ($retryWait > 0 ? '，等待重试 ' . $retryWait . ' 张' : '') . '。',
        ], self::ACTIVE);
    }

    private static function applyImageBatchUnitResult(
        array $attempt,
        array $task,
        array $interface,
        array $result,
        array &$unit,
        int $maxRetries,
        string $lockToken
    ): void {
        $attemptId = intval($attempt['id'] ?? 0);
        $index = intval($unit['index'] ?? -1);
        if ($index < 0) throw new RuntimeException('多图并发状态序号无效');
        $result = self::sanitizeProviderResult($result, self::interfaceSecrets($interface), false);
        $status = strtolower(trim((string)($result['status'] ?? 'failed')));
        $externalId = trim((string)($result['external_task_id'] ?? $unit['external_task_id'] ?? ''));
        if ($externalId !== '') {
            $unit['external_task_id'] = $externalId;
            $history = array_values(array_unique(array_filter(array_map(
                static fn($value): string => trim((string)$value),
                (array)($unit['external_task_history'] ?? [])
            ))));
            if (!in_array($externalId, $history, true)) $history[] = $externalId;
            $unit['external_task_history'] = $history;
        }
        if ($status === 'succeeded') {
            $images = array_values(array_filter((array)($result['outputs'] ?? []), static function ($output): bool {
                return is_array($output) && (string)($output['type'] ?? '') === 'image';
            }));
            if (!$images) {
                self::scheduleDetailUnitFailure($task, $unit, 'image_batch_output_missing', '供应商成功响应未返回可保存图片', true, $maxRetries);
                return;
            }
            $persist = static fn(): array => ResultPersistenceService::persist(
                'generation',
                $task,
                [
                    'outputs' => [$images[0]],
                    'persistence_meta' => [
                        'batch_attempt_public_id' => (string)($attempt['public_id'] ?? ''),
                        'batch_index' => $index,
                    ],
                ],
                static fn(): bool => self::renewAttemptLease($attemptId, $lockToken)
            );
            $saved = StorageCleanupService::withTenantResultMutationLock(
                intval($task['tenant_id'] ?? 0),
                $persist,
                5
            );
            $savedItem = is_array($saved[0] ?? null) ? $saved[0] : [];
            $savedId = intval($savedItem['id'] ?? 0);
            $savedUrl = trim((string)($savedItem['file_url'] ?? ''));
            if ($savedId <= 0 || $savedUrl === '') throw new RuntimeException('单图结果未形成有效的持久化记录');
            TaskBillingService::settleGenerationUnit(intval($task['id'] ?? 0), $index, $savedId);
            $unit['status'] = 'succeeded';
            $unit['result_id'] = $savedId;
            $unit['file_url'] = $savedUrl;
            $unit['content_hash'] = (string)($savedItem['content_hash'] ?? '');
            $unit['external_task_id'] = '';
            $unit['next_action_time'] = 0;
            $unit['poll_count'] = 0;
            $unit['error_code'] = '';
            $unit['error_message'] = '';
            return;
        }
        if (in_array($status, ['queued', 'submitting', 'processing'], true)) {
            if ($externalId === '') {
                self::scheduleDetailUnitFailure($task, $unit, 'image_batch_task_id_missing', '异步任务未返回供应商任务编号', true, $maxRetries);
                return;
            }
            $poll = intval($unit['poll_count'] ?? 0) + 1;
            $unit['status'] = 'processing';
            $unit['poll_count'] = $poll;
            $unit['next_action_time'] = time() + self::POLL_DELAYS[min($poll - 1, count(self::POLL_DELAYS) - 1)];
            return;
        }
        $error = is_array($result['error'] ?? null) ? $result['error'] : [];
        self::scheduleDetailUnitFailure(
            $task,
            $unit,
            (string)($error['code'] ?? 'image_batch_generation_failed'),
            (string)($error['message'] ?? '供应商任务失败'),
            true,
            $maxRetries
        );
    }

    /**
     * 1.4.7 以前的活动任务继续沿用原串行快照，避免升级过程中改变已提交任务语义。
     */
    private static function processImageBatchLegacy(
        array $attempt,
        array $task,
        object $adapter,
        array $model,
        array $interface,
        string $lockToken
    ): void
    {
        $attemptId = intval($attempt['id']);
        $expected = max(2, intval($task['generate_count'] ?? 1));
        $stored = self::decode($attempt['normalized_result'] ?? '');
        $state = is_array($stored['image_batch_orchestration'] ?? null)
            ? $stored['image_batch_orchestration']
            : [];
        if (intval($state['expected_count'] ?? 0) !== $expected) {
            $state = [
                'expected_count' => $expected,
                'outputs' => [],
                'next_index' => 0,
                'current_external_task_id' => '',
                'external_task_ids' => [],
                'submitting_index' => null,
                'submission_key' => '',
            ];
        }

        try {
            $persisted = ResultPersistenceService::persistedBatchImages($task, (string)($attempt['public_id'] ?? ''));
        } catch (\Throwable $e) {
            self::finishFailed($attempt, $task, 'image_batch_index_invalid', $e->getMessage(), false, $lockToken);
            return;
        }
        $outputsByIndex = [];
        foreach ($persisted as $saved) {
            if (!is_array($saved)) continue;
            $batchIndex = intval($saved['batch_index'] ?? -1);
            $resultId = intval($saved['id'] ?? 0);
            $fileUrl = trim((string)($saved['file_url'] ?? ''));
            if ($batchIndex < 0 || $batchIndex >= $expected || $resultId <= 0 || $fileUrl === '') {
                self::finishFailed($attempt, $task, 'image_batch_index_invalid', '多图结果批次序号或文件引用无效', false, $lockToken);
                return;
            }
            if (isset($outputsByIndex[$batchIndex])
                && intval($outputsByIndex[$batchIndex]['result_id'] ?? 0) !== $resultId) {
                self::finishFailed($attempt, $task, 'image_batch_index_conflict', '同一批次序号关联了多个结果，已停止自动恢复', false, $lockToken);
                return;
            }
            $outputsByIndex[$batchIndex] = [
                'type' => 'image',
                'url' => $fileUrl,
                'result_id' => $resultId,
                'content_hash' => (string)($saved['content_hash'] ?? ''),
                'batch_index' => $batchIndex,
            ];
        }
        ksort($outputsByIndex, SORT_NUMERIC);
        $outputs = array_values($outputsByIndex);
        $unitBilling = TaskBillingService::hasGenerationUnitBilling(intval($task['id']));
        if ($unitBilling) {
            try {
                // Worker 可能在结果落库后、计费状态更新前退出；result_id + index
                // 的双幂等结算允许这里安全补偿，而不会再次扣减。
                foreach ($outputsByIndex as $persistedIndex => $output) {
                    TaskBillingService::settleGenerationUnit(
                        intval($task['id']),
                        intval($persistedIndex),
                        intval($output['result_id'] ?? 0)
                    );
                }
            } catch (\Throwable $e) {
                self::deferImageBatchBilling($attempt, $task, $state, $e, $lockToken);
                return;
            }
        }
        $externalIds = array_values(array_unique(array_filter(array_map(
            static fn($value): string => trim((string)$value),
            (array)($state['external_task_ids'] ?? [])
        ))));
        $index = 0;
        while ($index < $expected && isset($outputsByIndex[$index])) $index++;
        if ($index >= $expected && count($outputsByIndex) === $expected) {
            self::finishImageBatchSucceeded($attempt, $task, $outputsByIndex, $state, $externalIds, $lockToken);
            return;
        }

        $context = self::context($task, $model, $attempt, [], $interface);
        $context['params']['generate_count'] = 1;
        $context['params']['count'] = 1;
        $externalId = trim((string)($state['current_external_task_id'] ?? $attempt['external_task_id'] ?? ''));
        if ((string)$attempt['status'] === 'submitting' && $externalId === '') {
            $submittingIndex = array_key_exists('submitting_index', $state)
                ? intval($state['submitting_index'])
                : -1;
            if ($submittingIndex < 0 || $index <= $submittingIndex) {
                self::finishFailed(
                    $attempt,
                    $task,
                    'image_batch_submission_ambiguous',
                    '第 ' . ($index + 1) . '/' . $expected . ' 张图片的供应商受理结果未知；为避免重复生成和重复扣费，已停止自动重提',
                    false,
                    $lockToken
                );
                return;
            }
            // 上一轮已完成文件落库但尚未来得及推进编排快照，按持久化结果恢复。
            $state['submitting_index'] = null;
            $state['submission_key'] = '';
        }
        if (in_array((string)$attempt['status'], ['processing', 'submitting'], true) && $externalId !== '') {
            $result = $adapter->query($externalId, $context);
        } else {
            if ($unitBilling) {
                try {
                    // 只预占当前即将提交的一张；第 N 张不足不会撤销前 N-1 张。
                    TaskBillingService::reserveGenerationUnit(intval($task['id']), $index, (string)($task['model_code'] ?? ''));
                } catch (\Throwable $e) {
                    self::finishFailed(
                        $attempt,
                        $task,
                        'image_unit_billing_reservation_failed',
                        '第 ' . ($index + 1) . '/' . $expected . ' 张图片计费预占失败：' . $e->getMessage(),
                        false,
                        $lockToken
                    );
                    return;
                }
            }
            $submissionKey = hash('sha256', (string)($attempt['public_id'] ?? $attemptId) . '|image|' . $index);
            $context['idempotency_key'] = $submissionKey;
            $state['outputs'] = $outputs;
            $state['next_index'] = $index;
            $state['current_external_task_id'] = '';
            $state['submitting_index'] = $index;
            $state['submission_key'] = $submissionKey;
            $requestSnapshot = $context;
            unset($requestSnapshot['callback_url']);
            if (!self::updateAttempt($attemptId, [
                'status' => 'submitting',
                'external_task_id' => '',
                'request_snapshot' => self::json(self::redact($requestSnapshot, self::interfaceSecrets($interface))),
                'normalized_result' => self::json(['image_batch_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::updateTask('generation', intval($task['id']), [
                'status' => 'submitting',
                'phase' => 'image_batch_submitting',
                'progress' => intval(floor($index / $expected * 90)),
                'result_summary' => '正在生成第 ' . ($index + 1) . '/' . $expected . ' 张图片。',
            ], self::ACTIVE);
            $result = $adapter->submit($context);
        }

        $status = (string)($result['status'] ?? 'failed');
        $externalId = trim((string)($result['external_task_id'] ?? $externalId));
        if ($externalId !== '' && !in_array($externalId, $externalIds, true)) {
            $externalIds[] = $externalId;
        }
        if (!self::renewAttemptLease($attemptId, $lockToken)) return;
        if (!self::updateAttempt($attemptId, [
            'external_task_id' => $externalId,
            'response_snapshot' => self::json(self::redact(
                is_array($result['raw'] ?? null) ? $result['raw'] : [],
                self::interfaceSecrets($interface)
            )),
        ], $lockToken, self::ACTIVE)) return;

        if ($status === 'succeeded') {
            $images = array_values(array_filter((array)($result['outputs'] ?? []), static function ($output): bool {
                return is_array($output) && (string)($output['type'] ?? '') === 'image';
            }));
            if (!$images) {
                self::finishFailed(
                    $attempt,
                    $task,
                    'image_batch_output_missing',
                    '第 ' . ($index + 1) . '/' . $expected . ' 次生图未返回可保存图片',
                    false,
                    $lockToken
                );
                return;
            }
            try {
                $persist = static fn(): array => ResultPersistenceService::persist(
                    'generation',
                    $task,
                    [
                        'outputs' => [$images[0]],
                        'persistence_meta' => [
                            'batch_attempt_public_id' => (string)($attempt['public_id'] ?? ''),
                            'batch_index' => $index,
                        ],
                    ],
                    static fn(): bool => self::renewAttemptLease($attemptId, $lockToken)
                );
                $saved = StorageCleanupService::withTenantResultMutationLock(
                    intval($task['tenant_id']),
                    $persist,
                    5
                );
            } catch (\Throwable $e) {
                self::finishFailed(
                    array_merge($attempt, ['external_task_id' => $externalId]),
                    $task,
                    'image_batch_result_persist_failed',
                    '第 ' . ($index + 1) . '/' . $expected . ' 张图片保存失败：' . $e->getMessage(),
                    false,
                    $lockToken
                );
                return;
            }
            $savedItem = is_array($saved[0] ?? null) ? $saved[0] : [];
            $savedId = intval($savedItem['id'] ?? 0);
            $savedUrl = trim((string)($savedItem['file_url'] ?? ''));
            $savedHash = trim((string)($savedItem['content_hash'] ?? ''));
            $knownIds = array_values(array_filter(array_map(
                static fn(array $output): int => intval($output['result_id'] ?? 0),
                $outputs
            )));
            $knownHashes = array_values(array_filter(array_map(
                static fn(array $output): string => trim((string)($output['content_hash'] ?? '')),
                $outputs
            )));
            if ($savedId <= 0 || $savedUrl === '') {
                self::finishFailed($attempt, $task, 'image_batch_result_missing', '单图结果未形成有效的持久化记录', false, $lockToken);
                return;
            }
            if (in_array($savedId, $knownIds, true) || ($savedHash !== '' && in_array($savedHash, $knownHashes, true))) {
                self::finishFailed(
                    $attempt,
                    $task,
                    'image_batch_duplicate_content',
                    '第 ' . ($index + 1) . '/' . $expected . ' 张图片与已生成图片内容重复，已阻止按不同签名地址重复结算',
                    false,
                    $lockToken
                );
                return;
            }
            if ($unitBilling) {
                try {
                    TaskBillingService::settleGenerationUnit(intval($task['id']), $index, $savedId);
                } catch (\Throwable $e) {
                    // 文件已经唯一落库，不能按失败退款；保留执行态等待幂等补结算。
                    self::deferImageBatchBilling($attempt, $task, $state, $e, $lockToken);
                    return;
                }
            }
            $outputsByIndex[$index] = [
                'type' => 'image',
                'url' => $savedUrl,
                'result_id' => $savedId,
                'content_hash' => $savedHash,
                'batch_index' => $index,
            ];
            ksort($outputsByIndex, SORT_NUMERIC);
            $outputs = array_values($outputsByIndex);
            $state = [
                'expected_count' => $expected,
                'outputs' => $outputs,
                'next_index' => $index + 1,
                'current_external_task_id' => '',
                'external_task_ids' => $externalIds,
                'submitting_index' => null,
                'submission_key' => '',
            ];
            if (count($outputsByIndex) === $expected) {
                self::finishImageBatchSucceeded($attempt, $task, $outputsByIndex, $state, $externalIds, $lockToken);
                return;
            }
            $progress = intval(floor(count($outputsByIndex) / $expected * 90));
            if (!self::updateAttempt($attemptId, [
                'status' => 'processing',
                'external_task_id' => '',
                'progress' => $progress,
                'retry_count' => 0,
                'poll_count' => 0,
                'next_action_time' => time(),
                'normalized_result' => self::json(['image_batch_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::updateTask('generation', intval($task['id']), [
                'status' => 'processing',
                'phase' => 'image_batch_processing',
                'progress' => $progress,
                'result_summary' => '已生成 ' . count($outputsByIndex) . '/' . $expected . ' 张图片，继续生成下一张。',
            ], self::ACTIVE);
            return;
        }

        $state['current_external_task_id'] = $externalId;
        $state['external_task_ids'] = $externalIds;
        $state['next_index'] = $index;
        $state['outputs'] = $outputs;
        if (in_array($status, ['queued', 'processing', 'submitting'], true)) {
            if ($externalId === '') {
                self::finishFailed($attempt, $task, 'image_batch_task_id_missing', '多图异步任务未返回任务编号', false, $lockToken);
                return;
            }
            $poll = intval($attempt['poll_count'] ?? 0) + 1;
            $delay = self::POLL_DELAYS[min($poll - 1, count(self::POLL_DELAYS) - 1)];
            $progress = intval(floor($index / $expected * 90));
            if (!self::updateAttempt($attemptId, [
                'status' => 'processing',
                'poll_count' => $poll,
                'progress' => $progress,
                'next_action_time' => time() + $delay,
                'normalized_result' => self::json(['image_batch_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return;
            self::updateTask('generation', intval($task['id']), [
                'status' => 'processing',
                'phase' => 'image_batch_processing',
                'progress' => $progress,
                'result_summary' => '正在生成第 ' . ($index + 1) . '/' . $expected . ' 张图片。',
            ], self::ACTIVE);
            return;
        }

        if (!self::updateAttempt($attemptId, [
            'normalized_result' => self::json(['image_batch_orchestration' => $state]),
        ], $lockToken, self::ACTIVE)) return;
        $error = is_array($result['error'] ?? null) ? $result['error'] : [];
        $failureAttempt = array_merge($attempt, ['external_task_id' => $externalId]);
        self::finishFailed(
            $failureAttempt,
            $task,
            (string)($error['code'] ?? 'image_batch_generation_failed'),
            '第 ' . ($index + 1) . '/' . $expected . ' 张图片生成失败：' . (string)($error['message'] ?? '供应商任务失败'),
            !empty($error['retryable']),
            $lockToken
        );
    }

    private static function reconcilePendingImageBatchBilling(
        array $attempt,
        array $task,
        string $lockToken,
        bool $persistedResultRequired = true
    ): bool
    {
        $stored = self::decode($attempt['normalized_result'] ?? '');
        $state = is_array($stored['image_batch_orchestration'] ?? null)
            ? $stored['image_batch_orchestration']
            : [];
        try {
            $persisted = ResultPersistenceService::persistedBatchImages(
                $task,
                (string)($attempt['public_id'] ?? '')
            );
            if (!$persisted) {
                if ($persistedResultRequired) throw new RuntimeException('未找到等待逐张结算的持久化图片');
                return true;
            }
            $outputsByIndex = [];
            foreach ($persisted as $saved) {
                $batchIndex = intval($saved['batch_index'] ?? -1);
                $resultId = intval($saved['id'] ?? 0);
                if ($batchIndex < 0 || $resultId <= 0) {
                    throw new RuntimeException('等待逐张结算的图片缺少稳定批次序号');
                }
                TaskBillingService::settleGenerationUnit(intval($task['id']), $batchIndex, $resultId);
                $outputsByIndex[$batchIndex] = [
                    'type' => 'image',
                    'url' => (string)($saved['file_url'] ?? ''),
                    'result_id' => $resultId,
                    'content_hash' => (string)($saved['content_hash'] ?? ''),
                    'batch_index' => $batchIndex,
                ];
            }
            ksort($outputsByIndex, SORT_NUMERIC);
            $expected = max(2, intval($task['generate_count'] ?? 1));
            $complete = count($outputsByIndex) === $expected;
            if ($complete) {
                for ($index = 0; $index < $expected; $index++) {
                    if (!isset($outputsByIndex[$index])) {
                        $complete = false;
                        break;
                    }
                }
            }
            if ($complete) {
                self::finishImageBatchSucceeded(
                    $attempt,
                    $task,
                    $outputsByIndex,
                    $state,
                    (array)($state['external_task_ids'] ?? []),
                    $lockToken
                );
                return false;
            }
            $state['outputs'] = array_values($outputsByIndex);
            $state['next_index'] = 0;
            while ($state['next_index'] < $expected && isset($outputsByIndex[$state['next_index']])) {
                $state['next_index']++;
            }
            $state['current_external_task_id'] = '';
            $state['submitting_index'] = null;
            $state['submission_key'] = '';
            if (!self::updateAttempt(intval($attempt['id']), [
                'status' => 'processing',
                'external_task_id' => '',
                'error_code' => '',
                'error_message' => '',
                'next_action_time' => time(),
                'normalized_result' => self::json(['image_batch_orchestration' => $state]),
            ], $lockToken, self::ACTIVE)) return false;
            self::updateTask('generation', intval($task['id']), [
                'status' => 'processing',
                'phase' => 'image_batch_processing',
                'progress' => intval(floor(count($outputsByIndex) / $expected * 90)),
                'result_summary' => '已生成并结算 ' . count($outputsByIndex) . '/' . $expected . ' 张图片，继续生成下一张。',
                'fail_reason' => '',
            ], self::ACTIVE);
            return true;
        } catch (\Throwable $e) {
            self::deferImageBatchBilling($attempt, $task, $state, $e, $lockToken);
            return false;
        }
    }

    /**
     * Multi-image outputs have already been downloaded, validated and stored one
     * by one. Finalization must only verify those durable rows and atomically move
     * attempt/task to the terminal state; routing the stored URLs through the
     * generic result handler would download and insert them for a second time.
     */
    private static function finishImageBatchSucceeded(
        array $attempt,
        array $task,
        array $outputsByIndex,
        array $state,
        array $externalIds,
        string $lockToken
    ): void {
        $attemptId = intval($attempt['id'] ?? 0);
        $taskId = intval($task['id'] ?? 0);
        $expected = max(2, intval($task['generate_count'] ?? 1));
        ksort($outputsByIndex, SORT_NUMERIC);
        for ($index = 0; $index < $expected; $index++) {
            if (!isset($outputsByIndex[$index])
                || intval($outputsByIndex[$index]['batch_index'] ?? -1) !== $index
                || intval($outputsByIndex[$index]['result_id'] ?? 0) <= 0) {
                self::finishFailed(
                    $attempt,
                    $task,
                    'image_batch_terminal_incomplete',
                    '多图结果未按稳定批次序号完整落库，已阻止成功结算',
                    false,
                    $lockToken
                );
                return;
            }
        }
        if (count($outputsByIndex) !== $expected || !self::renewAttemptLease($attemptId, $lockToken)) return;

        $resultIds = array_values(array_map(
            static fn(array $output): int => intval($output['result_id'] ?? 0),
            $outputsByIndex
        ));
        if (count(array_unique($resultIds)) !== $expected) {
            self::finishFailed($attempt, $task, 'image_batch_terminal_duplicate', '多图结果存在重复记录，已阻止重复计费', false, $lockToken);
            return;
        }
        $state['expected_count'] = $expected;
        $state['outputs'] = array_values($outputsByIndex);
        $state['next_index'] = $expected;
        $state['current_external_task_id'] = '';
        $state['external_task_ids'] = array_values(array_unique(array_filter(array_map(
            static fn($value): string => trim((string)$value),
            $externalIds
        ))));
        $state['submitting_index'] = null;
        $state['submission_key'] = '';

        try {
            $completed = Db::transaction(function () use (
                $attemptId,
                $taskId,
                $expected,
                $resultIds,
                $outputsByIndex,
                $state,
                $lockToken
            ): bool {
                $lockedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->lock(true)
                    ->find();
                if (!$lockedAttempt || !in_array((string)$lockedAttempt['status'], self::ACTIVE, true)) {
                    return false;
                }
                $lockedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->whereIn('status', self::ACTIVE)
                    ->lock(true)
                    ->find();
                if (!$lockedTask) return false;

                $rows = Db::name('ed_generation_result')
                    ->where('tenant_id', intval($lockedTask['tenant_id'] ?? 0))
                    ->where('task_id', $taskId)
                    ->where('result_type', 'image')
                    ->where('status', 'succeeded')
                    ->where('delete_time', 0)
                    ->whereIn('id', $resultIds)
                    ->lock(true)
                    ->field('id')
                    ->select()
                    ->toArray();
                $durableIds = array_values(array_unique(array_map(
                    static fn(array $row): int => intval($row['id'] ?? 0),
                    $rows
                )));
                sort($durableIds, SORT_NUMERIC);
                $expectedIds = $resultIds;
                sort($expectedIds, SORT_NUMERIC);
                if ($durableIds !== $expectedIds) {
                    throw new RuntimeException('多图成功终态核对发现结果记录缺失');
                }

                $units = Db::name('ed_generation_unit_billing')
                    ->where('task_id', $taskId)
                    ->order('unit_index', 'asc')
                    ->lock(true)
                    ->field('unit_index,result_id,status')
                    ->select()
                    ->toArray();
                if ($units) {
                    $unitMap = [];
                    foreach ($units as $unit) {
                        $unitMap[intval($unit['unit_index'] ?? -1)] = $unit;
                    }
                    for ($index = 0; $index < $expected; $index++) {
                        $unit = $unitMap[$index] ?? [];
                        if ((string)($unit['status'] ?? '') !== 'consumed'
                            || intval($unit['result_id'] ?? 0) !== intval($outputsByIndex[$index]['result_id'] ?? 0)) {
                            throw new RuntimeException('第 ' . ($index + 1) . ' 张图片尚未完成逐张计费结算');
                        }
                    }
                }

                $now = time();
                $changedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->where('status', (string)$lockedAttempt['status'])
                    ->update([
                        'status' => 'succeeded',
                        'external_task_id' => '',
                        'progress' => 100,
                        'normalized_result' => self::json([
                            'image_batch_orchestration' => $state,
                            'saved' => array_values($outputsByIndex),
                        ]),
                        'error_code' => '',
                        'error_message' => '',
                        'lock_token' => '',
                        'locked_until' => 0,
                        'finish_time' => $now,
                        'update_time' => $now,
                    ]);
                if ($changedAttempt !== 1) throw new RuntimeException('多图执行终态已变化');
                $changedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->where('status', (string)$lockedTask['status'])
                    ->update([
                        'status' => 'succeeded',
                        'phase' => 'completed',
                        'progress' => 100,
                        'result_summary' => '已生成 ' . $expected . ' 张图片。',
                        'fail_reason' => '',
                        'update_time' => $now,
                    ]);
                if ($changedTask !== 1) throw new RuntimeException('多图任务终态已变化');
                return true;
            });
        } catch (\Throwable $e) {
            // Every output is durable at this point. Keep the task active for an
            // idempotent reconciliation; never refund a stored image.
            self::deferImageBatchBilling($attempt, $task, $state, $e, $lockToken);
            return;
        }
        if ($completed) self::settleTerminalTask('generation', $taskId, 'succeeded');
    }

    private static function deferImageBatchBilling(
        array $attempt,
        array $task,
        array $state,
        \Throwable $error,
        string $lockToken
    ): void {
        $message = self::safeFailureMessage($error->getMessage(), '逐张计费结算暂时失败');
        $current = Db::name('ed_ai_execution_attempt')
            ->where('id', intval($attempt['id'] ?? 0))
            ->where('lock_token', $lockToken)
            ->find();
        if (!$current || !in_array((string)($current['status'] ?? ''), self::ACTIVE, true)) return;
        $billingRetryCount = intval($current['persist_retry_count'] ?? 0) + 1;
        if ($billingRetryCount >= 12 || time() > intval($current['deadline_time'] ?? 0)) {
            self::finishImageBatchBillingManualReview($current, $task, $message, $lockToken);
            return;
        }
        if (!self::updateAttempt(intval($attempt['id']), [
            'status' => 'processing',
            'external_task_id' => '',
            'next_action_time' => time() + 5,
            'persist_retry_count' => $billingRetryCount,
            'error_code' => 'image_unit_billing_pending',
            'error_message' => $message,
            'normalized_result' => self::json(['image_batch_orchestration' => $state]),
        ], $lockToken, self::ACTIVE)) return;
        self::updateTask('generation', intval($task['id']), [
            'status' => 'processing',
            'phase' => 'image_unit_billing_pending',
            'result_summary' => '图片已保存，正在补偿逐张计费结算。',
            'fail_reason' => $message,
        ], self::ACTIVE);
    }

    private static function finishImageBatchBillingManualReview(
        array $attempt,
        array $task,
        string $message,
        string $lockToken
    ): void {
        try {
            $persisted = ResultPersistenceService::persistedBatchImages(
                $task,
                (string)($attempt['public_id'] ?? '')
            );
        } catch (\Throwable) {
            $persisted = [];
        }
        $savedCount = count($persisted);
        $expected = max(1, intval($task['generate_count'] ?? 1));
        try {
            $completed = Db::transaction(function () use (
                $attempt,
                $task,
                $message,
                $lockToken,
                $savedCount,
                $expected
            ): bool {
                $attemptId = intval($attempt['id'] ?? 0);
                $taskId = intval($task['id'] ?? 0);
                $lockedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->lock(true)
                    ->find();
                if (!$lockedAttempt || !in_array((string)$lockedAttempt['status'], self::ACTIVE, true)) {
                    return false;
                }
                $lockedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->whereIn('status', self::ACTIVE)
                    ->lock(true)
                    ->find();
                if (!$lockedTask) return false;

                // A durable image must never be refunded merely because its unit
                // ledger is missing or conflicting. Freeze every unresolved unit
                // and the aggregate task for an operator reconciliation.
                Db::name('ed_generation_unit_billing')
                    ->where('task_id', $taskId)
                    ->where('status', 'reserved')
                    ->update(['status' => 'manual_review', 'update_time' => time()]);
                $now = time();
                $changedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->where('status', (string)$lockedTask['status'])
                    ->update([
                        'status' => 'failed',
                        'phase' => 'billing_manual_review',
                        'quota_status' => 'manual_review',
                        'result_summary' => '已保留 ' . $savedCount . '/' . $expected . ' 张图片；逐张计费异常已转人工核对，不会自动退款或重复扣费。',
                        'fail_reason' => substr($message, 0, 512),
                        'update_time' => $now,
                    ]);
                if ($changedTask !== 1) throw new RuntimeException('逐张计费人工核对任务状态已变化');
                $changedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->where('status', (string)$lockedAttempt['status'])
                    ->update([
                        'status' => 'failed',
                        'error_code' => 'image_unit_billing_manual_review',
                        'error_message' => substr($message, 0, 512),
                        'lock_token' => '',
                        'locked_until' => 0,
                        'finish_time' => $now,
                        'update_time' => $now,
                    ]);
                if ($changedAttempt !== 1) throw new RuntimeException('逐张计费人工核对执行状态已变化');
                return true;
            });
        } catch (\Throwable $e) {
            Log::error('ecom_design image unit billing manual review failed: ' . self::safeFailureMessage($e->getMessage()));
            return;
        }
        if ($completed) {
            $terminalTask = self::task('generation', intval($task['id'] ?? 0));
            if ($terminalTask) NotificationService::notifyTask('generation', $terminalTask, 'failed');
        }
    }

    private static function hasCompletePersistedDetailSegments(array $attempt, array $task): bool
    {
        if ((string)($attempt['task_kind'] ?? '') !== 'generation'
            || !DetailPageImageService::isDetailTask($task)
            || !TaskBillingService::hasGenerationUnitBilling(intval($task['id'] ?? 0))) {
            return false;
        }
        try {
            $segments = DetailPageImageService::assertSegments([
                'material_type' => 'detail_page',
                'detail_segments' => $task['detail_segments'] ?? [],
            ]);
            return count(ResultPersistenceService::persistedDetailSegments(
                $task,
                (string)($attempt['public_id'] ?? '')
            )) === count($segments);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * All supplier images are already durable and billed. Exhausting the local
     * composite retry must freeze the task for reconciliation, never refund the
     * successful segment units or submit the supplier again.
     */
    private static function finishDetailCompositeManualReview(
        array $attempt,
        array $task,
        string $message,
        string $lockToken
    ): void {
        try {
            $persisted = ResultPersistenceService::persistedDetailSegments(
                $task,
                (string)($attempt['public_id'] ?? '')
            );
        } catch (\Throwable) {
            $persisted = [];
        }
        $savedCount = count($persisted);
        $expected = count(DetailPageImageService::segments($task['detail_segments'] ?? []));
        try {
            $completed = Db::transaction(function () use (
                $attempt,
                $task,
                $message,
                $lockToken,
                $savedCount,
                $expected
            ): bool {
                $attemptId = intval($attempt['id'] ?? 0);
                $taskId = intval($task['id'] ?? 0);
                $lockedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->lock(true)
                    ->find();
                if (!$lockedAttempt || !in_array((string)$lockedAttempt['status'], self::ACTIVE, true)) {
                    return false;
                }
                $lockedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->whereIn('status', self::ACTIVE)
                    ->lock(true)
                    ->find();
                if (!$lockedTask) return false;

                Db::name('ed_generation_unit_billing')
                    ->where('task_id', $taskId)
                    ->where('status', 'reserved')
                    ->update(['status' => 'manual_review', 'update_time' => time()]);
                $now = time();
                $changedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->where('status', (string)$lockedTask['status'])
                    ->update([
                        'status' => 'failed',
                        'phase' => 'billing_manual_review',
                        'quota_status' => 'manual_review',
                        'result_summary' => '已保留 ' . $savedCount . '/' . max(1, $expected)
                            . ' 张详情分段图；长图拼接重试耗尽，已转人工核对，不会自动退款或重复扣费。',
                        'fail_reason' => substr($message, 0, 512),
                        'update_time' => $now,
                    ]);
                if ($changedTask !== 1) throw new RuntimeException('详情长图人工核对任务状态已变化');
                $changedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->where('status', (string)$lockedAttempt['status'])
                    ->update([
                        'status' => 'failed',
                        'error_code' => 'detail_composite_persist_manual_review',
                        'error_message' => substr($message, 0, 512),
                        'lock_token' => '',
                        'locked_until' => 0,
                        'finish_time' => $now,
                        'update_time' => $now,
                    ]);
                if ($changedAttempt !== 1) throw new RuntimeException('详情长图人工核对执行状态已变化');
                return true;
            });
        } catch (\Throwable $e) {
            Log::error('ecom_design detail composite manual review failed: ' . self::safeFailureMessage($e->getMessage()));
            return;
        }
        if ($completed) {
            $terminalTask = self::task('generation', intval($task['id'] ?? 0));
            if ($terminalTask) NotificationService::notifyTask('generation', $terminalTask, 'failed');
        }
    }

    private static function handleResult(array $attempt, array $task, array $interface, array $result, string $lockToken): void
    {
        $attemptId = intval($attempt['id']);
        $status = (string)($result['status'] ?? 'failed');
        $interfaceSecrets = self::interfaceSecrets($interface);
        $result = self::sanitizeProviderResult($result, $interfaceSecrets, false);
        if (!self::renewAttemptLease($attemptId, $lockToken)) return;
        if (!self::updateAttempt($attemptId, [
            'external_task_id' => (string)($result['external_task_id'] ?? $attempt['external_task_id'] ?? ''),
            'progress' => max(intval($attempt['progress'] ?? 0), intval($result['progress'] ?? 0)),
            'response_snapshot' => self::json(self::redact(
                is_array($result['raw'] ?? null) ? $result['raw'] : [],
                $interfaceSecrets
            )),
            'normalized_result' => self::json(array_diff_key($result, ['raw' => true])),
        ], $lockToken, self::ACTIVE)) return;
        if ($status === 'succeeded') {
            if ((string)$attempt['task_kind'] === 'generation'
                && (string)($task['kind'] ?? '') === 'image'
                && !DetailPageImageService::isDetailTask($task)) {
                $expected = max(1, intval($task['generate_count'] ?? 1));
                $imageOutputs = array_values(array_filter((array)($result['outputs'] ?? []), static function ($output): bool {
                    return is_array($output) && (string)($output['type'] ?? '') === 'image';
                }));
                $actual = count($imageOutputs);
                $distinct = count(array_unique(array_map(
                    static fn(array $output): string => hash('sha256', self::canonicalJson($output)),
                    $imageOutputs
                )));
                if ($actual < $expected || $distinct < $expected) {
                    self::finishFailed(
                        $attempt,
                        $task,
                        'generation_output_count_mismatch',
                        '供应商返回 ' . $actual . '/' . $expected . ' 张图片，其中不同结果 '
                        . $distinct . ' 张，已阻止不完整多图任务成功结算',
                        false,
                        $lockToken
                    );
                    return;
                }
            }
            if (!self::updateAttempt($attemptId, [
                'status' => 'persisting',
                'error_code' => '',
                'error_message' => '',
                'normalized_result' => self::json(['provider' => array_diff_key($result, ['raw' => true])]),
            ], $lockToken, self::ACTIVE)) return;
            self::updateTask((string)$attempt['task_kind'], intval($task['id']), ['status' => 'persisting', 'phase' => 'persisting', 'progress' => 95, 'result_summary' => 'AI 已完成，正在保存结果。'], self::ACTIVE);
            try {
                if (!self::renewAttemptLease($attemptId, $lockToken, ['persisting'])) return;
                $persist = static fn(): array => ResultPersistenceService::persist(
                    (string)$attempt['task_kind'],
                    $task,
                    $result,
                    static fn(): bool => self::renewAttemptLease($attemptId, $lockToken, ['persisting'])
                );
                $saved = (string)$attempt['task_kind'] === 'generation'
                    ? StorageCleanupService::withTenantResultMutationLock(intval($task['tenant_id']), $persist, 5)
                    : $persist();
                if ((string)$attempt['task_kind'] === 'generation'
                    && (string)($task['kind'] ?? '') === 'image'
                    && !DetailPageImageService::isDetailTask($task)) {
                    $expectedSaved = max(1, intval($task['generate_count'] ?? 1));
                    $savedIds = array_values(array_unique(array_filter(array_map(
                        static fn($item): int => is_array($item) ? intval($item['id'] ?? 0) : 0,
                        $saved
                    ))));
                    if (count($savedIds) < $expectedSaved) {
                        throw new RuntimeException(
                            '任务要求保存 ' . $expectedSaved . ' 张图片，实际仅保存 '
                            . count($savedIds) . ' 张不同结果，已阻止不完整任务成功结算'
                        );
                    }
                }
                $traceProvider = self::sanitizeProviderResult($result, $interfaceSecrets, true);
                if (!self::updateAttempt($attemptId, ['status' => 'succeeded', 'progress' => 100, 'finish_time' => time(), 'normalized_result' => self::json(['provider' => array_diff_key($traceProvider, ['raw' => true]), 'saved' => $saved])], $lockToken, ['persisting'])) return;
                $summary = 'AI 任务执行成功。';
                if (DetailPageImageService::isDetailTask($task)) {
                    $segmentCount = count(DetailPageImageService::segments($task['detail_segments'] ?? []));
                    $summary = '已生成 ' . $segmentCount . ' 张详情分段图，并完成 1 张纵向详情长图拼接。';
                } elseif ((string)$attempt['task_kind'] === 'generation' && (string)($task['kind'] ?? '') === 'image') {
                    $summary = '已生成 ' . count($saved) . ' 张图片。';
                }
                self::updateTask((string)$attempt['task_kind'], intval($task['id']), ['status' => 'succeeded', 'phase' => 'completed', 'progress' => 100, 'result_summary' => $summary, 'fail_reason' => ''], ['persisting']);
            } catch (\Throwable $e) {
                $failureMessage = self::safeFailureMessage(
                    $e->getMessage(),
                    'AI 结果保存失败',
                    $interfaceSecrets
                );
                $persistRetries = intval($attempt['persist_retry_count'] ?? 0) + 1;
                $detailCompositeRetry = self::hasCompletePersistedDetailSegments($attempt, $task);
                $persistRetryLimit = $detailCompositeRetry ? 12 : 3;
                if ($persistRetries < $persistRetryLimit) {
                    if (!self::updateAttempt($attemptId, [
                        'status' => 'persisting',
                        'persist_retry_count' => $persistRetries,
                        'next_action_time' => time() + min(30, 5 * (2 ** ($persistRetries - 1))),
                        'error_code' => 'result_persist_failed',
                        'error_message' => $failureMessage,
                    ], $lockToken, ['persisting'])) return;
                    self::updateTask((string)$attempt['task_kind'], intval($task['id']), [
                        'status' => 'persisting',
                        'phase' => 'persist_retry',
                        'progress' => 95,
                        'result_summary' => $detailCompositeRetry
                            ? '详情分段已保存，正在重试长图拼接，不会再次调用供应商。'
                            : '结果保存失败，等待自动补偿。',
                        'fail_reason' => $failureMessage,
                    ], ['persisting']);
                } else {
                    $traceProvider = self::sanitizeProviderResult($result, $interfaceSecrets, true);
                    if ($detailCompositeRetry) {
                        self::finishDetailCompositeManualReview(
                            $attempt,
                            $task,
                            $failureMessage,
                            $lockToken
                        );
                        return;
                    }
                    if (self::finishLegacyImageBatchBillingManualReview(
                        $attempt,
                        $task,
                        $failureMessage,
                        $lockToken
                    )) {
                        return;
                    }
                    if (!self::updateAttempt($attemptId, [
                        'status' => 'failed',
                        'persist_retry_count' => $persistRetries,
                        'error_code' => 'result_persist_failed',
                        'error_message' => $failureMessage,
                        'normalized_result' => self::json(['provider' => array_diff_key($traceProvider, ['raw' => true])]),
                        'finish_time' => time(),
                    ], $lockToken, ['persisting'])) return;
                    self::updateTask((string)$attempt['task_kind'], intval($task['id']), ['status' => 'failed', 'phase' => 'failed', 'result_summary' => 'AI 结果保存失败。', 'fail_reason' => $failureMessage], ['persisting']);
                }
            }
            return;
        }
        if (in_array($status, ['queued', 'processing', 'submitting'], true)) {
            $poll = intval($attempt['poll_count']) + 1;
            $delay = self::POLL_DELAYS[min($poll - 1, count(self::POLL_DELAYS) - 1)];
            if (!self::updateAttempt($attemptId, ['status' => 'processing', 'poll_count' => $poll, 'next_action_time' => time() + $delay], $lockToken, self::ACTIVE)) return;
            self::updateTask((string)$attempt['task_kind'], intval($task['id']), ['status' => 'processing', 'phase' => 'processing', 'progress' => max(1, intval($attempt['progress'] ?? 0), intval($result['progress'] ?? 0)), 'result_summary' => 'AI 任务处理中。'], self::ACTIVE);
            return;
        }
        $error = is_array($result['error'] ?? null) ? $result['error'] : [];
        self::finishFailed($attempt, $task, (string)($error['code'] ?? 'provider_failed'), (string)($error['message'] ?? '供应商任务失败'), !empty($error['retryable']), $lockToken);
    }

    /**
     * A legacy/whole-batch multi-image task may already own one reservation while
     * generic persistence is not atomic across N remote downloads/uploads: rows
     * 1..k can be durable when row k+1 exhausts its retries. Never refund the whole
     * reservation while those rows remain downloadable. This is provider-agnostic
     * so an incomplete/missing historical template snapshot cannot bypass the guard.
     */
    private static function finishLegacyImageBatchBillingManualReview(
        array $attempt,
        array $task,
        string $message,
        string $lockToken
    ): bool {
        $expected = max(1, intval($task['generate_count'] ?? 1));
        if ((string)($attempt['task_kind'] ?? '') !== 'generation'
            || (string)($task['kind'] ?? '') !== 'image'
            || $expected < 2
            || TaskBillingService::hasGenerationUnitBilling(intval($task['id'] ?? 0))) {
            return false;
        }
        $taskId = intval($task['id'] ?? 0);
        $tenantId = intval($task['tenant_id'] ?? 0);
        $durable = intval(Db::name('ed_generation_result')
            ->where('tenant_id', $tenantId)
            ->where('task_id', $taskId)
            ->where('result_type', 'image')
            ->where('status', 'succeeded')
            ->where('delete_time', 0)
            ->count());
        if ($durable <= 0) return false;

        try {
            $completed = Db::transaction(function () use (
                $attempt,
                $taskId,
                $tenantId,
                $expected,
                $message,
                $lockToken
            ): bool {
                $attemptId = intval($attempt['id'] ?? 0);
                $lockedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->lock(true)
                    ->find();
                if (!$lockedAttempt || !in_array((string)($lockedAttempt['status'] ?? ''), self::ACTIVE, true)) {
                    return false;
                }
                $lockedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->where('tenant_id', $tenantId)
                    ->lock(true)
                    ->find();
                if (!$lockedTask || !in_array((string)($lockedTask['status'] ?? ''), self::ACTIVE, true)) {
                    return false;
                }
                $savedRows = Db::name('ed_generation_result')
                    ->where('tenant_id', $tenantId)
                    ->where('task_id', $taskId)
                    ->where('result_type', 'image')
                    ->where('status', 'succeeded')
                    ->where('delete_time', 0)
                    ->lock(true)
                    ->field('id')
                    ->select()
                    ->toArray();
                $savedCount = count($savedRows);
                if ($savedCount <= 0) return false;

                $now = time();
                $changedTask = Db::name('ed_generation_task')
                    ->where('id', $taskId)
                    ->where('status', (string)$lockedTask['status'])
                    ->update([
                        'status' => 'failed',
                        'phase' => 'billing_manual_review',
                        'quota_status' => 'manual_review',
                        'result_summary' => '已保留 ' . min($expected, $savedCount) . '/' . $expected
                            . ' 张图片；旧版整批预占与实际结果不一致，已转人工核对，不会自动全额退款。',
                        'fail_reason' => substr($message, 0, 512),
                        'update_time' => $now,
                    ]);
                if ($changedTask !== 1) throw new RuntimeException('旧版多图人工核对任务状态已变化');
                $changedAttempt = Db::name('ed_ai_execution_attempt')
                    ->where('id', $attemptId)
                    ->where('lock_token', $lockToken)
                    ->where('status', (string)$lockedAttempt['status'])
                    ->update([
                        'status' => 'failed',
                        'error_code' => 'legacy_image_batch_billing_manual_review',
                        'error_message' => substr($message, 0, 512),
                        'lock_token' => '',
                        'locked_until' => 0,
                        'finish_time' => $now,
                        'update_time' => $now,
                    ]);
                if ($changedAttempt !== 1) throw new RuntimeException('旧版多图人工核对执行状态已变化');
                return true;
            });
        } catch (\Throwable $e) {
            // Do not fall through to generic failed settlement: that would refund
            // the whole legacy reservation while durable images remain. Leaving
            // the attempt active makes the scheduled worker retry this transition.
            Log::error('ecom_design legacy image batch manual review failed: ' . self::safeFailureMessage($e->getMessage()));
            return true;
        }
        if ($completed) {
            $terminalTask = self::task('generation', $taskId);
            if ($terminalTask) NotificationService::notifyTask('generation', $terminalTask, 'failed');
            return true;
        }
        // Losing the execution lease means another terminal owner won the race;
        // this worker must not perform an independent refund.
        return true;
    }

    private static function finishFailed(array $attempt, array $task, string $code, string $message, bool $retryable, string $lockToken): void
    {
        $code = self::safeFailureCode($code);
        $maxRetries = 0;
        $secrets = [];
        try {
            $interface = self::interface(intval($attempt['tenant_id']), (string)$attempt['interface_code'], false);
            $maxRetries = max(0, intval($interface['max_retries'] ?? 0));
            $secrets = self::interfaceSecrets($interface);
        } catch (\Throwable) {
            // 配置被异常移除时必须进入终态，不能在 finishFailed 内再次抛出并无限续租。
            $retryable = false;
            $message .= '；任务使用的接口配置已不存在';
        }
        $message = self::safeFailureMessage($message, '任务执行失败', $secrets);
        if ($retryable && intval($attempt['retry_count']) < $maxRetries) {
            $retry = intval($attempt['retry_count']) + 1;
            $resumeStatus = empty($attempt['external_task_id']) ? 'queued' : 'processing';
            if (!self::updateAttempt(intval($attempt['id']), ['status' => $resumeStatus, 'retry_count' => $retry, 'next_action_time' => time() + min(300, 5 * (3 ** ($retry - 1))), 'error_code' => $code, 'error_message' => substr($message, 0, 512)], $lockToken, self::ACTIVE)) return;
            self::updateTask((string)$attempt['task_kind'], intval($task['id']), ['status' => $resumeStatus, 'phase' => 'retry_wait', 'result_summary' => empty($attempt['external_task_id']) ? '接口暂时不可用，等待重新提交。' : '查询暂时不可用，等待继续查询原任务。', 'fail_reason' => substr($message, 0, 512)], self::ACTIVE);
            return;
        }
        if (self::hasCompletePersistedDetailSegments($attempt, $task)) {
            self::finishDetailCompositeManualReview($attempt, $task, $message, $lockToken);
            return;
        }
        // All terminal failure paths converge here, including timeout, removed
        // interface configuration and unexpected worker exceptions. A whole-batch
        // multi-image task may already have durable rows from generic persistence;
        // freeze its whole-batch reservation before fallback or generic failed
        // settlement can refund it in full.
        if (self::finishLegacyImageBatchBillingManualReview(
            $attempt,
            $task,
            $message,
            $lockToken
        )) {
            return;
        }
        $hasUnitBilling = (string)($attempt['task_kind'] ?? '') === 'generation'
            && TaskBillingService::hasGenerationUnitBilling(intval($task['id'] ?? 0));
        $hasConsumedUnits = $hasUnitBilling
            && TaskBillingService::hasConsumedGenerationUnits(intval($task['id'] ?? 0));
        $savedCount = 0;
        $expectedCount = max(1, intval($task['generate_count'] ?? 1));
        if ($hasConsumedUnits) {
            try {
                $savedCount = count(ResultPersistenceService::persistedBatchImages(
                    $task,
                    (string)($attempt['public_id'] ?? '')
                ));
            } catch (\Throwable) {
                $savedCount = intval(Db::name('ed_generation_unit_billing')
                    ->where(['task_id' => intval($task['id'] ?? 0), 'status' => 'consumed'])
                    ->count());
            }
            $savedCount = min($expectedCount, max(1, $savedCount));
        }
        if ($retryable && $hasConsumedUnits) {
            // 兜底 attempt 会按任务总数重新生成，部分结果已经落库并收费时禁止切换，
            // 避免为已成功图片重复生成、重复结算。
            $retryable = false;
            $message .= '；已成功图片已保留并按张结算，停止创建整批兜底任务';
        }
        $fallback = trim((string)($task['fallback_model_code'] ?? ''));
        if ($retryable && $fallback !== '' && $fallback !== (string)$attempt['model_code']) {
            try {
                $tenantId = intval($attempt['tenant_id']);
                // 锁顺序必须与后台配置写入保持一致：先租户配置命名锁，再开启事务并按
                // attempt -> task 加行锁。旧 attempt 终态化与新 queued attempt 插入在
                // 同一事务完成，删除配置永远不会观察到两者之间的“无活动任务”空窗。
                $switched = AiInterfaceResourceService::withConfigurationLock(
                    $tenantId,
                    function () use (
                        $tenantId,
                        $fallback,
                        $attempt,
                        $task,
                        $hasUnitBilling,
                        $code,
                        $message,
                        $lockToken
                    ): bool {
                        $model = self::model($tenantId, $fallback);
                        $fallbackInterface = self::interface(
                            $tenantId,
                            (string)$model['interface_code'],
                            true
                        );
                        if ($hasUnitBilling
                            && ProviderParameterGuard::imageCountMode($fallbackInterface) !== 'serial_single') {
                            throw new RuntimeException('逐张计费多图任务不能切换到整批生成兜底接口');
                        }
                        AiInterfaceResourceService::assertModelCompatible($fallbackInterface, $model);
                        ProviderParameterGuard::sanitizeForExecution(
                            self::decode($task['request_payload'] ?? ''),
                            self::decode($task['execution_snapshot'] ?? ''),
                            $model,
                            $fallbackInterface
                        );

                        return Db::transaction(function () use (
                            $tenantId,
                            $fallback,
                            $attempt,
                            $task,
                            $model,
                            $fallbackInterface,
                            $code,
                            $message,
                            $lockToken
                        ): bool {
                            $ownedAttempt = Db::name('ed_ai_execution_attempt')
                                ->where('id', intval($attempt['id']))
                                ->where('tenant_id', $tenantId)
                                ->where('lock_token', $lockToken)
                                ->whereIn('status', self::ACTIVE)
                                ->lock(true)
                                ->find();
                            if (!$ownedAttempt) return false;

                            $taskKind = (string)$attempt['task_kind'];
                            $taskId = intval($task['id']);
                            $ownedTask = Db::name(self::taskTable($taskKind))
                                ->where('id', $taskId)
                                ->where('tenant_id', $tenantId)
                                ->whereIn('status', self::ACTIVE)
                                ->lock(true)
                                ->find();
                            if (!$ownedTask) return false;

                            $repricing = $taskKind === 'generation'
                                ? TaskBillingService::repriceGenerationTaskLocked($ownedTask, $fallback)
                                : [];

                            $next = intval($ownedAttempt['attempt_no']) + 1;
                            $publicId = bin2hex(random_bytes(16));
                            $token = self::callbackToken($publicId);
                            $now = time();
                            $changedAttempt = Db::name('ed_ai_execution_attempt')
                                ->where('id', intval($ownedAttempt['id']))
                                ->where('tenant_id', $tenantId)
                                ->where('lock_token', $lockToken)
                                ->whereIn('status', self::ACTIVE)
                                ->update([
                                    'status' => 'failed',
                                    'error_code' => $code,
                                    'error_message' => substr($message, 0, 512),
                                    'finish_time' => $now,
                                    'update_time' => $now,
                                ]);
                            if (intval($changedAttempt) !== 1) {
                                throw new RuntimeException('主模型执行状态已变化，停止创建兜底任务');
                            }

                            $inserted = Db::name('ed_ai_execution_attempt')->insert([
                                'tenant_id' => $tenantId, 'public_id' => $publicId,
                                'task_kind' => $taskKind, 'task_id' => $taskId, 'attempt_no' => $next,
                                'model_code' => $fallback, 'interface_code' => (string)$model['interface_code'],
                                'template_code' => (string)$fallbackInterface['template_code'],
                                'operation_region' => (string)$fallbackInterface['operation_region'],
                                'external_task_id' => '', 'callback_token_hash' => hash('sha256', $token),
                                'status' => 'queued', 'progress' => 0, 'retry_count' => 0, 'poll_count' => 0,
                                'next_action_time' => $now,
                                'deadline_time' => $now + (($task['kind'] ?? '') === 'video' ? 3600 : 900),
                                'lock_token' => '', 'locked_until' => 0, 'request_snapshot' => '{}',
                                'response_snapshot' => '{}', 'normalized_result' => '{}', 'error_code' => '',
                                'error_message' => '', 'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
                            ]);
                            if (intval($inserted) !== 1) {
                                throw new RuntimeException('兜底任务创建失败，本次切换已回滚');
                            }
                            if (!self::updateTask($taskKind, $taskId, array_merge([
                                'status' => 'queued', 'phase' => 'fallback_queued',
                                'model_code' => $fallback, 'interface_code' => (string)$model['interface_code'],
                                'progress' => 0, 'result_summary' => '主模型失败，已切换兜底模型。',
                                'fail_reason' => substr($message, 0, 512),
                            ], $repricing), self::ACTIVE)) {
                                throw new RuntimeException('任务状态已变化，兜底切换已回滚');
                            }
                            return true;
                        });
                    }
                );
                if (!$switched) return;
                return;
            } catch (\Throwable $e) {
                $failureMessage = self::safeFailureMessage($e->getMessage(), '兜底接口不符合当前运营要求');
                if (!self::updateAttempt(intval($attempt['id']), ['status' => 'failed', 'error_code' => 'fallback_not_compliant', 'error_message' => $failureMessage, 'finish_time' => time()], $lockToken, self::ACTIVE)) return;
                self::updateTask((string)$attempt['task_kind'], intval($task['id']), ['status' => 'failed', 'phase' => 'failed', 'result_summary' => '主模型失败，当前运营模式禁止使用兜底接口。', 'fail_reason' => $failureMessage], self::ACTIVE);
                return;
            }
        }
        if (!self::updateAttempt(intval($attempt['id']), ['status' => 'failed', 'error_code' => $code, 'error_message' => substr($message, 0, 512), 'finish_time' => time()], $lockToken, self::ACTIVE)) return;
        $latestTask = self::task((string)$attempt['task_kind'], intval($task['id']));
        $billingManualReview = (string)($latestTask['quota_status'] ?? $task['quota_status'] ?? '') === 'manual_review';
        $terminalSummary = $hasConsumedUnits
            ? '已保留 ' . $savedCount . '/' . $expectedCount . ' 张图片，按 ' . $savedCount . ' 张计费；后续图片失败，已停止整批重做。'
            : 'AI 任务执行失败。';
        if ($billingManualReview) {
            $terminalSummary = (preg_replace('/[。；;]+$/u', '', $terminalSummary) ?? $terminalSummary)
                . '；计费异常已转人工核对，不会自动退款或重复扣费。';
        }
        self::updateTask((string)$attempt['task_kind'], intval($task['id']), [
            'status' => 'failed',
            'phase' => $billingManualReview ? 'billing_manual_review' : ($hasConsumedUnits ? 'partial_failed' : 'failed'),
            'result_summary' => $terminalSummary,
            'fail_reason' => substr($message, 0, 512),
        ], self::ACTIVE);
    }

    private static function context(
        array $task,
        array $model,
        array $attempt,
        array $detailSegment = [],
        array $interface = []
    ): array
    {
        $params = self::decode($task['request_payload'] ?? '');
        $snapshot = self::decode($task['execution_snapshot'] ?? '');
        if (!$interface) {
            $interface = self::interface(
                intval($task['tenant_id'] ?? 0),
                (string)($attempt['interface_code'] ?? ''),
                false
            );
        }
        $guarded = ProviderParameterGuard::sanitizeForExecution($params, $snapshot, $model, $interface);
        $params = $guarded['request_params'];
        $params = SourceAssetGuard::providerParams(
            $params,
            intval($task['tenant_id'] ?? 0),
            intval($task['user_id'] ?? 0)
        );
        foreach ($guarded['provider_options'] as $key => $value) {
            $params[$key] = $value;
        }
        $prompt = (string)($snapshot['prompt'] ?? $params['prompt'] ?? '');
        if (DetailPageImageService::isDetailTask($task)) {
            $segments = DetailPageImageService::assertSegments([
                'detail_segments' => $task['detail_segments'] ?? $params['detail_segments'] ?? [],
                'material_type' => 'detail_page',
            ]);
            $snapshotSegments = DetailPageImageService::segments($snapshot['provider_policy']['detail_segments'] ?? []);
            if ($segments !== $snapshotSegments) {
                throw new RuntimeException('[nonretryable]详情分段与已计费任务快照不一致');
            }
            $params['detail_segments'] = $segments;
            $params['mode'] = 'segment_generate';
            $copy = is_array($snapshot['detail_copy'] ?? null) ? $snapshot['detail_copy'] : [];
            if ($detailSegment) {
                $code = (string)($detailSegment['code'] ?? '');
                $params['generate_count'] = 1;
                $params['count'] = 1;
                $params['detail_segment_code'] = $code;
                $params['detail_segment_index'] = intval($detailSegment['index'] ?? 1);
                $params['detail_segment_total'] = intval($detailSegment['total'] ?? count($segments));
                $prompt = DetailPageImageService::segmentPrompt(
                    $prompt,
                    $code,
                    intval($detailSegment['index'] ?? 1),
                    intval($detailSegment['total'] ?? count($segments)),
                    $copy
                );
            } else {
                $params['generate_count'] = count($segments);
                $params['count'] = count($segments);
                $prompt = DetailPageImageService::appendSegmentPlan($prompt, $segments, $copy);
            }
        }
        return [
            'model_name' => (string)($model['model_name'] ?? ''), 'model_type' => (string)($model['model_type'] ?? ''),
            'prompt' => $prompt, 'negative_prompt' => (string)($snapshot['negative_prompt'] ?? ''),
            'params' => $params,
            'provider_policy' => (array)($guarded['provider_policy'] ?? []),
            'callback_url' => self::callbackUrl((string)$attempt['public_id']),
        ];
    }

    private static function attemptTemplateCode(array $attempt, array $interface): string
    {
        $code = strtolower(trim((string)($attempt['template_code'] ?? '')));
        return $code !== '' ? $code : strtolower(trim((string)($interface['template_code'] ?? '')));
    }

    private static function callbackUrl(string $publicId): string
    {
        $host = rtrim((string)config('app.app_host'), '/');
        return $host === '' ? '' : $host . '/api/app.ecom_design.ai_callback/notify?attempt=' . rawurlencode($publicId) . '&token=' . rawurlencode(self::callbackToken($publicId));
    }

    private static function callbackContext(array $attempt, array $task = []): array
    {
        if (!$task) {
            $task = self::task((string)($attempt['task_kind'] ?? ''), intval($attempt['task_id'] ?? 0));
        }
        return [
            'params' => self::decode($task['request_payload'] ?? ''),
            'callback_url' => self::callbackUrl((string)($attempt['public_id'] ?? '')),
        ];
    }

    private static function callbackToken(string $publicId): string
    {
        $secret = (string)config('project.unique_identification') . '|' . (string)config('database.connections.mysql.password');
        if (trim($secret, '|') === '') $secret = (string)config('app.app_host') . '|ecom-design-callback';
        return hash_hmac('sha256', $publicId, $secret);
    }

    private static function task(string $kind, int $id): array { return Db::name(self::taskTable($kind))->where('id', $id)->find() ?: []; }
    private static function taskTable(string $kind): string { return $kind === 'analysis' ? 'ed_analysis_task' : 'ed_generation_task'; }
    private static function updateTask(string $kind, int $id, array $data, array $expectedStatuses = []): bool
    {
        $data['update_time'] = time();
        $query = Db::name(self::taskTable($kind))->where('id', $id);
        if ($expectedStatuses) $query->whereIn('status', $expectedStatuses);
        if ($query->update($data) < 1) return false;
        $status = (string)($data['status'] ?? '');
        if (in_array($status, ['succeeded', 'failed', 'cancelled'], true)) self::settleTerminalTask($kind, $id, $status);
        return true;
    }

    private static function settleTerminalTask(string $kind, int $id, string $status): void
    {
        $task = self::task($kind, $id);
        if ($task) {
            try {
                TaskBillingService::settle($kind, $id, $status === 'succeeded');
            } catch (\Throwable $e) {
                Log::error('ecom_design task billing settle failed: ' . self::safeFailureMessage($e->getMessage()));
                // The outbox payload is immutable once inserted. Do not enqueue a
                // refund/partial-settlement message before billing reaches a known
                // state; reconcileTerminalBilling will retry and notify afterwards.
                return;
            }
            // Settlement may promote a terminal task to billing_manual_review.
            // Build the durable outbox payload from that final state, not from the
            // stale pre-settlement row that could incorrectly promise a refund.
            $task = self::task($kind, $id) ?: $task;
            NotificationService::notifyTask($kind, $task, $status);
        }
    }

    private static function reconcileTerminalBilling(int $limit): int
    {
        $reconciled = 0;
        foreach (['analysis' => 'ed_analysis_task', 'generation' => 'ed_generation_task'] as $kind => $table) {
            $rows = Db::name($table)
                ->whereIn('status', ['success', 'succeeded', 'failed', 'cancelled', 'canceled'])
                ->whereIn('quota_status', ['reserved', 'partial_reserved'])
                ->order('update_time', 'asc')
                ->limit(max(1, min(100, $limit)))
                ->field('id,status')
                ->select()
                ->toArray();
            foreach ($rows as $row) {
                try {
                    $succeeded = in_array((string)($row['status'] ?? ''), ['success', 'succeeded'], true);
                    TaskBillingService::settle($kind, intval($row['id']), $succeeded);
                    $pendingUnit = $kind === 'generation'
                        && TaskBillingService::hasGenerationUnitBilling(intval($row['id']))
                        && (bool)Db::name('ed_generation_unit_billing')
                            ->where(['task_id' => intval($row['id']), 'status' => 'reserved'])
                            ->count();
                    $remaining = Db::name($table)->where('id', intval($row['id']))->value('quota_status');
                    if (!$pendingUnit && !in_array((string)$remaining, ['reserved', 'partial_reserved'], true)) {
                        $reconciled++;
                    }
                    $terminalTask = Db::name($table)->where('id', intval($row['id']))->find() ?: [];
                    if ($terminalTask) {
                        NotificationService::notifyTask($kind, $terminalTask, (string)($row['status'] ?? ''));
                    }
                } catch (\Throwable $e) {
                    Log::error('ecom_design terminal billing reconcile failed kind=' . $kind . ' id=' . intval($row['id']) . ' error=' . self::safeFailureMessage($e->getMessage()));
                }
            }
        }
        return $reconciled;
    }

    private static function updateAttempt(int $id, array $data, string $lockToken, array $expectedStatuses = []): bool
    {
        if ($lockToken === '') return false;
        $data['update_time'] = time();
        $query = Db::name('ed_ai_execution_attempt')->where('id', $id)->where('lock_token', $lockToken);
        if ($expectedStatuses) $query->whereIn('status', $expectedStatuses);
        $updated = $query->update($data);
        if ($updated > 0) return true;

        $owned = Db::name('ed_ai_execution_attempt')->where('id', $id)->where('lock_token', $lockToken);
        if ($expectedStatuses) $owned->whereIn('status', $expectedStatuses);
        return (bool)$owned->count();
    }

    private static function renewAttemptLease(int $id, string $lockToken, array $expectedStatuses = []): bool
    {
        if ($lockToken === '') return false;
        $query = Db::name('ed_ai_execution_attempt')->where('id', $id)->where('lock_token', $lockToken);
        if ($expectedStatuses) $query->whereIn('status', $expectedStatuses);
        $updated = $query->update([
            'locked_until' => time() + self::WORKER_LEASE_SECONDS,
            'update_time' => time(),
        ]);
        if ($updated > 0) return true;

        $owned = Db::name('ed_ai_execution_attempt')->where('id', $id)->where('lock_token', $lockToken);
        if ($expectedStatuses) $owned->whereIn('status', $expectedStatuses);
        return (bool)$owned->count();
    }

    private static function parallelOrchestrationState(array $attempt): array
    {
        $stored = self::decode($attempt['normalized_result'] ?? '');
        foreach (['detail_parallel_orchestration', 'image_batch_parallel_orchestration'] as $key) {
            if (is_array($stored[$key] ?? null) && is_array($stored[$key]['units'] ?? null)) {
                return $stored[$key];
            }
        }
        return [];
    }

    private static function parallelCancellationTargets(array $attempt): array
    {
        $state = self::parallelOrchestrationState($attempt);
        if (!$state) return [];
        $targets = [];
        foreach ((array)$state['units'] as $unit) {
            if (!is_array($unit)
                || !in_array((string)($unit['status'] ?? ''), ['submitting', 'processing'], true)) continue;
            $externalId = trim((string)($unit['external_task_id'] ?? ''));
            if ($externalId === '') continue;
            $targets[$externalId] = [
                'external_task_id' => $externalId,
                'interface_code' => trim((string)($unit['interface_code'] ?? $attempt['interface_code'] ?? '')),
            ];
        }
        return array_values($targets);
    }

    private static function parallelHasAmbiguousSubmission(array $attempt): bool
    {
        $state = self::parallelOrchestrationState($attempt);
        if (!$state) return false;
        foreach ((array)$state['units'] as $unit) {
            if (is_array($unit)
                && (string)($unit['status'] ?? '') === 'submitting'
                && trim((string)($unit['external_task_id'] ?? '')) === '') return true;
        }
        return false;
    }

    private static function isSafeImageBatchBetweenUnitsCancellation(array $attempt, array $task): bool
    {
        if ((string)($attempt['task_kind'] ?? '') !== 'generation'
            || (string)($task['kind'] ?? '') !== 'image'
            || max(1, intval($task['generate_count'] ?? 1)) < 2
            || (string)($attempt['status'] ?? '') !== 'processing'
            || trim((string)($attempt['external_task_id'] ?? '')) !== ''
            || (string)($attempt['error_code'] ?? '') === 'image_unit_billing_pending') {
            return false;
        }
        $parallelState = self::parallelOrchestrationState($attempt);
        if ($parallelState) {
            if (self::parallelHasAmbiguousSubmission($attempt)
                || self::parallelCancellationTargets($attempt)) return false;
        }
        $stored = self::decode($attempt['normalized_result'] ?? '');
        if (!$parallelState) {
            $state = is_array($stored['image_batch_orchestration'] ?? null)
                ? $stored['image_batch_orchestration']
                : [];
            if (intval($state['expected_count'] ?? 0) !== max(1, intval($task['generate_count'] ?? 1))
                || trim((string)($state['current_external_task_id'] ?? '')) !== ''
                || ($state['submitting_index'] ?? null) !== null) {
                return false;
            }
        }
        try {
            $persisted = ResultPersistenceService::persistedBatchImages(
                $task,
                (string)($attempt['public_id'] ?? '')
            );
            if (!$persisted) return false;
            foreach ($persisted as $saved) {
                $batchIndex = intval($saved['batch_index'] ?? -1);
                $resultId = intval($saved['id'] ?? 0);
                if ($batchIndex < 0 || $resultId <= 0) return false;
                $consumed = Db::name('ed_generation_unit_billing')
                    ->where([
                        'task_id' => intval($task['id'] ?? 0),
                        'unit_index' => $batchIndex,
                        'result_id' => $resultId,
                        'status' => 'consumed',
                    ])
                    ->count();
                if (!$consumed) return false;
            }
        } catch (\Throwable) {
            return false;
        }
        return true;
    }

    private static function releaseCancellationLease(int $id, string $cancelToken): void
    {
        Db::name('ed_ai_execution_attempt')->where('id', $id)->where('lock_token', $cancelToken)->update([
            'lock_token' => '',
            'locked_until' => 0,
            'update_time' => time(),
        ]);
    }

    /**
     * Worker 在真正提交供应商前再次幂等确认套餐额度或积分已预占。
     * 新任务通常已在创建阶段预占；历史 queued 任务会在这里补做统一结算预占。
     */
    private static function ensureBillingReserved(string $taskKind, array $task): void
    {
        Db::transaction(function () use ($taskKind, $task): void {
            $table = self::taskTable($taskKind);
            $locked = Db::name($table)->where('id', intval($task['id']))->lock(true)->find();
            if (!$locked || (string)($locked['status'] ?? '') !== 'queued') {
                throw new RuntimeException('任务状态已变化，停止提交供应商');
            }
            $quotaStatus = (string)($locked['quota_status'] ?? '');
            if ($taskKind === 'generation'
                && TaskBillingService::hasGenerationUnitBilling(intval($locked['id']))) {
                // 逐张任务由子计费单负责当前图片的预占与结算；partial 状态
                // 不能回退到任务级全量预占，否则 Worker 重入会重复扣费。
                return;
            }
            if ($quotaStatus === 'reserved'
                && (string)($locked['billing_mode'] ?? 'package') === 'package'
                && (trim((string)($locked['quota_package_code'] ?? '')) === ''
                    || intval($locked['quota_entitlement_revision'] ?? 0) <= 0)) {
                Db::name($table)->where('id', intval($locked['id']))->where('quota_status', 'reserved')->update([
                    'quota_status' => 'manual_review',
                    'update_time' => time(),
                ]);
                throw new RuntimeException('历史任务缺少套餐预占版本，已停止提交并转人工核对');
            }
            if (!in_array($quotaStatus, ['reserved', 'consumed'], true)) {
                $quotaKind = $taskKind === 'analysis'
                    ? 'analysis'
                    : ((string)($locked['kind'] ?? '') === 'video' ? 'video' : 'generation');
                $amount = $taskKind === 'analysis' ? 1 : max(1, intval($locked['generate_count'] ?? 1));
                $reservation = TaskBillingService::reserveWithSnapshot(
                    intval($locked['tenant_id']),
                    intval($locked['user_id']),
                    $quotaKind,
                    $amount,
                    floatval($locked['estimated_credits'] ?? 0),
                    $taskKind,
                    (string)($locked['task_no'] ?? ''),
                    $taskKind === 'generation' ? intval($locked['id']) : 0,
                    $taskKind === 'analysis' ? intval($locked['id']) : 0
                );
                Db::name($table)->where('id', intval($locked['id']))->update([
                    'billing_mode' => (string)$reservation['mode'],
                    'quota_package_code' => (string)$reservation['package_code'],
                    'quota_entitlement_revision' => intval($reservation['entitlement_revision']),
                    'quota_status' => 'reserved',
                    'update_time' => time(),
                ]);
            }
        });
    }

    private static function interface(int $tenantId, string $code, bool $requireAvailable): array
    {
        // 接口凭据属于租户私有配置；系统租户只提供模板，绝不能作为业务租户的密钥兜底。
        $row = Db::name('ed_ai_interface')->where('tenant_id', $tenantId)->where('code', $code)->where('delete_time', 0)->order('id', 'desc')->find();
        if (!$row || ($requireAvailable && intval($row['status'] ?? 0) !== 1)) throw new RuntimeException('AI 接口不存在或已停用：' . $code);
        if ($requireAvailable) AiInterfaceResourceService::assertAvailable($row, $tenantId);
        return $row;
    }

    private static function model(int $tenantId, string $code): array
    {
        $row = Db::name('ed_ai_model')->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))->where('code', $code)->where('delete_time', 0)->order(['tenant_id' => 'desc', 'id' => 'desc'])->find();
        if (!$row || intval($row['status'] ?? 0) !== 1) throw new RuntimeException('AI 模型不存在或已停用：' . $code);
        return $row;
    }

    private static function bindTenant(int $tenantId): void
    {
        $tenant = Db::name('tenant')->where('id', $tenantId)->find() ?: [];
        request()->tenantId = $tenantId;
        request()->tenantSn = (string)($tenant['sn'] ?? $tenantId);
    }

    private static function unexpectedFailure(int $attemptId, string $lockToken, \Throwable $e): void
    {
        $attempt = Db::name('ed_ai_execution_attempt')->where('id', $attemptId)->where('lock_token', $lockToken)->find();
        if (!$attempt || !in_array((string)$attempt['status'], self::ACTIVE, true)) return;
        $task = self::task((string)$attempt['task_kind'], intval($attempt['task_id']));
        if ($task) {
            $message = $e->getMessage();
            $retryable = !str_starts_with($message, '[nonretryable]');
            if (!$retryable) $message = trim(substr($message, strlen('[nonretryable]')));
            self::finishFailed($attempt, $task, 'worker_exception', $message, $retryable, $lockToken);
            return;
        }
        self::updateAttempt($attemptId, [
            'status' => 'failed',
            'error_code' => 'task_missing',
            'error_message' => '任务记录不存在，执行已终止',
            'finish_time' => time(),
        ], $lockToken, self::ACTIVE);
    }

    private static function interfaceSecrets(array $interface): array
    {
        $extra = self::decode($interface['extra_config'] ?? '');
        $secrets = [
            $interface['api_key'] ?? '',
            $interface['secret_key'] ?? '',
            $extra['callback_secret'] ?? '',
        ];
        foreach ((array)($extra['headers'] ?? []) as $value) $secrets[] = $value;
        foreach ([
            $interface['base_url'] ?? '',
            $extra['edit_api_url'] ?? '',
            $extra['query_api_url'] ?? '',
            $extra['cancel_api_url'] ?? '',
        ] as $endpointUrl) {
            array_push($secrets, ...self::urlQuerySecrets((string)$endpointUrl));
        }
        return array_values(array_filter($secrets, static fn($value): bool => is_scalar($value) && strlen((string)$value) >= 4));
    }

    /**
     * 标准化结果中的文本、JSON、usage、error 会进入任务 trace 或业务结果，必须递归脱敏。
     * 媒体 URL/Base64 在持久化前保持可用；成功落盘后的 trace 只保留媒体类型标记。
     */
    private static function sanitizeProviderResult(
        array $result,
        array $secrets,
        bool $stripMaterializedMedia
    ): array {
        if (is_array($result['usage'] ?? null)) {
            $result['usage'] = self::redact($result['usage'], $secrets);
        }
        if (is_array($result['error'] ?? null)) {
            $result['error'] = self::redact($result['error'], $secrets);
        }
        $outputs = [];
        foreach ((array)($result['outputs'] ?? []) as $output) {
            if (!is_array($output)) continue;
            $type = strtolower(trim((string)($output['type'] ?? '')));
            if (in_array($type, ['image', 'video'], true)) {
                if ($stripMaterializedMedia) {
                    $outputs[] = [
                        'type' => $type,
                        'materialized' => true,
                        'segment_code' => (string)($output['segment_code'] ?? ''),
                        'segment_index' => intval($output['segment_index'] ?? 0),
                    ];
                } else {
                    $outputs[] = $output;
                }
                continue;
            }
            $outputs[] = self::redact($output, $secrets);
        }
        $result['outputs'] = $outputs;
        return $result;
    }

    private static function urlQuerySecrets(string $url): array
    {
        $query = parse_url(trim($url), PHP_URL_QUERY);
        if (!is_string($query) || $query === '') return [];
        $secrets = [];
        foreach (preg_split('/[&;]/', $query) ?: [] as $pair) {
            $offset = strpos($pair, '=');
            if ($offset === false) continue;
            $raw = substr($pair, $offset + 1);
            foreach ([$raw, rawurldecode(str_replace('+', ' ', $raw))] as $value) {
                $value = trim((string)$value);
                if ($value !== '') $secrets[$value] = true;
            }
        }
        return array_keys($secrets);
    }

    private static function redactSnapshotText(string $message, array $secrets = []): string
    {
        if ($message === '') return '';
        foreach ($secrets as $secret) {
            if (is_scalar($secret) && strlen((string)$secret) >= 4) {
                $message = str_replace((string)$secret, '***', $message);
            }
        }
        $message = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=:-]{4,}/i', '$1 ***', $message) ?? '';
        $message = preg_replace('/((?:authorization|proxy-authorization|x-api-key|api[-_ ]?key|access[-_ ]?token|secret|token|password|passwd|credential|cookie|session)\s*[:=]\s*)([^\s,;]+)/i', '$1***', $message) ?? '';
        $message = preg_replace('/([?&](?:api_?key|access_?token|token|secret|signature|sig|password)=)[^&\s]+/i', '$1***', $message) ?? '';
        $message = preg_replace('/([?&][^\s=&?#]+)=([^&#\s]*)/u', '$1=***', $message) ?? '';
        return preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message) ?? '';
    }

    private static function safeFailureMessage(
        string $message,
        string $fallback = '任务执行失败',
        array $secrets = []
    ): string
    {
        $message = trim($message);
        if ($message === '') $message = $fallback;
        $message = self::redactSnapshotText($message, $secrets);
        $message = trim((string)(preg_replace('/\s+/', ' ', $message) ?? $message));
        return $message !== '' ? mb_substr($message, 0, 512) : $fallback;
    }

    private static function safeFailureCode(string $code): string
    {
        $code = preg_replace('/[^A-Za-z0-9._:-]+/', '_', trim($code)) ?? '';
        return $code !== '' ? substr($code, 0, 64) : 'provider_failed';
    }

    private static function decode($value): array { if (is_array($value)) return $value; $data = json_decode((string)$value, true); return is_array($data) ? $data : []; }
    private static function json($value): string
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            throw new RuntimeException('[nonretryable]执行快照无法编码为 JSON');
        }
        if (strlen($encoded) > self::MAX_SNAPSHOT_BYTES) {
            // 截断 JSON 会留下不可解析快照并让 Worker 重置编排后重复提交，必须显式失败。
            throw new RuntimeException('[nonretryable]执行快照超过安全存储上限');
        }
        return $encoded;
    }
    private static function canonicalJson(array $value): string { ksort($value); return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    private static function redact(array $value, array $secrets = []): array { foreach ($value as $key => &$item) { if (preg_match('/key|secret|token|authorization|base64|b64|password|passwd|credential|cookie|session/i', (string)$key)) $item = '***'; elseif (is_array($item)) $item = self::redact($item, $secrets); elseif (is_string($item)) { $item = self::redactSnapshotText($item, $secrets); if (strlen($item) > 65536) $item = substr($item, 0, 65536) . '...[truncated]'; } } return $value; }
}
