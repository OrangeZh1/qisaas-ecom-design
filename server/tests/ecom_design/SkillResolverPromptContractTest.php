<?php
declare(strict_types=1);

use app\ecom_design\service\SkillResolverService;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/SceneModelCapabilityService.php';
require_once $sourceServer . '/app/ecom_design/service/SkillResolverService.php';

$contextMethod = privateMethod(SkillResolverService::class, 'buildPromptContext');
$context = (string)$contextMethod->invoke(null, [
    'language_codes' => ['zh', 'en', 'zh'],
    'detail_segments' => ['hero', 'scene'],
    'selling_points' => ['internal_warranty_code'],
    'sku_colors' => ['米白', '雾蓝'],
    'video_style_code' => 'product_showcase',
    'camera' => '环绕推拉',
    'resolution' => '1080p',
    'duration' => 15,
], [[
    'code' => 'internal_warranty_code',
    'label' => '信息图标',
    'instruction' => '为用户提供的真实信息预留图标加短文案版式，不虚构认证或保障。',
]]);
assertContains('目标语言：zh、en', $context, '语言选择未进入模型上下文');
assertContains('详情模块：hero、scene', $context, '详情模块未进入模型上下文');
assertContains('重点卖点视觉指令：', $context, '卖点视觉指令标题未进入模型上下文');
assertContains('信息图标：为用户提供的真实信息预留图标加短文案版式', $context, '解析后的卖点中文指令未进入模型上下文');
assertContains('禁止新增用户未提供的价格、折扣、参数、认证、包邮、功效、销量、评价或保障承诺', $context, '卖点上下文缺少真实性约束');
assertNotContains('internal_warranty_code', $context, '内部卖点编码仍被直接发送给模型');
assertContains('SKU 颜色：米白、雾蓝', $context, 'SKU 颜色未进入模型上下文');
assertContains('镜头 环绕推拉', $context, '镜头语言未进入模型上下文');
assertContains('分辨率 1080p', $context, '视频分辨率未进入模型上下文');

$promptMethod = privateMethod(SkillResolverService::class, 'buildPrompt');
$prompt = (string)$promptMethod->invoke(null, [
    'prompt_template' => '为 {product_name} 生成 {ratio} 主图。',
], [
    'product_name' => '测试商品',
    'ratio' => '1:1',
    'language_codes' => ['zh'],
    'prompt' => '自然侧光',
]);
assertContains('为 测试商品 生成 1:1 主图。', $prompt, 'Skill 模板变量未替换');
assertContains('目标语言：zh', $prompt, '用户配置未拼入最终提示词');
assertContains('自然侧光', $prompt, '用户补充提示词丢失');

$instructionMethod = privateMethod(SkillResolverService::class, 'sellingPointInstruction');
$configuredInstruction = (string)$instructionMethod->invoke(null, [
    'name' => '自定义氛围',
    'prompt_instruction' => '使用柔和暖光和居中构图。',
]);
assertSame('使用柔和暖光和居中构图。', $configuredInstruction, '后台配置的视觉指令未被原样采用');
$fallbackInstruction = (string)$instructionMethod->invoke(null, [
    'name' => '自定义氛围',
    'prompt_instruction' => '',
]);
assertContains('围绕“自定义氛围”调整构图、光影、背景或信息层级', $fallbackInstruction, '自定义标签缺少安全通用指令');
assertContains('不新增未经提供的价格、折扣、参数、认证、包邮、功效或保障承诺', $fallbackInstruction, '自定义标签通用指令缺少真实性约束');

$analysisContractMethod = privateMethod(SkillResolverService::class, 'buildAnalysisPromptContract');
$analysisDimensions = [
    ['code' => 'information_architecture', 'name' => '信息架构', 'weight' => 18, 'criteria' => '检查浏览顺序'],
    ['code' => 'first_screen_impact', 'name' => '首屏承接', 'weight' => 18, 'criteria' => '检查首屏价值'],
    ['code' => 'selling_point_evidence', 'name' => '卖点与证据', 'weight' => 18, 'criteria' => '检查证据链'],
    ['code' => 'visual_hierarchy', 'name' => '视觉层级', 'weight' => 16, 'criteria' => '检查信息层级'],
    ['code' => 'trust_conversion', 'name' => '信任与转化', 'weight' => 15, 'criteria' => '检查信任与行动'],
    ['code' => 'brand_mobile_fit', 'name' => '品牌与移动适配', 'weight' => 15, 'criteria' => '检查移动可读性'],
];
$analysisContract = (string)$analysisContractMethod->invoke(null, [
    'code' => 'default_detail_page_score',
    'name' => '详情页转化力评分',
    'total_score' => 100,
], $analysisDimensions);
assertSame(6, substr_count($analysisContract, "\n- "), '分析契约必须且只能包含当前配置的六个维度');
foreach ($analysisDimensions as $dimension) {
    $line = '- ' . $dimension['code'] . ' | ' . $dimension['name'] . ' | 权重 ' . $dimension['weight'] . ' 分';
    assertSame(1, substr_count($analysisContract, $line), '维度编码或权重未原样写入分析契约：' . $dimension['code']);
}
assertContains('每个判断必须先引用图片中可定位的文字、模块、布局或视觉事实', $analysisContract, '分析契约缺少证据优先纪律');
assertContains('不可把未知当成确定缺失', $analysisContract, '分析契约缺少未知信息处理纪律');
assertContains('禁止虚构转化率、点击率、提升比例、销量、评价数量、认证', $analysisContract, '分析契约缺少未证实声明禁令');
assertContains('范围 0 到该维度 weight', $analysisContract, '分析契约未限定加权分范围');
assertContains('可见内容结构', $analysisContract, '通用分析契约仍使用页面专属结构名称');
assertContains('当前提供素材中实际可辨认', $analysisContract, '通用分析契约未使用场景中性的素材口径');
assertNotContains('可见页面段落', $analysisContract, '广告、主图或封面分析仍会收到页面专属提示词');

$projectRoot = dirname($sourceServer);
$installSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/update.sql');
assertContains('不得新增、删减或改写评分维度，也不得自行决定最终总分', $installSql, '新安装默认提示词未升级为评分规则权威口径');
assertContains('详情页分析提示词升级：仅迁移仍等于历史默认值的记录，不覆盖租户自定义提示词', $updateSql, '更新 SQL 缺少安全迁移说明');
assertMatches('/WHERE `code` = \'detail_page_analyze\'\s+AND `prompt_template` IN \(/u', $updateSql, '更新 SQL 未按历史精确默认值进行幂等迁移');
assertContains('`prompt_instruction` varchar(1000) NOT NULL DEFAULT \'\' COMMENT \'发送给AI的视觉指令\'', $installSql, '新安装卖点表缺少 AI 视觉指令字段');
assertContains("COLUMN_NAME='prompt_instruction'", $updateSql, '更新 SQL 未幂等新增卖点视觉指令字段');
assertContains('v1.4.6 卖点视觉指令：只迁移名称和标签仍等于已发布系统默认值', $updateSql, '卖点指令迁移缺少默认指纹保护说明');
assertContains("AND BINARY CONCAT(`code`,'|',`name`,'|',`label`) IN", $updateSql, '卖点指令迁移未按编码、名称、标签完整指纹保护租户自定义内容');
assertContains('只规划信息层级，不虚构认证、参数、正品或保障承诺', $installSql, '信息图标默认指令语义不明确');

echo 'Skill resolver prompt contracts passed: resolved selling-point instructions and exact weighted evidence schema reach provider prompt', PHP_EOL;

function privateMethod(string $class, string $name): ReflectionMethod
{
    $method = new ReflectionMethod($class, $name);
    $method->setAccessible(true);
    return $method;
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle . ' actual=' . $haystack);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' needle=' . $needle);
    }
}

function assertMatches(string $pattern, string $haystack, string $message): void
{
    if (!preg_match($pattern, $haystack)) {
        throw new RuntimeException($message . ' pattern=' . $pattern);
    }
}
