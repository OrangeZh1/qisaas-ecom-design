<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$configFile = $projectRoot . '/app/ecom_design/config/scoring-rules.json';
$installFile = $projectRoot . '/app/ecom_design/database/install.sql';
$updateFile = $projectRoot . '/app/ecom_design/database/update.sql';

$config = json_decode((string)file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);
$rules = is_array($config['rules'] ?? null) ? $config['rules'] : [];
$expected = [
    'default_main_image_prediction',
    'default_ecommerce_page_score',
    'default_detail_page_score',
    'default_store_visual_score',
    'default_ad_creative_score',
    'default_competitor_compare_score',
    'default_reference_clone_score',
    'default_video_cover_score',
];
$expectedUrlPolicies = [
    'default_ecommerce_page_score' => '上传 1 至 10 张页面截图/长图，或每次提交 1 个无需登录、验证码或 Cookie 的公开图片 URL；二者不能混用且不抓取 HTML 页面。',
    'default_detail_page_score' => '上传 1 至 10 张详情长图/完整截图，或每次提交 1 个无需登录、验证码或 Cookie 的公开图片 URL；二者不能混用且不抓取 HTML 页面。',
];

$actual = [];
foreach ($rules as $rule) {
    $code = trim((string)($rule['code'] ?? ''));
    if ($code === '' || isset($actual[$code])) {
        throw new RuntimeException('评分规则配置存在空编码或重复编码');
    }
    $dimensions = is_array($rule['dimensions'] ?? null) ? $rule['dimensions'] : [];
    if (!$dimensions) {
        throw new RuntimeException('评分规则缺少维度：' . $code);
    }
    $weight = array_sum(array_map(static fn(array $row): int => (int)($row['weight'] ?? 0), $dimensions));
    if ($weight !== (int)($rule['total_score'] ?? 0)) {
        throw new RuntimeException('评分规则维度权重不等于总分：' . $code);
    }
    if (isset($expectedUrlPolicies[$code]) && ($rule['url_policy'] ?? '') !== $expectedUrlPolicies[$code]) {
        throw new RuntimeException('页面类评分规则 URL 策略未锁定单张公开图片且禁抓 HTML：' . $code);
    }
    $actual[$code] = true;
}

if (array_keys($actual) !== $expected) {
    throw new RuntimeException('评分规则配置清单不完整或顺序不正确');
}

foreach ([$installFile => $expected, $updateFile => array_slice($expected, 2)] as $sqlFile => $requiredCodes) {
    $sql = (string)file_get_contents($sqlFile);
    foreach ($requiredCodes as $code) {
        if (!str_contains($sql, "'" . $code . "'")) {
            throw new RuntimeException(basename($sqlFile) . ' 缺少评分规则种子：' . $code);
        }
    }
    foreach ($expectedUrlPolicies as $code => $policy) {
        assertContains($policy, $sql, basename($sqlFile) . ' 页面类 URL 策略与 JSON 种子不一致：' . $code);
    }
    assertSame(
        [
            'product_clarity' => 18,
            'visual_differentiation' => 18,
            'selling_point_competitiveness' => 18,
            'information_readability' => 16,
            'trust_conversion' => 15,
            'platform_fit' => 15,
        ],
        sqlDimensionWeights($sql, 'default_competitor_compare_score'),
        basename($sqlFile) . ' 竞品视觉对比维度或权重与配置不一致'
    );
}

$updateSql = (string)file_get_contents($updateFile);
$tenantMigration = statementAfter($updateSql, '-- 已有租户仅迁移与历史安装默认完全一致的页面类 URL 策略');
assertContains('WHERE `tenant_id` > 0', $tenantMigration, '租户历史默认 URL 策略迁移未限定 tenant_id > 0');
assertContains("`code` = 'default_detail_page_score' AND `url_policy` IN (", $tenantMigration, '租户详情页 URL 策略迁移未使用历史默认精确白名单');
assertContains("`code` = 'default_ecommerce_page_score' AND `url_policy` IN (", $tenantMigration, '租户电商页面 URL 策略迁移未使用历史默认精确白名单');
foreach ([
    '优先分析用户上传的详情长图或完整截图；URL 仅支持无需登录、验证码或 Cookie 的公开页面。',
    '上传 1 至 10 张详情长图/完整截图，或提交无需登录、验证码、Cookie 的公开 URL。',
    '上传 1 至 10 张详情长图/完整截图，或每次提交 1 个公开图片 URL；二者不能混用且不抓取 HTML 页面。',
    '上传 1 至 10 张详情长图/完整截图，或每次提交 1 个无需登录、验证码或 Cookie 的公开图片 URL；不抓取 HTML 页面。',
    '只处理公开可访问页面；需要登录、验证码、Cookie或绕过反爬的页面改为上传截图或详情页长图。',
    '只处理公开可访问页面；需要登录、验证码、Cookie 或绕过反爬的页面改为上传截图或详情页长图。',
    '上传 1 至 10 张页面截图/长图，或提交无需登录、验证码、Cookie 的公开 URL。',
    '上传 1 至 10 张页面截图/长图，或每次提交 1 个公开图片 URL；二者不能混用且不抓取 HTML 页面。',
    '上传 1 至 10 张页面截图/长图，或每次提交 1 个无需登录、验证码或 Cookie 的公开图片 URL；不抓取 HTML 页面。',
] as $historicalPolicy) {
    assertContains($historicalPolicy, $tenantMigration, '租户 URL 策略迁移遗漏历史安装默认文案');
}
assertTrue(!str_contains($tenantMigration, '`url_policy` IS NULL'), '租户 URL 策略迁移不得把空值当作安装默认');
assertTrue(!str_contains($tenantMigration, "`url_policy` IN ('',"), '租户 URL 策略迁移不得覆盖空白自定义文案');

echo 'Score rule seed contracts passed: 8 rules, unique codes, balanced dimensions, SQL parity', PHP_EOL;

/** @return array<string, int> */
function sqlDimensionWeights(string $sql, string $ruleCode): array
{
    $pattern = "~\\(0,'" . preg_quote($ruleCode, '~') . "','([^']+)','[^']+',([0-9]+),~u";
    preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER);
    $weights = [];
    foreach ($matches as $match) {
        $weights[(string)$match[1]] = (int)$match[2];
    }
    return $weights;
}

function statementAfter(string $sql, string $anchor): string
{
    $start = strpos($sql, $anchor);
    if ($start === false) {
        throw new RuntimeException('缺少 SQL 迁移锚点：' . $anchor);
    }
    $end = strpos($sql, ';', $start);
    if ($end === false) {
        throw new RuntimeException('SQL 迁移语句缺少结束分号：' . $anchor);
    }
    return substr($sql, $start, $end - $start + 1);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}
