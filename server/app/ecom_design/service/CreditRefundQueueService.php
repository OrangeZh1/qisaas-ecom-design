<?php
namespace app\ecom_design\service;

use think\facade\Db;
use think\facade\Log;

/** 为同步助手调用提供可持久化、幂等的积分退款补偿。 */
class CreditRefundQueueService
{
    private const PROCESSING_TIMEOUT = 300;

    public static function enqueueAndProcess(
        int $tenantId,
        int $userId,
        int $credits,
        string $sceneCode,
        string $sourceType,
        string $sourceNo,
        string $reason
    ): void {
        if ($tenantId <= 0 || $userId <= 0 || $credits <= 0 || trim($sourceNo) === '') return;
        $id = Db::transaction(function () use ($tenantId, $userId, $credits, $sceneCode, $sourceType, $sourceNo, $reason): int {
            $existing = Db::name('ed_credit_refund_queue')->where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'source_type' => $sourceType,
                'source_no' => $sourceNo,
            ])->lock(true)->find();
            if ($existing) return intval($existing['id']);
            $now = time();
            return intval(Db::name('ed_credit_refund_queue')->insertGetId([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'credits' => $credits,
                'scene_code' => mb_substr($sceneCode, 0, 64),
                'source_type' => mb_substr($sourceType, 0, 32),
                'source_no' => mb_substr($sourceNo, 0, 64),
                'reason' => mb_substr($reason, 0, 512),
                'status' => 'pending',
                'retry_count' => 0,
                'next_retry_time' => 0,
                'last_error' => '',
                'create_time' => $now,
                'update_time' => $now,
            ]));
        });
        self::claimAndProcess($id, true);
    }

    public static function processPending(int $limit = 20): int
    {
        $now = time();
        Db::name('ed_credit_refund_queue')
            ->where('status', 'processing')
            ->where('update_time', '<', $now - self::PROCESSING_TIMEOUT)
            ->update(['status' => 'failed', 'next_retry_time' => $now, 'last_error' => '补偿处理超时，已重新排队', 'update_time' => $now]);
        $rows = Db::name('ed_credit_refund_queue')
            ->whereIn('status', ['pending', 'failed'])
            ->where('next_retry_time', '<=', $now)
            ->order('id', 'asc')
            ->limit(max(1, min(100, $limit)))
            ->field('id')
            ->select()
            ->toArray();
        $processed = 0;
        foreach ($rows as $row) {
            if (self::claimAndProcess(intval($row['id']), false)) $processed++;
        }
        return $processed;
    }

    private static function claimAndProcess(int $id, bool $ignoreBackoff): bool
    {
        if ($id <= 0) return false;
        $claim = Db::name('ed_credit_refund_queue')
            ->where('id', $id)
            ->whereIn('status', ['pending', 'failed']);
        if (!$ignoreBackoff) $claim->where('next_retry_time', '<=', time());
        if ($claim->update(['status' => 'processing', 'update_time' => time()]) !== 1) return false;

        $row = Db::name('ed_credit_refund_queue')->where(['id' => $id, 'status' => 'processing'])->find();
        if (!$row) return false;
        try {
            CreditService::refund(
                intval($row['tenant_id']),
                intval($row['user_id']),
                intval($row['credits']),
                (string)$row['scene_code'],
                (string)$row['source_type'],
                (string)$row['source_no'],
                (string)$row['reason']
            );
            Db::name('ed_credit_refund_queue')->where(['id' => $id, 'status' => 'processing'])->update([
                'status' => 'succeeded',
                'last_error' => '',
                'next_retry_time' => 0,
                'update_time' => time(),
            ]);
            return true;
        } catch (\Throwable $e) {
            $retry = intval($row['retry_count'] ?? 0) + 1;
            Db::name('ed_credit_refund_queue')->where(['id' => $id, 'status' => 'processing'])->update([
                'status' => 'failed',
                'retry_count' => $retry,
                'next_retry_time' => time() + min(3600, 30 * (2 ** min(6, $retry))),
                'last_error' => mb_substr($e->getMessage(), 0, 512),
                'update_time' => time(),
            ]);
            Log::error('ecom_design credit refund compensation failed id=' . $id . ' error=' . $e->getMessage());
            return false;
        }
    }
}
