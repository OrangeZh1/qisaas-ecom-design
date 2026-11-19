<?php
declare(strict_types=1);

use app\api\logic\app\ecom_design\AppDataLogic;
use app\ecom_design\service\AnalysisResultNormalizerService;

$sourceServer = dirname(__DIR__, 2);
$runtimeServer = rtrim((string)(getenv('QISAAS_SERVER_ROOT') ?: $sourceServer), '/\\');
$autoload = $runtimeServer . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('缺少框架运行时，请设置 QISAAS_SERVER_ROOT 指向含 vendor 的 server 目录');
}
require $autoload;
require_once $sourceServer . '/app/api/logic/app/ecom_design/AppDataLogic.php';
require_once $sourceServer . '/app/ecom_design/service/AnalysisResultNormalizerService.php';

$app = new think\App();
$app->initialize();

$taskListsSource = methodSource(AppDataLogic::class, 'taskLists');
assertContains("if (\$type === 'analysis')", $taskListsSource, '任务列表没有识别 type=analysis');
assertContains('return self::analysisTaskLists($params, $userId);', $taskListsSource, 'type=analysis 没有进入独立分析历史分页');

$analysisTaskLists = privateMethod(AppDataLogic::class, 'analysisTaskLists');
$emptyPage = $analysisTaskLists->invoke(null, [
    'page_no' => 0,
    'page_size' => 999,
    'status' => 'all',
], 0);
assertSame([], $emptyPage['lists'] ?? null, '未登录用户的分析历史必须返回空列表');
assertSame(0, $emptyPage['count'] ?? null, '未登录用户的分析历史总数必须为 0');
assertSame(1, $emptyPage['page_no'] ?? null, '分析历史页码下限未生效');
assertSame(50, $emptyPage['page_size'] ?? null, '分析历史每页数量上限未生效');
assertSame(false, $emptyPage['more'] ?? null, '空分析历史错误标记为还有下一页');
assertSame(
    ['total', 'succeeded', 'processing', 'failed', 'cancelled'],
    array_keys($emptyPage['stats'] ?? []),
    '分析历史缺少状态统计元数据'
);

$fixturePath = __DIR__ . '/fixtures/task-8-analysis-provider-result.json';
$fixture = json_decode((string)file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);
$normalized = AnalysisResultNormalizerService::normalize(
    $fixture['output'],
    ['code' => 'default_detail_page_score', 'name' => '详情页转化力评分', 'total_score' => 100],
    [
        ['code' => 'information_architecture', 'name' => '信息架构', 'weight' => 18],
        ['code' => 'first_screen_impact', 'name' => '首屏承接', 'weight' => 18],
        ['code' => 'selling_point_evidence', 'name' => '卖点与证据', 'weight' => 18],
        ['code' => 'visual_hierarchy', 'name' => '视觉层级', 'weight' => 16],
        ['code' => 'trust_conversion', 'name' => '信任与转化', 'weight' => 15],
        ['code' => 'brand_mobile_fit', 'name' => '品牌与移动适配', 'weight' => 15],
    ]
);
$actions = $normalized['optimization_advice'] ?? [];
assertSame(9, count($actions), '任务 8 的 9 条结构化建议被拆分或丢失');
foreach ($actions as $index => $action) {
    assertSame(true, is_array($action), '任务 8 建议必须保持结构化对象');
    $actionText = trim((string)($action['action'] ?? ''));
    $evidenceText = trim((string)($action['evidence'] ?? ''));
    if ($actionText === '' || preg_match('/^\d+(?:\.\d+)?$/', $actionText)) {
        throw new RuntimeException('任务 8 第 ' . ($index + 1) . ' 条建议退化为数字或空卡片');
    }
    if ($evidenceText === '') {
        throw new RuntimeException('任务 8 第 ' . ($index + 1) . ' 条建议缺少可见依据');
    }
}

$tenantViewPath = dirname($sourceServer) . '/tenant/ecom_design/views/analysis-task/index.vue';
$tenantView = file_get_contents($tenantViewPath) ?: '';
$tenantLogic = file_get_contents($sourceServer . '/app/tenantapi/logic/app/ecom_design/AnalysisTaskLogic.php') ?: '';
assertContains('use app\\common\\service\\FileService;', $tenantLogic, '分析任务详情未接入统一文件 URL 解析');
assertContains('FileService::getFileUrl($uri)', $tenantLogic, '分析原图对象键仍会被浏览器按后台路由解析');
assertContains('@click="openVisualReport(row)">可视化报告</el-button>', $tenantView, '分析任务列表缺少可视化报告按钮');
assertContains('row.status === \'succeeded\'', $tenantView, '可视化报告按钮没有限制为成功任务');
assertContains('title="页面分析可视化报告"', $tenantView, '后台缺少页面分析可视化报告容器');
assertContains('await analysisTaskDetail({ id: row.id })', $tenantView, '可视化报告没有加载任务详情结果');
assertContains('v-for="(item, index) in reportView.actions"', $tenantView, '可视化报告没有按结构化行动逐条渲染');
assertContains('保存报告图片', $tenantView, '后台可视化报告缺少完整图片导出入口');
assertContains('activeReportSection', $tenantView, '后台可视化报告仍一次性纵向展开');

$pcViewPath = dirname($sourceServer) . '/pc/src/views/AnalysisView.vue';
$pcView = file_get_contents($pcViewPath) ?: '';
assertContains('保存图片', $pcView, 'PC 分析报告缺少图片导出入口');
assertContains('reportSection', $pcView, 'PC 分析报告仍一次性纵向展开');

$normalizeActionsSource = sourceBetween($tenantView, 'const normalizeActions =', 'const normalizeRisks =');
assertContains('item.action || item.suggestion', $normalizeActionsSource, '后台建议归一化没有优先读取行动/建议字段');
assertContains('item.visible_evidence || item.evidence', $normalizeActionsSource, '后台建议归一化没有保留可见依据');
assertNotContains('Object.values(item)', $normalizeActionsSource, '后台建议归一化仍会把对象字段递归拆成数字/文本卡片');

echo 'Analysis history visualization contracts passed: paginated history metadata, report entry, task-8 actions preserved', PHP_EOL;

function privateMethod(string $class, string $name): ReflectionMethod
{
    $method = new ReflectionMethod($class, $name);
    $method->setAccessible(true);
    return $method;
}

function methodSource(string $class, string $name): string
{
    $method = new ReflectionMethod($class, $name);
    $lines = file($method->getFileName(), FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException('无法读取方法源码：' . $class . '::' . $name);
    }
    return implode("\n", array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
}

function sourceBetween(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = $startAt === false ? false : strpos($source, $end, $startAt + strlen($start));
    if ($startAt === false || $endAt === false) {
        throw new RuntimeException('无法提取后台建议归一化源码片段');
    }
    return substr($source, $startAt, $endAt - $startAt);
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle);
    }
}
