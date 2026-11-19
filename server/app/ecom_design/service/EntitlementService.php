<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;

/** 套餐额度与并发控制。 */
class EntitlementService
{
    private const ACTIVE_TASK_STATUSES = ['queued', 'submitting', 'processing', 'persisting'];

    public static function reserve(
        int $tenantId,
        int $userId,
        string $kind,
        int $amount = 1,
        int $currentGenerationTaskId = 0,
        int $currentAnalysisTaskId = 0
    ): void
    {
        $amount = max(1, $amount);
        $assignment = Db::name('ed_user_package')
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'status' => 1, 'delete_time' => 0])
            ->lock(true)
            ->find();
        if (!$assignment) {
            throw new RuntimeException('当前账号尚未分配可用套餐');
        }
        $now = time();
        if (intval($assignment['start_time'] ?? 0) > $now) {
            throw new RuntimeException('当前套餐尚未生效');
        }
        if (intval($assignment['end_time'] ?? 0) > 0 && intval($assignment['end_time']) < $now) {
            throw new RuntimeException('当前套餐已到期');
        }

        [$quotaField, $usedField] = self::quotaFields($kind);
        $quota = max(0, intval($assignment[$quotaField] ?? 0));
        $used = max(0, intval($assignment[$usedField] ?? 0));
        if ($quota === 0 || $used + $amount > $quota) {
            throw new RuntimeException('套餐额度不足：剩余 ' . max(0, $quota - $used) . '，本次需要 ' . $amount);
        }

        $concurrentLimit = max(1, intval($assignment['concurrent_limit'] ?? 1));
        self::assertConcurrency(
            $tenantId,
            $userId,
            $concurrentLimit,
            $currentGenerationTaskId,
            $currentAnalysisTaskId
        );

        Db::name('ed_user_package')
            ->where(['id' => intval($assignment['id']), 'tenant_id' => $tenantId, 'user_id' => $userId])
            ->inc($usedField, $amount)
            ->update(['update_time' => $now]);
    }

    public static function assertConcurrency(
        int $tenantId,
        int $userId,
        int $concurrentLimit = 0,
        int $currentGenerationTaskId = 0,
        int $currentAnalysisTaskId = 0
    ): void
    {
        if ($concurrentLimit <= 0) {
            $now = time();
            $assignment = Db::name('ed_user_package')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'status' => 1, 'delete_time' => 0])
                ->where('start_time', '<=', $now)
                ->where(static function ($query) use ($now) {
                    $query->where('end_time', 0)->whereOr('end_time', '>=', $now);
                })
                ->find();
            $concurrentLimit = max(1, intval($assignment['concurrent_limit'] ?? 1));
        }
        $generationQuery = Db::name('ed_generation_task')
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'delete_time' => 0])
            ->where('billing_mode', '<>', 'credit')
            ->whereIn('status', self::ACTIVE_TASK_STATUSES);
        if ($currentGenerationTaskId > 0) {
            // 逐张任务会在任务行创建后继续预占下一张；当前任务不应被当成
            // 新并发任务，否则并发上限为 1 时第 2 张永远无法开始。
            $generationQuery->where('id', '<>', $currentGenerationTaskId);
        }
        $analysisQuery = Db::name('ed_analysis_task')
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'delete_time' => 0])
            ->where('billing_mode', '<>', 'credit')
            ->whereIn('status', self::ACTIVE_TASK_STATUSES);
        if ($currentAnalysisTaskId > 0) {
            $analysisQuery->where('id', '<>', $currentAnalysisTaskId);
        }
        $active = intval($generationQuery->count()) + intval($analysisQuery->count());
        if ($active >= $concurrentLimit) {
            throw new RuntimeException('进行中的任务已达到并发上限 ' . $concurrentLimit);
        }
    }

    public static function settle(string $taskKind, int $taskId, bool $succeeded): void
    {
        $table = $taskKind === 'analysis' ? 'ed_analysis_task' : 'ed_generation_task';
        Db::transaction(function () use ($table, $taskKind, $taskId, $succeeded): void {
            $task = Db::name($table)->where('id', $taskId)->lock(true)->find();
            if (!$task || (string)($task['quota_status'] ?? '') !== 'reserved') {
                return;
            }
            if ($succeeded) {
                Db::name($table)->where('id', $taskId)->where('quota_status', 'reserved')->update([
                    'quota_status' => 'consumed',
                    'update_time' => time(),
                ]);
                return;
            }

            $kind = $taskKind === 'analysis' ? 'analysis' : ((string)($task['kind'] ?? '') === 'video' ? 'video' : 'generation');
            $amount = $taskKind === 'analysis' ? 1 : max(1, intval($task['generate_count'] ?? 1));
            $reservedPackageCode = trim((string)($task['quota_package_code'] ?? ''));
            $reservedRevision = intval($task['quota_entitlement_revision'] ?? 0);
            if ($reservedPackageCode === '' || $reservedRevision <= 0) {
                Db::name($table)->where('id', $taskId)->where('quota_status', 'reserved')->update([
                    'quota_status' => 'manual_review',
                    'phase' => 'billing_manual_review',
                    'result_summary' => self::billingManualReviewSummary((string)($task['result_summary'] ?? '')),
                    'update_time' => time(),
                ]);
                return;
            }
            [, $usedField] = self::quotaFields($kind);
            $assignment = Db::name('ed_user_package')
                ->where(['tenant_id' => intval($task['tenant_id']), 'user_id' => intval($task['user_id']), 'delete_time' => 0])
                ->lock(true)
                ->find();
            $snapshotMatches = $assignment
                && (string)($assignment['package_code'] ?? '') === $reservedPackageCode
                && intval($assignment['entitlement_revision'] ?? 0) === $reservedRevision;
            if (!$snapshotMatches || max(0, intval($assignment[$usedField] ?? 0)) < $amount) {
                // Never decrement a newer package revision or claim a full release
                // when the immutable reservation owner/counter no longer matches.
                // This is especially important for pre-1.4.1 Image2 whole-batch
                // reservations that may finish after a package switch.
                Db::name($table)->where('id', $taskId)->where('quota_status', 'reserved')->update([
                    'quota_status' => 'manual_review',
                    'phase' => 'billing_manual_review',
                    'result_summary' => self::billingManualReviewSummary((string)($task['result_summary'] ?? '')),
                    'update_time' => time(),
                ]);
                return;
            }
            Db::name('ed_user_package')->where('id', intval($assignment['id']))
                ->dec($usedField, $amount)
                ->update(['update_time' => time()]);
            Db::name($table)->where('id', $taskId)->where('quota_status', 'reserved')->update([
                'quota_status' => 'released',
                'update_time' => time(),
            ]);
        });
    }

    private static function quotaFields(string $kind): array
    {
        return match ($kind) {
            'analysis' => ['analysis_quota', 'analysis_used'],
            'video' => ['video_quota', 'video_used'],
            default => ['generation_quota', 'generation_used'],
        };
    }

    private static function billingManualReviewSummary(string $summary): string
    {
        $notice = '计费异常已转人工核对，不会自动退款或重复扣费。';
        if (str_contains($summary, $notice)) return $summary;
        $base = preg_replace('/[。；;]+$/u', '', trim($summary)) ?? trim($summary);
        $combined = $base !== '' ? $base . '；' . $notice : $notice;
        return function_exists('mb_substr') ? mb_substr($combined, 0, 512) : substr($combined, 0, 512);
    }
}
