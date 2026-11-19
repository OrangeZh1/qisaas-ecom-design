<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;

/** 套餐额度优先、积分兜底的统一任务结算。 */
class TaskBillingService
{
    public static function reserve(
        int $tenantId,
        int $userId,
        string $quotaKind,
        int $amount,
        float $estimatedCredits,
        string $sourceType,
        string $sourceNo
    ): string {
        return (string)self::reserveWithSnapshot(
            $tenantId,
            $userId,
            $quotaKind,
            $amount,
            $estimatedCredits,
            $sourceType,
            $sourceNo
        )['mode'];
    }

    public static function reserveWithSnapshot(
        int $tenantId,
        int $userId,
        string $quotaKind,
        int $amount,
        float $estimatedCredits,
        string $sourceType,
        string $sourceNo,
        int $currentGenerationTaskId = 0,
        int $currentAnalysisTaskId = 0
    ): array {
        try {
            EntitlementService::reserve(
                $tenantId,
                $userId,
                $quotaKind,
                $amount,
                $currentGenerationTaskId,
                $currentAnalysisTaskId
            );
        } catch (RuntimeException $e) {
            try {
                CreditService::consume(
                    $tenantId,
                    $userId,
                    $estimatedCredits,
                    $quotaKind,
                    $sourceType,
                    $sourceNo
                );
            } catch (RuntimeException $creditError) {
                throw new RuntimeException($e->getMessage() . '；' . $creditError->getMessage());
            }
            // 并发上限是套餐额度的权益，不是积分账户的限制。
            // 套餐不可用（包括额度不足、过期或并发已满）时，
            // 只要积分预扣成功就按纯积分任务执行。
            return ['mode' => 'credit', 'package_code' => '', 'entitlement_revision' => 0];
        }
        $assignment = Db::name('ed_user_package')
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'status' => 1, 'delete_time' => 0])
            ->lock(true)
            ->field('package_code,entitlement_revision')
            ->find();
        $packageCode = trim((string)($assignment['package_code'] ?? ''));
        $entitlementRevision = intval($assignment['entitlement_revision'] ?? 0);
        if ($packageCode === '') throw new RuntimeException('套餐预占快照缺失，请重试');
        if ($entitlementRevision <= 0) throw new RuntimeException('套餐授予版本缺失，请先完成数据库升级');
        return [
            'mode' => 'package',
            'package_code' => $packageCode,
            'entitlement_revision' => $entitlementRevision,
        ];
    }

    /**
     * 逐张生成只预占当前即将提交的图片。task_id + unit_index 串行化并防止
     * Worker 重入重复预占；积分流水再使用独立 source_no 做第二层幂等。
     */
    public static function reserveGenerationUnit(int $taskId, int $unitIndex, string $modelCode = ''): array
    {
        if ($taskId <= 0 || $unitIndex < 0) {
            throw new RuntimeException('逐张计费参数无效');
        }
        return Db::transaction(function () use ($taskId, $unitIndex, $modelCode): array {
            $task = Db::name('ed_generation_task')->where('id', $taskId)->lock(true)->find();
            if (!$task || (string)($task['kind'] ?? '') !== 'image') {
                throw new RuntimeException('逐张计费生成任务不存在');
            }
            $expected = max(1, intval($task['generate_count'] ?? 1));
            if ($unitIndex >= $expected) {
                throw new RuntimeException('逐张计费序号超出生成数量');
            }
            $snapshot = json_decode((string)($task['execution_snapshot'] ?? ''), true);
            $creditUnit = is_array($snapshot) && is_array($snapshot['credits'] ?? null)
                ? strtolower(trim((string)($snapshot['credits']['unit'] ?? '')))
                : '';
            if ($creditUnit !== 'image') {
                throw new RuntimeException('当前任务未明确配置 credits.unit=image，禁止逐张计费');
            }
            $existing = Db::name('ed_generation_unit_billing')
                ->where(['task_id' => $taskId, 'unit_index' => $unitIndex])
                ->lock(true)
                ->find();
            if ($existing) {
                $status = (string)($existing['status'] ?? '');
                if ($status === 'reserved') {
                    if ($modelCode !== '') {
                        $credits = self::generationUnitCredits($task, $unitIndex, $modelCode);
                        $sourceNo = self::generationUnitSourceNo($task, $unitIndex, $modelCode);
                        if ((string)($existing['source_no'] ?? '') !== $sourceNo
                            || floatval($existing['estimated_credits'] ?? 0) !== $credits) {
                            $existing = self::repriceGenerationUnitReservation($task, $existing, $credits, $sourceNo);
                        }
                    }
                    return self::formatUnitReservation($existing);
                }
                if ($status === 'consumed') {
                    throw new RuntimeException('当前图片已成功落库并结算，禁止重复提交供应商');
                }
                throw new RuntimeException('当前图片计费预占已释放，不能重复提交供应商');
            }

            $credits = self::generationUnitCredits($task, $unitIndex, $modelCode);
            $sourceNo = self::generationUnitSourceNo($task, $unitIndex, $modelCode);
            $reservation = self::reserveWithSnapshot(
                intval($task['tenant_id'] ?? 0),
                intval($task['user_id'] ?? 0),
                'generation',
                1,
                $credits,
                'generation_unit',
                $sourceNo,
                $taskId
            );
            $now = time();
            $id = intval(Db::name('ed_generation_unit_billing')->insertGetId([
                'tenant_id' => intval($task['tenant_id'] ?? 0),
                'user_id' => intval($task['user_id'] ?? 0),
                'task_id' => $taskId,
                'result_id' => null,
                'unit_index' => $unitIndex,
                'source_no' => $sourceNo,
                'billing_mode' => (string)$reservation['mode'],
                'quota_package_code' => (string)$reservation['package_code'],
                'quota_entitlement_revision' => intval($reservation['entitlement_revision']),
                'estimated_credits' => $credits,
                'status' => 'reserved',
                'create_time' => $now,
                'update_time' => $now,
            ]));
            $taskMode = trim((string)($task['billing_mode'] ?? ''));
            $unitMode = (string)$reservation['mode'];
            Db::name('ed_generation_task')->where('id', $taskId)->update([
                'billing_mode' => $unitIndex === 0 || $taskMode === '' || $taskMode === $unitMode
                    ? $unitMode
                    : 'mixed',
                'quota_package_code' => $unitIndex === 0 ? (string)$reservation['package_code'] : (string)($task['quota_package_code'] ?? ''),
                'quota_entitlement_revision' => $unitIndex === 0 ? intval($reservation['entitlement_revision']) : intval($task['quota_entitlement_revision'] ?? 0),
                'quota_status' => $unitIndex === 0 ? 'reserved' : self::generationAggregateStatus($taskId, $expected),
                'update_time' => $now,
            ]);
            return [
                'id' => $id,
                'mode' => $unitMode,
                'package_code' => (string)$reservation['package_code'],
                'entitlement_revision' => intval($reservation['entitlement_revision']),
                'credits' => $credits,
                'status' => 'reserved',
            ];
        });
    }

    /** 唯一结果落库后结算当前图片；result_id 与 unit_index 均只能结算一次。 */
    public static function settleGenerationUnit(int $taskId, int $unitIndex, int $resultId): void
    {
        if ($taskId <= 0 || $unitIndex < 0 || $resultId <= 0) {
            throw new RuntimeException('逐张计费结算参数无效');
        }
        Db::transaction(function () use ($taskId, $unitIndex, $resultId): void {
            $task = Db::name('ed_generation_task')->where('id', $taskId)->lock(true)->find();
            if (!$task) throw new RuntimeException('逐张计费生成任务不存在');
            $unit = Db::name('ed_generation_unit_billing')
                ->where(['task_id' => $taskId, 'unit_index' => $unitIndex])
                ->lock(true)
                ->find();
            if (!$unit) throw new RuntimeException('当前图片尚未预占计费额度');
            if ((string)($unit['status'] ?? '') === 'consumed') {
                if (intval($unit['result_id'] ?? 0) !== $resultId) {
                    throw new RuntimeException('当前图片计费已绑定其他结果');
                }
                return;
            }
            if ((string)($unit['status'] ?? '') !== 'reserved') {
                throw new RuntimeException('当前图片计费状态不允许结算');
            }
            $result = Db::name('ed_generation_result')
                ->where([
                    'id' => $resultId,
                    'tenant_id' => intval($task['tenant_id'] ?? 0),
                    'task_id' => $taskId,
                    'result_type' => 'image',
                    'status' => 'succeeded',
                    'delete_time' => 0,
                ])
                ->lock(true)
                ->find();
            if (!$result) throw new RuntimeException('图片结果尚未完成唯一落库，不能结算');
            $bound = Db::name('ed_generation_unit_billing')
                ->where('task_id', $taskId)
                ->where('result_id', $resultId)
                ->where('id', '<>', intval($unit['id']))
                ->lock(true)
                ->find();
            if ($bound) throw new RuntimeException('同一图片结果不能重复扣费');

            $updated = Db::name('ed_generation_unit_billing')
                ->where('id', intval($unit['id']))
                ->where('status', 'reserved')
                ->update([
                    'result_id' => $resultId,
                    'status' => 'consumed',
                    'update_time' => time(),
                ]);
            if ($updated !== 1) throw new RuntimeException('当前图片计费状态已变化');
            self::syncGenerationAggregate($taskId, max(1, intval($task['generate_count'] ?? 1)));
        });
    }

    public static function hasGenerationUnitBilling(int $taskId): bool
    {
        return $taskId > 0 && (bool)Db::name('ed_generation_unit_billing')->where('task_id', $taskId)->count();
    }

    public static function hasConsumedGenerationUnits(int $taskId): bool
    {
        return $taskId > 0 && (bool)Db::name('ed_generation_unit_billing')
            ->where(['task_id' => $taskId, 'status' => 'consumed'])
            ->count();
    }

    /**
     * 调用方已经持有生成任务行锁。自动切换兜底前把积分预扣原子迁移到
     * 兜底模型自己的价格；外层事务失败时，退款、重新预扣和任务更新一并回滚。
     */
    public static function repriceGenerationTaskLocked(array $task, string $modelCode): array
    {
        if ((string)($task['kind'] ?? '') === 'analysis' || $modelCode === '') return [];
        $taskId = intval($task['id'] ?? 0);
        if ($taskId > 0 && self::hasGenerationUnitBilling($taskId)) {
            // 逐张任务的预扣来源是 generation_unit + 图片序号/模型哈希，
            // 不能用整任务 generation 流水退款。下一次实际提交图片前，
            // reserveGenerationUnit() 会通过 repriceGenerationUnitReservation()
            // 将当前子单原子迁移到兜底模型自己的价格。
            return [];
        }
        $snapshot = json_decode((string)($task['execution_snapshot'] ?? ''), true);
        if (!is_array($snapshot)) throw new RuntimeException('任务积分快照无效，不能切换兜底模型');
        $creditsByModel = is_array($snapshot['credits_by_model'] ?? null)
            ? $snapshot['credits_by_model']
            : [];
        $credits = is_array($creditsByModel[$modelCode] ?? null) ? $creditsByModel[$modelCode] : [];
        if (!$credits) throw new RuntimeException('兜底模型缺少独立积分快照');
        $quote = self::billableQuote($credits);
        $taskNo = trim((string)($task['task_no'] ?? ''));
        if ($taskNo === '') throw new RuntimeException('任务编号缺失，不能切换兜底模型');

        if ((string)($task['billing_mode'] ?? 'package') === 'credit') {
            $currentSource = self::taskBillingSource($task, 'generation');
            $nextSource = [
                'type' => 'generation_model',
                'no' => mb_substr($taskNo . ':' . substr(hash('sha256', $modelCode), 0, 16), 0, 64),
            ];
            if ($currentSource !== $nextSource) {
                $refunded = CreditService::refund(
                    intval($task['tenant_id'] ?? 0),
                    intval($task['user_id'] ?? 0),
                    floatval($task['estimated_credits'] ?? 0),
                    (string)($task['scene_code'] ?? ''),
                    $currentSource['type'],
                    $currentSource['no'],
                    '主模型未成功，释放原模型预扣积分'
                );
                if (floatval($task['estimated_credits'] ?? 0) > 0.0 && $refunded <= 0) {
                    throw new RuntimeException('原模型积分预扣未找到，停止切换兜底模型以避免重复扣费');
                }
                CreditService::consume(
                    intval($task['tenant_id'] ?? 0),
                    intval($task['user_id'] ?? 0),
                    floatval($quote['total']),
                    (string)($task['scene_code'] ?? ''),
                    $nextSource['type'],
                    $nextSource['no']
                );
            }
            $snapshot['billing_source'] = $nextSource;
        }
        $snapshot['active_credit_model_code'] = $modelCode;
        return [
            'estimated_credits' => $quote['total'],
            'execution_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    public static function settle(string $taskKind, int $taskId, bool $succeeded): void
    {
        $table = $taskKind === 'analysis' ? 'ed_analysis_task' : 'ed_generation_task';
        $task = Db::name($table)->where('id', $taskId)->find();
        if (!$task) {
            return;
        }
        if ($taskKind === 'generation' && self::hasGenerationUnitBilling($taskId)) {
            self::settleGenerationUnitsForTerminal($task, $succeeded);
            return;
        }
        if ((string)($task['billing_mode'] ?? 'package') !== 'credit') {
            EntitlementService::settle($taskKind, $taskId, $succeeded);
            return;
        }

        Db::transaction(function () use ($table, $taskKind, $taskId, $succeeded): void {
            $locked = Db::name($table)->where('id', $taskId)->lock(true)->find();
            if (!$locked || (string)($locked['quota_status'] ?? '') !== 'reserved') {
                return;
            }
            if ($succeeded) {
                Db::name($table)->where('id', $taskId)->where('quota_status', 'reserved')->update([
                    'quota_status' => 'consumed',
                    'update_time' => time(),
                ]);
                return;
            }
            $billingSource = self::taskBillingSource($locked, $taskKind);
            $refunded = CreditService::refund(
                intval($locked['tenant_id'] ?? 0),
                intval($locked['user_id'] ?? 0),
                floatval($locked['estimated_credits'] ?? 0),
                (string)($locked['scene_code'] ?? ''),
                $billingSource['type'],
                $billingSource['no'],
                $taskKind === 'analysis' ? '分析任务未成功，退回积分' : '生成任务未成功，退回积分'
            );
            if (floatval($locked['estimated_credits'] ?? 0) > 0.0 && $refunded <= 0) {
                Db::name($table)->where('id', $taskId)->where('quota_status', 'reserved')->update([
                    'quota_status' => 'manual_review',
                    'phase' => 'billing_manual_review',
                    'result_summary' => self::billingManualReviewSummary((string)($locked['result_summary'] ?? '')),
                    'update_time' => time(),
                ]);
                return;
            }
            Db::name($table)->where('id', $taskId)->where('quota_status', 'reserved')->update([
                'quota_status' => 'released',
                'update_time' => time(),
            ]);
        });
    }

    private static function settleGenerationUnitsForTerminal(array $task, bool $succeeded): void
    {
        Db::transaction(function () use ($task, $succeeded): void {
            $taskId = intval($task['id'] ?? 0);
            $lockedTask = Db::name('ed_generation_task')->where('id', $taskId)->lock(true)->find();
            if (!$lockedTask) return;
            $units = Db::name('ed_generation_unit_billing')
                ->where('task_id', $taskId)
                ->order('unit_index', 'asc')
                ->lock(true)
                ->select()
                ->toArray();
            if (!$units) return;
            $hasReserved = false;
            foreach ($units as $unit) {
                if ((string)($unit['status'] ?? '') !== 'reserved') continue;
                $hasReserved = true;
                if (!$succeeded) self::releaseGenerationUnitReservation($unit);
            }
            if ($succeeded && $hasReserved) {
                // 成功任务仍存在未绑定结果的预占，不能猜测消费或退款，交由人工核对。
                Db::name('ed_generation_unit_billing')->where('task_id', $taskId)->where('status', 'reserved')->update([
                    'status' => 'manual_review',
                    'update_time' => time(),
                ]);
            }
            self::syncGenerationAggregate($taskId, max(1, intval($lockedTask['generate_count'] ?? 1)));
        });
    }

    private static function releaseGenerationUnitReservation(array $unit): void
    {
        if ((string)($unit['billing_mode'] ?? '') === 'credit') {
            $refunded = CreditService::refund(
                intval($unit['tenant_id'] ?? 0),
                intval($unit['user_id'] ?? 0),
                floatval($unit['estimated_credits'] ?? 0),
                'generation',
                'generation_unit',
                (string)($unit['source_no'] ?? ''),
                '当前图片未成功落库，退回逐张预扣积分'
            );
            // A positive reservation without its matching consume/refund ledger
            // cannot be reported as released. Keep the row visible for an operator
            // instead of silently losing the customer's prepaid credits.
            if (floatval($unit['estimated_credits'] ?? 0) > 0.0 && $refunded <= 0) {
                self::markGenerationUnitManualReview($unit);
                return;
            }
        } else {
            $packageCode = trim((string)($unit['quota_package_code'] ?? ''));
            $revision = intval($unit['quota_entitlement_revision'] ?? 0);
            $assignment = Db::name('ed_user_package')
                ->where([
                    'tenant_id' => intval($unit['tenant_id'] ?? 0),
                    'user_id' => intval($unit['user_id'] ?? 0),
                    'delete_time' => 0,
                ])
                ->lock(true)
                ->find();
            if (!$assignment
                || $packageCode === ''
                || $revision <= 0
                || (string)($assignment['package_code'] ?? '') !== $packageCode
                || intval($assignment['entitlement_revision'] ?? 0) !== $revision
                || max(0, intval($assignment['generation_used'] ?? 0)) < 1) {
                // The current package counter is not the immutable reservation
                // owner. Decrementing it would corrupt a newer entitlement, while
                // marking this row released would hide an unreturned quota unit.
                self::markGenerationUnitManualReview($unit);
                return;
            }
            Db::name('ed_user_package')->where('id', intval($assignment['id']))
                ->dec('generation_used', 1)
                ->update(['update_time' => time()]);
        }
        Db::name('ed_generation_unit_billing')
            ->where('id', intval($unit['id']))
            ->where('status', 'reserved')
            ->update(['status' => 'released', 'update_time' => time()]);
    }

    private static function markGenerationUnitManualReview(array $unit): void
    {
        Db::name('ed_generation_unit_billing')
            ->where('id', intval($unit['id'] ?? 0))
            ->where('status', 'reserved')
            ->update(['status' => 'manual_review', 'update_time' => time()]);
    }

    /** 返回与公开报价一致的不可变单张整数积分。 */
    private static function generationUnitCredits(array $task, int $unitIndex, string $modelCode = ''): float
    {
        $expected = max(1, intval($task['generate_count'] ?? 1));
        if ($unitIndex < 0 || $unitIndex >= $expected) {
            throw new RuntimeException('逐张计费序号超出生成数量');
        }

        $snapshot = json_decode((string)($task['execution_snapshot'] ?? ''), true);
        $creditsByModel = is_array($snapshot) && is_array($snapshot['credits_by_model'] ?? null)
            ? $snapshot['credits_by_model']
            : [];
        $credits = $modelCode !== '' && is_array($creditsByModel[$modelCode] ?? null)
            ? $creditsByModel[$modelCode]
            : (is_array($snapshot) && is_array($snapshot['credits'] ?? null) ? $snapshot['credits'] : []);
        $unit = strtolower(trim((string)($credits['unit'] ?? '')));
        $base = $credits['base'] ?? null;
        $addition = $credits['addition'] ?? null;
        if ($unit === 'image'
            && is_numeric($base)
            && is_numeric($addition)
            && is_finite(floatval($base))
            && is_finite(floatval($addition))) {
            $price = max(0.0, floatval($base) + floatval($addition));
        } else {
            // 旧任务没有逐张报价时，所有序号仍使用同一个均摊后整数价。
            $total = max(0.0, floatval($task['estimated_credits'] ?? 0));
            $price = $total / $expected;
        }

        if (!is_finite($price)) {
            throw new RuntimeException('逐张计费价格快照无效');
        }
        $unitPrice = round($price, 2);
        return $price > 0.0 ? max(1.0, (float)ceil($unitPrice)) : 0.0;
    }

    private static function generationUnitSourceNo(array $task, int $unitIndex, string $modelCode = ''): string
    {
        $base = trim((string)($task['task_no'] ?? '')) . ':image:' . $unitIndex;
        return $modelCode === '' ? $base : $base . ':' . substr(hash('sha256', $modelCode), 0, 12);
    }

    private static function repriceGenerationUnitReservation(
        array $task,
        array $unit,
        float $credits,
        string $sourceNo
    ): array {
        if ((string)($unit['billing_mode'] ?? '') === 'credit') {
            $refunded = CreditService::refund(
                intval($unit['tenant_id'] ?? 0),
                intval($unit['user_id'] ?? 0),
                floatval($unit['estimated_credits'] ?? 0),
                (string)($task['scene_code'] ?? 'generation'),
                'generation_unit',
                (string)($unit['source_no'] ?? ''),
                '图片子任务切换模型，释放原模型预扣积分'
            );
            if (floatval($unit['estimated_credits'] ?? 0) > 0.0 && $refunded <= 0) {
                throw new RuntimeException('原模型单图积分预扣未找到，停止切换模型以避免重复扣费');
            }
            CreditService::consume(
                intval($unit['tenant_id'] ?? 0),
                intval($unit['user_id'] ?? 0),
                $credits,
                (string)($task['scene_code'] ?? 'generation'),
                'generation_unit',
                $sourceNo
            );
        }
        Db::name('ed_generation_unit_billing')->where('id', intval($unit['id']))->update([
            'source_no' => $sourceNo,
            'estimated_credits' => $credits,
            'update_time' => time(),
        ]);
        $unit['source_no'] = $sourceNo;
        $unit['estimated_credits'] = $credits;
        return $unit;
    }

    private static function formatUnitReservation(array $row): array
    {
        return [
            'id' => intval($row['id'] ?? 0),
            'mode' => (string)($row['billing_mode'] ?? ''),
            'package_code' => (string)($row['quota_package_code'] ?? ''),
            'entitlement_revision' => intval($row['quota_entitlement_revision'] ?? 0),
            'credits' => floatval($row['estimated_credits'] ?? 0),
            'status' => (string)($row['status'] ?? ''),
        ];
    }

    private static function taskBillingSource(array $task, string $taskKind): array
    {
        $snapshot = json_decode((string)($task['execution_snapshot'] ?? ''), true);
        $source = is_array($snapshot) && is_array($snapshot['billing_source'] ?? null)
            ? $snapshot['billing_source']
            : [];
        $type = trim((string)($source['type'] ?? ''));
        $no = trim((string)($source['no'] ?? ''));
        return [
            'type' => $type !== '' ? $type : $taskKind,
            'no' => $no !== '' ? $no : (string)($task['task_no'] ?? ''),
        ];
    }

    private static function billableQuote(array $credits): array
    {
        $unit = strtolower(trim((string)($credits['unit'] ?? 'task')));
        if (!in_array($unit, ['task', 'image', 'second'], true)) {
            throw new RuntimeException('模型积分计费单位无效');
        }
        $multiplier = max(1, intval($credits['multiplier'] ?? 1));
        if ($unit === 'image') {
            $raw = max(0.0, floatval($credits['base'] ?? 0) + floatval($credits['addition'] ?? 0));
            $unitCredits = $raw > 0.0 ? max(1, (int)ceil(round($raw, 2))) : 0;
            return ['unit' => $unit, 'unit_credits' => $unitCredits, 'total' => $unitCredits * $multiplier];
        }
        $rawTotal = max(0.0, floatval($credits['total'] ?? 0));
        return [
            'unit' => $unit,
            'unit_credits' => 0,
            'total' => $rawTotal > 0.0 ? max(1, (int)ceil(round($rawTotal, 2))) : 0,
        ];
    }

    private static function generationAggregateStatus(int $taskId, int $expected): string
    {
        $counts = ['reserved' => 0, 'consumed' => 0, 'released' => 0, 'manual_review' => 0];
        $rows = Db::name('ed_generation_unit_billing')
            ->where('task_id', $taskId)
            ->field('status,COUNT(*) AS total')
            ->group('status')
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $status = (string)($row['status'] ?? '');
            if (array_key_exists($status, $counts)) $counts[$status] = intval($row['total'] ?? 0);
        }
        if ($counts['manual_review'] > 0) return 'manual_review';
        if ($counts['consumed'] >= $expected) return 'consumed';
        if ($counts['consumed'] > 0 && $counts['reserved'] > 0) return 'partial_reserved';
        if ($counts['consumed'] > 0) return 'partial';
        if ($counts['reserved'] > 0) return 'reserved';
        return 'released';
    }

    private static function syncGenerationAggregate(int $taskId, int $expected): void
    {
        $aggregate = self::generationAggregateStatus($taskId, $expected);
        $data = [
            'quota_status' => $aggregate,
            'update_time' => time(),
        ];
        if ($aggregate === 'manual_review') {
            $task = Db::name('ed_generation_task')->where('id', $taskId)->field('status,result_summary')->find() ?: [];
            $taskStatus = (string)($task['status'] ?? '');
            if (in_array($taskStatus, ['success', 'succeeded', 'failed', 'cancelled', 'canceled'], true)) {
                $data['phase'] = 'billing_manual_review';
                $data['result_summary'] = self::billingManualReviewSummary((string)($task['result_summary'] ?? ''));
            }
        }
        Db::name('ed_generation_task')->where('id', $taskId)->update($data);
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
