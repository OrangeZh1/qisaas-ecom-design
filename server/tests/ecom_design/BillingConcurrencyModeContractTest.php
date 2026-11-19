<?php
declare(strict_types=1);

namespace app\ecom_design\service {
    final class EntitlementService
    {
        public static string $reservation = 'package';
        public static int $reserveCalls = 0;
        public static int $assertConcurrencyCalls = 0;

        public static function reserve(
            int $tenantId,
            int $userId,
            string $kind,
            int $amount = 1,
            int $currentGenerationTaskId = 0,
            int $currentAnalysisTaskId = 0
        ): void {
            self::$reserveCalls++;
            if (self::$reservation === 'concurrency_saturated') {
                throw new \RuntimeException('进行中的任务已达到并发上限 1');
            }
            if (self::$reservation !== 'package') {
                throw new \RuntimeException('套餐额度不足：剩余 0，本次需要 ' . $amount);
            }
        }

        public static function assertConcurrency(
            int $tenantId,
            int $userId,
            int $concurrentLimit = 0,
            int $currentGenerationTaskId = 0,
            int $currentAnalysisTaskId = 0
        ): void {
            self::$assertConcurrencyCalls++;
            throw new \RuntimeException('积分路径不应再检查套餐并发');
        }

        public static function settle(string $taskKind, int $taskId, bool $succeeded): void
        {
        }
    }

    final class CreditService
    {
        public static int $balance = 0;
        public static int $consumeCalls = 0;

        public static function consume(
            int $tenantId,
            int $userId,
            float $amount,
            string $sceneCode,
            string $sourceType,
            string $sourceNo
        ): int {
            self::$consumeCalls++;
            $credits = max(0, (int)ceil($amount));
            if (self::$balance < $credits) {
                throw new \RuntimeException('积分不足：当前可用 ' . self::$balance . '，本次需要 ' . $credits);
            }
            self::$balance -= $credits;
            return $credits;
        }

        public static function refund(...$args): int
        {
            return 1;
        }
    }
}

namespace think\facade {
    final class BillingModeFixtureQuery
    {
        public function where(...$args): self { return $this; }
        public function lock(bool $lock = true): self { return $this; }
        public function field(string $fields): self { return $this; }
        public function find(): array
        {
            return ['package_code' => 'PRO', 'entitlement_revision' => 7];
        }
    }

    final class Db
    {
        public static function name(string $table): BillingModeFixtureQuery
        {
            return new BillingModeFixtureQuery();
        }
    }
}

namespace {
use app\ecom_design\service\CreditService;
use app\ecom_design\service\EntitlementService;
use app\ecom_design\service\TaskBillingService;

$serverRoot = dirname(__DIR__, 2);
$billing = billingRead($serverRoot . '/app/ecom_design/service/TaskBillingService.php');
$entitlement = billingRead($serverRoot . '/app/ecom_design/service/EntitlementService.php');
$execution = billingRead($serverRoot . '/app/ecom_design/service/AiExecutionService.php');
require_once $serverRoot . '/app/ecom_design/service/TaskBillingService.php';

EntitlementService::$reservation = 'concurrency_saturated';
EntitlementService::$reserveCalls = 0;
EntitlementService::$assertConcurrencyCalls = 0;
CreditService::$balance = 10;
CreditService::$consumeCalls = 0;
$creditReservation = TaskBillingService::reserveWithSnapshot(
    9,
    17,
    'generation',
    1,
    3,
    'generation',
    'TASK-CREDIT'
);
billingSame('credit', $creditReservation['mode'] ?? '', '套餐并发饱和且积分充足时未真实切换为 credit 模式');
billingSame(7, CreditService::$balance, '积分兜底未扣除真实预扣数量');
billingSame(1, CreditService::$consumeCalls, '套餐并发饱和时积分预扣次数错误');
billingSame(0, EntitlementService::$assertConcurrencyCalls, '积分预扣成功后仍再次执行套餐并发检查');

CreditService::$balance = 0;
CreditService::$consumeCalls = 0;
billingThrows(
    static fn() => TaskBillingService::reserveWithSnapshot(
        9,
        17,
        'generation',
        1,
        3,
        'generation',
        'TASK-NO-CREDIT'
    ),
    ['并发上限 1', '积分不足：当前可用 0，本次需要 3'],
    '套餐并发饱和且无积分时没有清晰返回两个真实失败原因'
);
billingSame(0, EntitlementService::$assertConcurrencyCalls, '无积分失败路径仍额外执行套餐并发检查');

EntitlementService::$reservation = 'package';
CreditService::$balance = 10;
CreditService::$consumeCalls = 0;
$packageReservation = TaskBillingService::reserveWithSnapshot(
    9,
    17,
    'generation',
    1,
    3,
    'generation',
    'TASK-PACKAGE'
);
billingSame('package', $packageReservation['mode'] ?? '', '套餐预占成功后未保留 package 模式');
billingSame('PRO', $packageReservation['package_code'] ?? '', '套餐计费快照缺少真实套餐编码');
billingSame(7, $packageReservation['entitlement_revision'] ?? 0, '套餐计费快照缺少真实授予版本');
billingSame(0, CreditService::$consumeCalls, 'package 模式错误扣除了积分');

$packageReserve = billingSection(
    $entitlement,
    'public static function reserve(',
    'public static function assertConcurrency('
);
billingContains('self::assertConcurrency(', $packageReserve, '套餐额度预占缺少并发权益检查');
billingContains("->inc(\$usedField, \$amount)", $packageReserve, '套餐额度预占未增加已用计数');

$unifiedReserve = billingSection(
    $billing,
    'public static function reserveWithSnapshot(',
    'public static function reserveGenerationUnit('
);
billingContains('EntitlementService::reserve(', $unifiedReserve, '统一计费未优先尝试套餐额度');
billingContains('CreditService::consume(', $unifiedReserve, '套餐不可用时未进入积分兜底');
billingContains("return ['mode' => 'credit', 'package_code' => '', 'entitlement_revision' => 0]", $unifiedReserve, '积分兜底没有返回纯积分快照');
billingNotContains("str_contains(\$e->getMessage(), '并发上限')", $unifiedReserve, '套餐并发已满时仍禁止积分兜底');
billingNotContains('EntitlementService::assertConcurrency', $unifiedReserve, '纯积分任务仍被套餐并发上限限制');

$fallbackReprice = billingSection(
    $billing,
    'public static function repriceGenerationTaskLocked(',
    'public static function settle('
);
billingNotContains('EntitlementService::assertConcurrency', $fallbackReprice, '积分任务切换兜底模型时重新施加套餐并发上限');
billingBefore('CreditService::refund(', 'CreditService::consume(', $fallbackReprice, '整任务兜底重定价必须先退回原预扣再扣新价格');
billingContains('原模型积分预扣未找到，停止切换兜底模型以避免重复扣费', $fallbackReprice, '整任务兜底重定价丢失幂等退款保护');

$unitReprice = billingSection(
    $billing,
    'private static function repriceGenerationUnitReservation(',
    'private static function formatUnitReservation('
);
billingNotContains('EntitlementService::assertConcurrency', $unitReprice, '积分单图切换模型时重新施加套餐并发上限');
billingBefore('CreditService::refund(', 'CreditService::consume(', $unitReprice, '单图兜底重定价必须先退回原预扣再扣新价格');
billingContains('原模型单图积分预扣未找到，停止切换模型以避免重复扣费', $unitReprice, '单图兜底重定价丢失幂等退款保护');

billingContains("if ((string)(\$unit['status'] ?? '') !== 'reserved') continue;", $billing, '部分成功任务仍可能退回已落库图片的预扣');
billingContains("floatval(\$unit['estimated_credits'] ?? 0) > 0.0 && \$refunded <= 0", $billing, '单图正数积分退款失败未转人工核对');
billingContains("if (\$counts['consumed'] > 0) return 'partial';", $billing, '部分成功计费缺少 partial 聚合终态');
billingContains('TaskBillingService::reserveWithSnapshot(', $execution, 'Worker 历史任务补预占未复用统一计费模式');
billingContains("\$taskKind === 'generation' ? intval(\$locked['id']) : 0", $execution, 'Worker 补预占把当前历史生成任务误算为新的套餐并发');
billingContains("\$taskKind === 'analysis' ? intval(\$locked['id']) : 0", $execution, 'Worker 补预占把当前历史分析任务误算为新的套餐并发');
billingContains("->where('id', '<>', \$currentAnalysisTaskId)", $entitlement, '分析任务补预占未从并发计数中排除自身');

echo "Billing concurrency mode contracts passed: package-only limit, uncapped credits, idempotent fallback and partial refunds\n";

function billingRead(string $path): string
{
    $source = file_get_contents($path);
    if (!is_string($source) || $source === '') throw new RuntimeException('源码不存在或为空：' . $path);
    return str_replace(["\r\n", "\r"], "\n", $source);
}

function billingSection(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = strpos($source, $end, $startAt === false ? 0 : $startAt);
    if ($startAt === false || $endAt === false || $endAt <= $startAt) {
        throw new RuntimeException('无法提取计费契约源码区段');
    }
    return substr($source, $startAt, $endAt - $startAt);
}

function billingContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ' missing=' . $needle);
}

function billingNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ' unexpected=' . $needle);
}

function billingBefore(string $first, string $second, string $source, string $message): void
{
    $left = strpos($source, $first);
    $right = strpos($source, $second, $left === false ? 0 : $left);
    if ($left === false || $right === false || $left >= $right) throw new RuntimeException($message);
}

function billingSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function billingThrows(callable $callback, array $needles, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        foreach ($needles as $needle) {
            if (!str_contains($e->getMessage(), $needle)) {
                throw new RuntimeException($message . ' actual=' . $e->getMessage());
            }
        }
        return;
    }
    throw new RuntimeException($message . ' actual=no exception');
}
}
