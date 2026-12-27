<?php
declare(strict_types=1);

use app\ecom_design\service\AiModelCapabilityService;
use app\ecom_design\service\ProviderParameterGuard;
use app\ecom_design\service\provider\GenericProviderAdapter;

$service = dirname(__DIR__, 2) . '/app/ecom_design/service/';
foreach ([
    'AiModelCapabilityService', 'ProviderParameterGuard', 'RatioService', 'DetailPageImageService',
    'BackgroundRemovalService', 'provider/ProviderAdapterInterface', 'provider/GenericProviderAdapter',
] as $file) {
    require_once $service . $file . '.php';
}

function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function rejected(callable $action, string $message): void
{
    try {
        $action();
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), $message), $error->getMessage());
        return;
    }
    throw new RuntimeException('应拒绝该请求：' . $message);
}

$options = [
    'ratios' => ['1:1', '3:4'], 'sizes' => ['1024x1024', '2K'],
    'qualities' => ['standard', 'hd'], 'modes' => ['text_to_image', 'image_to_image'],
];
$model = [
    'tenant_id' => 17, 'interface_code' => 'media', 'code' => 'shop_image',
    'model_name' => 'tt-image-2.6', 'model_type' => 'image', 'status' => 1,
    'default_params' => json_encode($options),
];
$extra = ['protocol' => 'openai', 'query_api_url' => 'https://api.lk888.ai/v1/media/status?task_id={task_id}'];
$interface = [
    'tenant_id' => 17, 'code' => 'media', 'template_code' => 'custom_openai', 'status' => 1,
    'base_url' => 'https://api.lk888.ai/v1/media/generate', 'extra_config' => json_encode($extra),
];
$profile = AiModelCapabilityService::effectiveProfile($model, $interface);
$ref = $profile['inputs']['reference_images'] ?? [];
check(!empty($ref['supported']) && !empty($ref['multiple']) && $ref['max_count'] === 10, '参考图能力或上限错误');
check($ref['max_bytes'] === 10485760 && $ref['provider_field'] === 'params.images', '素材限制或字段错误');
check(!$profile['verified'] && $profile['output']['business_ratios'] === $options['ratios'], '覆盖了租户输出配置');
$nested = ['default_params' => json_encode(['param_schema' => $options]), 'code' => 'another_image'] + $model;
$modern = ['query_api_url' => 'https://api.lk888.ai/v1/skills/task-status?task_id={task_id}'] + $extra;
check(AiModelCapabilityService::effectiveProfile($nested, ['extra_config' => $modern] + $interface) === $profile,
    '嵌套配置、不同模型编码或新版查询地址未识别');
$disabled = ['inputs' => ['reference_images' => ['supported' => false]]] + $options;
foreach ([
    [['tenant_id' => 18], []],
    [[], ['code' => 'other']],
    [['model_name' => 'tt-image-2.5'], []],
    [['model_type' => 'video'], []],
    [['default_params' => json_encode($disabled)], []],
    [[], ['template_code' => 'other']],
    [[], ['base_url' => 'https://api.lk888.ai.example.test/v1/media/generate']],
    [[], ['base_url' => 'https://api.lk888.ai/v1/images/generations']],
    [[], ['extra_config' => ['protocol' => 'other'] + $extra]],
    [[], ['extra_config' => ['edit_api_url' => 'https://example.test/edit'] + $extra]],
    [[], ['extra_config' => ['query_api_url' => 'https://api.lk888.ai/v1/media/status?task_id=42']]],
] as [$modelChange, $interfaceChange]) {
    $other = AiModelCapabilityService::effectiveProfile($modelChange + $model, $interfaceChange + $interface);
    check(empty($other['inputs']['reference_images']['supported']), '误开放了不匹配或已禁用的连接');
}

$scene = [
    'code' => 'main_image', 'task_type' => 'main_image', 'scene_type' => 'image',
    'extra_config' => json_encode(['credit_rule' => [
        'base_credits' => 6, 'unit' => 'image', 'ratios' => ['1:1', '3:4'],
        'modes' => [['value' => 'text_to_image'], ['value' => 'image_to_image', 'credits' => 1]],
    ]]),
];
$images = ['https://cdn.example.test/one.png', 'https://cdn.example.test/two.webp'];
$guard = static fn(array $refs, array $changes = []) => ProviderParameterGuard::normalize(
    $changes + ['source_images' => $refs, 'ratio' => '1:1', 'count' => 1], $scene, $model, [], $interface
);
$adapter = new GenericProviderAdapter($interface);
$build = new ReflectionMethod($adapter, 'buildSubmitBody');
$body = static fn(array $policy, array $params) => $build->invoke($adapter, 'openai', [
    'model_name' => $model['model_name'], 'model_type' => 'image', 'prompt' => 'demo',
    'provider_policy' => $policy, 'params' => $params,
]);
$job = $guard($images, ['count' => 3, 'ratio' => '3:4', 'quality' => 'hd']);
$policy = $job['provider_policy'];
$credits = ProviderParameterGuard::calculateCreditsFromPolicy($job['provider_params'], $policy, 'image');
check($policy['image_count_mode'] === 'serial_single' && $credits['total'] === 18.0, '批量任务计费或拆分变化');
$key = $model['code'];
$snapshot = [
    'version' => 3, 'scene' => $scene, 'credits' => $credits,
    'provider_params' => $job['provider_params'], 'provider_policy' => $policy,
    'provider_policy_by_model' => [$key => $policy], 'provider_params_by_model' => [$key => $job['provider_params']],
    'provider_options_by_model' => [$key => $job['provider_options']], 'credits_by_model' => [$key => $credits],
    'provider_model_config_hashes' => [$key => $job['model_config_hash']],
    'provider_interface_config_hashes' => [$key => ProviderParameterGuard::interfaceConfigHash($interface)],
];
$snapshot['provider_parameter_hash'] = ProviderParameterGuard::auditHash($snapshot);
$worker = static fn(array $saved) => ProviderParameterGuard::sanitizeForExecution(
    $job['request_params'], $saved, $model, $interface
);
$verified = $worker(json_decode(json_encode($snapshot), true));
$snapshot['provider_policy_by_model'][$key]['tt26_reference_params']['resolution'] = '4K';
rejected(fn() => $worker($snapshot), '完整性');
$child = ['count' => 1, 'generate_count' => 1] + $verified['request_params'];
rejected(fn() => $body($policy, $child), '归属');
$child['_source_assets_verified'] = true;
$child['params'] = ['images' => ['https://other.example.test/ignored.jpg']];
$payload = $body($verified['provider_policy'], $child);
check(array_keys($payload) === ['model', 'prompt', 'params'], '顶层残留通用接口参数');
check($payload['params'] === [
    'aspect_ratio' => '3:4', 'resolution' => '1K', 'quality' => 'high', 'n' => 1, 'images' => $images,
], '应按原顺序只提交已验证的素材，每个子任务只生成一张');
rejected(fn() => $body($policy, ['source_images' => [$images[0]]] + $child), '参考图与本次任务参数不一致');
rejected(fn() => $body($policy, ['count' => 3] + $child), '参考图与本次任务参数不一致');
rejected(fn() => $guard(['https://cdn.example.test/file.gif']), '格式');
$many = array_map(fn(int $n) => "https://cdn.example.test/$n.jpg", range(1, 10));
check($guard($many)['provider_policy']['reference_image_count'] === 10, '平台上限内的参考图被拒绝');
rejected(fn() => $guard([...$many, $images[0]]), '最多支持');
$single = $guard([$images[0]]);
check($single['provider_policy']['tt26_reference_params'] === ['size' => '1024x1024', 'quality' => 'medium'],
    '正方形像素规格映射错误');
$text = $guard([]);
check($body($text['provider_policy'], $text['request_params']) === [
    'model' => 'tt-image-2.6', 'prompt' => 'demo', 'n' => 1, 'size' => '1024x1024', 'quality' => 'standard',
], '纯文生图请求发生变化');
check($body([], $child)['image_urls'] === $images, '旧快照不应切换请求格式');

// 回放异步回执，不发起网络请求。
$normalize = new ReflectionMethod($adapter, 'normalize');
$result = static fn(array $data) => $normalize->invoke($adapter, $data, ['provider_policy' => $policy, 'params' => $child]);
$submitted = $result(['code' => 200, 'data' => ['task_id' => 123]]);
check($submitted['status'] === 'processing' && $submitted['external_task_id'] === '123', '任务编号未识别');
check($result(['code' => 402, 'msg' => '余额不足'])['status'] === 'failed', '业务错误误判为提交成功');
$preview = $result(['state' => 'running', 'is_final' => false, 'result_url' => 'https://cdn.example.test/preview.png']);
check($preview['status'] === 'processing' && !$preview['outputs'], '预览图误判为成品');
$failed = $result(['state' => 'failed', 'status' => '生成失败', 'is_final' => true, 'input_files' => $images]);
check($failed['status'] === 'failed' && !$failed['outputs'], '失败任务未终止');
$done = $result(['state' => 'success', 'status' => '生成完成', 'is_final' => true,
    'result_url' => 'https://cdn.example.test/done.png', 'input_files' => $images]);
check($done['status'] === 'succeeded' && $done['outputs'][0]['url'] === 'https://cdn.example.test/done.png', '成品地址错误');
check($result(['state' => 'success', 'is_final' => true, 'result_url' => $images[0]])['status'] === 'failed',
    '回显参考图误判为成品');
echo 'TT Image 2.6 reference image contracts passed', PHP_EOL;
