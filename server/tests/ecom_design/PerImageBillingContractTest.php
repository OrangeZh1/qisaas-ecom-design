<?php

function assertTrue($condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    assertTrue(str_contains($haystack, $needle), $message . '，缺少：' . $needle);
}

function assertBefore(string $first, string $second, string $source, string $message): void
{
    $left = strpos($source, $first);
    $right = strpos($source, $second, $left === false ? 0 : $left);
    assertTrue($left !== false && $right !== false && $left < $right, $message);
}

$root = dirname(__DIR__, 2);
$billingPath = $root . '/app/ecom_design/service/TaskBillingService.php';
$resolverPath = $root . '/app/ecom_design/service/SkillResolverService.php';
$executionPath = $root . '/app/ecom_design/service/AiExecutionService.php';
$entitlementPath = $root . '/app/ecom_design/service/EntitlementService.php';
$createPath = $root . '/app/api/logic/app/ecom_design/AppDataLogic.php';
$installPath = dirname($root) . '/app/ecom_design/database/install.sql';
$updatePath = dirname($root) . '/app/ecom_design/database/update.sql';

$billing = file_get_contents($billingPath);
$resolver = file_get_contents($resolverPath);
$execution = file_get_contents($executionPath);
$entitlement = file_get_contents($entitlementPath);
$create = file_get_contents($createPath);
$install = file_get_contents($installPath);
$update = file_get_contents($updatePath);

foreach ([$install, $update] as $sql) {
    assertContains('CREATE TABLE IF NOT EXISTS `__PREFIX__ed_generation_unit_billing`', $sql, '安装/升级 SQL 缺少逐张计费子单');
    assertContains('UNIQUE KEY `uk_generation_unit` (`task_id`,`unit_index`)', $sql, '图片序号缺少幂等唯一键');
    assertContains('UNIQUE KEY `uk_generation_result_billing` (`task_id`,`result_id`)', $sql, '结果计费缺少幂等唯一键');
    assertContains('`result_id` int unsigned NULL DEFAULT NULL', $sql, '预占期 result_id 必须允许 NULL');
    assertContains('`estimated_credits` decimal(10,2) unsigned NOT NULL DEFAULT 0.00', $sql, '逐张子单必须保留不可变单图小数价格');
    assertContains('MODIFY COLUMN `estimated_credits` decimal(10,2) unsigned', $sql, '安装/升级 SQL 缺少旧整数字段的小数价格迁移');
}

assertContains("['provider_policy']['image_count_mode'] ?? '') === 'serial_single'", $create, '任务创建未按单图编排快照启用逐张计费');
assertContains("\$creditUnit === 'image'", $create, '并发多图未限定 credits.unit=image 才启用逐张计费');
assertContains("'billing_unit' => \$billingUnit", $create, '预检响应未返回计费单位');
assertContains("'unit_credits' => \$unitCredits", $create, '预检响应未返回实际整数单张价格');
assertContains("'estimated_credits' => \$estimatedCredits", $create, '预检响应未返回与实扣一致的整数总价');
assertContains('TaskBillingService::reserveGenerationUnit(intval($task[\'id\']), 0, (string)$taskData[\'model_code\'])', $create, '创建任务未按所选模型只预占第 1 张');
assertContains('int $currentGenerationTaskId = 0', $entitlement, '逐张追加预占未排除当前任务的并发占位');
assertContains("->where('id', '<>', \$currentGenerationTaskId)", $entitlement, '并发校验仍会把当前逐张任务重复计入');
assertContains("->where('id', '<>', \$currentAnalysisTaskId)", $entitlement, '历史分析任务补预占仍会把自身重复计入');

assertContains("'generation_unit'", $billing, '逐张积分流水未使用独立幂等来源类型');
assertContains("\$creditUnit !== 'image'", $billing, '逐张预占未在计费服务内复核 credits.unit=image');
assertContains("\$base = trim((string)(\$task['task_no'] ?? '')) . ':image:' . \$unitIndex", $billing, '逐张积分流水缺少稳定 source_no');
assertContains("substr(hash('sha256', \$modelCode), 0, 12)", $billing, '逐张积分流水没有隔离不同模型的预扣来源');
assertContains('function () use ($taskId, $unitIndex, $modelCode): array', $billing, '逐张计费事务没有捕获实际执行模型，运行时无法按模型计价');
assertContains('原模型单图积分预扣未找到，停止切换模型以避免重复扣费', $billing, '逐张切换模型退款异常时仍可能继续扣除新模型积分');
assertContains('原模型积分预扣未找到，停止切换兜底模型以避免重复扣费', $billing, '整任务切换兜底退款异常时仍可能继续扣除新模型积分');
assertContains('if ($taskId > 0 && self::hasGenerationUnitBilling($taskId))', $billing, '逐张计费任务仍会误用整任务 generation 流水重定价');
assertContains('reserveGenerationUnit() 会通过 repriceGenerationUnitReservation()', $billing, '逐张兜底没有保留按实际模型迁移子单预扣的路径');
assertContains("if (\$status === 'reserved')", $billing, 'Worker 重入不能复用已有预占子单');
assertContains('当前图片已成功落库并结算，禁止重复提交供应商', $billing, '已结算图片仍可能被重新提交供应商');
assertContains("'result_id' => \$resultId", $billing, '逐张结算未绑定唯一落库结果');
assertContains("->where('result_id', \$resultId)", $billing, '同一 result_id 缺少应用层重复计费保护');
assertContains("if (!\$succeeded) self::releaseGenerationUnitReservation(\$unit);", $billing, '失败任务未只释放仍处于 reserved 的子单');
assertContains("if ((string)(\$unit['status'] ?? '') !== 'reserved') continue;", $billing, '终态结算可能错误释放已 consumed 图片');
assertContains('markGenerationUnitManualReview', $billing, '逐张预占无法实际退回时仍会被误标为 released');
assertContains("intval(\$assignment['entitlement_revision'] ?? 0) !== \$revision", $billing, '套餐换版后仍可能错误释放新套餐计数');
assertContains("floatval(\$unit['estimated_credits'] ?? 0) > 0.0 && \$refunded <= 0", $billing, '正数积分预占缺少退款流水时未转人工核对');
assertContains("\$data['phase'] = 'billing_manual_review'", $billing, '退款异常终态未显式转入计费人工核对');
assertContains('billingManualReviewSummary', $billing, '计费人工核对终态仍展示旧的自动结算摘要');
assertContains("\$task = self::task(\$kind, \$id) ?: \$task", $execution, '结算后通知仍使用旧状态，可能错误承诺自动退款');
assertContains('reconcileTerminalBilling will retry and notify afterwards', $execution, '账务结算异常时仍可能提前写入退款通知');
assertContains("if (\$counts['consumed'] > 0 && \$counts['reserved'] > 0) return 'partial_reserved';", $billing, '部分成功且仍有预占的任务缺少可补偿状态');
assertContains("if (\$counts['consumed'] > 0) return 'partial';", $billing, '部分成功任务缺少 partial 聚合状态');

$releaseStart = strpos($billing, 'private static function releaseGenerationUnitReservation(');
$releaseEnd = strpos($billing, 'private static function markGenerationUnitManualReview(', $releaseStart === false ? 0 : $releaseStart);
assertTrue($releaseStart !== false && $releaseEnd !== false && $releaseEnd > $releaseStart, '缺少逐张预占释放区段');
$release = substr($billing, $releaseStart, $releaseEnd - $releaseStart);
$revisionMismatch = strpos($release, "intval(\$assignment['entitlement_revision'] ?? 0) !== \$revision");
$manualReview = strpos($release, 'self::markGenerationUnitManualReview($unit);', $revisionMismatch === false ? 0 : $revisionMismatch);
$stopRelease = strpos($release, 'return;', $manualReview === false ? 0 : $manualReview);
$released = strpos($release, "'status' => 'released'", $stopRelease === false ? 0 : $stopRelease);
assertTrue(
    $revisionMismatch !== false
        && $manualReview !== false
        && $stopRelease !== false
        && $released !== false
        && $revisionMismatch < $manualReview
        && $manualReview < $stopRelease
        && $stopRelease < $released,
    '套餐或授予版本变化时必须先转人工核对并停止，不能继续标记 released'
);

$batchStart = strpos($execution, 'private static function processImageBatch(');
$batchEnd = strpos($execution, 'private static function deferImageBatchBilling(', $batchStart);
assertTrue($batchStart !== false && $batchEnd !== false, '缺少普通多图逐张执行路径');
$batch = substr($execution, $batchStart, $batchEnd - $batchStart);
assertBefore('TaskBillingService::reserveGenerationUnit(', '$result = $adapter->submit($context);', $batch, '图片必须先预占再提交供应商');
assertContains("\$context['params']['generate_count'] = 1", $batch, '多图编排的供应商单次请求数量未固定为 1');
assertContains("\$context['params']['count'] = 1", $batch, '多图编排仍可能把业务总张数发送给供应商');
assertBefore('$savedId = intval(', 'TaskBillingService::settleGenerationUnit(', $batch, '图片必须唯一落库后才结算');
assertContains('foreach ($outputsByIndex as $persistedIndex => $output)', $batch, 'Worker 重入未按已落库批次序号补偿逐张结算');
assertContains('image_unit_billing_reservation_failed', $batch, '后续图片预占失败没有独立终态');
assertContains('deferImageBatchBilling', $batch, '落库后结算异常没有保留结果等待补偿');

assertContains('TaskBillingService::hasGenerationUnitBilling(intval($locked[\'id\']))', $execution, 'ensureBillingReserved 未识别逐张子单');
assertContains("->whereIn('quota_status', ['reserved', 'partial_reserved'])", $execution, '终态对账未覆盖部分成功但退款待补偿的子单');
assertContains('TaskBillingService::hasConsumedGenerationUnits', $execution, '部分成功任务未阻止普通兜底 attempt');
assertContains('逐张计费多图任务不能切换到整批生成兜底接口', $execution, '逐张任务仍可切换到不兼容的整批兜底接口');
assertContains('已成功图片已保留并按张结算，停止创建整批兜底任务', $execution, '部分成功后的兜底保护说明缺失');
assertContains("(\$hasConsumedUnits ? 'partial_failed' : 'failed')", $execution, '部分成功失败未使用 partial_failed 终态');
assertContains("'已保留 ' . \$savedCount . '/' . \$expectedCount . ' 张图片，按 ' . \$savedCount . ' 张计费", $execution, '部分成功失败摘要未明确 k/N 与按 k 张计费');

require_once $billingPath;
$creditsMethod = new ReflectionMethod(\app\ecom_design\service\TaskBillingService::class, 'generationUnitCredits');
$creditsMethod->setAccessible(true);
$task = ['generate_count' => 3, 'estimated_credits' => 10.1];
foreach ([0, 1, 2] as $index) {
    assertTrue(abs($creditsMethod->invoke(null, $task, $index) - 4.0) < 0.00001, '历史快照每张必须使用相同整数积分价格');
}
$task['execution_snapshot'] = json_encode([
    'credits' => ['base' => 3.25, 'addition' => 0.1, 'unit' => 'image', 'multiplier' => 3, 'total' => 10.05],
    'credits_by_model' => [
        'primary_image' => ['base' => 3.25, 'addition' => 0.1, 'unit' => 'image', 'multiplier' => 3, 'total' => 10.05],
        'fallback_image' => ['base' => 6.1, 'addition' => 0.0, 'unit' => 'image', 'multiplier' => 3, 'total' => 18.3],
    ],
]);
foreach ([0, 1, 2] as $index) {
    assertTrue(abs($creditsMethod->invoke(null, $task, $index) - 4.0) < 0.00001, '每张必须使用与实际扣费一致的向上取整价格');
    assertTrue(abs($creditsMethod->invoke(null, $task, $index, 'fallback_image') - 7.0) < 0.00001, '逐张兜底必须读取实际模型自己的积分价格');
}
$tinyPriceTask = ['generate_count' => 3, 'estimated_credits' => 0.02];
foreach ([0, 1, 2] as $index) {
    assertTrue(abs($creditsMethod->invoke(null, $tinyPriceTask, $index) - 1.0) < 0.00001, '正数单图价不能因总价均摊变成 0');
}

require_once $resolverPath;
$quoteMethod = new ReflectionMethod(\app\ecom_design\service\SkillResolverService::class, 'billableCreditQuote');
$quoteMethod->setAccessible(true);
$quote = $quoteMethod->invoke(null, [
    'base' => 3.25,
    'addition' => 0.1,
    'unit' => 'image',
    'multiplier' => 3,
    'total' => 10.05,
]);
assertTrue(($quote['unit_credits'] ?? 0) === 4, '单张 3.35 积分必须报价为实际扣费 4 积分');
assertTrue(($quote['total'] ?? 0) === 12, '3 张图片必须显示并最多扣除 12 积分');
$integerBoundaryQuote = $quoteMethod->invoke(null, [
    'base' => 3.9,
    'addition' => 0.1,
    'unit' => 'image',
    'multiplier' => 2,
    'total' => 8.0,
]);
assertTrue(($integerBoundaryQuote['unit_credits'] ?? 0) === 4, '浮点误差不能把单张 4 积分错误上取整为 5');
$positiveTinyQuote = $quoteMethod->invoke(null, [
    'base' => 0.001,
    'addition' => 0.0,
    'unit' => 'image',
    'multiplier' => 3,
    'total' => 0.0,
]);
assertTrue(($positiveTinyQuote['unit_credits'] ?? 0) === 1, '正数单图价格按两位小数规范化后仍不能归零');
assertTrue(($positiveTinyQuote['total'] ?? 0) === 3, '正数微小价格的多图总价必须与逐张扣费一致');
assertContains("'estimated_credits' => \$billingQuote['total']", $resolver, '任务总价仍可能展示小数理论价');

echo "Per-image billing contract passed.\n";
