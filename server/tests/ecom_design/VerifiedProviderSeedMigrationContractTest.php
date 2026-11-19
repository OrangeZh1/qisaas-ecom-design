<?php

declare(strict_types=1);

use app\ecom_design\service\AiModelCapabilityService;

$projectRoot = dirname(__DIR__, 3);
require_once $projectRoot . '/server/app/ecom_design/service/AiModelCapabilityService.php';

$sqlFiles = [
    'install.sql' => readVerifiedSql($projectRoot . '/app/ecom_design/database/install.sql'),
    'update.sql' => readVerifiedSql($projectRoot . '/app/ecom_design/database/update.sql'),
];
$manifest = json_decode((string)file_get_contents($projectRoot . '/app/ecom_design/manifest.json'), true);
$releaseVersion = trim((string)($manifest['version'] ?? ''));
assertVerified((bool)preg_match('/^\d+\.\d+\.\d+$/', $releaseVersion), 'manifest 缺少有效发布版本');

$verified = [
    'builtin_image' => ['duomi_image2', 'gpt-image-2'],
    'builtin_video' => ['duomi_veo_grok_video', 'veo3.1-fast'],
    'veo31_pro' => ['duomi_veo_grok_video', 'veo3.1-pro'],
    'grok_video' => ['duomi_veo_grok_video', 'grok-video'],
    'grok_video15' => ['duomi_veo_grok_video', 'grok-video-1.5'],
    'duomi_seedance_standard' => ['duomi_seedance2', 'doubao-seedance-2-0-260128'],
    'volc_seedance_standard' => ['volcengine_seedance2', 'doubao-seedance-2-0-260128'],
    'volc_seedance_fast' => ['volcengine_seedance2', 'doubao-seedance-2-0-fast-260128'],
    'volc_seedance_mini' => ['volcengine_seedance2', 'doubao-seedance-2-0-mini-260615'],
    'banana3_pro_image' => ['duomi_banana', 'gemini-3-pro-image-preview'],
    'banana31_flash_image' => ['duomi_banana', 'gemini-3.1-flash-image-preview'],
    'banana25_flash_image' => ['duomi_banana', 'gemini-2.5-flash-image'],
    'wan26_t2i' => ['aliyun_wan_image', 'wan2.6-t2i'],
    'wan25_t2i_preview' => ['aliyun_wan_image', 'wan2.5-t2i-preview'],
    'seedream50_lite' => ['volcengine_seedream_image', 'doubao-seedream-5-0-260128'],
    'seedream45' => ['volcengine_seedream_image', 'doubao-seedream-4-5-251128'],
    'happyhorse11' => ['aliyun_happyhorse_t2v', 'happyhorse-1.1'],
    'happyhorse10' => ['aliyun_happyhorse_t2v', 'happyhorse-1.0'],
];
$legacyEmpty = '{"param_schema":{"ratios":[],"sizes":[],"qualities":[],"durations":[],"modes":[],"defaults":{}},"extra":{}}';
$parsedModels = [];
$parsedScenes = [];
$inactiveModels = ['duomi_seedance_fast', 'duomi_seedance_mini'];
$verifiedInterfaces = ['aliyun_wan_image_api', 'volcengine_seedream_image_api', 'aliyun_happyhorse_video_api'];

foreach ($sqlFiles as $label => $sql) {
    $modelDdlPosition = strpos($sql, '`default_params` mediumtext NULL COMMENT \'默认参数JSON\'');
    $modelSeedPosition = strpos($sql, 'INSERT IGNORE INTO `__PREFIX__ed_ai_model`');
    assertVerified($modelDdlPosition !== false, $label . ' default_params 未使用 MEDIUMTEXT 承载已核验能力档案');
    assertVerified($modelSeedPosition !== false && $modelDdlPosition < $modelSeedPosition, $label . ' default_params 容量定义晚于模型种子');
    $capacityMigrationPosition = strpos($sql, 'SET @ecom_ai_model_default_params_sql = IF(');
    assertVerified($capacityMigrationPosition !== false, $label . ' 缺少存量 default_params MEDIUMTEXT 扩容迁移');
    assertVerified($capacityMigrationPosition < $modelSeedPosition, $label . ' 在 default_params 扩容前写入了模型种子');
    assertContainsVerified("COLUMN_NAME='default_params' AND DATA_TYPE IN ('mediumtext','longtext')", $sql, $label . ' default_params 扩容缺少幂等列类型守卫');

    $models = rowsByCode(insertVerifiedRows($sql, 'ed_ai_model'));
    $interfaces = rowsByCode(insertVerifiedRows($sql, 'ed_ai_interface'));
    $scenes = rowsByCode(insertVerifiedRows($sql, 'ed_ai_scene_assignment'));
    $parsedModels[$label] = $models;
    $parsedScenes[$label] = $scenes;

    assertModelDefaultParamUpdatesAreActiveOnly($sql, $label);
    assertExistingResourcesAreNeverBroadlyActivated($sql, $label);

    $largestVerifiedParamsBytes = 0;
    foreach ($verified as $code => [$templateCode, $modelName]) {
        assertVerified(isset($models[$code]), $label . ' 缺少已核验模型种子：' . $code);
        $row = $models[$code];
        assertSameVerified($modelName, $row['model_name'] ?? null, $label . ' 模型路由漂移：' . $code);
        assertSameVerified('1', $row['status'] ?? null, $label . ' 已形成官方闭环的模型未默认启用：' . $code);
        $expected = AiModelCapabilityService::normalizeModelDefaultParams(
            ['default_params' => $legacyEmpty, 'model_name' => $modelName],
            ['template_code' => $templateCode]
        );
        assertSameVerified($expected, $row['default_params'] ?? null, $label . ' 未使用最终已核验能力 JSON：' . $code);
        $params = json_decode((string)$row['default_params'], true, 512, JSON_THROW_ON_ERROR);
        $largestVerifiedParamsBytes = max($largestVerifiedParamsBytes, strlen((string)$row['default_params']));
        $schema = (array)($params['param_schema'] ?? []);
        assertSameVerified(true, $schema['provider_profile']['verified'] ?? null, $label . ' 缺少能力核验标志：' . $code);
        assertVerified(
            preg_match('/^[a-f0-9]{64}$/', (string)($schema['provider_profile']['profile_hash'] ?? '')) === 1,
            $label . ' 缺少稳定能力摘要：' . $code
        );
    }
    assertVerified($largestVerifiedParamsBytes > 0 && $largestVerifiedParamsBytes <= 16777215, $label . ' 已核验能力档案超过 MEDIUMTEXT 字节上限');

    foreach ($inactiveModels as $code) {
        assertVerified(isset($models[$code]), $label . ' 缺少 fail-closed 模型种子：' . $code);
        assertSameVerified('0', $models[$code]['status'] ?? null, $label . ' 尚未形成执行闭环的模型被误启用：' . $code);
    }
    foreach ($verifiedInterfaces as $code) {
        assertVerified(isset($interfaces[$code]), $label . ' 缺少已形成执行闭环的接口种子：' . $code);
        assertSameVerified('1', $interfaces[$code]['status'] ?? null, $label . ' 已核验接口未默认启用：' . $code);
    }
    $duomiSeedanceInterface = json_decode((string)($interfaces['duomi_seedance_api']['extra_config'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    assertSameVerified(
        ['doubao-seedance-2-0-260128'],
        optionValues($duomiSeedanceInterface['model_options'] ?? []),
        $label . ' 多米 Seedance 接口仍暴露未核验的 Fast/Mini'
    );
    $volcSeedanceInterface = json_decode((string)($interfaces['volcengine_seedance_api']['extra_config'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    assertSameVerified(
        ['doubao-seedance-2-0-260128', 'doubao-seedance-2-0-fast-260128', 'doubao-seedance-2-0-mini-260615'],
        optionValues($volcSeedanceInterface['model_options'] ?? []),
        $label . ' 火山 Seedance 已核验模型清单不完整'
    );
    assertSameVerified('https://duomiapi.com/v1/images/generations', $interfaces['duomi_image_api']['base_url'] ?? null, $label . ' Image2 创建地址错误');
    $image2Interface = json_decode((string)($interfaces['duomi_image_api']['extra_config'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    assertSameVerified('https://duomiapi.com/v1/images/generations', $image2Interface['edit_api_url'] ?? null, $label . ' Image2 编辑地址错误');
    assertSameVerified('https://duomiapi.com/v1/tasks/{task_id}', $image2Interface['query_api_url'] ?? null, $label . ' Image2 查询地址错误');
    assertVerified(!str_contains((string)$interfaces['duomi_image_api']['base_url'], '?'), $label . ' Image2 创建地址不得夹带 query');

    assertSameVerified(
        'https://dashscope.aliyuncs.com/api/v1/services/aigc/image-generation/generation',
        $interfaces['aliyun_wan_image_api']['base_url'] ?? null,
        $label . ' Wan 2.6 官方创建地址错误'
    );
    assertSameVerified(
        ['wan2.6-t2i', 'wan2.5-t2i-preview'],
        optionValues(json_decode((string)$interfaces['aliyun_wan_image_api']['extra_config'], true, 512, JSON_THROW_ON_ERROR)['model_options'] ?? []),
        $label . ' Wan 精确模型清单错误'
    );
    assertSameVerified(
        ['doubao-seedream-5-0-260128', 'doubao-seedream-4-5-251128'],
        optionValues(json_decode((string)$interfaces['volcengine_seedream_image_api']['extra_config'], true, 512, JSON_THROW_ON_ERROR)['model_options'] ?? []),
        $label . ' Seedream 精确模型清单错误'
    );
    assertSameVerified(
        ['happyhorse-1.1', 'happyhorse-1.0'],
        optionValues(json_decode((string)$interfaces['aliyun_happyhorse_video_api']['extra_config'], true, 512, JSON_THROW_ON_ERROR)['model_options'] ?? []),
        $label . ' HappyHorse 精确模型清单错误'
    );

    assertSchemaOptions($models['builtin_image'], [
        'ratios' => ['1:1', '3:2', '2:3', '3:4', '4:3', '16:9', '9:16', '1:2', '2:1', '4:5', '5:4'],
        'qualities' => ['low', 'medium', 'high'],
    ], $label . ' Image2');
    $imageSchema = modelSchema($models['builtin_image']);
    assertSameVerified(10, $imageSchema['inputs']['reference_images']['max_count'] ?? null, $label . ' Image2 多图上限错误');
    assertSameVerified('platform_safety_cap', $imageSchema['inputs']['reference_images']['limit_basis'] ?? null, $label . ' Image2 上限来源错误');
    assertSameVerified('image', $imageSchema['inputs']['reference_images']['provider_field'] ?? null, $label . ' Image2 官方输入字段错误');

    foreach (['builtin_video', 'veo31_pro'] as $code) {
        assertSchemaOptions($models[$code], [
            'ratios' => ['16:9', '9:16'],
            'qualities' => ['720p', '1080p', '4k'],
            'durations' => ['8'],
        ], $label . ' ' . $code);
        $schema = modelSchema($models[$code]);
        assertSameVerified(3, $schema['inputs']['reference_images']['max_count'] ?? null, $label . ' Veo 参考图上限错误');
        $combinations = (array)($schema['provider_profile']['video_combinations'] ?? []);
        assertVerified(hasVideoCombination($combinations, '16:9', '4k', '8', 'reference_to_video'), $label . ' Veo 缺少 16:9 REFERENCE 组合');
        assertVerified(!hasVideoCombination($combinations, '9:16', '720p', '8', 'reference_to_video'), $label . ' Veo 错误开放 9:16 REFERENCE');
    }

    $seedanceRatios = ['16:9', '4:3', '1:1', '3:4', '9:16', '21:9'];
    $seedanceDurations = array_map('strval', range(4, 15));
    foreach (['duomi_seedance_standard', 'volc_seedance_standard'] as $code) {
        assertSchemaOptions($models[$code], [
            'ratios' => $seedanceRatios,
            'qualities' => ['480p', '720p', '1080p', '4k'],
            'durations' => $seedanceDurations,
            'modes' => ['text_to_video', 'image_to_video', 'reference_to_video'],
        ], $label . ' ' . $code);
    }
    foreach (['volc_seedance_fast', 'volc_seedance_mini'] as $code) {
        assertSchemaOptions($models[$code], [
            'ratios' => $seedanceRatios,
            'qualities' => ['480p', '720p'],
            'durations' => $seedanceDurations,
            'modes' => ['text_to_video', 'image_to_video', 'reference_to_video'],
        ], $label . ' ' . $code);
    }
    foreach (['duomi_seedance_standard', 'volc_seedance_standard', 'volc_seedance_fast', 'volc_seedance_mini'] as $code) {
        $schema = modelSchema($models[$code]);
        assertSameVerified(9, $schema['inputs']['reference_images']['max_count'] ?? null, $label . ' Seedance 参考图上限错误：' . $code);
        assertSameVerified(3, $schema['inputs']['reference_videos']['max_count'] ?? null, $label . ' Seedance 参考视频上限错误：' . $code);
        foreach (['ratios', 'qualities', 'durations', 'modes'] as $group) {
            $values = optionValues($schema[$group] ?? []);
            assertVerified(!in_array('adaptive', $values, true), $label . ' Seedance 不得把 adaptive 暴露为业务选项：' . $code . '.' . $group);
            assertVerified(!in_array('-1', $values, true), $label . ' Seedance 不得把 -1 暴露为业务选项：' . $code . '.' . $group);
        }
    }

    assertSchemaOptions($models['grok_video'], [
        'ratios' => ['2:3', '3:2', '1:1', '9:16', '16:9'],
        'qualities' => ['720p'],
        'durations' => ['6', '10', '15', '20', '25', '30'],
        'modes' => ['text_to_video', 'image_to_video', 'reference_to_video'],
    ], $label . ' Grok Video');
    assertSameVerified(7, modelSchema($models['grok_video'])['inputs']['reference_images']['max_count'] ?? null, $label . ' Grok Video 参考图上限错误');

    assertSchemaOptions($models['grok_video15'], [
        'ratios' => ['2:3', '3:2', '1:1', '9:16', '16:9'],
        'qualities' => ['720p'],
        'durations' => ['6', '10', '15'],
        'modes' => ['text_to_video', 'image_to_video'],
    ], $label . ' Grok Video 1.5');
    $grok15Input = modelSchema($models['grok_video15'])['inputs']['reference_images'] ?? [];
    assertSameVerified(1, $grok15Input['max_count'] ?? null, $label . ' Grok Video 1.5 必须只允许单图');
    assertSameVerified(false, $grok15Input['multiple'] ?? null, $label . ' Grok Video 1.5 错误开放多图');

    foreach (['banana3_pro_image', 'banana31_flash_image', 'banana25_flash_image'] as $code) {
        assertSchemaOptions($models[$code], [
            'ratios' => ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9', '21:9'],
            'modes' => ['text_to_image', 'image_to_image'],
        ], $label . ' ' . $code);
        $schema = modelSchema($models[$code]);
        assertVerified(!in_array('auto', optionValues($schema['ratios'] ?? []), true), $label . ' Banana 不得把供应商 auto 暴露为业务比例');
        assertSameVerified(10, $schema['inputs']['reference_images']['max_count'] ?? null, $label . ' Banana 参考图上限错误');
    }
    assertSameVerified(['1K', '2K', '4K'], optionValues(modelSchema($models['banana3_pro_image'])['sizes'] ?? []), $label . ' Banana Pro 尺寸错误');
    assertSameVerified(['1K', '2K', '4K'], optionValues(modelSchema($models['banana31_flash_image'])['sizes'] ?? []), $label . ' Banana 3.1 尺寸错误');
    assertSameVerified([], optionValues(modelSchema($models['banana25_flash_image'])['sizes'] ?? []), $label . ' Banana 2.5 不应发送未记录的 image_size');

    foreach (['wan26_t2i', 'wan25_t2i_preview'] as $code) {
        assertSchemaOptions($models[$code], [
            'ratios' => ['1:1', '3:4', '4:3', '9:16', '16:9'],
            'sizes' => ['1280x1280', '1104x1472', '1472x1104', '960x1696', '1696x960'],
            'modes' => ['text_to_image'],
        ], $label . ' ' . $code);
        assertSameVerified(false, modelSchema($models[$code])['inputs']['reference_images']['supported'] ?? null, $label . ' Wan 文生图错误开放参考图');
    }

    foreach (['seedream50_lite', 'seedream45'] as $code) {
        assertSchemaOptions($models[$code], [
            'ratios' => ['1:1', '4:3', '3:4', '16:9', '9:16'],
            'sizes' => ['2048x2048', '2304x1728', '1728x2304', '2560x1440', '1440x2560'],
            'modes' => ['text_to_image', 'image_to_image'],
        ], $label . ' ' . $code);
        $input = modelSchema($models[$code])['inputs']['reference_images'] ?? [];
        assertSameVerified(10, $input['max_count'] ?? null, $label . ' Seedream 平台参考图上限错误');
        assertSameVerified('image', $input['provider_field'] ?? null, $label . ' Seedream 官方参考图字段错误');
    }

    foreach (['happyhorse11', 'happyhorse10'] as $code) {
        assertSchemaOptions($models[$code], [
            'ratios' => ['16:9', '9:16', '1:1', '4:3', '3:4', '4:5', '5:4', '9:21', '21:9'],
            'qualities' => ['480p', '720p', '1080p'],
            'durations' => array_map('strval', range(3, 15)),
            'modes' => ['text_to_video', 'image_to_video', 'reference_to_video'],
        ], $label . ' ' . $code);
        $schema = modelSchema($models[$code]);
        assertSameVerified(9, $schema['inputs']['reference_images']['max_count'] ?? null, $label . ' HappyHorse 参考图上限错误');
        assertVerified(
            hasVideoCombinationWith($schema['provider_profile']['video_combinations'] ?? [], '16:9', '1080p', '5', 'image_to_video', 'provider_ratio_strategy', 'follow_first_frame'),
            $label . ' HappyHorse I2V 未记录跟随首帧比例策略'
        );
    }

    foreach ([
        'prompt_deepseek', 'deepseek_v4_pro', 'duomi_seedance_fast', 'duomi_seedance_mini', 'midjourney_image',
    ] as $unverifiedCode) {
        $schema = modelSchema($models[$unverifiedCode]);
        foreach (['ratios', 'sizes', 'qualities', 'durations', 'modes'] as $group) {
            assertSameVerified([], $schema[$group] ?? null, $label . ' 不得猜测未核验模型能力：' . $unverifiedCode . '.' . $group);
        }
    }

    $productVideo = $scenes['product_video'] ?? null;
    assertVerified(is_array($productVideo), $label . ' 缺少产品视频场景种子');
    assertSameVerified('["video_9_16","video_16_9"]', $productVideo['spec_codes'] ?? null, $label . ' Veo 场景仍开放 1:1');
    $sceneExtra = json_decode((string)$productVideo['extra_config'], true, 512, JSON_THROW_ON_ERROR);
    $credit = (array)($sceneExtra['credit_rule'] ?? []);
    assertSameVerified(['9:16', '16:9'], optionValues($credit['ratios'] ?? []), $label . ' Veo 场景比例错误');
    assertSameVerified([
        ['resolution' => '720p', 'duration' => '8', 'credits' => 26],
        ['resolution' => '1080p', 'duration' => '8', 'credits' => 30],
    ], $credit['video_credit_rules'] ?? null, $label . ' Veo 场景必须只发布已定价的 8 秒组合');
    assertVerified(!str_contains((string)$productVideo['extra_config'], '"4k"'), $label . ' Veo 场景不得开放未定价 4K');
}

foreach ($verified as $code => $_) {
    assertSameVerified(
        $parsedModels['install.sql'][$code],
        $parsedModels['update.sql'][$code],
        'install/update 已核验模型种子漂移：' . $code
    );
}
assertSameVerified($parsedScenes['install.sql']['product_video'], $parsedScenes['update.sql']['product_video'], 'install/update 产品视频场景种子漂移');

$installMigration = migrationBlock($sqlFiles['install.sql']);
$updateMigration = migrationBlock($sqlFiles['update.sql']);
assertSameVerified($installMigration, $updateMigration, 'install/update v1.4.5 精确迁移块漂移');
foreach ([
    '5485e35a900ca8c09391a3ce241adac0172e60a8814cdbae5f5cfdffdb1b7194',
    '8f5cbed0391a322c822a8347b68930cb4a3e540886210ef30db7981a860de13d',
    'cd117331d3dc988f91184962be40658a11cbde0be17e0866ae1f18aedb7bedca',
    '734b6e60400f36f3f7473a254137b2d5666f5f7566552a06f8ae14d80c181232',
    '5cd9f6d1c7cee1ca81bc069c4bf74ec191e8d35094ed0ad9f83fd75bdcf661ea',
    'AND BINARY verified_seed.`name` = BINARY models.`name`',
    'AND BINARY verified_seed.`interface_code` = BINARY models.`interface_code`',
    'AND BINARY verified_seed.`capabilities` = BINARY models.`capabilities`',
    'AND BINARY interfaces.`template_code` = BINARY verified_seed.`template_code`',
    'AND models.`status` = 1',
    'AND BINARY models.`model_name` = BINARY \'veo3.1-fast\'',
    'AND BINARY interfaces.`template_code` = BINARY \'duomi_veo_grok_video\'',
    'AND interfaces.`status` = 1',
    'SET @ecom_v145_duomi_image2_extra_config =',
    'SET @ecom_v144_duomi_image2_extra_config =',
    "AND BINARY interfaces.`base_url` = BINARY 'https://duomiapi.com/v1/images/generations?async=true'",
    'SET @ecom_v145_wan_base_url =',
    'SET @ecom_v144_wan_base_url =',
    'SET @ecom_v145_seedream_extra_config =',
    'SET @ecom_v144_seedream_extra_config =',
    'SET models.`status` = 0',
    "BINARY interfaces.`code` = BINARY 'aliyun_wan_image_api'",
    "BINARY interfaces.`code` = BINARY 'volcengine_seedream_image_api'",
    "BINARY models.`code` = BINARY 'duomi_seedance_fast'",
    "BINARY models.`code` = BINARY 'duomi_seedance_mini'",
    "BINARY models.`code` = BINARY 'seedream50_lite'",
    "BINARY models.`code` = BINARY 'seedream45'",
    "SET interfaces.`model_image` = 'doubao-seedream-5-0-260128'",
    'SET models.`name` = verified_seed.`name`, models.`model_name` = verified_seed.`model_name`',
    'AND BINARY scenes.`spec_codes` = BINARY \'["video_9_16","video_16_9","video_1_1"]\'',
    'AND scenes.`status` = 1',
    'BINARY scenes.`extra_config` = BINARY @ecom_product_video_legacy_extra_config',
    'BINARY scenes.`extra_config` = BINARY @ecom_v144_product_video_extra_config',
] as $guard) {
    assertContainsVerified($guard, $updateMigration, 'v1.4.5 迁移缺少客户配置保护');
}
assertVerified(
    !preg_match("~UPDATE\\s+`__PREFIX__ed_ai_model`\\s+SET[^;]+WHERE\\s+`code`\\s*=\\s*'builtin_video'~is", $sqlFiles['update.sql']),
    'update.sql 仍有按 builtin_video 编码无指纹覆盖的旧迁移'
);
assertVerified(!str_contains($updateMigration, 'SET interfaces.`status` = 0'), '已形成执行闭环的接口仍会被升级停用');
$failClosedStart = strpos($updateMigration, '-- v1.4.5 多米文档未列出 Fast/Mini');
$failClosedEnd = strpos($updateMigration, '-- v1.4.5 Veo 默认产品视频场景');
assertVerified($failClosedStart !== false && $failClosedEnd !== false && $failClosedEnd > $failClosedStart, '无法定位多米 Seedance fail-closed 迁移');
$failClosedBlock = substr($updateMigration, (int)$failClosedStart, (int)$failClosedEnd - (int)$failClosedStart);
foreach (['wan26_t2i', 'wan25_t2i_preview', 'seedream50_lite', 'seedream45', 'happyhorse11', 'happyhorse10'] as $verifiedCode) {
    assertVerified(!str_contains($failClosedBlock, "'" . $verifiedCode . "'"), '已形成执行闭环的模型仍被 fail-closed：' . $verifiedCode);
}
assertVerified(
    str_ends_with(rtrim($sqlFiles['update.sql']), "WHERE `code` = 'ecom_design' AND `version` <> '" . $releaseVersion . "';"),
    'update.sql 未在迁移末尾回填 ' . $releaseVersion
);

echo "Verified provider seed migration contracts passed: exact profiles, Veo-safe pricing and customer-preserving v1.4.5 fingerprints\n";

/** @return array<string, array<string, string>> */
function rowsByCode(array $rows): array
{
    $result = [];
    foreach ($rows as $row) {
        if (($row['tenant_id'] ?? '') === '0' && isset($row['code'])) $result[$row['code']] = $row;
    }
    return $result;
}

/** @return array<int, array<string, string>> */
function insertVerifiedRows(string $sql, string $table): array
{
    preg_match_all(
        '~INSERT IGNORE INTO `__PREFIX__' . preg_quote($table, '~') . '`\s*\(([^)]*)\)\s*VALUES\s*(.*?);~su',
        $sql,
        $matches,
        PREG_SET_ORDER
    );
    $result = [];
    foreach ($matches as $match) {
        $columns = array_map(static fn(string $column): string => trim($column, " \t\r\n`"), explode(',', $match[1]));
        foreach (verifiedTuples($match[2]) as $tuple) {
            $values = verifiedFields($tuple);
            assertSameVerified(count($columns), count($values), $table . ' SQL 元组列数不匹配');
            $result[] = array_combine($columns, $values);
        }
    }
    return $result;
}

/** @return array<int, string> */
function verifiedTuples(string $values): array
{
    $rows = [];
    $start = null;
    $depth = 0;
    $quoted = false;
    for ($i = 0, $length = strlen($values); $i < $length; $i++) {
        $char = $values[$i];
        if ($char === "'") {
            if ($quoted && $i + 1 < $length && $values[$i + 1] === "'") { $i++; continue; }
            $quoted = !$quoted;
            continue;
        }
        if ($quoted) continue;
        if ($char === '(') {
            if ($depth === 0) $start = $i;
            $depth++;
        } elseif ($char === ')') {
            $depth--;
            if ($depth === 0 && $start !== null) {
                $rows[] = substr($values, $start, $i - $start + 1);
                $start = null;
            }
        }
    }
    assertVerified(!$quoted && $depth === 0, 'SQL VALUES 引号或括号不平衡');
    return $rows;
}

/** @return array<int, string> */
function verifiedFields(string $tuple): array
{
    $body = substr(trim($tuple), 1, -1);
    $fields = [];
    $buffer = '';
    $depth = 0;
    $quoted = false;
    for ($i = 0, $length = strlen($body); $i < $length; $i++) {
        $char = $body[$i];
        if ($char === "'") {
            if ($quoted && $i + 1 < $length && $body[$i + 1] === "'") { $buffer .= "''"; $i++; continue; }
            $quoted = !$quoted;
            $buffer .= $char;
            continue;
        }
        if (!$quoted) {
            if ($char === '(') $depth++;
            if ($char === ')') $depth--;
            if ($char === ',' && $depth === 0) { $fields[] = decodeVerifiedSql($buffer); $buffer = ''; continue; }
        }
        $buffer .= $char;
    }
    $fields[] = decodeVerifiedSql($buffer);
    return $fields;
}

function decodeVerifiedSql(string $value): string
{
    $value = trim($value);
    if (strlen($value) >= 2 && $value[0] === "'" && $value[strlen($value) - 1] === "'") {
        return str_replace("''", "'", substr($value, 1, -1));
    }
    return $value;
}

function modelSchema(array $row): array
{
    $params = json_decode((string)($row['default_params'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    return (array)($params['param_schema'] ?? []);
}

/** @param array<string, array<int, string>> $expected */
function assertSchemaOptions(array $row, array $expected, string $label): void
{
    $schema = modelSchema($row);
    foreach ($expected as $group => $values) {
        assertSameVerified($values, optionValues($schema[$group] ?? []), $label . ' ' . $group . ' 错误');
    }
}

/** @return array<int, string> */
function optionValues($options): array
{
    return array_values(array_map(
        static fn($option): string => is_array($option) ? (string)($option['value'] ?? '') : (string)$option,
        is_array($options) ? $options : []
    ));
}

function hasVideoCombination(array $rows, string $ratio, string $resolution, string $duration, string $mode): bool
{
    foreach ($rows as $row) {
        if (is_array($row)
            && (string)($row['ratio'] ?? '') === $ratio
            && (string)($row['resolution'] ?? '') === $resolution
            && (string)($row['duration'] ?? '') === $duration
            && (string)($row['mode'] ?? '') === $mode) return true;
    }
    return false;
}

function hasVideoCombinationWith(
    array $rows,
    string $ratio,
    string $resolution,
    string $duration,
    string $mode,
    string $field,
    string $value
): bool {
    foreach ($rows as $row) {
        if (is_array($row)
            && (string)($row['ratio'] ?? '') === $ratio
            && (string)($row['resolution'] ?? '') === $resolution
            && (string)($row['duration'] ?? '') === $duration
            && (string)($row['mode'] ?? '') === $mode
            && (string)($row[$field] ?? '') === $value) return true;
    }
    return false;
}

function assertModelDefaultParamUpdatesAreActiveOnly(string $sql, string $label): void
{
    preg_match_all('~UPDATE\s+`__PREFIX__ed_ai_model`.*?;~is', $sql, $matches);
    $checked = 0;
    foreach ($matches[0] ?? [] as $statement) {
        if (!preg_match('~\bSET\b.*?`default_params`\s*=~is', $statement)) continue;
        $wherePosition = stripos($statement, 'WHERE');
        assertVerified($wherePosition !== false, $label . ' default_params 更新缺少 WHERE');
        $where = substr($statement, (int)$wherePosition);
        assertVerified(
            preg_match('~(?:models\.)?`status`\s*=\s*1~i', $where) === 1,
            $label . ' default_params 更新可能触碰已停用模型'
        );
        assertVerified(
            preg_match('~(?:models\.)?`delete_time`\s*=\s*0~i', $where) === 1,
            $label . ' default_params 更新可能触碰软删除模型'
        );
        $checked++;
    }
    assertVerified($checked >= 5, $label . ' 未覆盖全部模型 default_params 迁移');
}

function assertExistingResourcesAreNeverBroadlyActivated(string $sql, string $label): void
{
    foreach ([
        'ed_ai_interface' => '(?:interfaces\.)?`status`',
        'ed_ai_model' => '(?:models\.)?`status`',
        'ed_ai_scene_assignment' => '(?:scenes\.)?`status`',
    ] as $table => $statusColumn) {
        preg_match_all(
            '~UPDATE\s+`__PREFIX__' . preg_quote($table, '~') . '`[^;]*;~is',
            $sql,
            $matches
        );
        foreach ($matches[0] ?? [] as $statement) {
            $setPosition = stripos($statement, 'SET');
            $wherePosition = stripos($statement, 'WHERE');
            assertVerified($setPosition !== false, $label . ' UPDATE 结构无法审计：' . $table);
            $setEnd = $wherePosition !== false && $wherePosition > $setPosition ? $wherePosition : strlen($statement);
            $setClause = substr($statement, (int)$setPosition + 3, (int)$setEnd - (int)$setPosition - 3);
            assertVerified(
                preg_match('~' . $statusColumn . '\s*=\s*1\b~i', $setClause) !== 1,
                $label . ' 升级会重新启用客户已停用资源：' . $table
            );
        }
    }
}

function migrationBlock(string $sql): string
{
    $start = strpos($sql, '-- v1.4.5 已核验服务商能力');
    assertVerified($start !== false, '缺少 v1.4.5 已核验能力迁移块');
    $endMarker = 'DROP TEMPORARY TABLE IF EXISTS `ecom_v145_verified_model_seed`;';
    $initialDrop = strpos($sql, $endMarker, (int)$start);
    assertVerified($initialDrop !== false, 'v1.4.5 已核验能力迁移块没有初始化临时表');
    $end = strpos($sql, $endMarker, (int)$initialDrop + strlen($endMarker));
    assertVerified($end !== false, 'v1.4.5 已核验能力迁移块没有清理临时表');
    return substr($sql, (int)$start, (int)$end + strlen($endMarker) - (int)$start);
}

function readVerifiedSql(string $path): string
{
    $sql = file_get_contents($path);
    if (!is_string($sql) || $sql === '') throw new RuntimeException('SQL 不存在或为空：' . basename($path));
    return str_replace(["\r\n", "\r"], "\n", $sql);
}

function assertContainsVerified(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ' missing=' . $needle);
}

function assertSameVerified($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

function assertVerified(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
