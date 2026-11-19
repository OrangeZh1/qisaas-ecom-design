<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$contracts = [
    'app/tenantapi/lists/app/ecom_design/GenerationTaskLists.php' => [
        'required' => [
            'id', 'task_no', 'skill_code', 'scene_code', 'model_code',
            'interface_code', 'task_type', 'platform_code', 'ratio',
            'spec_code', 'video_style_code', 'generate_count', 'status',
            'create_time',
        ],
        'query' => 'field(self::VISIBLE_FIELDS)',
    ],
    'app/tenantapi/lists/app/ecom_design/AnalysisTaskLists.php' => [
        'required' => [
            'id', 'task_no', 'interface_code', 'task_type', 'source_type',
            'platform_code', 'score_rule_code', 'status', 'fail_reason',
            'create_time',
        ],
        'query' => 'field(self::VISIBLE_FIELDS)',
    ],
    'app/tenantapi/lists/app/ecom_design/PackageOrderLists.php' => [
        'required' => [
            'id', 'order_no', 'user_id', 'package_code', 'package_name',
            'product_type', 'credit_amount', 'order_amount', 'pay_amount',
            'pay_way', 'pay_status', 'source', 'pay_time', 'refund_time',
            'remark', 'create_time', 'sn', 'nickname', 'account', 'mobile',
        ],
        'query' => 'field(self::QUERY_FIELDS)',
    ],
];

$forbidden = [
    'tenant_id',
    'request_payload',
    'execution_snapshot',
    'provider_params',
    'config_snapshot',
    'estimated_credits',
    'billing_mode',
    'quota_package_code',
    'quota_entitlement_revision',
    'quota_status',
    'request_key',
    'fulfillment_snapshot',
    'prepay_payload',
    'prepay_expire_time',
    'pay_sn',
    'transaction_id',
    'password',
    'salt',
    'callback_token_hash',
];

foreach ($contracts as $relative => $contract) {
    $source = file_get_contents($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));
    assertTrue($source !== false, '无法读取字段白名单文件：' . $relative);
    $fields = constantFields($source, 'VISIBLE_FIELDS');
    foreach ($contract['required'] as $field) {
        assertTrue(in_array($field, $fields, true), $relative . ' 缺少租户页面必需字段：' . $field);
    }
    foreach ($forbidden as $field) {
        assertTrue(!in_array($field, $fields, true), $relative . ' 暴露内部或敏感字段：' . $field);
    }
    assertTrue(str_contains($source, $contract['query']), $relative . ' 查询未使用显式字段白名单');
}

$order = file_get_contents($root . '/app/tenantapi/lists/app/ecom_design/PackageOrderLists.php') ?: '';
assertTrue(str_contains($order, 'array_intersect_key($row, array_flip(self::VISIBLE_FIELDS))'), '订单格式化出口未再次裁剪字段');
foreach (constantFields($order, 'QUERY_FIELDS') as $field) {
    $outputName = str_contains($field, '.') ? substr($field, strrpos($field, '.') + 1) : $field;
    assertTrue(in_array($outputName, constantFields($order, 'VISIBLE_FIELDS'), true), '订单查询字段未纳入输出白名单：' . $field);
}

echo 'List field whitelist contracts passed: generation, analysis and package order responses are least-privilege', PHP_EOL;

/** @return string[] */
function constantFields(string $source, string $constant): array
{
    $pattern = '/private const ' . preg_quote($constant, '/') . ' = \[(?<body>.*?)\];/s';
    if (!preg_match($pattern, $source, $match)) {
        throw new RuntimeException('缺少字段白名单常量：' . $constant);
    }
    preg_match_all("/'([^']+)'/", $match['body'], $fields);
    return $fields[1];
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
