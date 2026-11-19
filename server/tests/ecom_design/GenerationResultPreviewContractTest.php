<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
$logic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/GenerationTaskLogic.php') ?: '';
$view = file_get_contents($projectRoot . '/tenant/ecom_design/views/generation-image/index.vue') ?: '';

assertContains("\$result['role']", $logic, '任务详情接口没有暴露长图/分段角色');
assertContains("\$result['segment_name']", $logic, '任务详情接口没有暴露分段名称');
assertContains("unset(\$result['placeholder_meta'])", $logic, '任务详情接口仍直接暴露内部结果元数据');

assertContains('const compositeResult = computed', $view, '图片任务详情没有识别拼接长图');
assertContains('const segmentResults = computed', $view, '图片任务详情没有识别详情分段图');
assertContains('拼接后的详情长图', $view, '图片任务详情缺少最终长图标签');
assertContains('class="composite-result__viewport"', $view, '图片任务详情缺少可滚动长图预览');
assertContains(':src="safeFileUrl(compositeResult.file_url)"', $view, '长图预览未复用安全文件地址校验');
assertContains('1 张长图 + ${segmentResults.value.length} 张分段图', $view, '生成结果摘要没有区分长图和分段图');
assertContains('size="760px"', $view, '图片任务详情抽屉宽度不足以查看长图样式');

echo 'Generation result preview contracts passed: explicit metadata, composite preview and segment gallery', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}
