<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;
use think\facade\Log;

/** Safely removes terminal task aggregates without orphaning attempts or billing. */
class TaskDeletionService
{
    private const TASK_TERMINAL = ['success', 'succeeded', 'completed', 'failed', 'cancelled', 'canceled'];
    private const ATTEMPT_TERMINAL = ['success', 'succeeded', 'completed', 'failed', 'cancelled', 'canceled'];

    public static function deleteGeneration(int $tenantId, array $ids, string $kind): void
    {
        self::deleteTasks('generation', $tenantId, $ids, $kind);
    }

    public static function deleteAnalysis(int $tenantId, array $ids): void
    {
        self::deleteTasks('analysis', $tenantId, $ids, '');
    }

    private static function deleteTasks(string $taskKind, int $tenantId, array $ids, string $generationKind): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($tenantId <= 0 || !$ids) {
            throw new RuntimeException('请选择要删除的任务');
        }
        $taskTable = $taskKind === 'analysis' ? 'ed_analysis_task' : 'ed_generation_task';

        $cleanupQueued = Db::transaction(function () use ($taskKind, $tenantId, $ids, $generationKind, $taskTable): int {
            $query = Db::name($taskTable)
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $ids)
                ->lock(true);
            if ($taskKind === 'generation') {
                $query->where('kind', $generationKind);
            }
            $tasks = $query->select()->toArray();
            if (count($tasks) !== count($ids)) {
                throw new RuntimeException('任务不存在、类型不符或不属于当前租户');
            }
            foreach ($tasks as $task) {
                if (!in_array((string)($task['status'] ?? ''), self::TASK_TERMINAL, true)) {
                    throw new RuntimeException('进行中的任务不能删除，请先取消并等待任务进入终态');
                }
            }

            $attempts = Db::name('ed_ai_execution_attempt')
                ->where('tenant_id', $tenantId)
                ->where('task_kind', $taskKind)
                ->whereIn('task_id', $ids)
                ->lock(true)
                ->select()
                ->toArray();
            foreach ($attempts as $attempt) {
                if (!in_array((string)($attempt['status'] ?? ''), self::ATTEMPT_TERMINAL, true)) {
                    throw new RuntimeException('任务仍有活动执行记录，暂不能删除');
                }
            }

            foreach ($tasks as $task) {
                $succeeded = in_array((string)$task['status'], ['success', 'succeeded', 'completed'], true);
                TaskBillingService::settle($taskKind, intval($task['id']), $succeeded);
                $settled = Db::name($taskTable)->where('id', intval($task['id']))->lock(true)->find() ?: [];
                $quotaStatus = (string)($settled['quota_status'] ?? '');
                $settledStatuses = $succeeded ? ['consumed'] : ['released', 'partial'];
                $legacyUntracked = $quotaStatus === ''
                    && trim((string)($settled['quota_package_code'] ?? '')) === ''
                    && intval($settled['quota_entitlement_revision'] ?? 0) === 0;
                if (!in_array($quotaStatus, $settledStatuses, true) && !$legacyUntracked) {
                    throw new RuntimeException('任务额度或积分结算状态不明确，已禁止删除，请先人工核对');
                }
                $terminalEvent = NotificationService::taskTerminalEvent((string)($settled['status'] ?? ''));
                $expectsNotification = $terminalEvent !== ''
                    && !($taskKind === 'analysis' && $terminalEvent === 'cancelled');
                if ($expectsNotification && !NotificationService::notifyTask($taskKind, $settled, $terminalEvent)) {
                    // Once the aggregate is physically removed, a reconciliation scan
                    // can no longer rebuild its payload. Require the durable outbox row.
                    throw new RuntimeException('任务终态通知待办尚未持久化，暂不能删除，请稍后重试');
                }
            }

            $attemptIds = array_values(array_filter(array_map(
                static fn(array $attempt): int => intval($attempt['id'] ?? 0),
                $attempts
            )));
            if ($attemptIds) {
                Db::name('ed_ai_callback_event')->whereIn('attempt_id', $attemptIds)->delete();
                Db::name('ed_ai_execution_attempt')->whereIn('id', $attemptIds)->delete();
            }
            $cleanupQueued = 0;
            if ($taskKind === 'analysis') {
                Db::name('ed_analysis_result')->where('tenant_id', $tenantId)->whereIn('task_id', $ids)->delete();
                Db::name('ed_analysis_source')->where('tenant_id', $tenantId)->whereIn('task_id', $ids)->delete();
            } else {
                $resultRows = Db::name('ed_generation_result')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('task_id', $ids)
                    ->field('file_url,thumb_url,cover_status')
                    ->lock(true)
                    ->select()
                    ->toArray();
                foreach ($resultRows as $resultRow) {
                    if ((string)($resultRow['cover_status'] ?? '') === 'processing') {
                        throw new RuntimeException('任务封面仍在生成，暂不能删除，请稍后重试');
                    }
                }
                // The queue insert commits atomically with the aggregate delete;
                // a crash after commit therefore cannot orphan storage cleanup.
                $cleanupQueued = StorageCleanupService::enqueueGenerationResults($tenantId, $resultRows);
                // Billing is financial audit evidence, not disposable task UI data.
                // Snapshot the identifiers and detach live task/result references so
                // deleted aggregates remain traceable without blocking future IDs.
                foreach ($tasks as $task) {
                    $taskId = intval($task['id'] ?? 0);
                    Db::name('ed_generation_unit_billing')
                        ->where('tenant_id', $tenantId)
                        ->where('task_id', $taskId)
                        ->update([
                            'archived_task_id' => $taskId,
                            'archived_task_no' => substr(trim((string)($task['task_no'] ?? '')), 0, 64),
                            'archived_result_id' => Db::raw('result_id'),
                            'task_id' => null,
                            'result_id' => null,
                            'archive_time' => time(),
                            'update_time' => time(),
                        ]);
                }
                Db::name('ed_generation_result')->where('tenant_id', $tenantId)->whereIn('task_id', $ids)->delete();
            }
            Db::name($taskTable)->where('tenant_id', $tenantId)->whereIn('id', $ids)->delete();
            return $cleanupQueued;
        });

        if ($taskKind === 'generation' && $cleanupQueued > 0) {
            try {
                StorageCleanupService::processPending(min(20, $cleanupQueued), $tenantId);
            } catch (\Throwable $e) {
                // Deletion is already committed; keep the durable queue for the
                // scheduled worker rather than reporting a false rollback.
                Log::error('ecom_design post-delete storage cleanup tenant=' . $tenantId . ' error=' . mb_substr($e->getMessage(), 0, 512));
            }
        }
    }
}
