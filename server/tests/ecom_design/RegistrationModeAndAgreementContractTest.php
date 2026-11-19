<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$authLogic = str_replace(["\r\n", "\r"], "\n", file_get_contents($projectRoot . '/server/app/api/logic/app/ecom_design/AuthLogic.php') ?: '');
$authController = file_get_contents($projectRoot . '/server/app/api/controller/app/ecom_design/AuthController.php') ?: '';
$appData = file_get_contents($projectRoot . '/server/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$authModal = file_get_contents($projectRoot . '/pc/src/components/auth/AuthModal.vue') ?: '';
$pcService = file_get_contents($projectRoot . '/pc/src/services/ecomDesign.ts') ?: '';

assertContains("'register_mode' => \$registerMode", $appData, '公开配置未下发注册方式');
assertContains("['direct', 'email', 'sms']", $authLogic, '注册接口未限制为三种受支持模式');
assertContains("if (\$registerMode === 'direct')", $authLogic, '注册接口缺少账号直接注册分支');
assertContains("if (\$registerMode === 'email')", $authLogic, '注册接口缺少邮箱验证码分支');
assertContains("NoticeEnum::REGISTER_CAPTCHA", $authLogic, '手机注册未使用框架注册短信场景');
assertContains('withRegistrationIdentityLock', $authLogic, '三种注册身份未在服务端身份锁内唯一落库');
$register = methodSection($authLogic, 'public static function register');
$identityQueryBranch = sectionBetween(
    $register,
    "if (\$registerMode === 'direct') {\n                    // 登录账号按租户隔离",
    "                \$exists = \$existsQuery->find();"
);
$directIdentityBranch = sectionBetween(
    $identityQueryBranch,
    "if (\$registerMode === 'direct') {",
    "                } else {"
);
assertContains("'tenant_id' => \$tenantId", $directIdentityBranch, '直接注册账号查重未绑定当前租户');
assertContains("'account' => \$identity", $directIdentityBranch, '直接注册未按账号查重');
assertNotContains("whereNull('delete_time')", $directIdentityBranch, '直接注册错误忽略仍占用唯一键的软删除账号');
assertContains("} else {\n                    \$existsQuery->whereNull('delete_time')", $identityQueryBranch, '邮箱/手机注册未保留软删除过滤');
assertContains("\$tenantId . '|account|'", $authLogic, '直接注册账号命名锁未按租户隔离');
assertContains("'account' => \$registerMode === 'direct' ? \$account : 'ed' . \$sn", $authLogic, '直接注册账号未作为可登录账号保存');
assertContains("'mobile' => \$registerMode === 'sms' ? \$mobile : ''", $authLogic, '手机注册没有只保存已验证手机号');
assertContains("'email' => \$registerMode === 'email' ? \$email : ''", $authLogic, '邮箱注册没有只保存已验证邮箱');
assertContains("foreach (['account', 'email', 'mobile'] as \$field)", $authController, '注册限流键未覆盖三种身份');
if (!preg_match("/sendAuthSmsCode\\(\\s*mobile: string,\\s*scene: 'register' \\| 'reset_password',?\\s*\\)/", $pcService)) {
    throw new RuntimeException('PC 短信接口未区分注册和找回场景');
}

assertContains("registerMode.value === 'direct'", $authModal, 'PC 未展示直接注册账号字段');
assertContains("registerMode.value === 'email'", $authModal, 'PC 未展示邮箱验证码注册字段');
assertContains("registerMode.value === 'sms'", $authModal, 'PC 未展示手机验证码注册字段');
assertContains('policyReturnView', $authModal, '协议页未记录来源视图');
assertContains("view !== 'policy'", $authModal, '登录弹窗各入口缺少固定协议入口');
assertContains("openPolicy('service')", $authModal, '登录弹窗缺少用户协议入口');
assertContains("openPolicy('privacy')", $authModal, '登录弹窗缺少隐私政策入口');
assertContains('agreementRequired', $authModal, '注册协议勾选开关被误删');

echo 'Registration mode and agreement contracts passed', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function methodSection(string $source, string $signature): string
{
    $start = strpos($source, $signature);
    if ($start === false) return '';
    $next = strpos($source, "\n    public static function ", $start + strlen($signature));
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
}

function sectionBetween(string $source, string $startNeedle, string $endNeedle): string
{
    $start = strpos($source, $startNeedle);
    if ($start === false) return '';
    $end = strpos($source, $endNeedle, $start);
    return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
}
