<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
$service = file_get_contents($root . '/server/app/ecom_design/service/TenantDefaultDataService.php') ?: '';
$baseLists = file_get_contents($root . '/server/app/tenantapi/lists/app/ecom_design/BaseEdLists.php') ?: '';
$baseLogic = file_get_contents($root . '/server/app/tenantapi/logic/app/ecom_design/BaseEdCrudLogic.php') ?: '';
$appData = file_get_contents($root . '/server/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';

assertContains('use think\\facade\\Db;', $service, '租户默认数据服务未使用数据库事务与命名锁');
assertContains("Db::name('tenant')", $service, '默认数据服务未校验租户主记录');
assertContains("->whereNull('delete_time')", $service, '默认数据服务仍会为已删除租户补数据');
assertContains("throw new RuntimeException('租户不存在或已删除，不能初始化默认数据');", $service, '已删除租户未失败关闭');
assertContains("hash('sha256', (string)\$tenantId)", $service, '默认数据命名锁未绑定租户');
assertContains('SELECT GET_LOCK(?, 5)', $service, '默认数据服务缺少跨进程互斥锁');
assertContains('SELECT RELEASE_LOCK(?)', $service, '默认数据服务缺少命名锁释放');
assertContains('Db::transaction(function () use ($tenantId): void', $service, '全部默认表补齐未置于同一事务');
assertContains('foreach (self::SEEDS as [$model, $keyFields])', $service, '默认数据服务未逐表补齐完整种子清单');
assertContains('self::$completed[$tenantId] = true;', $service, '同一请求未缓存已完成租户');
assertOrdered('Db::transaction(function () use ($tenantId): void', 'self::$completed[$tenantId] = true;', $service, '事务成功前错误标记租户已完成');

$seedModels = [];
preg_match_all('/\[(Ed[A-Za-z]+)::class,\s*\[([^\]]+)\]\]/', $service, $matches, PREG_SET_ORDER);
foreach ($matches as $match) {
    $seedModels[$match[1]] = $match[2];
}
$expectedModels = [
    'EdPlatform', 'EdIndustry', 'EdPcCategory', 'EdLanguage', 'EdSkillType', 'EdSkill',
    'EdScoreRule', 'EdScoreDimension', 'EdMaterialType', 'EdSpec', 'EdDetailSegment',
    'EdSellingPoint', 'EdVideoStyle', 'EdAiInterface', 'EdAiModel', 'EdAiSceneAssignment',
    'EdPackage', 'EdShowcaseCase',
];
assertSame($expectedModels, array_keys($seedModels), '18 类租户初始化数据清单不完整或顺序异常');
assertContains("'rule_code', 'code'", $seedModels['EdScoreDimension'] ?? '', '评分维度未使用 rule_code+code 复合业务键');

$tenantRead = sourceSection($service, '        $tenantRows = ', '        $existing = [];');
assertContains("->where('tenant_id', \$tenantId)", $tenantRead, '补齐前未读取当前租户已有业务键');
assertNotContains("->where('delete_time', 0)", $tenantRead, '补齐逻辑会忽略软删除行并复活管理员删除的数据');
assertContains('isset($existing[$key])', $service, '补齐逻辑未逐业务键保护已有租户行');
$seedMethod = sourceSection($service, '    private static function seedModel', '    private static function businessKey');
assertNotContains("->count() > 0", $seedMethod, '补齐逻辑仍会因表中存在任意一行而跳过部分缺失数据');
assertContains('$model::create($row);', $service, '缺失默认行未在事务中创建');

assertContains('TenantDefaultDataService::ensure($tenantId);', $baseLists, '租户后台列表未触发全量默认数据补齐');
assertContains('TenantDefaultDataService::ensure(static::currentTenantId());', $baseLogic, '租户后台选项接口未触发全量默认数据补齐');
assertContains('TenantDefaultDataService::ensure(self::currentTenantId());', $appData, 'PC 首次初始化未触发全量默认数据补齐');
assertContains("Db::name('tenant')->where('id', \$tenantId)->whereNull('delete_time')->find();", $appData, 'PC 授权检查仍接受软删除租户');

echo "Tenant default data contracts passed: 18-table partial completion, soft-delete protection, lock and transaction\n";

function sourceSection(string $source, string $start, string $end): string
{
    $startOffset = strpos($source, $start);
    $endOffset = strpos($source, $end, $startOffset === false ? 0 : $startOffset);
    if ($startOffset === false || $endOffset === false || $endOffset <= $startOffset) {
        throw new RuntimeException('无法定位默认数据合同区段');
    }
    return substr($source, $startOffset, $endOffset - $startOffset);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertOrdered(string $first, string $second, string $haystack, string $message): void
{
    $firstOffset = strpos($haystack, $first);
    $secondOffset = strpos($haystack, $second);
    if ($firstOffset === false || $secondOffset === false || $firstOffset >= $secondOffset) {
        throw new RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}
