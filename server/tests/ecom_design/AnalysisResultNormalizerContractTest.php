<?php
declare(strict_types=1);

use app\ecom_design\service\AnalysisResultNormalizerService;
use app\ecom_design\service\ResultPersistenceService;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/AnalysisResultNormalizerService.php';
require_once $sourceServer . '/app/ecom_design/service/ResultPersistenceService.php';

$rule = [
    'code' => 'default_detail_page_score',
    'name' => '详情页转化力评分',
    'total_score' => 100,
];
$dimensions = [
    ['code' => 'information_architecture', 'name' => '信息架构', 'weight' => 18],
    ['code' => 'first_screen_impact', 'name' => '首屏承接', 'weight' => 18],
    ['code' => 'selling_point_evidence', 'name' => '卖点与证据', 'weight' => 18],
    ['code' => 'visual_hierarchy', 'name' => '视觉层级', 'weight' => 16],
    ['code' => 'trust_conversion', 'name' => '信任与转化', 'weight' => 15],
    ['code' => 'brand_mobile_fit', 'name' => '品牌与移动适配', 'weight' => 15],
];

$fixturePath = __DIR__ . '/fixtures/task-8-analysis-provider-result.json';
$fixture = json_decode((string)file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
$legacy = AnalysisResultNormalizerService::normalize($fixture['output'], $rule, $dimensions);
assertSame(false, $legacy['score_meta']['trusted'] ?? null, '任务8的十维旧结果不应被标记为可信评分');
assertSame('invalid_provider_schema', $legacy['score_meta']['status'] ?? '', '无效旧结构未透明标记');
assertSame(18.0, floatval($legacy['total_score'] ?? -1), '任务8总分应由匹配到的规则维度重算，不能信任模型5.2');
assertSame(6, count($legacy['dimension_scores'] ?? []), '持久化维度必须严格收敛到当前六维规则');
assertSame(9, count($legacy['optimization_advice'] ?? []), '任务8的9条行动被错误拆分');
foreach ($legacy['optimization_advice'] as $action) {
    if (preg_match('/^\d+$/', trim((string)($action['action'] ?? '')))) {
        throw new RuntimeException('行动列表出现了独立数字卡片');
    }
}
assertSame(true, $legacy['optimization_advice'][1]['requires_verification'] ?? false, '30%/1000+/ISO声明未标记为待核实');
assertContains('需核实', (string)($legacy['optimization_advice'][1]['verification'] ?? ''), '未证实声明缺少核实要求');
assertContains('真实依据', (string)($legacy['optimization_advice'][1]['verification'] ?? ''), '量化、评价与认证声明的核实要求被缺失判断覆盖');
assertSame(true, $legacy['optimization_advice'][8]['requires_verification'] ?? false, '桌面截图推断移动端未标记为待核实');
foreach ([4, 5, 6, 7] as $index) {
    assertSame(true, $legacy['optimization_advice'][$index]['requires_verification'] ?? false, '绝对缺失或虚构事实未标记待核实：action ' . ($index + 1));
    assertContains('不能据此确认', (string)($legacy['optimization_advice'][$index]['issue'] ?? ''), '绝对缺失断言未降级：action ' . ($index + 1));
}
$legacyJson = json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
assertContains('完整素材或对应内容', $legacyJson, '通用分析结果仍未使用场景中性的复核口径');
assertNotContains('完整页面不存在', $legacyJson, '广告、主图或封面报告仍会出现页面专属缺失判断');

$validDimensions = [];
$scores = [12, 14, 13, 12, 10, 11];
foreach ($dimensions as $index => $dimension) {
    $validDimensions[] = [
        'code' => $dimension['code'],
        'name' => $dimension['name'],
        'score' => $scores[$index],
        'weight' => $dimension['weight'],
        'evidence' => ['画面中可定位的模块与文字证据 ' . ($index + 1)],
        'judgment' => '仅依据当前画面作出的判断',
        'confidence' => 'medium',
    ];
}
$recalculated = AnalysisResultNormalizerService::normalize([
    'total_score' => 99,
    'dimension_scores' => $validDimensions,
    'optimization_advice' => [[
        'priority' => 1,
        'dimension_code' => 'selling_point_evidence',
        'issue' => '卖点缺少当前画面内的证据对应',
        'evidence' => '首屏只有新品标题和商品组合图',
        'action' => '把已提供的真实卖点与对应细节图放在同一屏',
        'verification' => '无需额外数据',
    ]],
], $rule, $dimensions);
assertSame(true, $recalculated['score_meta']['trusted'] ?? null, '完整六维证据结构应通过服务端校验');
assertSame(72.0, floatval($recalculated['total_score'] ?? -1), '服务端未替换供应商错误总分');
assertSame(false, $recalculated['score_meta']['provider_total_matches'] ?? true, '供应商总分不一致未被记录');
assertContains('服务端', (string)($recalculated['score_meta']['notice'] ?? ''), '重算说明不清晰');

$insufficientDimensions = $validDimensions;
$insufficientDimensions[5]['evidence'] = ['仅提供桌面端截图，无法从当前画面判断移动端适配'];
$insufficient = AnalysisResultNormalizerService::normalize([
    'total_score' => 72,
    'dimension_scores' => $insufficientDimensions,
], $rule, $dimensions);
assertSame(false, $insufficient['score_meta']['trusted'] ?? null, '必选维度无法观察时不应展示可信总分');
assertSame('insufficient_evidence', $insufficient['score_meta']['status'] ?? '', '证据不足未使用透明状态');
assertSame(['brand_mobile_fit'], $insufficient['score_meta']['insufficient_evidence_dimensions'] ?? [], '证据不足维度未记录');

$snapshotMethod = new ReflectionMethod(ResultPersistenceService::class, 'analysisRuleConfig');
$snapshotMethod->setAccessible(true);
$snapshotDimensions = $dimensions;
$snapshotDimensions[0]['weight'] = 17;
$snapshotDimensions[1]['weight'] = 19;
[$snapshotRule, $resolvedDimensions, $snapshotMeta] = $snapshotMethod->invoke(null, [
    'execution_snapshot' => json_encode([
        'resolved_at' => '2026-07-15 00:00:00',
        'analysis_rule' => [
            'rule' => $rule,
            'dimensions' => $snapshotDimensions,
            'resolved_at' => '2026-07-15 00:00:00',
            'hash' => 'snapshot-contract-hash',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
]);
assertSame($rule['code'], $snapshotRule['code'] ?? '', '持久化未使用任务提交时的规则快照');
assertSame(17, intval($resolvedDimensions[0]['weight'] ?? 0), '持久化错误读取了任务完成时的数据库权重');
assertSame('execution_snapshot', $snapshotMeta['rule_snapshot_source'] ?? '', '规则快照来源未记录');
assertSame('snapshot-contract-hash', $snapshotMeta['rule_snapshot_hash'] ?? '', '规则快照哈希未保留');

echo 'Analysis result normalizer contracts passed: legacy guarded, 9 actions preserved, weighted total recalculated', PHP_EOL;

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle . ' actual=' . $haystack);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle . ' actual=' . $haystack);
    }
}
