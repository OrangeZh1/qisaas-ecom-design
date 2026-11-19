<?php
declare(strict_types=1);

use app\ecom_design\service\SkillResolverService;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/DetailPageImageService.php';
require_once $sourceServer . '/app/ecom_design/service/SceneModelCapabilityService.php';
require_once $sourceServer . '/app/ecom_design/service/SkillResolverService.php';

$calculate = new ReflectionMethod(SkillResolverService::class, 'calculateCredits');
$calculate->setAccessible(true);
$segments = ['hero', 'scene', 'advantage', 'params', 'material', 'size', 'sku', 'steps', 'package', 'service'];
$result = $calculate->invoke(null, [
    'scene_type' => 'image',
    'task_type' => 'detail_page',
    'material_type' => 'detail_page',
    // 即使历史配置仍为 task，详情长图也必须按有效段落数强制核算。
    'extra_config' => '{"credit_rule":{"base_credits":2.5,"unit":"task"}}',
], [
    'skill_code' => 'detail_seg',
    'material_type' => 'detail_page',
    'detail_segments' => $segments,
    'generate_count' => 1,
]);

assertSame('image', $result['unit'] ?? '', '详情长图成本单位未强制按段图片计算');
assertSame(10, $result['multiplier'] ?? 0, '详情长图成本倍率未使用有效段落数');
assertSame(25.0, $result['total'] ?? 0, '详情长图最终成本不是单段成本乘段落数');

echo 'Detail page billing contracts passed: per-segment cost x 10 selected segments', PHP_EOL;

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}
