<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;

/**
 * AI 任务积分预扣与幂等退款。
 *
 * 积分账户和流水表均为整数，因此场景计费最终按向上取整后的整数积分结算。
 */
class CreditService
{
    public static function account(int $tenantId, int $userId): array
    {
        if ($tenantId <= 0 || $userId <= 0) {
            return ['balance' => 0, 'total_granted' => 0, 'total_consumed' => 0];
        }
        $row = Db::name('ed_credit_account')
            ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->find();
        return [
            'balance' => max(0, intval($row['balance'] ?? 0)),
            'total_granted' => max(0, intval($row['total_granted'] ?? 0)),
            'total_consumed' => max(0, intval($row['total_consumed'] ?? 0)),
        ];
    }

    public static function setBalance(
        int $tenantId,
        int $userId,
        int $targetBalance,
        string $remark = '',
        ?int $originalBalance = null
    ): int
    {
        if ($tenantId <= 0 || $userId <= 0 || $targetBalance < 0) {
            throw new RuntimeException('积分调整参数无效');
        }
        return Db::transaction(function () use ($tenantId, $userId, $targetBalance, $remark, $originalBalance): int {
            $account = Db::name('ed_credit_account')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->lock(true)
                ->find();
            $now = time();
            if (!$account) {
                Db::name('ed_credit_account')->insert([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'balance' => 0,
                    'total_granted' => 0,
                    'total_consumed' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $account = Db::name('ed_credit_account')
                    ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                    ->lock(true)
                    ->find();
            }
            $before = intval($account['balance'] ?? 0);
            if ($originalBalance !== null) {
                $originalBalance = max(0, $originalBalance);
                if ($targetBalance === $originalBalance) {
                    return $before;
                }
                if ($before !== $originalBalance) {
                    throw new RuntimeException('积分余额在编辑期间发生变化，请刷新用户列表后重新调整');
                }
            }
            if ($before === $targetBalance) {
                return $before;
            }
            $increase = $targetBalance > $before;
            $amount = abs($targetBalance - $before);
            $query = Db::name('ed_credit_account')
                ->where(['id' => intval($account['id']), 'tenant_id' => $tenantId, 'user_id' => $userId]);
            if ($increase) {
                $query->inc('balance', $amount)->inc('total_granted', $amount)->update(['update_time' => $now]);
            } else {
                $query->dec('balance', $amount)->update(['update_time' => $now]);
            }
            $logNo = 'A-' . substr(hash('sha256', implode('|', [$tenantId, $userId, $before, $targetBalance, microtime(true), random_bytes(8)])), 0, 48);
            self::insertLog(
                $tenantId,
                $userId,
                $logNo,
                $increase ? 'inc' : 'dec',
                'admin_adjust',
                '',
                'admin',
                'USER-' . $userId,
                $amount,
                $before,
                $targetBalance,
                $remark !== '' ? $remark : '租户后台调整用户积分'
            );
            return $targetBalance;
        });
    }

    public static function adjust(
        int $tenantId,
        int $userId,
        string $action,
        int $amount,
        string $requestKey,
        string $remark
    ): int {
        $action = trim($action);
        $requestKey = trim($requestKey);
        $remark = trim($remark);
        if ($tenantId <= 0 || $userId <= 0 || !in_array($action, ['inc', 'dec'], true)
            || $amount <= 0 || $amount > 1_000_000_000
            || !preg_match('/^[A-Za-z0-9:_-]{8,64}$/', $requestKey) || $remark === '') {
            throw new RuntimeException('自定义积分调整参数无效');
        }

        return Db::transaction(function () use ($tenantId, $userId, $action, $amount, $requestKey, $remark): int {
            $sourceType = 'admin_credit_adjust';
            $logNo = self::logNo('adjust', $tenantId, $userId, $sourceType, $requestKey);
            $existing = Db::name('ed_credit_log')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'log_no' => $logNo])
                ->lock(true)
                ->find();
            if ($existing) {
                self::assertAdjustReplayMatches($existing, $action, $amount, $requestKey);
                return intval($existing['after_credits'] ?? 0);
            }

            $account = Db::name('ed_credit_account')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->lock(true)
                ->find();
            $now = time();
            if (!$account) {
                if ($action === 'dec') {
                    throw new RuntimeException('积分不足：当前可用 0，本次需要扣减 ' . $amount);
                }
                Db::name('ed_credit_account')->insert([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'balance' => 0,
                    'total_granted' => 0,
                    'total_consumed' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $account = Db::name('ed_credit_account')
                    ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                    ->lock(true)
                    ->find();
            }

            $before = max(0, intval($account['balance'] ?? 0));
            if ($action === 'dec' && $before < $amount) {
                throw new RuntimeException('积分不足：当前可用 ' . $before . '，本次需要扣减 ' . $amount);
            }
            if ($action === 'inc' && $before > PHP_INT_MAX - $amount) {
                throw new RuntimeException('积分余额超过系统安全上限，停止调整');
            }
            $after = $action === 'inc' ? $before + $amount : $before - $amount;
            $query = Db::name('ed_credit_account')
                ->where(['id' => intval($account['id']), 'tenant_id' => $tenantId, 'user_id' => $userId]);
            if ($action === 'inc') {
                $updated = $query->inc('balance', $amount)->inc('total_granted', $amount)->update(['update_time' => $now]);
            } else {
                $updated = $query->where('balance', '>=', $amount)->dec('balance', $amount)->update(['update_time' => $now]);
            }
            if (intval($updated) !== 1) {
                throw new RuntimeException('积分余额已变化，请刷新用户列表后重试');
            }

            self::insertLog(
                $tenantId,
                $userId,
                $logNo,
                $action,
                'admin_adjust',
                '',
                $sourceType,
                $requestKey,
                $amount,
                $before,
                $after,
                $remark,
                ['operation' => 'admin_adjust', 'action' => $action, 'amount' => $amount, 'request_key' => $requestKey]
            );
            return $after;
        });
    }

    public static function consume(
        int $tenantId,
        int $userId,
        float $amount,
        string $sceneCode,
        string $sourceType,
        string $sourceNo
    ): int {
        $credits = self::credits($amount);
        if ($tenantId <= 0 || $userId <= 0 || $sourceNo === '') {
            throw new RuntimeException('积分扣减参数无效');
        }
        if ($credits === 0) {
            // 免费场景仍锁定积分账户行，使账户调整与任务创建保持稳定顺序。
            // 该锁不执行套餐并发检查，不会为积分任务施加套餐上限。
            $account = Db::name('ed_credit_account')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->lock(true)
                ->find();
            if (!$account) throw new RuntimeException('积分账户不存在');
            return 0;
        }

        return Db::transaction(function () use ($tenantId, $userId, $credits, $sceneCode, $sourceType, $sourceNo): int {
            $logNo = self::logNo('consume', $tenantId, $userId, $sourceType, $sourceNo);
            $existing = Db::name('ed_credit_log')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'log_no' => $logNo])
                ->lock(true)
                ->find();
            if ($existing) {
                return intval($existing['change_amount'] ?? 0);
            }

            $account = Db::name('ed_credit_account')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->lock(true)
                ->find();
            $balance = intval($account['balance'] ?? 0);
            if (!$account || $balance < $credits) {
                throw new RuntimeException('积分不足：当前可用 ' . $balance . '，本次需要 ' . $credits);
            }

            $updated = Db::name('ed_credit_account')
                ->where(['id' => intval($account['id']), 'tenant_id' => $tenantId, 'user_id' => $userId])
                ->where('balance', '>=', $credits)
                ->dec('balance', $credits)
                ->inc('total_consumed', $credits)
                ->update(['update_time' => time()]);
            if ($updated !== 1) {
                throw new RuntimeException('积分余额已变化，请刷新后重试');
            }

            self::insertLog($tenantId, $userId, $logNo, 'dec', 'task_consume', $sceneCode, $sourceType, $sourceNo, $credits, $balance, $balance - $credits, 'AI任务创建预扣积分');
            return $credits;
        });
    }

    public static function grant(
        int $tenantId,
        int $userId,
        int $amount,
        string $sourceType,
        string $sourceNo,
        string $remark = '购买积分方案到账',
        string $changeType = 'purchase_grant',
        array $metadata = []
    ): int {
        $sourceType = trim($sourceType);
        $sourceNo = trim($sourceNo);
        $changeType = trim($changeType);
        if ($tenantId <= 0 || $userId <= 0 || $amount <= 0 || $sourceType === '' || $sourceNo === ''
            || !in_array($changeType, ['purchase_grant', 'admin_package_grant'], true)) {
            throw new RuntimeException('积分发放参数无效');
        }
        $metadata = self::normalizeGrantMetadata($metadata, $amount, $changeType);
        return Db::transaction(function () use ($tenantId, $userId, $amount, $sourceType, $sourceNo, $remark, $changeType, $metadata): int {
            $logNo = self::logNo('grant', $tenantId, $userId, $sourceType, $sourceNo);
            $existing = Db::name('ed_credit_log')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'log_no' => $logNo])
                ->lock(true)
                ->find();
            if ($existing) {
                self::assertGrantReplayMatches($existing, $sourceType, $amount, $changeType, $metadata);
                return intval($existing['change_amount'] ?? 0);
            }

            $account = Db::name('ed_credit_account')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->lock(true)
                ->find();
            $now = time();
            if (!$account) {
                Db::name('ed_credit_account')->insert([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'balance' => 0,
                    'total_granted' => 0,
                    'total_consumed' => 0,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
                $account = Db::name('ed_credit_account')
                    ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                    ->lock(true)
                    ->find();
            }
            $before = max(0, intval($account['balance'] ?? 0));
            if ($before > PHP_INT_MAX - $amount) {
                throw new RuntimeException('积分余额超过系统安全上限，停止自动发放');
            }
            Db::name('ed_credit_account')
                ->where(['id' => intval($account['id']), 'tenant_id' => $tenantId, 'user_id' => $userId])
                ->inc('balance', $amount)
                ->inc('total_granted', $amount)
                ->update(['update_time' => $now]);
            self::insertLog(
                $tenantId,
                $userId,
                $logNo,
                'inc',
                $changeType,
                '',
                $sourceType,
                $sourceNo,
                $amount,
                $before,
                $before + $amount,
                $remark,
                $metadata
            );
            return $amount;
        });
    }

    public static function refund(
        int $tenantId,
        int $userId,
        float $amount,
        string $sceneCode,
        string $sourceType,
        string $sourceNo,
        string $reason = 'AI任务未成功，退回积分'
    ): int {
        $credits = self::credits($amount);
        if ($credits === 0 || $tenantId <= 0 || $userId <= 0 || $sourceNo === '') {
            return 0;
        }

        return Db::transaction(function () use ($tenantId, $userId, $credits, $sceneCode, $sourceType, $sourceNo, $reason): int {
            $consumeNo = self::logNo('consume', $tenantId, $userId, $sourceType, $sourceNo);
            $consume = Db::name('ed_credit_log')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'log_no' => $consumeNo, 'change_type' => 'task_consume'])
                ->lock(true)
                ->find();
            if (!$consume) {
                return 0;
            }
            $actualCredits = intval($consume['change_amount'] ?? $credits);
            $refundNo = self::logNo('refund', $tenantId, $userId, $sourceType, $sourceNo);
            $existing = Db::name('ed_credit_log')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'log_no' => $refundNo])
                ->lock(true)
                ->find();
            if ($existing) {
                return intval($existing['change_amount'] ?? 0);
            }

            $account = Db::name('ed_credit_account')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->lock(true)
                ->find();
            if (!$account) {
                throw new RuntimeException('积分账户不存在，无法自动退款');
            }
            $before = intval($account['balance'] ?? 0);
            Db::name('ed_credit_account')
                ->where(['id' => intval($account['id']), 'tenant_id' => $tenantId, 'user_id' => $userId])
                ->inc('balance', $actualCredits)
                ->dec('total_consumed', min($actualCredits, intval($account['total_consumed'] ?? 0)))
                ->update(['update_time' => time()]);
            self::insertLog($tenantId, $userId, $refundNo, 'inc', 'task_refund', $sceneCode, $sourceType, $sourceNo, $actualCredits, $before, $before + $actualCredits, $reason);
            return $actualCredits;
        });
    }

    private static function credits(float $amount): int
    {
        return max(0, (int)ceil($amount));
    }

    private static function logNo(string $action, int $tenantId, int $userId, string $sourceType, string $sourceNo): string
    {
        return strtoupper(substr($action, 0, 1)) . '-' . substr(hash('sha256', implode('|', [$tenantId, $userId, $sourceType, $sourceNo])), 0, 48);
    }

    private static function normalizeGrantMetadata(array $metadata, int $amount, string $changeType): array
    {
        if ($metadata === []) {
            if ($changeType === 'admin_package_grant') {
                throw new RuntimeException('后台积分发放缺少幂等内容，请刷新后重试');
            }
            return [];
        }

        $operation = trim((string)($metadata['operation'] ?? ''));
        $packageCode = trim((string)($metadata['package_code'] ?? ''));
        $metadataAmount = intval($metadata['amount'] ?? 0);
        if ($operation !== $changeType || $packageCode === '' || strlen($packageCode) > 128 || $metadataAmount !== $amount) {
            throw new RuntimeException('积分发放幂等内容无效');
        }
        return [
            'operation' => $operation,
            'package_code' => $packageCode,
            'amount' => $amount,
        ];
    }

    private static function assertGrantReplayMatches(
        array $existing,
        string $sourceType,
        int $amount,
        string $changeType,
        array $metadata
    ): void {
        if ((string)($existing['change_type'] ?? '') !== $changeType
            || (string)($existing['source_type'] ?? '') !== $sourceType
            || intval($existing['change_amount'] ?? 0) !== $amount) {
            throw new RuntimeException('积分发放请求标识已被不同内容使用，请刷新后重试');
        }

        $stored = json_decode((string)($existing['extra'] ?? ''), true);
        if (!is_array($stored)) {
            $stored = [];
        }
        // Legacy purchase logs predate metadata and remain replay-compatible.
        // Admin grants are security-sensitive and must never replay unverifiable
        // legacy rows. New purchase logs with metadata are also fully bound.
        if ($stored === [] && $changeType === 'purchase_grant') {
            return;
        }
        if ($stored === []) {
            throw new RuntimeException('历史积分发放记录缺少请求内容，无法安全重放；请使用新的请求标识');
        }
        if ((string)($stored['operation'] ?? '') !== (string)($metadata['operation'] ?? '')
            || (string)($stored['package_code'] ?? '') !== (string)($metadata['package_code'] ?? '')
            || intval($stored['amount'] ?? 0) !== intval($metadata['amount'] ?? 0)) {
            throw new RuntimeException('积分发放请求标识已被不同内容使用，请刷新后重试');
        }
    }

    private static function assertAdjustReplayMatches(
        array $existing,
        string $action,
        int $amount,
        string $requestKey
    ): void {
        $stored = json_decode((string)($existing['extra'] ?? ''), true);
        if ((string)($existing['change_type'] ?? '') !== 'admin_adjust'
            || (string)($existing['source_type'] ?? '') !== 'admin_credit_adjust'
            || (string)($existing['source_no'] ?? '') !== $requestKey
            || (string)($existing['action'] ?? '') !== $action
            || intval($existing['change_amount'] ?? 0) !== $amount
            || !is_array($stored)
            || (string)($stored['operation'] ?? '') !== 'admin_adjust'
            || (string)($stored['action'] ?? '') !== $action
            || intval($stored['amount'] ?? 0) !== $amount
            || (string)($stored['request_key'] ?? '') !== $requestKey) {
            throw new RuntimeException('积分调整请求标识已被不同内容使用，请刷新后重试');
        }
    }

    private static function insertLog(
        int $tenantId,
        int $userId,
        string $logNo,
        string $action,
        string $changeType,
        string $sceneCode,
        string $sourceType,
        string $sourceNo,
        int $amount,
        int $before,
        int $after,
        string $remark,
        array $extra = []
    ): void {
        $now = time();
        $encodedExtra = json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encodedExtra)) {
            throw new RuntimeException('积分流水扩展信息编码失败');
        }
        Db::name('ed_credit_log')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'log_no' => $logNo,
            'action' => $action,
            'change_type' => $changeType,
            'scene_code' => $sceneCode,
            'source_type' => $sourceType,
            'source_no' => $sourceNo,
            'change_amount' => $amount,
            'before_credits' => $before,
            'after_credits' => $after,
            'remark' => mb_substr($remark, 0, 512),
            'extra' => $encodedExtra,
            'create_time' => $now,
            'update_time' => $now,
        ]);
    }
}
