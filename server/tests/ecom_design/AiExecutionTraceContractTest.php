<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$service = file_get_contents($root . '/app/ecom_design/service/AiExecutionTraceService.php');
assertTrue($service !== false, '无法读取中转执行追踪服务');

foreach (['task_id', 'attempt_no', 'model_code', 'interface_code', 'external_task_id', 'status', 'error_message'] as $field) {
    assertTrue(str_contains($service, "'" . $field . "'"), '中转追踪响应缺少字段：' . $field);
}
foreach (['callback_token_hash', 'request_snapshot', 'response_snapshot'] as $field) {
    assertTrue(!str_contains($service, "'" . $field . "'"), '中转追踪响应不应暴露敏感字段：' . $field);
}
foreach (['interface_name', 'EdAiInterface::withoutGlobalScope', "whereIn('tenant_id'"] as $needle) {
    assertTrue(str_contains($service, $needle), '中转追踪缺少租户接口名称解析：' . $needle);
}
foreach (['interfaceSecrets', 'sanitizeAttempt', "['external_task_id', 'error_message']", "'edit_api_url'"] as $needle) {
    assertTrue(str_contains($service, $needle), '中转追踪未按接口凭据脱敏供应商可控字段：' . $needle);
}

$contracts = [
    'app/tenantapi/lists/app/ecom_design/GenerationTaskLists.php' => ['matchingTaskIds', 'decorateLists', 'external_task_id'],
    'app/tenantapi/lists/app/ecom_design/AnalysisTaskLists.php' => ['matchingTaskIds', 'decorateLists', 'external_task_id'],
    'app/tenantapi/logic/app/ecom_design/GenerationTaskLogic.php' => ['decorateDetail', "'generation'"],
    'app/tenantapi/logic/app/ecom_design/AnalysisTaskLogic.php' => ['decorateDetail', "'analysis'"],
];
foreach ($contracts as $file => $needles) {
    $content = file_get_contents($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file));
    assertTrue($content !== false, '无法读取契约文件：' . $file);
    foreach ($needles as $needle) {
        assertTrue(str_contains($content, $needle), $file . ' 缺少中转追踪契约：' . $needle);
    }
}

$workspace = dirname($root);
foreach (['generation-image', 'generation-video', 'analysis-task'] as $page) {
    $source = file_get_contents($workspace . '/tenant/ecom_design/views/' . $page . '/index.vue');
    assertTrue($source !== false, '无法读取任务页：' . $page);
    foreach (['external_task_id', '中转任务 ID', 'interface_name', '使用接口', 'execution_attempts', '中转执行记录'] as $needle) {
        assertTrue(str_contains($source, $needle), $page . ' 缺少中转追踪展示：' . $needle);
    }
    assertTrue(!str_contains($source, 'label="进度"'), $page . ' 不应继续展示冗余进度列');
    if ($page !== 'analysis-task') {
        assertTrue(str_contains($source, 'label="场景 / 模型"'), $page . ' 应使用明确的场景 / 模型列名');
        assertTrue(!str_contains($source, 'label="解析链"'), $page . ' 不应继续使用含混的解析链列名');
    }
}

echo 'AI execution trace contracts passed: interface names, concise task tables and 3 traced task pages', PHP_EOL;

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
