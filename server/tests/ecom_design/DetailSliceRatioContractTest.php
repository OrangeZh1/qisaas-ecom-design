<?php
declare(strict_types=1);

use app\ecom_design\service\DetailPageImageService as Detail;
use app\ecom_design\service\AiExecutionService;
use app\ecom_design\service\ProviderParameterGuard as Guard;
use app\ecom_design\service\SkillResolverService as Resolver;
use app\ecom_design\service\provider\GenericProviderAdapter;

$base = dirname(__DIR__, 2) . '/app/ecom_design/service/';
foreach ([
    'RatioService', 'DetailPageImageService', 'BackgroundRemovalService', 'SceneModelCapabilityService',
    'AiInterfaceResourceService', 'AiModelCapabilityService', 'ProviderParameterGuard', 'SkillResolverService',
    'provider/ProviderAdapterInterface', 'provider/GenericProviderAdapter', 'SourceAssetGuard', 'AiExecutionService',
] as $file) require_once $base . $file . '.php';

// 只提供解析器需要的已配置记录。整个测试不连接数据库、上传图片或提交供应商。
final class SliceRows
{
    public static array $tables = [];
    private array $rows;
    public static function name(string $table): self
    {
        $query = new self();
        $query->rows = self::$tables[$table] ?? [];
        return $query;
    }
    public function whereIn(string $field, array $values): self
    {
        $this->rows = array_filter($this->rows, fn($row) => in_array($row[$field], $values, true));
        return $this;
    }
    public function where(string $field, $value): self { return $this->whereIn($field, [$value]); }
    public function order(array $fields): self
    {
        usort($this->rows, fn($a, $b) => $b['tenant_id'] <=> $a['tenant_id']);
        return $this;
    }
    public function find(): ?array { return reset($this->rows) ?: null; }
    public function value(string $key) { return $this->find()[$key] ?? null; }
}
class_alias(SliceRows::class, 'think\facade\Db');
function config(string $key): string { return ''; }

function check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function rejectSlice(callable $f, string $reason): void
{
    try { $f(); } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), $reason), $error->getMessage());
        return;
    }
    throw new RuntimeException('未阻断错误请求：' . $reason);
}

$common = ['tenant_id' => 17, 'status' => 1, 'delete_time' => 0];
$options = [
    'ratios' => ['1:1', '16:9', '9:16', '4:3', '3:4', '2:3'],
    'sizes' => ['1024x1024', '1024x1536'], 'qualities' => ['hd'],
    'modes' => ['text_to_image', 'image_to_image'],
];
$model = [
    'code' => 'product', 'interface_code' => 'media', 'model_type' => 'image',
    'model_name' => 'tt-image-2.6', 'capabilities' => '["image_generation"]',
    'default_params' => json_encode($options),
] + $common;
$interface = [
    'code' => 'media', 'template_code' => 'custom_openai', 'operation_region' => 'domestic',
    'base_url' => 'https://api.lk888.ai/v1/media/generate', 'api_key' => 'fixture',
    'extra_config' => json_encode(['query_api_url' => 'https://api.lk888.ai/v1/media/status?task_id={task_id}']),
] + $common;
$specs = [];
foreach (['layout' => 'slice', 'wide' => '16:9', 'portrait' => '3:4', 'tall' => '2:3'] as $code => $ratio) {
    $specs[$code] = [
        'code' => $code, 'ratio' => $ratio, 'kind' => 'image',
        'sizes' => $ratio === 'slice' ? '["750宽","790宽"]' : '[]',
    ] + $common;
}
$rule = ['base_credits' => 6, 'unit' => 'image'];
$scene = [
    'code' => 'detail_page', 'scene_type' => 'image', 'task_type' => 'detail_page', 'skill_code' => 'detail_seg',
    'material_type' => 'detail_page', 'model_code' => 'product', 'spec_codes' => '["wide","portrait","layout"]',
    'extra_config' => json_encode(['credit_rule' => $rule]),
] + $common;
SliceRows::$tables = [
    'ed_ai_model' => [$model], 'ed_ai_interface' => [$interface], 'ed_spec' => $specs,
    'ed_ai_scene_assignment' => [$scene], 'ed_skill' => [['code' => 'detail_seg', 'prompt_template' => '{ratio}'] + $common],
];
$segments = ['hero', 'scene', 'advantage', 'material', 'service'];
$request = [
    'scene_code' => 'detail_page', 'skill_code' => 'detail_seg', 'material_type' => 'detail_page',
    'spec_code' => 'layout', 'ratio' => 'slice', 'detail_segments' => $segments, 'generate_count' => 5,
    'product_name' => '旅行香水', 'product_desc' => '方形玻璃瓶', 'language_codes' => ['zh'],
];
$resolve = static fn(array $overrides = []) => Resolver::resolve(17, 'detail_seg', $overrides + $request);
$adapter = new GenericProviderAdapter($interface);
$build = new ReflectionMethod($adapter, 'buildSubmitBody');
foreach ([[], ['https://cdn.example.test/item.png']] as $refs) {
    $resolved = $resolve(['source_images' => $refs]);
    $params = $resolved['request_params'];
    $snapshot = json_decode(json_encode($resolved['snapshot']), true);
    check($params['ratio'] === 'slice' && $snapshot['matched_spec']['code'] === 'layout', '任务丢失原切片规格');
    check(Detail::targetWidth($params) === 750, '成品宽度应独立于分段尺寸');
    check($snapshot['provider_params']['ratio'] === '3:4' && $snapshot['provider_policy']['detail_segments'] === $segments,
        '场景选择未授权比例，或分段顺序不正确');
    check($resolved['estimated_credits'] === 30 && $resolved['unit_credits'] === 6, '五段计费发生变化');
    $worker = Guard::sanitizeForExecution($params, $snapshot, $model, $interface);
    check($worker['request_params']['ratio'] === '3:4', 'Worker 没有恢复实际竖图比例');
    check(array_keys($snapshot['detail_copy']) === $segments, '分段文案没有进入任务快照');
    if (!$refs) {
        $context = new ReflectionMethod(AiExecutionService::class, 'context');
        $task = ['material_type' => 'detail_page', 'detail_segments' => $segments,
            'request_payload' => $params + ['detail_copy' => ['hero' => 'untrusted copy']], 'execution_snapshot' => $snapshot];
        $first = ['code' => 'hero', 'index' => 1, 'total' => 5];
        $ctx = $context->invoke(null, $task, $model, ['public_id' => 'demo'], $first, $interface);
        check(str_contains($ctx['prompt'], '主标题写「旅行香水」') && !str_contains($ctx['prompt'], 'untrusted copy'), 'Worker 未使用已保存的首屏文案');
        unset($task['execution_snapshot']['detail_copy']);
        $old = $context->invoke(null, $task, $model, ['public_id' => 'demo'], $first, $interface);
        check(!str_contains($old['prompt'], '中间 84%'), '旧快照不应被追加入队后的文案');
    }
    foreach ($segments as $index => $segment) {
        $body = $build->invoke($adapter, 'openai', [
            'model_type' => 'image', 'model_name' => $model['model_name'],
            'prompt' => Detail::segmentPrompt($resolved['prompt'], $segment, $index + 1, 5, $snapshot['detail_copy']),
            'params' => ['_source_assets_verified' => true, 'generate_count' => 1, 'count' => 1] + $worker['request_params'],
            'provider_policy' => $worker['provider_policy'],
        ]);
        check($body['params']['aspect_ratio'] === '3:4' && $body['params']['n'] === 1, '分段必须按 3:4 单张提交');
        check(str_contains($body['prompt'], $snapshot['detail_copy'][$segment]), '请求体丢失本段文字要求');
        check(($body['params']['images'] ?? []) === $refs && isset($body['params']['images']) === (bool)$refs,
            '参考图传递错误');
        check(!isset($body['params']['size']) && !str_contains(json_encode($body), 'slice'), '内部布局泄漏到请求');
    }
    $snapshot['provider_policy_by_model']['product']['detail_slice']['ratio'] = '1:1';
    rejectSlice(fn() => Guard::sanitizeForExecution($params, $snapshot, $model, $interface), '完整性');
}
check(Detail::targetWidth($resolve(['size' => '790w'])['request_params']) === 790, '显式拼接宽度丢失');
rejectSlice(fn() => $resolve(['size' => '999w']), '宽度');
rejectSlice(fn() => $resolve(['ratio' => '3:4']), '允许规格');
rejectSlice(fn() => $resolve(['generate_count' => 4]), '数量');
rejectSlice(fn() => $resolve(['detail_segments' => ['hero']]), '至少');
check(!isset($resolve(['spec_code' => 'wide', 'ratio' => '16:9'])['snapshot']['provider_policy']['detail_slice']),
    '普通比例不应被自动替换');
SliceRows::$tables['ed_spec']['portrait']['status'] = 0;
rejectSlice(fn() => $resolve(['detail_specs' => $specs]), '竖图');
SliceRows::$tables['ed_spec'] = $specs;
SliceRows::$tables['ed_ai_scene_assignment'][0]['spec_codes'] = '["portrait"]';
rejectSlice(fn() => $resolve(), '允许规格');
SliceRows::$tables['ed_ai_scene_assignment'][0]['spec_codes'] = '["layout","tall","portrait"]';
check($resolve()['snapshot']['provider_params']['ratio'] === '3:4', '应优先选择 3:4');
SliceRows::$tables['ed_ai_scene_assignment'][0]['extra_config'] = json_encode([
    'model_credit_rules' => ['product' => ['ratios' => ['2:3']] + $rule],
]);
check($resolve()['snapshot']['provider_params']['ratio'] === '2:3', '模型独立规则应限制分段比例');
SliceRows::$tables['ed_ai_scene_assignment'][0]['extra_config'] = json_encode(['credit_rule' => ['ratios' => ['16:9']] + $rule]);
rejectSlice(fn() => $resolve(), '竖图');

$layout = $specs['layout'] + ['detail_specs' => $specs];
foreach ([
    ['duomi_banana', 'gemini-2.5-flash-image', '3:4', null],
    ['aliyun_wan_image', 'wan2.6-t2i', '3:4', '1104x1472'],
    ['duomi_image2', 'gpt-image-2', 'slice', '1024x1536'],
] as [$template, $name, $expectedRatio, $expectedSize]) {
    $other = ['model_name' => $name] + $model;
    $connection = ['template_code' => $template] + $interface;
    $job = Guard::normalize($request, $scene, $other, $layout, $connection);
    check($job['provider_params']['ratio'] === $expectedRatio && ($job['provider_params']['size'] ?? null) === $expectedSize,
        $template . ' 分段输出规格不正确');
}
$generic = ['model_name' => 'custom-image', 'default_params' => ['sizes' => ['768x1024']] + $options] + $model;
$custom = Guard::normalize($request, $scene, $generic, $layout, $interface);
check($custom['provider_params']['size'] === '768x1024', '自定义接口未使用已声明的匹配尺寸');
$main = ['code' => 'main_image', 'skill_code' => 'main_image', 'task_type' => 'main_image', 'material_type' => 'main_image'] + $scene;
rejectSlice(fn() => Guard::normalize($request, $main, $model, $layout, $interface), '竖图');
echo 'Detail slice ratio contracts passed: scene, model, width, billing and five segment requests', PHP_EOL;
