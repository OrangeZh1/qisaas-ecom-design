<?php
declare(strict_types=1);

use app\ecom_design\service\AiExecutionService;
use app\ecom_design\service\ResultPersistenceService;

$serverRoot = dirname(__DIR__, 2);
require_once $serverRoot . '/app/ecom_design/service/AiExecutionService.php';
require_once $serverRoot . '/app/ecom_design/service/ResultPersistenceService.php';

$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$adapter = file_get_contents($serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php') ?: '';

foreach ([
    'ResultPersistenceService::persistedBatchImages' => '多图重入未从已落库结果恢复进度',
    "'image_batch_submission_ambiguous'" => '供应商受理结果未知时仍可能自动重复提交',
    "'batch_attempt_public_id'" => '增量持久化结果未绑定本次执行 attempt',
    '$context[\'idempotency_key\'] = $submissionKey' => '多图子请求缺少稳定幂等键',
    "'status' => 'processing'" => '完成一张后未保持同一 attempt 的续跑状态',
    "'persistence_meta' => [" => '单张供应商结果未在推进编排前持久化',
    "'image_batch_duplicate_content'" => '内容相同但地址不同的图片仍可能重复结算',
    'MAX_SNAPSHOT_BYTES = 16_000_000' => '执行快照上限与 MEDIUMTEXT 容量不匹配',
    "throw new RuntimeException('[nonretryable]执行快照超过安全存储上限')" => '超限快照仍可能被截断成非法 JSON',
] as $needle => $message) {
    assertContains($needle, $execution, $message);
}

foreach ([
    'public static function persistedBatchImages' => '结果服务缺少崩溃恢复查询',
    'hash_file(\'sha256\', $temp)' => '图片去重仍依赖 URL 或输出描述符',
    'findGenerationResultByContentHash' => '持久化前未按文件内容复核重复结果',
    '\'content_hash\' => $contentHash' => '结果内容指纹未随记录保存',
    'mergeGenerationResultBatchAttempts' => '内容去重命中旧结果时未合并当前 attempt',
    "'batch_attempt_public_ids' => \$ids" => '多图重入进度未支持多 attempt 关联',
    'enqueuePersistenceCompensation' => '已上传但未落库的对象缺少补偿入口',
    'StorageCleanupService::enqueueGenerationResults' => '上传孤儿未接入持久化存储清理队列',
] as $needle => $message) {
    assertContains($needle, $persistence, $message);
}
assertContains('[\'Idempotency-Key\' => $idempotencyKey]', $adapter, '供应商 POST 未携带多图子请求幂等键');

$ambiguousGuard = strpos($execution, "'image_batch_submission_ambiguous'");
$submit = strpos($execution, '$result = $adapter->submit($context);', $ambiguousGuard === false ? 0 : $ambiguousGuard);
if ($ambiguousGuard === false || $submit === false || $ambiguousGuard >= $submit) {
    throw new RuntimeException('受理结果未知保护必须发生在供应商重提之前');
}
$persist = strpos($execution, "'persistence_meta' => [", $submit);
$append = strpos($execution, '$outputs[] = [', $persist === false ? 0 : $persist);
if ($persist === false || $append === false || $persist >= $append) {
    throw new RuntimeException('多图子结果必须先完成持久化，再推进编排输出计数');
}

$materialize = strpos($persistence, '$temp = self::materialize($output, $type)');
$try = strpos($persistence, 'try {', $materialize === false ? 0 : $materialize);
$upload = strpos($persistence, '$uploadedUri = self::uploadLocal(', $try === false ? 0 : $try);
$insert = strpos($persistence, "Db::name('ed_generation_result')->insertGetId", $upload === false ? 0 : $upload);
$catch = strpos($persistence, '} catch (\\Throwable $e) {', $insert === false ? 0 : $insert);
$compensate = strpos($persistence, 'self::enqueuePersistenceCompensation(', $catch === false ? 0 : $catch);
$finally = strpos($persistence, '} finally {', $catch === false ? 0 : $catch);
$unlinkTemp = strpos($persistence, '@unlink($temp)', $finally === false ? 0 : $finally);
$unlinkCover = strpos($persistence, '@unlink($coverTemp)', $finally === false ? 0 : $finally);
if ($materialize === false || $try === false || $upload === false || $insert === false || $catch === false
    || $compensate === false || $finally === false || $unlinkTemp === false || $unlinkCover === false
    || !($materialize < $try && $try < $upload && $upload < $insert && $insert < $catch
        && $catch < $compensate && $compensate < $finally && $finally < $unlinkTemp && $finally < $unlinkCover)) {
    throw new RuntimeException('普通生成持久化未保证上传异常补偿与临时文件 finally 清理');
}

$attemptIds = new ReflectionMethod(ResultPersistenceService::class, 'batchAttemptPublicIds');
$attemptIds->setAccessible(true);
assertSame(
    ['attempt-old', 'attempt-current'],
    $attemptIds->invoke(null, [
        'batch_attempt_public_id' => 'attempt-old',
        'batch_attempt_public_ids' => ['attempt-old', ' attempt-current ', ''],
    ]),
    '新旧 attempt 元数据未安全兼容或去重'
);
$mergeMeta = new ReflectionMethod(ResultPersistenceService::class, 'mergeBatchAttemptMeta');
$mergeMeta->setAccessible(true);
$mergedMeta = $mergeMeta->invoke(null, [
    'role' => 'segment',
    'segment_code' => 'selling_points',
    'segment_index' => 2,
    'batch_attempt_public_id' => 'attempt-old',
], [
    'batch_attempt_public_id' => 'attempt-current',
]);
assertSame('segment', $mergedMeta['role'] ?? '', '合并 attempt 时破坏了详情图 role 元数据');
assertSame('selling_points', $mergedMeta['segment_code'] ?? '', '合并 attempt 时破坏了详情图分段元数据');
assertSame(2, $mergedMeta['segment_index'] ?? 0, '合并 attempt 时破坏了详情图顺序元数据');
assertSame(['attempt-old', 'attempt-current'], $mergedMeta['batch_attempt_public_ids'] ?? [], '已有结果未记录全部 attempt 归属');

$json = new ReflectionMethod(AiExecutionService::class, 'json');
$json->setAccessible(true);
$payload = ['image' => str_repeat('A', 512 * 1024)];
$encoded = $json->invoke(null, $payload);
if (strlen($encoded) <= 262144 || json_decode($encoded, true) !== $payload) {
    throw new RuntimeException('大于旧 256KB 阈值的合法 JSON 仍被截断或损坏');
}

echo 'Image batch crash safety contracts passed: staged outputs, content hashes, valid snapshots and ambiguous-submit guard', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . '，缺少：' . $needle);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}
