<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$validator = file_get_contents($projectRoot . '/server/app/tenantapi/validate/app/ecom_design/UserValidate.php') ?: '';
$tenantLogic = file_get_contents($projectRoot . '/server/app/tenantapi/logic/app/ecom_design/UserLogic.php') ?: '';
$authLogic = file_get_contents($projectRoot . '/server/app/api/logic/app/ecom_design/AuthLogic.php') ?: '';

$validatorCheck = methodSection($validator, 'public function checkAccount');
assertContains("'tenant_id' => \$tenantId", $validatorCheck, '租户后台账号预校验未绑定当前租户');
assertContains("'account' => trim((string)\$value)", $validatorCheck, '租户后台账号预校验未按账号查询');

$uniqueCheck = methodSection($tenantLogic, 'private static function assertUniqueUser');
assertContains("'tenant_id' => \$tenantId", $uniqueCheck, '租户后台写入前账号查重未绑定当前租户');
assertContains("'account' => \$account", $uniqueCheck, '租户后台写入前未按账号查重');
assertContains('包含历史删除记录中的账号', $uniqueCheck, '同租户软删除账号不再保留占用语义');
assertContains("\$tenantId . '|account|'", $tenantLogic, '租户后台账号命名锁未按租户隔离');

$register = methodSection($authLogic, 'public static function register');
assertContains("'tenant_id' => \$tenantId", $register, 'PC 直接注册账号查重未绑定当前租户');
assertContains("'account' => \$identity", $register, 'PC 直接注册未按账号查重');
assertContains("\$tenantId . '|account|'", $authLogic, 'PC 直接注册账号命名锁未按租户隔离');

foreach (['install.sql', 'update.sql'] as $filename) {
    $sql = file_get_contents($projectRoot . '/app/ecom_design/database/' . $filename) ?: '';
    assertContains('ecom_user_global_account_index', $sql, $filename . ' 未识别旧全局账号唯一索引');
    assertContains('DROP INDEX `', $sql, $filename . ' 未移除旧全局账号唯一索引');
    assertContains('ecom_user_tenant_account_unique_exists', $sql, $filename . ' 未幂等识别租户账号唯一索引');
    assertContains(
        'ADD UNIQUE KEY `uk_tenant_account` (`tenant_id`,`account`)',
        $sql,
        $filename . ' 未建立 tenant_id + account 唯一索引'
    );
    assertContains('`SEQ_IN_INDEX` = 1', $sql, $filename . ' 未验证租户账号索引首列顺序');
    assertContains('`SEQ_IN_INDEX` = 2', $sql, $filename . ' 未验证租户账号索引次列顺序');
    assertContains('PREPARE ecom_user_drop_global_account_stmt', $sql, $filename . ' 旧索引迁移不能安全重复执行');
    assertContains('PREPARE ecom_user_add_tenant_account_stmt', $sql, $filename . ' 新索引迁移不能安全重复执行');
}

echo "Tenant account scope contracts passed: validation, locks, registration and SQL index migration\n";

function methodSection(string $source, string $signature): string
{
    $start = strpos($source, $signature);
    if ($start === false) {
        return '';
    }
    $brace = strpos($source, '{', $start);
    if ($brace === false) {
        return '';
    }
    $depth = 0;
    $length = strlen($source);
    for ($i = $brace; $i < $length; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($source, $start, $i - $start + 1);
            }
        }
    }
    return substr($source, $start);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}
