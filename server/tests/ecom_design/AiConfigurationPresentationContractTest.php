<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$sceneSource = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-scene-assignment/index.vue');
$modelSource = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-model/index.vue');
$modelLogicSource = file_get_contents($projectRoot . '/server/app/tenantapi/logic/app/ecom_design/AiModelLogic.php');
$appDataSource = file_get_contents($projectRoot . '/server/app/api/logic/app/ecom_design/AppDataLogic.php');
$installSql = file_get_contents($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql');

if (!is_string($sceneSource) || !is_string($modelSource) || !is_string($modelLogicSource) || !is_string($appDataSource)
    || !is_string($installSql) || !is_string($updateSql)) {
    throw new RuntimeException('无法读取 AI 配置页面源码');
}

assertContains('label="积分价格"', $sceneSource, '场景列表没有展示真实积分价格');
assertContains("'单段积分价格' : '积分价格'", $sceneSource, '场景编辑仍未使用积分价格文案');
assertContains('套餐额度不足时按此价格扣除用户积分', $sceneSource, '场景编辑没有说明套餐额度与积分的真实扣费顺序');
assertNotContains('内部成本权重', $sceneSource, '场景页面仍把积分价格误写为内部成本权重');
assertNotContains('不扣用户额度', $sceneSource, '场景页面仍声称积分价格不会扣用户额度');
assertNotContains('供应商成本', $modelSource, '模型能力页面仍展示供应商成本');
assertContains('referenceImageCapability.multiple', $modelSource, '参考图输入文案未按模型单图/多图能力动态展示');
assertContains("'模型仅支持单图输入'", $modelSource, '单图模型缺少准确的参考图能力说明');
assertContains('verifiedCapabilityProfile.value?.verified === true', $modelSource, '模型输出锁定未严格要求完整 verified 画像');
assertContains(':allow-create="!verifiedOutputProfile"', $modelSource, '仅核验输入的视频模型仍禁止维护已有输出规格');
assertContains(':disabled="Boolean(verifiedOutputProfile)"', $modelSource, '仅核验输入的视频模型仍会禁用输出规格控件');
assertContains('if (verifiedOutputProfile.value)', $modelSource, '输出选项仍直接读取 input_verified-only 画像');
assertContains('if (!verifiedOutputProfile.value) return', $modelSource, '仅核验输入的视频模型仍会被画像空输出覆盖');
assertContains('参考图输入能力已核验；输出规格继续保留当前模型配置', $modelSource, '仅核验输入的视频模型缺少保留旧输出配置的说明');
assertContains('清晰度 × 视频时长售价', $sceneSource, '场景编辑缺少视频清晰度与时长组合售价');
assertContains('video_credit_rules', $sceneSource, '场景编辑未保存视频组合售价规则');
assertContains('每条视频按所选组合售价扣积分', $sceneSource, '视频组合售价的真实计费说明缺失');
assertContains('include_codes:', $sceneSource, '场景编辑没有请求当前已绑定但尚未连接的模型用于安全回显');
assertContains(':disabled="item.available === false"', $sceneSource, '尚未连接的历史模型仍可被重新选择');
assertContains('已有 720p 等能力和售价会保留显示', $sceneSource, '未连接模型缺少保留已有参数的明确说明');
assertContains("\$row['available'] = \$available", $modelLogicSource, '模型选项没有区分可执行候选与仅回显的历史绑定');
assertContains('!in_array($code, $includeCodes, true)', $modelLogicSource, '模型选项会泄露未请求的不可执行模型');
assertNotContains('credits: 0 }', $modelSource, '模型能力仍把技术选项写入积分价格');
assertContains("'video_credit_rules' => \$videoCreditRules", $appDataSource, '公开场景配置未安全下发视频组合售价');
assertNotContains("'extra_config' =>", methodSection($appDataSource, 'private static function sceneAssignments'), '公开场景配置泄露了完整后台 extra_config');
foreach ([$installSql, $updateSql] as $sql) {
    assertContains('"video_credit_rules"', $sql, '安装或升级 SQL 缺少默认视频组合售价');
    assertContains('BINARY scenes.`extra_config` = BINARY @ecom_product_video_legacy_extra_config', $sql, '商品视频迁移未校验带场景别名的完整旧默认配置指纹');
    assertContains('BINARY `extra_config` = BINARY @ecom_viral_video_legacy_extra_config', $sql, '爆款视频迁移未校验完整旧默认配置指纹');
    assertContains('BINARY `extra_config` = BINARY @ecom_viral_video_pricing_legacy_extra_config', $sql, '爆款视频迁移未校验历史组合售价指纹');
    assertContains('BINARY `extra_config` = BINARY \'{"phase":"phase1_placeholder"}\'', $sql, '视频售价迁移未覆盖严格的租户级 phase-only 旧占位');
    assertNotContains('`extra_config` LIKE', $sql, '视频售价迁移不得使用宽泛文本匹配覆盖租户自定义配置');

    $viralSceneSeed = sqlSeedRow($sql, "(0,'viral_video_remix','爆款视频复刻场景'");
    assertContains("'video','viral_remix','viral_video_remix','viral_video_remix'", $viralSceneSeed, '爆款复刻场景的 skill_code/task_type 未统一');
    assertContains('"phase":"skill_resolved"', $viralSceneSeed, '爆款复刻场景仍写入占位阶段');
    assertContains('"source_policy":{"types":["reference_video"],"min_count":1}', $viralSceneSeed, '爆款复刻场景未声明参考视频为必需业务输入');
    assertContains('"label":"参考视频复刻","value":"reference_to_video"', $viralSceneSeed, '爆款复刻场景仍使用图生视频旧语义');
    assertContains('实际生成模型、接口与输入能力由租户场景配置及运行时已核验模型能力决定', $viralSceneSeed, '爆款复刻场景未说明模型能力来源');
    assertNotContains('phase1_placeholder', $viralSceneSeed, '爆款复刻当前场景种子仍写 phase1_placeholder');
    assertNotContains('Seedance', $viralSceneSeed, '爆款复刻场景不应硬绑定具体视频模型');

    $viralSkillSeed = sqlSeedRow($sql, "(0,'video','viral_remix','爆款视频复刻'");
    assertContains("'viral_video_remix'", $viralSkillSeed, '爆款复刻 Skill task_type 不正确');
    assertContains('参考视频结构、节奏与转场', $viralSkillSeed, '爆款复刻 Skill 仍描述为泛化脚本复刻');
    assertNotContains('占位任务', $viralSkillSeed, '爆款复刻当前 Skill 种子仍写占位任务');

    assertContains("'product_image,reference_video'", $sql, '视频 Skill 类型未明确支持 reference_video');
    assertContains('@ecom_viral_video_pricing_legacy_extra_config', $sql, '爆款复刻升级未识别已写入组合价格的旧占位行');
    assertContains('SET `extra_config` = @ecom_viral_video_current_extra_config', $sql, '爆款复刻旧行没有幂等迁移到当前输入合同');
    assertContains("AND `remark` IN ('一期仅保存场景分配，不触发真实AI调用。','爆款视频复刻 Skill 调用场景。'", $sql, '爆款复刻元数据迁移未精确限制系统旧行');

    foreach (preg_split('/;\s*(?:\r?\n|\z)/', $sql) ?: [] as $statement) {
        if (str_contains($statement, "WHERE `code` = 'viral_video_remix'")
            && str_contains($statement, 'SET `extra_config` =')) {
            assertNotContains('SET `extra_config` = \'{"phase":"phase1_placeholder"', $statement, '爆款复刻升级仍把当前配置写回 phase1_placeholder');
        }
    }
}

assertSame(
    sqlSeedRow($installSql, "(0,'viral_video_remix','爆款视频复刻场景'"),
    sqlSeedRow($updateSql, "(0,'viral_video_remix','爆款视频复刻场景'"),
    'install/update 爆款复刻场景种子漂移'
);
assertSame(
    sqlSeedRow($installSql, "(0,'video','viral_remix','爆款视频复刻'"),
    sqlSeedRow($updateSql, "(0,'video','viral_remix','爆款视频复刻'"),
    'install/update 爆款复刻 Skill 种子漂移'
);

echo 'AI configuration presentation contracts passed', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}

function assertSame(string $expected, string $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

function sqlSeedRow(string $sql, string $prefix): string
{
    $start = strpos($sql, $prefix);
    if ($start === false) {
        throw new RuntimeException('SQL 缺少种子行：' . $prefix);
    }
    $end = strpos($sql, "\n", $start);
    return trim($end === false ? substr($sql, $start) : substr($sql, $start, $end - $start));
}

function methodSection(string $source, string $signature): string
{
    $start = strpos($source, $signature);
    if ($start === false) return '';
    $next = strpos($source, "\n    private static function ", $start + strlen($signature));
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
}
