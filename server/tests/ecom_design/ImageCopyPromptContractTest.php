<?php
declare(strict_types=1);

use app\ecom_design\service\DetailPageImageService as Detail;
use app\ecom_design\service\SkillResolverService as Resolver;

$base = dirname(__DIR__, 2) . '/app/ecom_design/service/';
require_once $base . 'DetailPageImageService.php';
require_once $base . 'SkillResolverService.php';

function checkCopy(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$plan = new ReflectionMethod(Resolver::class, 'imageCopyPlan');
$compose = new ReflectionMethod(Resolver::class, 'buildPrompt');
$build = static function (string $type, array $input = [], array $overrides = []) use ($plan, $compose): array {
    $scene = ['scene_type' => 'image', 'task_type' => $type];
    $skill = $overrides + [
        'task_type' => $type, 'prompt_template' => '商品 {product_name}，信息 {product_desc}，按 {ratio} 与 {size} 输出。',
        'negative_prompt' => '低分辨率、错误文字、文字乱码、错误 Logo、水印',
    ];
    $params = $input + [
        'material_type' => $type, 'product_name' => '琥珀色香水', 'product_desc' => '透明玻璃瓶，方形瓶盖',
        'ratio' => '3:4', 'language_codes' => ['zh'], 'detail_segments' => ['hero', 'scene', 'advantage'],
    ];
    $copy = $plan->invoke(null, $scene, $skill, $params);
    return [$compose->invoke(null, $skill, $params, [], $copy['layout'] ?? ''), $copy['segments'] ?? []];
};

foreach (['main_image', 'long_image'] as $kind) {
    [$prompt, $parts] = $build($kind);
    checkCopy(str_contains($prompt, '主标题写「琥珀色香水」') && str_contains($prompt, '实际绘制清晰可读的简体中文'), '空提示词未生成可见标题');
    checkCopy(str_contains($prompt, '一项有依据的卖点') && str_contains($prompt, '禁止捏造价格'), '缺少真实卖点约束');
    checkCopy(!$parts && !str_contains($prompt, '与  输出'), '主图不应包含空尺寸或分段指令');
}
[$custom] = $build('main_image', ['size' => '1024x1024'], ['prompt_template' => '居中构图。']);
checkCopy(str_contains($custom, '居中构图') && str_contains($custom, '透明玻璃瓶') && !str_contains($custom, '视频要求'), '自定义模板漏商品信息或误带视频要求');
[$bilingual] = $build('main_image', ['language_codes' => ['zh', 'zh-CN', 'en']]);
checkCopy(str_contains($bilingual, '简体中文、英语标题') && !str_contains($bilingual, '简体中文、简体中文'), '目标语言未去重或未使用语言名');
[$localized] = $build('main_image', ['language_codes' => []], ['default_language' => 'ja']);
checkCopy(str_contains($localized, '日语标题') && !str_contains($localized, '主标题写「'), '非中文物料不应写死中文标题');
$literal = '白底图，标题写「光影之间」，只印这四个字，不要添加额外文字';
[$quoted] = $build('main_image', ['prompt' => $literal]);
checkCopy(str_ends_with($quoted, $literal) && str_contains($quoted, '指定原文逐字保留') && !str_contains($quoted, '主标题写「'), '用户指定文案被覆盖');
[$auto] = $build('main_image', ['prompt' => '请添加标题和一句卖点']);
checkCopy(str_contains($auto, '主标题写「琥珀色香水」'), '仅要求生成标题时仍应自动拟文案');

foreach ([
    ['prompt' => '纯白背景'], ['prompt' => '白底图'], ['prompt' => '无字图'], ['prompt' => '纯商品图'],
    ['prompt' => '不要加任何文字'], ['prompt' => 'No text, product only'], ['negative_prompt' => '水印、文字、价格'],
    ['product_desc' => '透明玻璃瓶，禁止添加文案'],
] as $input) {
    foreach (['main_image', 'detail_page'] as $kind) {
        [$prompt, $copy] = $build($kind, $input);
        checkCopy(!$copy && str_contains($prompt, '不要新增文字') && !str_contains($prompt, '实际绘制'), '无字要求被覆盖');
    }
}
[$restricted, $copy] = $build('detail_page', [], ['prompt_template' => '拍摄商品，不允许添加文字']);
checkCopy(!$copy && str_contains($restricted, '不要新增文字'), '租户无字模板失效');
[$normal] = $build('main_image', ['prompt' => '不要白底图，拍摄自然光场景', 'negative_prompt' => '多余文字、乱码']);
checkCopy(str_contains($normal, '实际绘制'), '误把排除白底或文字瑕疵识别为无字图');
foreach (['sku_image','reference_clone','background_remove','fashion_try_on','product_video','detail_page_analyze'] as $type) {
    [$other, $parts] = $build($type);
    checkCopy(!$parts && !str_contains($other, '画面标题'), '影响其他工具 ' . $type);
}
checkCopy($plan->invoke(null, ['task_type'=>'main_image','scene_type'=>'analysis'], [], []) === [], '污染分析任务');
checkCopy($plan->invoke(null, ['task_type'=>'main_image','scene_type'=>'image'], [], ['material_type'=>'custom_material']) === [], '污染共用场景的自定义生图');

$codes = ['hero','scene','advantage','params','material','size','sku','steps','package','service'];
[$basePrompt, $parts] = $build('detail_page', ['detail_segments' => $codes]);
checkCopy(array_keys($parts) === $codes && count(array_unique($parts)) === 10, '段落缺失、乱序或使用相同文案要求');
foreach ($parts as $code => $brief) {
    $segment = Detail::segmentPrompt($basePrompt, $code, 1, count($codes), $parts);
    checkCopy(str_contains($segment, $brief) && str_contains($segment, '中间 84%') && str_contains($segment, '顶部和底部至少 8%'), '文字与接缝范围错误');
    foreach ($parts as $other => $otherBrief) {
        if ($other !== $code) checkCopy(!str_contains($segment, $otherBrief), '串用了其他段落文案');
    }
}
$all = Detail::appendSegmentPlan($basePrompt, $codes, $parts);
foreach ($parts as $brief) checkCopy(substr_count($all, $brief) === 1, '整组计划没有逐段分配文案');
checkCopy(!str_contains(Detail::segmentPrompt('old', 'hero', 1, 3), '中间 84%'), '改写了旧任务提示词');
echo 'Image copy contracts passed: titles, product facts, user choices, languages and distinct panels', PHP_EOL;
