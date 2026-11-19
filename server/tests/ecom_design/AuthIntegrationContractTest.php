<?php
declare(strict_types=1);

use app\ecom_design\service\AuthCaptchaService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/AuthCaptchaService.php';
$appData = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$authLogic = str_replace(["\r\n", "\r"], "\n", file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AuthLogic.php') ?: '');
$authController = file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/AuthController.php') ?: '';
$captcha = file_get_contents($serverRoot . '/app/ecom_design/service/AuthCaptchaService.php') ?: '';
$emailAuth = file_get_contents($serverRoot . '/app/ecom_design/service/AuthEmailService.php') ?: '';
$passwordRecovery = file_get_contents($serverRoot . '/app/ecom_design/service/PasswordRecoveryService.php') ?: '';
$tenantUserLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/UserLogic.php') ?: '';
$emailConfigLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/EmailConfigLogic.php') ?: '';
$emailConfigValidate = file_get_contents($serverRoot . '/app/tenantapi/validate/app/ecom_design/EmailConfigValidate.php') ?: '';
$emailConfigView = file_get_contents($projectRoot . '/tenant/ecom_design/views/email-config/index.vue') ?: '';
$pcAuth = file_get_contents($projectRoot . '/pc/src/components/auth/AuthModal.vue') ?: '';
$pcService = file_get_contents($projectRoot . '/pc/src/services/ecomDesign.ts') ?: '';
$pcAuthStore = file_get_contents($projectRoot . '/pc/src/stores/auth.ts') ?: '';
$pcAccount = file_get_contents($projectRoot . '/pc/src/views/AccountView.vue') ?: '';

foreach (['login_ways', 'register_open', 'login_agreement', 'wechat_auth', 'login_captcha', 'register_captcha', 'register_sms', 'email_verification', 'email_delivery_ready', 'password_recovery_enabled', 'password_recovery_email_enabled', 'password_recovery_sms_enabled'] as $field) {
    assertContains("'{$field}'", $appData, '公开配置缺少登录注册字段：' . $field);
}
assertContains("ConfigService::get('agreement', 'service_content'", $appData, '服务协议未读取框架配置');
assertContains("ConfigService::get('agreement', 'privacy_content'", $appData, '隐私协议未读取框架配置');
assertContains("ConfigService::get('login', 'register_open'", $authLogic, '注册接口未强制执行开放注册开关');
assertContains('PasswordRecoveryService::capabilities', $appData, '找回密码公开能力未由统一服务判定');
assertContains("ConfigService::get(self::CONFIG_TYPE, self::CONFIG_NAME, 0)", $passwordRecovery, '找回密码独立开关未默认关闭');
foreach (['password_recovery_enabled', 'password_recovery_email_enabled', 'password_recovery_sms_enabled'] as $field) {
    assertContains("'{$field}'", $passwordRecovery, '找回密码服务缺少公开能力字段：' . $field);
}
assertContains('AuthEmailService::isEnabled()', $passwordRecovery, '邮箱找回未校验 SMTP 真实就绪');
assertContains('new SmsDriver()', $passwordRecovery, '短信找回未校验短信驱动');
assertContains("Db::name('tenant_notice_setting')", $passwordRecovery, '短信找回未检查当前租户通知场景');
assertContains('NoticeEnum::FIND_LOGIN_PASSWORD_CAPTCHA', $passwordRecovery, '短信找回场景不正确');
assertNotContains('::ensureTenantSmsScenes(', $passwordRecovery, '公开能力检查不应自动写入短信场景');
assertContains('agreement_accepted', $authLogic, '注册接口未强制执行协议勾选');
assertContains('AuthCaptchaService::assertValid', $authLogic, '登录注册图文验证码未在后端校验');
assertContains('ensureLocalAvatarPublicFile', $authLogic, '头像资料返回前未校验本地公开文件');
assertContains("getData('avatar')", $authLogic, '头像校验未读取模型中的原始相对路径');
assertContains('StorageConfigService::getUploadConfig()', $authLogic, '头像校验未区分本地与云存储');
assertContains('public_path()', $authLogic, '头像校验未限定公开目录');
assertContains('realpath(', $authLogic, '头像校验未解析真实路径防止符号链接逃逸');
assertContains('@getimagesize($publicFile)', $authLogic, '已保存头像未重新校验真实图片类型');
assertContains('/ecom_design/avatars/', $authLogic, '资料保存未限定应用受控头像目录');
assertNotContains('root_path()', sourceSection($authLogic, 'function ensureLocalAvatarPublicFile', 'function clearSessionCaches'), '头像兼容逻辑仍可读取项目根目录文件');
assertNotContains('@copy(', sourceSection($authLogic, 'function ensureLocalAvatarPublicFile', 'function clearSessionCaches'), '头像校验仍会把任意本地文件复制进公开目录');
assertContains("Cache::delete(\$key)", $captcha, '图文验证码未做一次性消费');
assertContains('SELECT GET_LOCK(?, 2)', $captcha, '图文验证码一次性消费缺少跨节点互斥');
assertContains("private const TTL = 300", $captcha, '图文验证码未设置短时有效期');
assertContains("'captcha'", $authController, '图文验证码接口未设为公开接口');
assertContains("'sendEmailCode'", $authController, '邮箱验证码接口未设为公开接口');
assertContains("'sendSmsCode'", $authController, '短信找回验证码接口未设为公开接口');
assertContains("'resetPassword'", $authController, '邮箱找回密码接口未设为公开接口');
assertContains('AuthCaptchaService::assertScene($scene);', $authController, '验证码刷新未在创建限流桶前校验场景');
assertOrdered(
    'AuthCaptchaService::assertScene($scene);',
    "authGlobalIpRateKey('captcha')",
    $authController,
    '验证码场景必须先于任意IP限流桶校验'
);
assertContains("authGlobalIpRateKey('login')", $authController, '登录缺少跨租户、跨身份的纯IP总限流');
assertContains("authGlobalIpRateKey('register')", $authController, '注册缺少跨租户、跨身份的纯IP总限流');
assertContains("authGlobalIpRateKey('email-code')", $authController, '公开邮箱验证码缺少跨租户纯IP总限流');
assertContains("authGlobalIpRateKey('sms-code')", $authController, '公开短信验证码缺少跨租户纯IP总限流');
assertContains("authGlobalIpRateKey('reset-password')", $authController, '找回密码缺少跨租户、跨身份的纯IP总限流');
assertNotContains('Cache::delete($this->authGlobalIpRateKey', $authController, '认证成功不应清空纯IP总限流桶');
assertContains("authIdentityRateKey('login'", $authController, '登录缺少不含IP的租户+身份失败窗口');
assertContains("authIdentityRateKey('register'", $authController, '注册缺少不含IP的租户+邮箱失败窗口');
assertContains("authIdentityRateKey('reset-password-'", $authController, '找回密码缺少按通道区分的租户+身份失败窗口');
assertContains("authTenantRateKey('email-code')", $authController, '公开邮箱发送缺少租户级总窗口');
assertContains("authTenantRateKey('sms-code')", $authController, '公开短信发送缺少租户级总窗口');
if (!preg_match('/private function authIdentityRateKey\(string \$action, string \$identity\): string\s*\{(?<body>.*?)\n\s*\}/s', $authController, $identityMethod)) {
    throw new RuntimeException('缺少跨IP身份限流键方法');
}
assertContains('tenantId', $identityMethod['body'], '身份限流键未绑定租户');
assertContains('$identity', $identityMethod['body'], '身份限流键未绑定规范化身份');
assertNotContains('->ip()', $identityMethod['body'], '身份限流键包含IP，仍可轮换IP绕过');
if (!preg_match('/private function authGlobalIpRateKey\(string \$action\): string\s*\{(?<body>.*?)\n\s*\}/s', $authController, $globalIpMethod)) {
    throw new RuntimeException('缺少纯IP总限流键方法');
}
assertContains('$this->request->ip()', $globalIpMethod['body'], '纯IP总限流键未包含请求IP');
assertNotContains('tenantId', $globalIpMethod['body'], '纯IP总限流键错误包含租户，可通过切换 tenant_sn 绕过');
assertNotContains('identity', $globalIpMethod['body'], '纯IP总限流键错误包含身份，可通过轮换账号绕过');
assertContains('private const SCENES', $captcha, '图文验证码缺少固定场景白名单');
assertContains('self::assertScene($scene);', $captcha, '图文验证码服务未在创建与消费时复用场景白名单');
AuthCaptchaService::assertScene('login');
AuthCaptchaService::assertScene('register');
assertThrows(
    fn() => AuthCaptchaService::assertScene('random-' . bin2hex(random_bytes(4))),
    '验证码场景无效',
    '随机验证码 scene 未在创建缓存键前被拒绝'
);
assertContains("AuthEmailService::assertValid(\$tenantId, \$email, 'register'", $authLogic, '注册接口未强制校验邮箱验证码');
assertContains('withEmailIdentityLock($tenantId, $email', $authLogic, '注册邮箱唯一性检查与写入未置于同一跨节点锁');
assertContains('self::acquireEmailIdentityLocks($tenantId, [$currentEmail, $email])', $authLogic, '改邮箱未同时锁定旧邮箱与新邮箱');
assertContains("strtolower(trim((string)(\$lockedUser['email'] ?? ''))) !== \$currentEmail", $authLogic, '改邮箱未在身份锁内复读并校验当前邮箱');
assertContains('acquireIdentityLocks($tenantId, $account, $mobile, $email)', $tenantUserLogic, '租户后台用户写入未与前台共用邮箱身份锁');
assertContains('acquireIdentityLocks($tenantId, $account, $mobile, $email, $originalIdentity)', $tenantUserLogic, '租户后台改身份未同时锁定旧、新身份');
assertContains('userModel($tenantId, $userId, true)', $tenantUserLogic, '租户后台改身份未在命名锁后执行当前读');
$sendEmailCodeLogic = sourceSection($authLogic, 'public static function sendEmailCode', 'public static function resetPassword');
if (!preg_match('/if\s*\(\$exists\)\s*\{\s*(?:\/\/[^\r\n]*\R\s*)?return true;\s*\}/s', $sendEmailCodeLogic)) {
    throw new RuntimeException('已有邮箱请求注册验证码时未静默成功');
}
assertNotContains('该邮箱已注册，请直接登录', $sendEmailCodeLogic, '注册验证码接口仍通过错误信息披露账号存在');
assertOrdered('if ($exists)', 'AuthEmailService::sendCode', $sendEmailCodeLogic, '已有邮箱必须在邮件发送前短路');
$sendEmailCodeController = sourceSection($authController, 'public function sendEmailCode', 'public function resetPassword');
assertContains("return \$this->success('如果该邮箱符合当前操作条件，验证码将发送至邮箱');", $sendEmailCodeController, '注册与找回密码验证码接口未使用统一防枚举文案');
assertNotContains("\$scene === 'reset_password'", $sendEmailCodeController, '验证码成功文案仍按场景分支，可能泄露账号状态');
$resetPasswordLogic = sourceSection($authLogic, 'public static function resetPassword', 'public static function sendProfileEmailCode');
$emailResetAt = strpos($resetPasswordLogic, '$email = strtolower(trim((string)($params[\'email\'] ?? \'\')));');
if ($emailResetAt === false) throw new RuntimeException('找回密码缺少邮箱通道分支');
$emailResetLogic = substr($resetPasswordLogic, $emailResetAt);
assertOrdered('withEmailIdentityLock($tenantId, $email', '(new User())->withoutGlobalScope', $emailResetLogic, '邮箱找回仍在身份锁外读取用户');
assertOrdered('(new User())->withoutGlobalScope', "AuthEmailService::assertValid(\$tenantId, \$email, 'reset_password'", $emailResetLogic, '邮箱找回未在锁内重读用户后消费验证码');
assertOrdered("AuthEmailService::assertValid(\$tenantId, \$email, 'reset_password'", '$user->save();', $emailResetLogic, '邮箱找回未先消费验证码再更新密码');
assertOrdered('$user->save();', 'self::revokeSessions($tenantId', $emailResetLogic, '邮箱找回更新密码后未在同一锁内撤销会话');
foreach ([
    'PasswordRecoveryService::assertEmailRecoveryEnabled()',
    'PasswordRecoveryService::assertSmsRecoveryEnabled($tenantId)',
    'withMobileIdentityLock($tenantId, $mobile',
    'NoticeEnum::FIND_LOGIN_PASSWORD_CAPTCHA',
    '$smsDriver->verify($mobile, $code',
] as $needle) {
    assertContains($needle, $authLogic, '找回密码缺少邮箱/短信服务端门禁或验证：' . $needle);
}
$sendSmsLogic = sourceSection($authLogic, 'public static function sendSmsCode', 'public static function resetPassword');
assertContains("where(['tenant_id' => \$tenantId, 'mobile' => \$mobile])", $sendSmsLogic, '找回短信发送未按租户查询手机号');
assertContains("event('Notice'", $sendSmsLogic, '找回短信未走框架通知通道');
assertContains('if (!$exists || intval($exists[\'is_disable\'] ?? 0) === 1)', $sendSmsLogic, '不存在/禁用手机号未静默成功，可能泄露账号');
$smsResetAt = strpos($resetPasswordLogic, "if (\$channel === 'sms')");
$emailBranchAt = strpos($resetPasswordLogic, '$email = strtolower', $smsResetAt === false ? 0 : $smsResetAt);
if ($smsResetAt === false || $emailBranchAt === false) throw new RuntimeException('找回密码缺少短信通道分支');
$smsResetLogic = substr($resetPasswordLogic, $smsResetAt, $emailBranchAt - $smsResetAt);
assertOrdered('withMobileIdentityLock($tenantId, $mobile', '(new User())->withoutGlobalScope', $smsResetLogic, '短信找回仍在手机身份锁外读取用户');
assertOrdered('$smsDriver->verify($mobile, $code', '$user->save();', $smsResetLogic, '短信找回未先消费验证码再更新密码');
assertOrdered('$user->save();', 'self::revokeSessions($tenantId', $smsResetLogic, '短信找回更新密码后未撤销旧会话');
$tenantUserEdit = sourceSection($tenantUserLogic, 'public static function edit', 'public static function delete');
foreach (['$identityChanged', '$passwordChanged', '$statusChanged'] as $changeFlag) {
    assertContains($changeFlag, $tenantUserEdit, '租户管理员编辑用户缺少会话撤销变化标记：' . $changeFlag);
}
assertContains('if ($identityChanged || $passwordChanged || $statusChanged)', $tenantUserEdit, '租户管理员修改身份、密码或禁用状态时未统一撤销会话');
assertNotContains("intval(\$data['is_disable']) === 1", $tenantUserEdit, '租户管理员仅在禁用时撤销会话，重新启用仍保留旧会话');
if (!preg_match('/private const DETAIL_FIELDS = \[(?<fields>.*?)\];/s', $tenantUserLogic, $detailFields)) {
    throw new RuntimeException('租户用户详情缺少显式字段白名单');
}
foreach (['id', 'sn', 'nickname', 'account', 'mobile', 'email', 'avatar', 'channel', 'is_disable', 'user_money', 'login_time'] as $field) {
    assertContains("'{$field}'", $detailFields['fields'], '租户用户详情白名单缺少业务字段：' . $field);
}
foreach (['password', 'salt', 'token', 'session', 'login_ip', 'register_ip'] as $field) {
    assertNotContains("'{$field}'", $detailFields['fields'], '租户用户详情白名单包含敏感字段：' . $field);
}
$tenantUserDetail = sourceSection($tenantUserLogic, 'public static function detail', 'public static function add');
assertContains('foreach (self::DETAIL_FIELDS as $field)', $tenantUserDetail, '租户用户详情未按白名单构造响应');
assertNotContains('$user = $userModel->toArray();', $tenantUserDetail, '租户用户详情仍原样返回框架用户模型');
assertContains("AuthEmailService::assertValid(\$tenantId, \$email, 'reset_password'", $authLogic, '找回密码接口未校验邮箱验证码');
assertContains('public function sendProfileEmailCode()', $authController, '登录态更换邮箱缺少验证码发送接口');
assertContains("authTenantRateKey('email-code')", $authController, '公开邮箱验证码接口缺少租户级全局发送上限');
assertContains("authUserRateKey('profile-email-code-global')", $authController, '改邮箱验证码接口缺少不含IP的账号级全局发送上限');
assertNotContains("['login', 'register', 'captcha', 'sendEmailCode', 'resetPassword', 'sendProfileEmailCode']", $authController, '更换邮箱验证码接口被错误设为公开接口');
assertContains("'change_email'", $emailAuth, '邮箱验证码服务缺少更换邮箱独立场景');
assertContains("(\$params['current_password'] ?? '')", $authLogic, '更换邮箱未校验当前密码');
assertContains("AuthEmailService::assertValid(\n                    \$tenantId,\n                    \$email,\n                    'change_email'", $authLogic, '更换邮箱未校验新邮箱验证码');
assertContains("'/api/app.ecom_design.auth/sendProfileEmailCode'", $pcService, 'PC未接登录态更换邮箱验证码接口');
assertContains('requestProfileEmailCode', $pcAccount, '账户页未提供新邮箱验证码发送动作');
assertContains('current_password: editCurrentPassword.value', $pcAccount, '账户页更换邮箱未提交当前密码');
assertContains('email_code: editEmailCode.value.trim()', $pcAccount, '账户页更换邮箱未提交验证码');
assertContains('revokeSessions', $authLogic, '重置密码后未清理旧登录会话');
assertContains("'password_recovery_enabled'", $emailConfigValidate, '租户后台保存校验缺少独立找回密码开关');
assertContains("ConfigService::set(\n                        'login',\n                        'password_recovery_enabled'", $emailConfigLogic, '租户后台未保存独立找回密码开关');
assertContains('Db::transaction(function () use ($config, $params)', $emailConfigLogic, 'SMTP 配置与找回开关未原子保存');
foreach (['password_recovery_enabled', 'email_recovery_ready', 'sms_recovery_ready'] as $field) {
    assertContains($field, $emailConfigView, '租户后台 UI 缺少找回密码开关/通道状态：' . $field);
}
assertContains('允许找回密码', $emailConfigView, '租户后台 UI 缺少独立开关文案');
assertContains('前台只会显示已完成配置的邮箱或短信通道', $emailConfigView, '后台 UI 未说明总开关与通道就绪的区别');
assertContains('private const TTL = 300', $emailAuth, '邮箱验证码未设置5分钟有效期');
assertContains('private const SEND_COOLDOWN = 60', $emailAuth, '邮箱验证码未限制重发间隔');
assertContains('private const TENANT_WINDOW_LIMIT', $emailAuth, 'SMTP 缺少租户级短窗口上限');
assertContains('private const TENANT_DAILY_LIMIT', $emailAuth, 'SMTP 缺少租户级日投递预算');
assertContains('reserveTenantSendBudget($tenantId)', $emailAuth, 'SMTP 投递前未原子预占租户发送预算');
assertContains("self::lockName('tenant-budget'", $emailAuth, 'SMTP 租户预算不是跨进程原子');
assertContains('finalizeSend', $emailAuth, '慢速 SMTP 请求缺少发送代次保护，可能覆盖新版验证码');
assertContains('hash_hmac', $emailAuth, '邮箱验证码未以不可逆摘要缓存');
assertContains("Cache::delete(\$key)", $emailAuth, '邮箱验证码未做一次性消费');

assertContains('loadWechatScanUrl', $pcAuth, 'PC未加载框架微信公众号/开放平台扫码会话');
assertContains('loadWechatScanStatus', $pcAuth, 'PC未轮询框架公众号扫码状态');
assertContains('QRCode.toDataURL', $pcAuth, 'PC未本地渲染公众号 OAuth 二维码');
assertContains('auth.loginWithWechat(code, state)', $pcAuth, 'PC未用微信回调code/state换取真实会话');
assertNotContains('qrDots', $pcAuth, 'PC微信扫码仍使用装饰性假二维码');
assertContains('DOMPurify.sanitize', $pcAuth, '协议富文本未做XSS净化');
assertContains('sendLoginSms', $pcAuth, '手机号登录未接框架短信验证码');
assertContains("'/api/login/account'", $pcService, '手机号验证码未接框架登录接口');
assertContains("'/api/login/scanLogin'", $pcService, '微信扫码未接框架登录接口');
assertContains("'/api/login/scanStatus'", $pcService, '微信公众号扫码未接框架公共轮询接口');
assertContains("provider: 'open' | 'oa'", $pcService, '微信扫码会话未支持公众号与开放平台双渠道');
assertContains('忘记密码？', $pcAuth, 'PC登录页未提供真实找回密码入口');
assertContains('v-if="mode === \'login\' && passwordRecoveryEnabled"', $pcAuth, 'PC未按后端找回密码能力隐藏无效入口');
assertContains('if (!passwordRecoveryEnabled.value) return', $pcAuth, 'PC找回密码视图缺少能力状态守卫');
assertContains('config.auth_config?.password_recovery_enabled === true', $pcAuth, 'PC 未仅按后端明确 true 展示找回入口');
assertNotContains('?? (emailAuthEnabled.value && emailDeliveryReady.value)', $pcAuth, 'PC 仍对旧字段执行不安全的自动开启回退');
foreach (['password_recovery_email_enabled', 'password_recovery_sms_enabled'] as $field) {
    assertContains($field, $pcService, 'PC 公开配置缺少找回通道能力：' . $field);
}
assertContains("'/api/app.ecom_design.auth/sendSmsCode'", $pcService, 'PC 未接电商应用专用找回短信接口');
assertContains("channel: 'email'", $pcAuth, 'PC 邮箱重置未显式提交通道');
assertContains("channel: 'sms'", $pcAuth, 'PC 短信重置未显式提交通道');
assertContains('recoverySmsCountdown', $pcAuth, 'PC 短信找回未使用独立倒计时');
assertContains('passwordRecoveryEmailEnabled && passwordRecoverySmsEnabled', $pcAuth, 'PC 未在双通道就绪时提供找回方式切换');
assertContains("requestEmailCode('register')", $pcAuth, 'PC注册页未提供邮箱验证码');
assertContains("'/api/app.ecom_design.auth/sendEmailCode'", $pcService, 'PC未接邮箱验证码接口');
assertContains("'/api/app.ecom_design.auth/resetPassword'", $pcService, 'PC未接邮箱找回密码接口');
assertContains('public function changePassword()', $authController, '登录态修改密码接口未接入控制器');
assertContains('public function logout()', $authController, '退出登录接口未接入控制器');
assertContains('public static function changePassword', $authLogic, '登录态修改密码逻辑缺失');
assertContains('verify_password($oldPassword', $authLogic, '修改密码未校验当前密码');
assertContains('UserTokenService::setToken($user, $terminal)', $authLogic, '修改密码后未为当前设备续签会话');
assertContains('public static function logout', $authLogic, '服务端退出登录逻辑缺失');
assertContains("'token' => \$token", $authLogic, '退出登录未限定当前会话token');
assertContains("'/api/app.ecom_design.auth/changePassword'", $pcService, 'PC未接登录态修改密码接口');
assertContains("'/api/app.ecom_design.auth/logout'", $pcService, 'PC未接服务端退出登录接口');
assertContains('changeAuthPassword', $pcAuthStore, '登录状态仓库未接修改密码并续签会话');
assertContains('logoutAuthSession', $pcAuthStore, '登录状态仓库退出时未调用服务端');
assertContains('修改登录密码', $pcAccount, '账户页缺少修改密码弹窗');
assertContains('auth.changePassword', $pcAccount, '账户页修改密码未调用真实状态逻辑');
assertContains('auth.logout()', $pcAccount, '账户页退出未调用真实状态逻辑');
assertContains('确认退出', $pcAccount, '账户页退出缺少二次确认');
assertContains('MAX_AVATAR_DIMENSION = 8192', $authController, '头像上传缺少单边尺寸上限');
assertContains('MAX_AVATAR_PIXELS = 16_000_000', $authController, '头像上传缺少总像素上限');
assertContains('intdiv(self::MAX_AVATAR_PIXELS, $height)', $authController, '头像上传未在落盘前执行防溢出的像素边界校验');
assertContains("in_array(\$extension, \$extensions[\$mime], true)", $authController, '头像上传未校验真实图片类型与扩展名一致');
assertContains("'uploads/ecom_design/avatars'", $authController, '头像未写入应用受控存储目录');
assertContains("'tenant_id' => \$tenantId", $authController, '头像文件记录未显式绑定当前租户');
assertContains("'source_id' => \$userId", $authController, '头像文件记录未显式绑定当前用户');
assertContains("Db::name('tenant_file')->insertGetId", $authController, '头像上传未显式持久化租户文件记录');
assertContains('StorageDriver', $authController, '头像上传未使用租户存储驱动');
assertContains('setUploadFileByReal($path', $authController, '头像本地上传未直接写入公开存储');
assertNotContains('UploadService::image', $authController, '头像上传仍使用未显式写 tenant_id 的框架通用服务');
foreach (['acquireAvatarUploadGuard', 'rollbackAvatarUploadBudget', 'releaseAvatarUploadGuard'] as $needle) {
    assertContains($needle, $authController, '头像上传缺少并发、频率或预算防护');
}

echo 'Auth integration contracts passed: global IP limits, controlled avatar upload, user detail whitelist, validated captcha scenes, email verification, password recovery, password change, logout, SMS, WeChat scan, agreements', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertOrdered(string $first, string $second, string $haystack, string $message): void
{
    $firstOffset = strpos($haystack, $first);
    $secondOffset = strpos($haystack, $second);
    if ($firstOffset === false || $secondOffset === false || $firstOffset >= $secondOffset) {
        throw new RuntimeException($message);
    }
}

function assertThrows(callable $callback, string $expectedMessage, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), $expectedMessage)) {
            throw new RuntimeException($message . ' actual=' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException($message);
}

function sourceSection(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = strpos($source, $end, $startAt === false ? 0 : $startAt);
    if ($startAt === false || $endAt === false || $endAt <= $startAt) {
        throw new RuntimeException('无法提取源码契约区段');
    }
    return substr($source, $startAt, $endAt - $startAt);
}
