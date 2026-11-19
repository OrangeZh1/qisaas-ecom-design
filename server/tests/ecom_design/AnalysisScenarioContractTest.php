<?php

declare(strict_types=1);

use app\ecom_design\service\AnalysisScenarioService;

$sourceServer = dirname(__DIR__, 2);
require_once $sourceServer . '/app/ecom_design/service/AnalysisScenarioService.php';

$catalog = AnalysisScenarioService::catalog();
$expectedScenarios = [
    'main_image_prediction' => ['main_image_predict', 'default_main_image_prediction', ['image_upload'], 1, 1],
    'ad_creative' => ['ad_creative_analyze', 'default_ad_creative_score', ['image_upload'], 1, 10],
    'detail_page' => ['detail_page_analyze', 'default_detail_page_score', ['image_upload', 'public_url'], 1, 10],
    'ecommerce_page' => ['ecommerce_page_analyze', 'default_ecommerce_page_score', ['image_upload', 'public_url'], 1, 10],
    'store_visual' => ['store_image_analyze', 'default_store_visual_score', ['image_upload'], 3, 10],
    'competitor_compare' => ['competitor_compare_analyze', 'default_competitor_compare_score', ['image_upload'], 2, 2],
    'reference_clone_quality' => ['reference_clone_analyze', 'default_reference_clone_score', ['image_upload'], 3, 3],
    'video_cover' => ['video_cover_analyze', 'default_video_cover_score', ['image_upload'], 1, 1],
];
assertSame(
    array_column($expectedScenarios, 0),
    array_column($catalog, 'skill_code'),
    '页面分析未按指定顺序开放八套 Skill'
);
assertSame(
    array_column($expectedScenarios, 1),
    array_column($catalog, 'score_rule_code'),
    '八套页面分析场景没有一一绑定各自的评分规则'
);
assertSame(8, count(array_unique(array_column($catalog, 'report_title'))), '八套场景没有独立报告标题');
assertSame(8, count(array_unique(array_column($catalog, 'upload_label'))), '八套场景没有独立上传说明');
assertSame(8, count(array_unique(array_column($catalog, 'description'))), '八套场景没有独立场景说明');
assertSame(true, in_array('ecommerce_page', array_column($catalog, 'code'), true), '电商页面综合未恢复到公开协议');
assertSame(8, count(AnalysisScenarioService::publicList(35)), '未启动 ThinkPHP 的独立契约测试丢失了八套 legacy fallback');

$catalogByCode = array_column($catalog, null, 'code');
$expectedTypeLimits = [
    'main_image_prediction' => ['image_upload' => 1],
    'ad_creative' => ['image_upload' => 10],
    'detail_page' => ['image_upload' => 10, 'public_url' => 1],
    'ecommerce_page' => ['image_upload' => 10, 'public_url' => 1],
    'store_visual' => ['image_upload' => 10],
    'competitor_compare' => ['image_upload' => 2],
    'reference_clone_quality' => ['image_upload' => 3],
    'video_cover' => ['image_upload' => 1],
];
foreach ($expectedScenarios as $scenarioCode => [$skillCode, $ruleCode, $sourceTypes, $sourceMin, $sourceMax]) {
    $scenario = $catalogByCode[$scenarioCode] ?? [];
    assertSame($skillCode, $scenario['task_type'] ?? '', $scenarioCode . ' task_type 没有锁定为 Skill 路由');
    assertSame($skillCode, $scenario['scene_code'] ?? '', $scenarioCode . ' scene_code 没有锁定为 canonical 场景');
    assertSame($sourceTypes, $scenario['source_types'] ?? [], $scenarioCode . ' 素材类型契约不一致');
    assertSame($sourceMin, $scenario['source_count_min'] ?? 0, $scenarioCode . ' 最少素材数不一致');
    assertSame($sourceMax, $scenario['source_count_max'] ?? 0, $scenarioCode . ' 最大素材数不一致');
    assertSame($expectedTypeLimits[$scenarioCode], $scenario['source_type_limits'] ?? [], $scenarioCode . ' 分来源类型上限不一致');

    $sources = makeSources($sourceMin, $sourceTypes[0]);
    $normalized = AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => $skillCode,
        'task_type' => $skillCode,
        'sources' => $sources,
        'score_rule_code' => $ruleCode,
    ]);
    assertSame($skillCode, $normalized['skill_code'] ?? '', $scenarioCode . ' Skill 被改写');
    assertSame($skillCode, $normalized['task_type'] ?? '', $scenarioCode . ' task_type 被改写');
    assertSame($skillCode, $normalized['scene_code'] ?? '', $scenarioCode . ' scene_code 未锁定');
    assertSame($ruleCode, $normalized['score_rule_code'] ?? '', $scenarioCode . ' 评分规则被改写');
    assertSame($sourceTypes[0], $normalized['source_type'] ?? '', $scenarioCode . ' 素材类型被改写');
    AnalysisScenarioService::assertResolved($normalized, [
        'code' => $skillCode,
        'task_type' => $skillCode,
    ], [
        'code' => $skillCode,
        'scene_type' => 'analysis',
        'skill_code' => $skillCode,
        'task_type' => $skillCode,
    ]);
}

$detail = AnalysisScenarioService::normalizeCreateParams([
    'skill_code' => 'detail_page_analyze',
    'task_type' => 'detail_page_analyze',
    'source_type' => 'public_url',
    'sources' => [['source_type' => 'public_url', 'source_url' => 'https://example.test/detail.webp']],
    'score_rule_code' => 'default_detail_page_score',
]);
assertSame('detail_page_analyze', $detail['skill_code'] ?? '', '详情页 Skill 被改写');
assertSame('detail_page_analyze', $detail['task_type'] ?? '', '详情页任务类型被改写');
assertSame('default_detail_page_score', $detail['score_rule_code'] ?? '', '详情页评分规则被改写');
assertSame('public_url', $detail['source_type'] ?? '', '详情页公开 URL 来源被拒绝');
assertSame('每次仅支持 1 个公开图片 URL，不支持 HTML 页面地址', $catalogByCode['detail_page']['source_type_notes']['public_url'] ?? '', '详情页未公开单个图片 URL 边界');
$topLevelPublicUrl = AnalysisScenarioService::normalizeCreateParams([
    'skill_code' => 'detail_page_analyze',
    'task_type' => 'detail_page_analyze',
    'source_type' => 'public_url',
    'source_url' => 'https://example.test/top-level-detail.webp',
    'score_rule_code' => 'default_detail_page_score',
]);
assertSame('public_url', $topLevelPublicUrl['source_type'] ?? '', '顶层 source_url 兼容路径未保留公开图片来源类型');
assertSame(1, count($topLevelPublicUrl['sources'] ?? []), '顶层 source_url 兼容路径未规范为单个 sources 条目');
foreach (['/uploads/detail.webp', 'ftp://example.test/detail.webp'] as $invalidPublicUrl) {
    assertThrows(
        static fn() => AnalysisScenarioService::normalizeCreateParams([
            'skill_code' => 'detail_page_analyze',
            'task_type' => 'detail_page_analyze',
            'source_type' => 'public_url',
            'source_url' => $invalidPublicUrl,
            'score_rule_code' => 'default_detail_page_score',
        ]),
        '缺少有效地址',
        '详情页错误接受非 HTTP(S) 的公开图片 URL：' . $invalidPublicUrl
    );
}
foreach ([
    ['detail_page_analyze', 'default_detail_page_score'],
    ['ecommerce_page_analyze', 'default_ecommerce_page_score'],
] as [$pageSkillCode, $pageRuleCode]) {
    $tenUploads = AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => $pageSkillCode,
        'task_type' => $pageSkillCode,
        'sources' => makeSources(10),
        'score_rule_code' => $pageRuleCode,
    ]);
    assertSame(10, count($tenUploads['sources'] ?? []), $pageSkillCode . ' 错误拒绝 10 张上传图片');
    assertSame('image_upload', $tenUploads['source_type'] ?? '', $pageSkillCode . ' 多图上传来源类型错误');
    assertThrows(
        static fn() => AnalysisScenarioService::normalizeCreateParams([
            'skill_code' => $pageSkillCode,
            'task_type' => $pageSkillCode,
            'sources' => makeSources(11),
            'score_rule_code' => $pageRuleCode,
        ]),
        '支持 1 至 10 个分析来源',
        $pageSkillCode . ' 错误接受超过 10 张上传图片'
    );
}
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'detail_page_analyze',
        'task_type' => 'detail_page_analyze',
        'sources' => makeSources(2, 'public_url'),
        'score_rule_code' => 'default_detail_page_score',
    ]),
    '公开图片 URL最多允许 1 个',
    '详情页错误接受多个公开图片 URL'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'detail_page_analyze',
        'task_type' => 'detail_page_analyze',
        'sources' => [
            ['source_type' => 'image_upload', 'file_url' => '/uploads/detail.webp'],
            ['source_type' => 'public_url', 'source_url' => 'https://example.test/detail.webp'],
        ],
        'score_rule_code' => 'default_detail_page_score',
    ]),
    '不能混合提交',
    '详情页错误接受上传图片与公开图片 URL 混合来源'
);
$ecommercePublicUrl = AnalysisScenarioService::normalizeCreateParams([
    'skill_code' => 'ecommerce_page_analyze',
    'task_type' => 'ecommerce_page_analyze',
    'source_type' => 'public_url',
    'sources' => [['source_type' => 'public_url', 'source_url' => 'https://example.test/ecommerce.webp']],
    'score_rule_code' => 'default_ecommerce_page_score',
]);
assertSame('public_url', $ecommercePublicUrl['source_type'] ?? '', '电商综合错误拒绝单个公开图片 URL');
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'ecommerce_page_analyze',
        'task_type' => 'ecommerce_page_analyze',
        'sources' => makeSources(2, 'public_url'),
        'score_rule_code' => 'default_ecommerce_page_score',
    ]),
    '公开图片 URL最多允许 1 个',
    '电商综合错误接受多个公开图片 URL'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'ecommerce_page_analyze',
        'task_type' => 'ecommerce_page_analyze',
        'sources' => [
            ['source_type' => 'image_upload', 'file_url' => '/uploads/ecommerce.webp'],
            ['source_type' => 'public_url', 'source_url' => 'https://example.test/ecommerce.webp'],
        ],
        'score_rule_code' => 'default_ecommerce_page_score',
    ]),
    '不能混合提交',
    '电商综合错误接受上传图片与公开图片 URL 混合来源'
);
foreach (['source_images', 'images', 'source_image'] as $generationAlias) {
    assertThrows(
        static fn() => AnalysisScenarioService::normalizeCreateParams([
            'skill_code' => 'video_cover_analyze',
            'task_type' => 'video_cover_analyze',
            'sources' => makeSources(1, 'image_upload'),
            $generationAlias => $generationAlias === 'source_image'
                ? '/uploads/hidden-extra.webp'
                : ['/uploads/hidden-extra.webp'],
            'score_rule_code' => 'default_video_cover_score',
        ]),
        '不支持生成参考图字段',
        '分析场景可通过 ' . $generationAlias . ' 绕过素材数量与角色顺序契约'
    );
}

$storeSources = array_map(
    static fn(int $index): array => ['source_type' => 'image_upload', 'file_url' => '/uploads/store-' . $index . '.webp'],
    range(1, 3)
);
$store = AnalysisScenarioService::normalizeCreateParams([
    'skill_code' => 'store_image_analyze',
    'task_type' => 'store_image_analyze',
    'sources' => $storeSources,
    'score_rule_code' => 'default_store_visual_score',
]);
assertSame('store_image_analyze', $store['skill_code'] ?? '', '店铺视觉 Skill 被改写');
assertSame('store_image_analyze', $store['task_type'] ?? '', '店铺视觉任务类型被改写');
assertSame('store_image_analyze', $store['scene_code'] ?? '', '店铺视觉 scene_code 未锁定');
assertSame('default_store_visual_score', $store['score_rule_code'] ?? '', '店铺视觉评分规则被改写');
assertSame('image_upload', $store['source_type'] ?? '', '店铺视觉图片来源被改写');

assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'detail_page_analyze',
        'task_type' => 'detail_page_analyze',
        'source_type' => 'image_upload',
        'score_rule_code' => 'default_store_visual_score',
    ]),
    '不支持所选评分规则',
    '详情页 Skill 可以越权调用店铺视觉规则'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'detail_page_analyze',
        'task_type' => 'store_image_analyze',
        'source_type' => 'image_upload',
        'score_rule_code' => 'default_detail_page_score',
    ]),
    '不支持该 Skill 或任务类型',
    'Skill 与 task_type 交叉组合未被拒绝'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'detail_page_analyze',
        'task_type' => 'detail_page_analyze',
        'scene_code' => 'tenant_priority_alternate_scene',
        'sources' => makeSources(1),
        'score_rule_code' => 'default_detail_page_score',
    ]),
    '不支持所选执行场景',
    '客户端可以把固定分析 Skill 路由到其他高优先级场景'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'store_image_analyze',
        'task_type' => 'store_image_analyze',
        'source_type' => 'public_url',
        'sources' => makeSources(3, 'public_url'),
        'score_rule_code' => 'default_store_visual_score',
    ]),
    '不支持该素材来源',
    '店铺视觉错误接受公开 URL'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'store_image_analyze',
        'task_type' => 'store_image_analyze',
        'sources' => array_fill(0, 11, ['source_type' => 'image_upload']),
        'score_rule_code' => 'default_store_visual_score',
    ]),
    '支持 3 至 10 个分析来源',
    '店铺视觉来源数量上限未生效'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'store_image_analyze',
        'task_type' => 'store_image_analyze',
        'sources' => makeSources(2),
        'score_rule_code' => 'default_store_visual_score',
    ]),
    '支持 3 至 10 个分析来源',
    '店铺视觉错误接受少于三张素材'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'reference_clone_analyze',
        'task_type' => 'reference_clone_analyze',
        'sources' => [
            ['source_type' => 'image_upload', 'file_url' => '/uploads/same.webp'],
            ['source_type' => 'image_upload', 'file_url' => 'uploads/same.webp'],
            ['source_type' => 'image_upload', 'file_url' => '/uploads/generated.webp'],
        ],
        'score_rule_code' => 'default_reference_clone_score',
    ]),
    '不允许重复提交同一素材',
    '参考仿制可用等价 URI 重复素材凑足三个角色'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'detail_page_analyze',
        'task_type' => 'detail_page_analyze',
        'source_type' => 'image_upload',
        'score_rule_code' => 'default_detail_page_score',
    ]),
    '支持 1 至 10 个分析来源',
    '只有 source_type 的空请求被错误当成一张素材'
);
assertThrows(
    static fn() => AnalysisScenarioService::normalizeCreateParams([
        'skill_code' => 'video_cover_analyze',
        'task_type' => 'video_cover_analyze',
        'source_type' => 'public_url',
        'source_url' => 'https://example.test/cover.webp',
        'score_rule_code' => 'default_video_cover_score',
    ]),
    '不支持该素材来源',
    '仅上传场景可在素材导入前用公开 URL 绕过来源类型限制'
);

$competitorCompare = AnalysisScenarioService::normalizeCreateParams([
    'skill_code' => 'competitor_compare_analyze',
    'task_type' => 'competitor_compare_analyze',
    'sources' => [
        ['source_type' => 'image_upload', 'file_url' => '/uploads/own.webp', 'source_role' => 'tampered'],
        ['source_type' => 'image_upload', 'file_url' => '/uploads/competitor.webp', 'source_role' => 'tampered'],
    ],
    'score_rule_code' => 'default_competitor_compare_score',
]);
assertSame(
    ['own_material', 'competitor_material'],
    array_column($competitorCompare['sources'] ?? [], 'source_role'),
    '竞品视觉对比没有锁定为自有素材、竞品素材两张固定顺序'
);
assertSame(
    ['own_material', 'competitor_material'],
    $competitorCompare['source_roles'] ?? [],
    '竞品视觉对比请求没有保留固定素材角色契约'
);
foreach ([1, 3] as $invalidCount) {
    assertThrows(
        static fn() => AnalysisScenarioService::normalizeCreateParams([
            'skill_code' => 'competitor_compare_analyze',
            'task_type' => 'competitor_compare_analyze',
            'sources' => makeSources($invalidCount),
            'score_rule_code' => 'default_competitor_compare_score',
        ]),
        '必须提交 2 个分析来源',
        '竞品视觉对比错误接受 ' . $invalidCount . ' 张素材'
    );
}

$referenceClone = AnalysisScenarioService::normalizeCreateParams([
    'skill_code' => 'reference_clone_analyze',
    'task_type' => 'reference_clone_analyze',
    'sources' => [
        ['source_type' => 'image_upload', 'file_url' => '/uploads/product.webp', 'source_role' => 'tampered'],
        ['source_type' => 'image_upload', 'file_url' => '/uploads/reference.webp'],
        ['source_type' => 'image_upload', 'file_url' => '/uploads/generated.webp'],
    ],
    'score_rule_code' => 'default_reference_clone_score',
]);
assertSame(
    ['product_image', 'reference_image', 'generated_result'],
    array_column($referenceClone['sources'] ?? [], 'source_role'),
    '参考仿制没有锁定为自有商品图、参考图、生成结果三张固定顺序'
);
assertSame(
    ['product_image', 'reference_image', 'generated_result'],
    $referenceClone['source_roles'] ?? [],
    '参考仿制请求没有保留固定素材角色契约'
);
$postGuardReference = AnalysisScenarioService::normalizeCreateParams([
    'skill_code' => 'reference_clone_analyze',
    'task_type' => 'reference_clone_analyze',
    'sources' => makeSources(3),
    'score_rule_code' => 'default_reference_clone_score',
]);
assertSame(
    ['product_image', 'reference_image', 'generated_result'],
    array_column($postGuardReference['sources'] ?? [], 'source_role'),
    '素材归属处理重建 sources 后没有恢复参考仿制固定角色'
);
foreach ([2, 4] as $invalidCount) {
    assertThrows(
        static fn() => AnalysisScenarioService::normalizeCreateParams([
            'skill_code' => 'reference_clone_analyze',
            'task_type' => 'reference_clone_analyze',
            'sources' => makeSources($invalidCount),
            'score_rule_code' => 'default_reference_clone_score',
        ]),
        '必须提交 3 个分析来源',
        '参考仿制错误接受 ' . $invalidCount . ' 张素材'
    );
}
foreach (['video_cover_analyze' => 'default_video_cover_score', 'main_image_predict' => 'default_main_image_prediction'] as $skillCode => $ruleCode) {
    assertThrows(
        static fn() => AnalysisScenarioService::normalizeCreateParams([
            'skill_code' => $skillCode,
            'task_type' => $skillCode,
            'sources' => makeSources(2),
            'score_rule_code' => $ruleCode,
        ]),
        '必须提交 1 个分析来源',
        $skillCode . ' 错误接受多张素材'
    );
}

AnalysisScenarioService::assertResolved($store, [
    'code' => 'store_image_analyze',
    'task_type' => 'store_image_analyze',
], [
    'code' => 'store_image_analyze',
    'scene_type' => 'analysis',
    'skill_code' => 'store_image_analyze',
    'task_type' => 'store_image_analyze',
]);
assertThrows(
    static fn() => AnalysisScenarioService::assertResolved($store, [
        'code' => 'store_image_analyze',
        'task_type' => 'store_image_analyze',
    ], [
        'code' => 'store_image_analyze',
        'scene_type' => 'analysis',
        'skill_code' => 'detail_page_analyze',
        'task_type' => 'store_image_analyze',
    ]),
    '场景配置与所选评分协议不一致',
    '解析后的错误场景仍可执行'
);
assertThrows(
    static fn() => AnalysisScenarioService::assertResolved($store, [
        'code' => 'store_image_analyze',
        'task_type' => 'store_image_analyze',
    ], [
        'code' => 'tenant_priority_store_scene',
        'scene_type' => 'analysis',
        'skill_code' => 'store_image_analyze',
        'task_type' => 'store_image_analyze',
    ]),
    '场景配置与所选评分协议不一致',
    '同一 Skill 的替代场景可绕过 canonical scene_code'
);
assertThrows(
    static fn() => AnalysisScenarioService::assertResolved([
        'skill_code' => 'ad_creative_analyze',
        'task_type' => 'ad_creative_analyze',
        'sources' => makeSources(1),
        'score_rule_code' => 'default_video_cover_score',
    ], [
        'code' => 'ad_creative_analyze',
        'task_type' => 'ad_creative_analyze',
    ], [
        'code' => 'ad_creative_analyze',
        'scene_type' => 'analysis',
        'skill_code' => 'ad_creative_analyze',
        'task_type' => 'ad_creative_analyze',
    ]),
    '不支持所选评分规则',
    '解析后的评分规则仍可被替换为其他协议'
);

$appDataSource = (string)file_get_contents($sourceServer . '/app/api/logic/app/ecom_design/AppDataLogic.php');
$createStart = strpos($appDataSource, 'public static function createAnalysis');
$createEnd = strpos($appDataSource, 'public static function taskLists', $createStart === false ? 0 : $createStart);
$createSection = ($createStart !== false && $createEnd !== false && $createEnd > $createStart)
    ? substr($appDataSource, $createStart, $createEnd - $createStart)
    : '';
$firstScenarioGuard = strpos($createSection, 'AnalysisScenarioService::normalizeCreateParams($params, $tenantId)');
$assetGuard = strpos($createSection, 'SourceAssetGuard::normalizeParams($params, $tenantId, $userId)');
$secondScenarioGuard = $assetGuard === false
    ? false
    : strpos($createSection, 'AnalysisScenarioService::normalizeCreateParams($params, $tenantId)', $assetGuard + 1);
assertSame(
    true,
    $firstScenarioGuard !== false && $assetGuard !== false && $secondScenarioGuard !== false
        && $firstScenarioGuard < $assetGuard && $assetGuard < $secondScenarioGuard,
    '分析创建流程必须先校验原始来源，再处理素材归属，最后重建固定路由与角色'
);
assertContains("\$params['submitted_source_type'] = \$submittedSourceType;", $createSection, '分析请求没有记录用户原始 public_url/image_upload 类型');
assertContains("'source_type' => \$submittedSourceType", $createSection, '分析历史任务 source_type 被素材导入后的 image_upload 覆盖');

$formatStart = strpos($appDataSource, 'private static function formatAnalysisTask');
$formatEnd = strpos($appDataSource, 'private static function formatAnalysisResult', $formatStart === false ? 0 : $formatStart);
$formatSection = ($formatStart !== false && $formatEnd !== false && $formatEnd > $formatStart)
    ? substr($appDataSource, $formatStart, $formatEnd - $formatStart)
    : '';
foreach ([
    "'skill_code' => \$row['skill_code'] ?? ''",
    "'task_type' => \$row['task_type']",
    "'score_rule_code' => \$row['score_rule_code']",
    "'source_type' => \$row['source_type']",
] as $historyField) {
    assertContains($historyField, $formatSection, '分析历史任务没有原样返回场景路由字段');
}

$projectRoot = dirname($sourceServer);
$skillTypes = json_decode((string)file_get_contents($projectRoot . '/app/ecom_design/config/skill-types.json'), true, 512, JSON_THROW_ON_ERROR);
$typesByCode = array_column($skillTypes['skill_types'] ?? [], null, 'code');
foreach ($expectedScenarios as $scenarioCode => [$skillCode, $ruleCode, $sourceTypes, $sourceMin, $sourceMax]) {
    assertSame($ruleCode, $typesByCode[$skillCode]['score_rule_code'] ?? '', $scenarioCode . ' Skill 配置未绑定固定评分规则');
    assertSame($sourceTypes, $typesByCode[$skillCode]['source_types'] ?? [], $scenarioCode . ' Skill 配置素材类型不一致');
    assertSame($sourceMin, $typesByCode[$skillCode]['source_count_min'] ?? 0, $scenarioCode . ' Skill 配置最少素材数不一致');
    assertSame($sourceMax, $typesByCode[$skillCode]['source_count_max'] ?? 0, $scenarioCode . ' Skill 配置最大素材数不一致');
}
assertSame(
    ['own_material', 'competitor_material'],
    $typesByCode['competitor_compare_analyze']['source_roles'] ?? [],
    'Skill 配置没有锁定竞品视觉对比两张素材的顺序'
);
assertSame(
    ['product_image', 'reference_image', 'generated_result'],
    $typesByCode['reference_clone_analyze']['source_roles'] ?? [],
    'Skill 配置没有锁定参考仿制三张素材的顺序'
);

$scoreRules = json_decode((string)file_get_contents($projectRoot . '/app/ecom_design/config/scoring-rules.json'), true, 512, JSON_THROW_ON_ERROR);
$rulesByCode = array_column($scoreRules['rules'] ?? [], null, 'code');
foreach ($expectedScenarios as $scenarioCode => [, $ruleCode]) {
    $rule = $rulesByCode[$ruleCode] ?? [];
    $dimensions = $rule['dimensions'] ?? [];
    assertSame(true, count($dimensions) > 0, $scenarioCode . ' 评分规则缺少维度');
    assertSame(
        intval($rule['total_score'] ?? 0),
        array_sum(array_map(static fn(array $dimension): int => intval($dimension['weight'] ?? 0), $dimensions)),
        $scenarioCode . ' 评分维度权重不完整'
    );
}

$scenarioServiceSource = (string)file_get_contents($sourceServer . '/app/ecom_design/service/AnalysisScenarioService.php');
assertContains('self::activeAnalysisScenes($tenantId)', $scenarioServiceSource, 'publicList 未从租户的已启用 analysis 场景动态组装公开协议');
assertContains("self::decodeObject(\$scene['extra_config'] ?? [])", $scenarioServiceSource, 'publicList 未解析场景 extra_config 中的自定义分析协议');
assertContains('self::scenarioFromRows($scene, $skill, $rule, $extra, $legacy)', $scenarioServiceSource, '租户场景、Skill 与评分规则未组装为前台协议');
assertContains('private static function activeRow', $scenarioServiceSource, '动态协议未校验租户 Skill 和评分规则状态');
assertContains('!self::hasValidDimensions($rule)', $scenarioServiceSource, '动态协议未过滤维度不完整的评分规则');

$pcView = (string)file_get_contents($projectRoot . '/pc/src/views/AnalysisView.vue');
assertContains('skill_code: scenario.skill_code', $pcView, 'PC 提交未携带所选 Skill');
assertContains('task_type: scenario.task_type', $pcView, 'PC 提交未携带所选 task_type');
assertContains('score_rule_code: scenario.score_rule_code', $pcView, 'PC 提交未携带所选评分规则');
assertContains("activeReportScenarioCode.value = scenario?.code || ''", $pcView, '历史报告没有恢复原任务场景文案');
assertContains('const legacyScenarios: AnalysisScenarioConfig[] = []', $pcView, 'PC 仍重复保留已恢复的电商页面综合兼容协议');
$fallbackStart = strpos($pcView, 'const fallbackScenarios: AnalysisScenarioConfig[]');
$fallbackEnd = strpos($pcView, 'const legacyScenarios: AnalysisScenarioConfig[]', $fallbackStart === false ? 0 : $fallbackStart);
$fallbackSection = ($fallbackStart !== false && $fallbackEnd !== false && $fallbackEnd > $fallbackStart)
    ? substr($pcView, $fallbackStart, $fallbackEnd - $fallbackStart)
    : '';
assertSame(true, str_contains($fallbackSection, "code: 'ecommerce_page'"), 'PC 默认公开目录未恢复电商页面综合协议');
assertContains('analysisScenarios.value = remoteScenarios.length ? remoteScenarios : [...fallbackScenarios]', $pcView, 'PC 未在 remote 存在时直接保留服务端完整协议列表');
assertSame(false, str_contains($pcView, 'fallbackScenarios.map((fallback)'), 'PC 仍用八套 fallback 作为主列表，会丢失第 9 个动态协议');
assertContains('请先配置分析 API 后再使用素材分析', $createSection, '分析提交未对缺少模型/API 的租户返回可操作提示');

echo 'Analysis scenario contracts passed: legacy fallbacks, tenant dynamic protocols, source constraints and resolved routing', PHP_EOL;

function makeSources(int $count, string $sourceType = 'image_upload'): array
{
    $sources = [];
    for ($index = 1; $index <= $count; $index++) {
        $sources[] = [
            'source_type' => $sourceType,
            $sourceType === 'public_url' ? 'source_url' : 'file_url' => $sourceType === 'public_url'
                ? 'https://example.test/source-' . $index . '.webp'
                : '/uploads/source-' . $index . '.webp',
        ];
    }
    return $sources;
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
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertThrows(callable $callback, string $messagePart, string $message): void
{
    try {
        $callback();
    } catch (Throwable $throwable) {
        if ($messagePart === '' || str_contains($throwable->getMessage(), $messagePart)) {
            return;
        }
        throw new RuntimeException($message . ' unexpected=' . $throwable->getMessage());
    }
    throw new RuntimeException($message . ' no exception');
}
