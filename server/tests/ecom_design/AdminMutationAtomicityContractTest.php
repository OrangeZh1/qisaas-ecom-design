<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$cardLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/CardCodeLogic.php') ?: '';
$packageLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/PackageLogic.php') ?: '';
$interfaceLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';

$cardDelete = methodSection($cardLogic, 'public static function delete');
assertContains('Db::transaction(', $cardDelete, '卡密删除未使用事务');
assertContains("->where('tenant_id', \$tenantId)", $cardDelete, '卡密删除未显式限定租户');
assertContains('->lock(true)', $cardDelete, '卡密删除未锁定目标行');
assertContains("\$card['use_count']", $cardDelete, '卡密删除未检查已用计数');
assertContains("\$card['use_user_id']", $cardDelete, '卡密删除未检查使用用户关联');
assertContains("\$card['use_order_id']", $cardDelete, '卡密删除未检查订单关联');
assertContains("\$card['use_time']", $cardDelete, '卡密删除未检查使用时间标记');
assertOrdered('->lock(true)', "\$card['use_count']", $cardDelete, '卡密必须先加锁再检查使用引用');
assertOrdered("\$card['use_order_id']", '->delete()', $cardDelete, '卡密必须检查引用后才删除');

$packageDelete = methodSection($packageLogic, 'public static function delete');
$packageReferences = methodSection($packageLogic, 'private static function isReferenced');
assertContains('Db::transaction(', $packageDelete, '套餐删除未使用事务');
assertContains("->where('tenant_id', \$tenantId)", $packageDelete, '套餐删除未显式限定租户');
assertContains('->lock(true)', $packageDelete, '套餐删除未锁定目标行');
assertContains('self::isReferenced($tenantId, $code, true)', $packageDelete, '套餐删除未启用关联行锁');
assertOrdered('->lock(true)', 'self::isReferenced($tenantId, $code, true)', $packageDelete, '套餐必须先加锁再检查关联');
assertOrdered('self::isReferenced($tenantId, $code, true)', '->delete()', $packageDelete, '套餐必须检查关联后才删除');
assertNotContains('parent::delete(', $packageDelete, '套餐删除仍跳出当前事务调用通用删除');
foreach (['EdUserPackage', 'EdPackageOrder', 'EdCardCode'] as $model) {
    assertContains("new {$model}()", $packageReferences, '套餐关联检查缺少模型：' . $model);
}
assertSame(3, substr_count($packageReferences, "['tenant_id' => \$tenantId, 'package_code' => \$packageCode]"), '套餐三类关联检查必须全部隔离租户');
assertSame(3, substr_count($packageReferences, '->lock(true)'), '套餐三类关联检查必须支持在事务内加锁');

foreach (['add' => 'add', 'edit' => 'edit'] as $method => $parentMethod) {
    $section = methodSection($interfaceLogic, 'public static function ' . $method);
    assertContains('Db::transaction(', $section, 'AI 接口保存未使用事务：' . $method);
    assertContains("\$saved = parent::{$parentMethod}(\$params);", $section, 'AI 接口未捕获通用保存结果：' . $method);
    assertContains('if (!$saved)', $section, 'AI 接口保存 false 未转为异常：' . $method);
    assertContains('throw new RuntimeException(', $section, 'AI 接口保存 false 无法触发事务回滚：' . $method);
    assertOrdered('static::clearDefault(', "\$saved = parent::{$parentMethod}(\$params);", $section, '默认值清理与保存顺序异常：' . $method);
    assertOrdered("\$saved = parent::{$parentMethod}(\$params);", 'if (!$saved)', $section, '必须立即检查保存结果：' . $method);
}

echo 'Admin mutation atomicity contracts passed: locked tenant deletes and rollback-on-false defaults', PHP_EOL;

function methodSection(string $source, string $method): string
{
    $startAt = strpos($source, $method);
    if ($startAt === false) {
        throw new RuntimeException('缺少方法：' . $method);
    }
    $nextPublic = strpos($source, "\n    public static function ", $startAt + strlen($method));
    $nextPrivate = strpos($source, "\n    private static function ", $startAt + strlen($method));
    $nextProtected = strpos($source, "\n    protected static function ", $startAt + strlen($method));
    $ends = array_values(array_filter([$nextPublic, $nextPrivate, $nextProtected], static fn($value): bool => $value !== false));
    $endAt = $ends ? min($ends) : strlen($source);
    return substr($source, $startAt, $endAt - $startAt);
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
    $firstAt = strpos($haystack, $first);
    $secondAt = strpos($haystack, $second);
    if ($firstAt === false || $secondAt === false || $firstAt >= $secondAt) {
        throw new RuntimeException($message);
    }
}

function assertSame(int $expected, int $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected=' . $expected . ', actual=' . $actual);
    }
}
