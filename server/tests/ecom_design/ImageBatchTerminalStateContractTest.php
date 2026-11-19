<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';

$batch = sourceSection(
    $execution,
    'private static function processImageBatch(',
    'private static function deferImageBatchBilling('
);
$batchSuccess = sourceSection(
    $execution,
    'private static function finishImageBatchSucceeded(',
    'private static function handleResult('
);
$cancel = sourceSection(
    $execution,
    'public static function cancel(',
    'private static function process('
);
$safeBatchCancellation = sourceSection(
    $execution,
    'private static function isSafeImageBatchBetweenUnitsCancellation(',
    'private static function releaseCancellationLease('
);
$finishFailed = sourceSection(
    $execution,
    'private static function finishFailed(',
    'private static function context('
);
$process = sourceSection(
    $execution,
    'private static function process(',
    'private static function processDetailSegments('
);
$billingDeferral = sourceSection(
    $execution,
    'private static function deferImageBatchBilling(',
    'private static function handleResult('
);
$persistedBatchImages = sourceSection(
    $persistence,
    'public static function persistedBatchImages(',
    'public static function persistedDetailSegments('
);
$detailFinalize = sourceSection(
    $persistence,
    'private static function finalizePersistedDetailGeneration(',
    'private static function findGenerationResult('
);
$detailRetry = sourceSection(
    $execution,
    'private static function hasCompletePersistedDetailSegments(',
    'private static function handleResult('
);
$handleResult = sourceSection(
    $execution,
    'private static function handleResult(',
    'private static function finishLegacyImageBatchBillingManualReview('
);

// Multi-image outputs have already been downloaded, uploaded and inserted one by
// one. The terminal transition must only verify those rows; sending their local
// URLs through handleResult would materialize them a second time and may also be
// rejected by the outbound URL guard.
assertContains('self::finishImageBatchSucceeded(', $batch, '多图凑齐后缺少专用成功终态');
assertNotContains('self::handleResult(', $batch, '多图成功仍会回到通用结果持久化路径');
assertContains("Db::name('ed_generation_result')", $batchSuccess, '专用成功终态未在事务内重新核对已落库结果');
assertContains('$durableIds !== $expectedIds', $batchSuccess, '专用成功终态未核对 N 张结果均真实存在');
assertContains('count($outputsByIndex) !== $expected', $batchSuccess, '专用成功终态未核对稳定索引数量等于 N');
assertContains("'status' => 'succeeded'", $batchSuccess, '专用成功终态未把 attempt 更新为 succeeded');
assertContains("'phase' => 'completed'", $batchSuccess, '专用成功终态未把任务更新为 completed');
assertNotContains('ResultPersistenceService::persist(', $batchSuccess, '专用成功终态再次持久化了已落库图片');
assertNotContains('self::handleResult(', $batchSuccess, '专用成功终态仍委托给通用 handleResult');
assertNotContains('materialize(', $batchSuccess, '专用成功终态再次 materialize 已落库 URL');
assertNotContains('materialize(', $persistedBatchImages, '崩溃恢复查询不应下载或 materialize 已落库 URL');

// Detail-page segments are already durable before the composite is built. Local
// storage must be read from the trusted stored URI, not converted to localhost
// and sent back through the supplier URL guard. Cleanup must never unlink those
// source-of-truth segment files.
assertContains("\$saved['stored_file_url']", $detailFinalize, '详情长图拼接未读取原始持久化文件地址');
assertContains('self::localPublicPath($storedFileUrl)', $detailFinalize, '详情长图拼接未优先使用租户本地文件');
assertContains("\$localPath !== '' && is_file(\$localPath)", $detailFinalize, '本地详情分段缺少存在性校验');
assertContains('$temporaryTemps[] = $temp', $detailFinalize, '远程分段临时文件未单独跟踪');
assertContains('foreach ($temporaryTemps as $temp)', $detailFinalize, '详情拼接清理未限定为临时副本');
assertNotContains('foreach ($temps as $temp) @unlink', $detailFinalize, '详情拼接仍可能删除已落库分段原文件');

// Composite persistence retries are local-only and longer-lived. Exhaustion or
// a deadline transition freezes unresolved billing instead of refunding images
// that are already durable and consumed.
assertContains('ResultPersistenceService::persistedDetailSegments(', $detailRetry, '详情拼接重试未核对完整分段结果');
assertContains("->where('status', 'reserved')", $detailRetry, '详情拼接重试耗尽未冻结未决子单');
assertContains("'quota_status' => 'manual_review'", $detailRetry, '详情拼接重试耗尽仍可能进入自动退款');
assertContains('不会自动退款或重复扣费', $detailRetry, '详情拼接人工核对缺少资金安全说明');
assertNotContains('TaskBillingService::settle(', $detailRetry, '详情拼接人工核对仍调用失败退款结算');
assertContains('$persistRetryLimit = $detailCompositeRetry ? 12 : 3', $handleResult, '详情拼接未使用独立自动重试上限');
assertContains('不会再次调用供应商', $handleResult, '详情拼接重试未明确禁止重新请求供应商');
assertContains('self::finishDetailCompositeManualReview(', $finishFailed, '详情拼接超时仍可能绕过退款保护');

// A database id/count is not the provider unit number. Stable batch_index must
// survive persistence and be used both for crash recovery and billing replay.
assertContains("'batch_index' => \$index", $batch, '单张持久化元数据缺少稳定 batch_index');
assertContains("'batch_index'", $persistedBatchImages, '已落库结果恢复没有读取 batch_index');
assertContains("'batch_index'", $batchSuccess, '成功终态没有按 batch_index 核对结果');
assertNotContains('$index = count($outputs);', $batch, '下一张序号仍由结果数量推导，重入时可能索引倒退');
assertContains('$outputsByIndex[$batchIndex]', $batch, '恢复结果没有以 batch_index 建立稳定索引映射');
assertContains('foreach ($outputsByIndex as $persistedIndex => $output)', $batch, '补结算没有遍历稳定 batch_index 映射');
assertMatches('/settleGenerationUnit\s*\([^;]+\$persistedIndex/s', $batch, '逐张补结算未使用稳定 batch_index 键');
assertMatches(
    '/(?:usort|ksort|uksort|array_multisort)\s*\(/',
    $persistedBatchImages,
    '恢复结果未按稳定 batch_index 排序'
);

// Once at least one unit is consumed, an eventual failure is a failed task with
// an explicit partial_failed phase and an auditable k/N per-image charge summary.
assertContains("(\$hasConsumedUnits ? 'partial_failed' : 'failed')", $finishFailed, '部分成功后的失败终态未写入 partial_failed phase');
assertContains("'status' => 'failed'", $finishFailed, '部分失败没有保持 failed 终态');
assertContains("\$billingManualReview ? 'billing_manual_review'", $finishFailed, '已转人工核对的账务状态被失败流程覆盖');
assertContains(
    "'已保留 '",
    $finishFailed,
    '部分失败摘要未说明已保留结果'
);
assertMatches(
    '~\'已保留 \'\s*\.\s*\$[A-Za-z]+Count\s*\.\s*\'/\'\s*\.\s*\$expected[A-Za-z]*\s*\.\s*\' 张图片，按 \'\s*\.\s*\$[A-Za-z]+Count\s*\.\s*\' 张计费~',
    $finishFailed,
    '部分失败摘要未明确 k/N 和按 k 张计费'
);

// Between units no provider request is in flight, so processing + empty external
// id is cancellable. submitting + empty external id is deliberately different:
// provider acceptance is unknown and cancellation must be rejected.
assertContains('$safeImageBatchBetweenUnitsCancellation', $cancel, '取消流程未识别多图张间安全窗口');
assertContains('self::isSafeImageBatchBetweenUnitsCancellation($attempt, $task)', $cancel, '张间取消未调用完整安全状态检查');
assertContains("(string)(\$attempt['status'] ?? '') !== 'processing'", $safeBatchCancellation, '张间安全检查没有限定 processing');
assertContains("trim((string)(\$attempt['external_task_id'] ?? '')) !== ''", $safeBatchCancellation, '张间安全检查没有要求 external_task_id 为空');
assertContains("trim((string)(\$state['current_external_task_id'] ?? '')) !== ''", $safeBatchCancellation, '张间安全检查没有排除仍在查询的子任务');
assertContains("(\$state['submitting_index'] ?? null) !== null", $safeBatchCancellation, '张间安全检查没有排除供应商受理结果未知状态');
assertContains("'status' => 'consumed'", $safeBatchCancellation, '张间安全检查未确保已保留图片完成逐张结算');
assertContains('$ambiguousImageBatchSubmission', $cancel, '取消流程未单独识别供应商受理结果未知状态');
assertMatches(
    '/\$ambiguousImageBatchSubmission\s*=.*\$status\s*===\s*\'submitting\'.*\$externalTaskId\s*===\s*\'\'/sU',
    $cancel,
    'submitting 且 external_task_id 为空没有被标记为受理结果未知'
);
assertContains('$safeImageBatchBetweenUnitsCancellation = !$ambiguousImageBatchSubmission', $cancel, '供应商受理结果未知状态仍可能被当作张间安全窗口');
assertContains("\$status === 'processing' && \$providerExternalTaskIds", $cancel, '供应商取消确认分支未限制为已有外部任务的 processing');
assertContains('foreach ($targets as $target)', $cancel, '并发多图取消没有逐一取消全部在途供应商任务');
assertContains('$lockedProviderExternalTaskIds === $expectedProviderExternalTaskIds', $cancel, '取消终态未核对全部在途任务编号保持一致');
assertContains('if (!$safeQueuedCancellation && !$safeImageBatchBetweenUnitsCancellation && !$providerConfirmed)', $cancel, '非安全窗口且供应商未确认时仍可取消');
assertTrue(
    substr_count($cancel, '$safeImageBatchBetweenUnitsCancellation') >= 3,
    '张间安全取消没有在加锁前判断和事务内 CAS 中同时复核'
);
assertMatches('~\'phase\'\s*=>\s*\$partial[A-Za-z]+\s*\?\s*\'partial_cancelled\'\s*:\s*\'cancelled\'~', $cancel, '保留已完成图片时未写 partial_cancelled phase');
assertMatches(
    '~\'已保留 \'\s*\.\s*\$[A-Za-z]+Count\s*\.\s*\'/\'\s*\.\s*\$expected[A-Za-z]*\s*\.\s*\' 张图片，按 \'\s*\.\s*\$[A-Za-z]+Count\s*\.\s*\' 张计费~',
    $cancel,
    '部分取消摘要未明确保留 k/N 且按 k 张计费'
);

// A pre-1.4.1 queued task owns one legacy all-or-nothing reservation and has no
// unit ledger. It must be refunded before a new supplier submission; an already
// submitted legacy provider task remains on the original all-or-nothing handler.
assertContains('$duomiImageBatch', $process, '执行入口未识别 Image2 多图升级边界');
assertContains('TaskBillingService::hasGenerationUnitBilling', $process, '多图编排未要求逐张计费子单');
assertContains('legacy_image_batch_requires_retry', $process, '升级前 queued 多图任务仍可能按新编排提交供应商');
assertContains('original all-or-nothing handler', $process, '已提交的旧多图任务未保留原子结算路径');
assertContains('finishLegacyImageBatchBillingManualReview', $execution, '旧多图部分落库后仍可能全额退回整批预占');
assertContains('legacy_image_batch_billing_manual_review', $execution, '旧多图部分落库没有可审计的人工核对终态');
assertContains('不会自动全额退款', $execution, '旧多图部分落库仍会对用户承诺全额退款');
$legacyFreeze = sourceSection(
    $execution,
    'private static function finishLegacyImageBatchBillingManualReview(',
    'private static function finishFailed('
);
assertContains("!in_array((string)(\$lockedAttempt['status'] ?? ''), self::ACTIVE, true)", $legacyFreeze, '旧任务从持久化重试恢复到 processing 后无法进入人工核对终态');
assertContains("->where('status', (string)\$lockedAttempt['status'])", $legacyFreeze, '旧任务人工核对未按实际活动执行状态做 CAS');
assertContains("->where('status', (string)\$lockedTask['status'])", $legacyFreeze, '旧任务人工核对未按实际活动任务状态做 CAS');
assertNotContains("attemptTemplateCode(\$attempt", $legacyFreeze, '历史模板快照缺失时旧多图部分落库保护仍会被绕过');
assertContains('finishLegacyImageBatchBillingManualReview(', $finishFailed, '旧多图保护只覆盖持久化重试耗尽，其他终态失败仍可能全额退款');
$legacyFreezePosition = strpos($finishFailed, 'finishLegacyImageBatchBillingManualReview(');
$fallbackPosition = strpos($finishFailed, '$fallback =', $legacyFreezePosition === false ? 0 : $legacyFreezePosition);
$genericTerminalPosition = strpos($finishFailed, "['status' => 'failed'", $legacyFreezePosition === false ? 0 : $legacyFreezePosition);
assertTrue(
    $legacyFreezePosition !== false
        && $fallbackPosition !== false
        && $genericTerminalPosition !== false
        && $legacyFreezePosition < $fallbackPosition
        && $legacyFreezePosition < $genericTerminalPosition,
    '旧多图部分落库冻结必须早于兜底切换和通用失败结算'
);

// Billing reconciliation may retry transiently, but a missing/conflicting unit
// can never keep processing forever or release a durable image reservation.
assertContains('$billingRetryCount >= 12', $billingDeferral, '逐张计费永久错误没有补偿次数上限');
assertContains('finishImageBatchBillingManualReview', $billingDeferral, '补偿耗尽后未进入人工核对终态');
assertContains("'phase' => 'billing_manual_review'", $billingDeferral, '人工核对终态缺少明确 phase');
assertContains("'quota_status' => 'manual_review'", $billingDeferral, '已落库图片的异常账单仍可能被自动退款');
assertContains("->where('status', 'reserved')", $billingDeferral, '人工核对未冻结未决逐张预占');
assertNotContains("self::settleTerminalTask('generation'", $billingDeferral, '人工核对终态仍调用失败退款结算');

echo 'Image batch terminal-state contracts passed: no rematerialization, stable indexes, partial failure and safe cancellation', PHP_EOL;

function sourceSection(string $source, string $startNeedle, string $endNeedle): string
{
    $start = strpos($source, $startNeedle);
    if ($start === false) {
        throw new RuntimeException('源码缺少区段起点：' . $startNeedle);
    }
    $end = strpos($source, $endNeedle, $start + strlen($startNeedle));
    if ($end === false || $end <= $start) {
        throw new RuntimeException('源码缺少区段终点：' . $endNeedle);
    }
    return substr($source, $start, $end - $start);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    assertTrue(str_contains($haystack, $needle), $message . '，缺少：' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    assertTrue(!str_contains($haystack, $needle), $message . '，不应包含：' . $needle);
}

function assertMatches(string $pattern, string $source, string $message): void
{
    assertTrue(preg_match($pattern, $source) === 1, $message . '，未匹配：' . $pattern);
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
