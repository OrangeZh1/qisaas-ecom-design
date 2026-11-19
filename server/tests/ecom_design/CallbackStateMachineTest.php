<?php
declare(strict_types=1);

use app\ecom_design\service\AiExecutionService;
use think\facade\Db;

$sourceServer = dirname(__DIR__, 2);
$runtimeServer = rtrim((string)(getenv('QISAAS_SERVER_ROOT') ?: $sourceServer), '/\\');
$autoload = $runtimeServer . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('缺少框架运行时，请设置 QISAAS_SERVER_ROOT 指向含 vendor 的 server 目录');
}
$loader = require $autoload;
if (is_object($loader) && method_exists($loader, 'addPsr4')) {
    $loader->addPsr4('app\\', $sourceServer . '/app/', true);
}
require_once $sourceServer . '/app/ecom_design/service/AiExecutionService.php';

$app = new think\App();
$app->initialize();

$tokenMethod = new ReflectionMethod(AiExecutionService::class, 'callbackToken');
$tokenMethod->setAccessible(true);
$publicId = 'callback_test_' . bin2hex(random_bytes(8));
$interfaceCode = 'callback_' . bin2hex(random_bytes(8));
$token = (string)$tokenMethod->invoke(null, $publicId);
$now = time();
$interfaceId = Db::name('ed_ai_interface')->insertGetId([
    'tenant_id' => 10,
    'code' => $interfaceCode,
    'name' => 'Callback contract fixture',
    'template_code' => 'custom_openai',
    'operation_region' => 'domestic',
    'provider' => 'openai_compatible',
    'base_url' => 'https://provider.example.test/v1',
    'capabilities' => '[]',
    'extra_config' => '{}',
    'status' => 1,
    'create_time' => $now,
    'update_time' => $now,
]);
$attemptId = Db::name('ed_ai_execution_attempt')->insertGetId([
    'tenant_id' => 10,
    'public_id' => $publicId,
    'task_kind' => 'generation',
    'task_id' => 2000000000 + random_int(1, 1000000),
    'attempt_no' => 1,
    'model_code' => 'default_video',
    'interface_code' => $interfaceCode,
    'template_code' => 'custom_openai',
    'operation_region' => 'domestic',
    'external_task_id' => 'provider-task-test',
    'callback_token_hash' => hash('sha256', $token),
    'status' => 'processing',
    'progress' => 20,
    'next_action_time' => $now + 30,
    'deadline_time' => $now + 900,
    'create_time' => $now,
    'update_time' => $now,
]);

try {
    $payload = ['id' => 'event-1', 'status' => 'processing'];
    $first = AiExecutionService::receiveCallback($publicId, $token, json_encode($payload), $payload, [], 'application/json');
    assertTrue(($first['accepted'] ?? false) && !($first['duplicate'] ?? true), '首次回调未被接收');
    $duplicate = AiExecutionService::receiveCallback($publicId, $token, json_encode($payload), $payload, [], 'application/json');
    assertTrue(($duplicate['duplicate'] ?? false), '重复事件未去重');

    $wrongTokenRejected = false;
    try {
        AiExecutionService::receiveCallback($publicId, 'wrong-token', '{}', [], [], 'application/json');
    } catch (RuntimeException) {
        $wrongTokenRejected = true;
    }
    assertTrue($wrongTokenRejected, '错误回调令牌未拒绝');

    Db::name('ed_ai_execution_attempt')->where('id', $attemptId)->update(['status' => 'succeeded', 'progress' => 100, 'finish_time' => time()]);
    $latePayload = ['id' => 'event-2', 'status' => 'failed'];
    AiExecutionService::receiveCallback($publicId, $token, json_encode($latePayload), $latePayload, [], 'application/json');
    $attempt = Db::name('ed_ai_execution_attempt')->where('id', $attemptId)->find();
    $lateEvent = Db::name('ed_ai_callback_event')->where('attempt_id', $attemptId)->where('provider_event_id', 'event-2')->find();
    assertTrue(($attempt['status'] ?? '') === 'succeeded', '成功终态被迟到失败回调覆盖');
    assertTrue(($lateEvent['status'] ?? '') === 'ignored', '迟到终态事件未记录为 ignored');

    echo 'Callback state machine passed: token, duplicate, terminal ordering', PHP_EOL;
} finally {
    Db::name('ed_ai_callback_event')->where('attempt_id', $attemptId)->delete();
    Db::name('ed_ai_execution_attempt')->where('id', $attemptId)->delete();
    Db::name('ed_ai_interface')->where('id', $interfaceId)->delete();
}

function assertTrue(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}
