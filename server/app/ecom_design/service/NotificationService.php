<?php
namespace app\ecom_design\service;

use think\facade\Db;
use think\facade\Log;
use Throwable;

class NotificationService
{
    private const TYPES = ['success', 'info', 'warning', 'error'];
    private const SOURCE_TYPES = ['generation', 'analysis', 'export', 'package'];
    private const EVENTS = ['succeeded', 'failed', 'cancelled', 'expiring'];
    private const ACTION_URLS = ['/works', '/history', '/analysis', '/account'];
    private const OUTBOX_RETRY_DELAYS = [5, 30, 120, 600, 1800];

    /**
     * 写入一条业务事件通知。唯一索引保证同一来源、同一事件只通知一次；
     * 通知属于辅助能力，写入失败不能反向改变已完成的业务任务状态。
     */
    public static function emit(
        int $tenantId,
        int $userId,
        string $sourceType,
        int $sourceId,
        string $event,
        string $type,
        string $title,
        string $content,
        string $actionUrl = ''
    ): bool {
        $sourceType = strtolower(trim($sourceType));
        $event = strtolower(trim($event));
        $type = strtolower(trim($type));
        if ($tenantId <= 0 || $userId <= 0 || $sourceId <= 0
            || !in_array($sourceType, self::SOURCE_TYPES, true)
            || !in_array($event, self::EVENTS, true)
            || !in_array($type, self::TYPES, true)) {
            return false;
        }

        $title = self::truncate(trim($title), 191);
        $content = self::truncate(trim($content), 512);
        if ($title === '' || $content === '') {
            return false;
        }

        $now = time();
        try {
            Db::name('ed_notification')->insert([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'content' => $content,
                'action_url' => self::safeActionUrl($actionUrl),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'event' => $event,
                'read_time' => 0,
                'create_time' => $now,
                'update_time' => $now,
                'delete_time' => 0,
            ]);
            return true;
        } catch (Throwable $e) {
            $message = strtolower($e->getMessage());
            if (!str_contains($message, 'duplicate') && !str_contains($message, '1062')) {
                try {
                    Log::warning(sprintf(
                        'ecom_design notification write failed tenant=%d user=%d source=%s:%d event=%s error=%s',
                        $tenantId,
                        $userId,
                        $sourceType,
                        $sourceId,
                        $event,
                        $e->getMessage()
                    ));
                } catch (Throwable) {
                    // 日志故障同样不能影响主任务终态。
                }
            }
            // 重复事件和通知基础设施异常都不能让主任务回滚或改写终态。
            return false;
        }
    }

    public static function notifyTask(string $taskKind, array $task, string $event): bool
    {
        $event = self::taskTerminalEvent($event);
        if ($event === '') {
            return false;
        }
        if ($taskKind === 'generation'
            && in_array((string)($task['phase'] ?? ''), ['partial_failed', 'partial_cancelled', 'billing_manual_review'], true)
            && !array_key_exists('result_count', $task)) {
            $task['result_count'] = self::generationResultCount($task);
        }
        $payload = self::taskNotification($taskKind, $task, $event);
        if (!$payload) {
            return false;
        }
        $outboxId = self::enqueueTaskNotification($task, $event, $payload);
        if ($outboxId <= 0) {
            return false;
        }
        // The durable outbox is the success boundary. Immediate delivery is only
        // a latency optimization; a later worker pass can safely retry it.
        self::dispatchOutbox($outboxId);
        return true;
    }

    /** Normalize legacy terminal spellings used by older task rows. */
    public static function taskTerminalEvent(string $status): string
    {
        $status = strtolower(trim($status));
        if (in_array($status, ['success', 'succeeded'], true)) return 'succeeded';
        if ($status === 'failed') return 'failed';
        if (in_array($status, ['cancelled', 'canceled'], true)) return 'cancelled';
        return '';
    }

    /**
     * Repair the crash window between a terminal task update and its outbox write,
     * then deliver pending rows. Notification and outbox unique keys make races safe.
     */
    public static function reconcileTerminalTasks(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $queued = 0;
        foreach (['analysis' => 'ed_analysis_task', 'generation' => 'ed_generation_task'] as $taskKind => $table) {
            $events = [
                'succeeded' => ['success', 'succeeded'],
                'failed' => ['failed'],
                'cancelled' => ['cancelled', 'canceled'],
            ];
            if ($taskKind === 'analysis') unset($events['cancelled']);
            foreach ($events as $event => $statuses) {
                $remaining = $limit - $queued;
                if ($remaining <= 0) break 2;
                try {
                    $join = "notice.tenant_id = task.tenant_id"
                        . " AND notice.user_id = task.user_id"
                        . " AND notice.source_type = '" . $taskKind . "'"
                        . " AND notice.source_id = task.id"
                        . " AND notice.event = '" . $event . "'";
                    $rows = Db::name($table)->alias('task')
                        ->leftJoin('ed_notification_outbox notice', $join)
                        ->whereIn('task.status', $statuses)
                        ->where('task.tenant_id', '>', 0)
                        ->where('task.user_id', '>', 0)
                        ->where('task.delete_time', 0)
                        // Billing reconciliation runs before this scan. A task that
                        // still owns unresolved reservations must not create an
                        // immutable notification with a premature refund promise.
                        ->whereNotIn('task.quota_status', ['reserved', 'partial_reserved'])
                        ->whereNull('notice.id')
                        ->field('task.*')
                        ->order('task.update_time', 'asc')
                        ->limit($remaining)
                        ->select()
                        ->toArray();
                    foreach ($rows as $task) {
                        if (self::notifyTask($taskKind, $task, $event)) $queued++;
                    }
                } catch (Throwable $e) {
                    self::logFailure('terminal notification reconcile', $e);
                }
            }
        }
        return ['queued' => $queued, 'delivered' => self::processPending($limit)];
    }

    /** Retry durable terminal task notifications that were not delivered inline. */
    public static function processPending(int $limit = 100): int
    {
        $delivered = 0;
        try {
            $ids = Db::name('ed_notification_outbox')
                ->where('status', 'pending')
                ->where('next_retry_time', '<=', time())
                ->order('next_retry_time', 'asc')
                ->order('id', 'asc')
                ->limit(max(1, min(500, $limit)))
                ->column('id');
        } catch (Throwable $e) {
            self::logFailure('notification outbox select', $e);
            return 0;
        }
        foreach ($ids as $id) {
            if (self::dispatchOutbox(intval($id))) $delivered++;
        }
        return $delivered;
    }

    public static function notifyExport(array $record, string $event): bool
    {
        if (!in_array($event, ['succeeded', 'failed'], true)) {
            return false;
        }
        $name = self::truncate(trim((string)($record['name'] ?? '')) ?: '本次导出', 80);
        $ready = $event === 'succeeded';
        return self::emit(
            intval($record['tenant_id'] ?? 0),
            intval($record['user_id'] ?? 0),
            'export',
            intval($record['id'] ?? 0),
            $event,
            $ready ? 'success' : 'error',
            $ready ? '导出包已完成' : '导出包生成失败',
            $ready
                ? '“' . $name . '”已打包完成。'
                : '“' . $name . '”打包失败。'
        );
    }

    private static function taskNotification(string $taskKind, array $task, string $event): array
    {
        if (!in_array($event, ['succeeded', 'failed', 'cancelled'], true)) {
            return [];
        }
        $taskNo = self::truncate(trim((string)($task['task_no'] ?? '')), 80);
        $suffix = $taskNo !== '' ? '（' . $taskNo . '）' : '';
        $succeeded = $event === 'succeeded';
        if ($taskKind === 'analysis') {
            if ($event === 'cancelled') {
                return [];
            }
            return [
                'source_type' => 'analysis',
                'type' => $succeeded ? 'success' : 'error',
                'title' => $succeeded ? '智能分析已完成' : '智能分析失败',
                'content' => $succeeded
                    ? '分析任务' . $suffix . '已完成，可进入智能分析查看报告。'
                    : '分析任务' . $suffix . '执行失败，可进入智能分析查看详情。',
                'action_url' => '/analysis',
            ];
        }
        if ($taskKind !== 'generation') {
            return [];
        }
        $isVideo = (string)($task['kind'] ?? '') === 'video';
        $label = $isVideo ? '短视频生成' : '商品素材生成';
        $phase = trim((string)($task['phase'] ?? ''));
        $partial = ($event === 'failed' && $phase === 'partial_failed')
            || ($event === 'cancelled' && $phase === 'partial_cancelled');
        if ($event === 'failed' && $phase === 'billing_manual_review') {
            $kept = max(0, intval($task['result_count'] ?? 0));
            $expected = max($kept, max(1, intval($task['generate_count'] ?? 1)));
            return [
                'source_type' => 'generation',
                'type' => 'warning',
                'title' => $label . '计费待核对',
                'content' => '生成任务' . $suffix . '已保留 ' . $kept . '/' . $expected
                    . ' 张，计费异常已转人工核对，不会自动退款或重复扣费。',
                'action_url' => '/works',
            ];
        }
        if ($partial) {
            $kept = max(0, intval($task['result_count'] ?? 0));
            $expected = max($kept, max(1, intval($task['generate_count'] ?? 1)));
            return [
                'source_type' => 'generation',
                'type' => 'warning',
                'title' => $label . ($event === 'cancelled' ? '部分完成并取消' : '部分完成'),
                'content' => '生成任务' . $suffix . '已保留 ' . $kept . '/' . $expected . ' 张，按实际成功张数结算。',
                'action_url' => '/works',
            ];
        }
        if ($event === 'cancelled') {
            return [
                'source_type' => 'generation',
                'type' => 'info',
                'title' => $label . '已取消',
                'content' => '生成任务' . $suffix . '已取消，结算结果以实际成功产出为准。',
                'action_url' => '/works',
            ];
        }
        return [
            'source_type' => 'generation',
            'type' => $succeeded ? 'success' : 'error',
            'title' => $label . ($succeeded ? '完成' : '失败'),
            'content' => $succeeded
                ? '生成任务' . $suffix . '已完成，结果已进入生成历史。'
                : '生成任务' . $suffix . '执行失败，可进入生成历史查看详情。',
            'action_url' => '/works',
        ];
    }

    private static function generationResultCount(array $task): int
    {
        $tenantId = intval($task['tenant_id'] ?? 0);
        $taskId = intval($task['id'] ?? 0);
        if ($tenantId <= 0 || $taskId <= 0) {
            return 0;
        }
        try {
            return intval(Db::name('ed_generation_result')
                ->where('tenant_id', $tenantId)
                ->where('task_id', $taskId)
                ->where('status', 'succeeded')
                ->where('delete_time', 0)
                ->count());
        } catch (Throwable) {
            return 0;
        }
    }

    private static function enqueueTaskNotification(array $task, string $event, array $payload): int
    {
        $tenantId = intval($task['tenant_id'] ?? 0);
        $userId = intval($task['user_id'] ?? 0);
        $sourceId = intval($task['id'] ?? 0);
        if ($tenantId <= 0 || $userId <= 0 || $sourceId <= 0) return 0;
        $now = time();
        try {
            return intval(Db::name('ed_notification_outbox')->insertGetId([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'source_type' => (string)$payload['source_type'],
                'source_id' => $sourceId,
                'event' => $event,
                'type' => (string)$payload['type'],
                'title' => self::truncate(trim((string)$payload['title']), 191),
                'content' => self::truncate(trim((string)$payload['content']), 512),
                'action_url' => self::safeActionUrl((string)$payload['action_url']),
                'status' => 'pending',
                'attempt_count' => 0,
                'next_retry_time' => $now,
                'last_error' => '',
                'delivered_time' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]));
        } catch (Throwable $e) {
            try {
                $existing = Db::name('ed_notification_outbox')->where([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'source_type' => (string)$payload['source_type'],
                    'source_id' => $sourceId,
                    'event' => $event,
                ])->value('id');
                if (intval($existing) > 0) return intval($existing);
            } catch (Throwable) {
                // Preserve the original failure in the diagnostic below.
            }
            self::logFailure('notification outbox enqueue', $e);
            return 0;
        }
    }

    private static function dispatchOutbox(int $id): bool
    {
        if ($id <= 0) return false;
        try {
            $row = Db::name('ed_notification_outbox')->where('id', $id)->find();
            if (!$row) return false;
            if ((string)($row['status'] ?? '') === 'delivered') return true;
            $delivered = self::emit(
                intval($row['tenant_id'] ?? 0),
                intval($row['user_id'] ?? 0),
                (string)($row['source_type'] ?? ''),
                intval($row['source_id'] ?? 0),
                (string)($row['event'] ?? ''),
                (string)($row['type'] ?? ''),
                (string)($row['title'] ?? ''),
                (string)($row['content'] ?? ''),
                (string)($row['action_url'] ?? '')
            );
            if (!$delivered) {
                $delivered = (bool)Db::name('ed_notification')->where([
                    'tenant_id' => intval($row['tenant_id'] ?? 0),
                    'user_id' => intval($row['user_id'] ?? 0),
                    'source_type' => (string)($row['source_type'] ?? ''),
                    'source_id' => intval($row['source_id'] ?? 0),
                    'event' => (string)($row['event'] ?? ''),
                ])->count();
            }
            $now = time();
            if ($delivered) {
                Db::name('ed_notification_outbox')->where('id', $id)->update([
                    'status' => 'delivered',
                    'delivered_time' => $now,
                    'last_error' => '',
                    'update_time' => $now,
                ]);
                return true;
            }
            $attempt = intval($row['attempt_count'] ?? 0) + 1;
            $delay = self::OUTBOX_RETRY_DELAYS[min($attempt - 1, count(self::OUTBOX_RETRY_DELAYS) - 1)];
            Db::name('ed_notification_outbox')->where('id', $id)->update([
                'attempt_count' => $attempt,
                'next_retry_time' => $now + $delay,
                'last_error' => '通知记录尚未确认写入，将自动重试',
                'update_time' => $now,
            ]);
        } catch (Throwable $e) {
            self::logFailure('notification outbox dispatch', $e);
        }
        return false;
    }

    private static function logFailure(string $operation, Throwable $e): void
    {
        try {
            Log::warning('ecom_design ' . $operation . ' failed error=' . self::truncate($e->getMessage(), 512));
        } catch (Throwable) {
            // Logging must never alter terminal business state.
        }
    }

    private static function safeActionUrl(string $actionUrl): string
    {
        $actionUrl = trim($actionUrl);
        return in_array($actionUrl, self::ACTION_URLS, true) ? $actionUrl : '';
    }

    private static function truncate(string $value, int $length): string
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $length) : substr($value, 0, $length);
    }
}
