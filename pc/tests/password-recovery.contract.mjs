import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const [modalSource, serviceSource] = await Promise.all([
  readFile(new URL('../src/components/auth/AuthModal.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/services/ecomDesign.ts', import.meta.url), 'utf8'),
])

for (const field of [
  'password_recovery_enabled',
  'password_recovery_email_enabled',
  'password_recovery_sms_enabled',
]) {
  assert.ok(serviceSource.includes(field), `公开配置缺少找回能力字段：${field}`)
}

assert.match(
  modalSource,
  /config\.auth_config\?\.password_recovery_enabled === true[\s\S]*passwordRecoveryEmailEnabled\.value \|\| passwordRecoverySmsEnabled\.value/,
  '找回入口必须仅在后端明确开启且至少一个通道可用时显示',
)
assert.doesNotMatch(
  modalSource,
  /password_recovery_enabled[\s\S]{0,120}\?\?/,
  '缺失找回能力字段时不得按旧配置自动开启',
)
assert.match(modalSource, /v-if="mode === 'login' && passwordRecoveryEnabled"/, '不可用时必须隐藏忘记密码入口')
assert.match(modalSource, /passwordRecoveryEmailEnabled && passwordRecoverySmsEnabled/, '双通道就绪时必须提供切换')
assert.match(modalSource, /recoveryChannel = 'email'/, '缺少邮箱找回选择')
assert.match(modalSource, /recoveryChannel = 'sms'/, '缺少短信找回选择')

assert.match(serviceSource, /sendAuthSmsCode[\s\S]*\/api\/app\.ecom_design\.auth\/sendSmsCode/, '短信验证码未走应用专用接口')
assert.match(serviceSource, /sendPasswordRecoverySmsCode[\s\S]*sendAuthSmsCode\(mobile, 'reset_password'\)/, '找回密码短信未显式使用 reset_password 场景')
assert.match(serviceSource, /channel: 'email'; email: string; email_code: string/, '邮箱重置 payload 未显式区分通道')
assert.match(serviceSource, /channel: 'sms'; mobile: string; sms_code: string/, '短信重置 payload 未显式区分通道')
assert.match(modalSource, /channel: 'email'[\s\S]*email_code:/, '邮箱找回未提交邮箱验证码')
assert.match(modalSource, /channel: 'sms'[\s\S]*sms_code:/, '短信找回未提交短信验证码')
assert.match(modalSource, /\^\\d\{6\}\$[\s\S]*6位邮箱验证码/, '邮箱验证码必须校验6位')
assert.match(modalSource, /\^\\d\{4\}\$[\s\S]*4位短信验证码/, '短信验证码必须校验4位')

assert.match(modalSource, /const recoverySmsCountdown = ref\(0\)/, '短信找回必须使用独立倒计时')
assert.match(modalSource, /startRecoverySmsCountdown\(\)/, '短信找回发送成功后未启动独立倒计时')
assert.match(modalSource, /stopRecoverySmsCountdown\(\)/, '弹窗销毁时未回收短信找回计时器')
const smsRecoveryFunction = modalSource.match(/async function requestRecoverySmsCode\(\) \{([\s\S]*?)\n\}/)?.[1] || ''
assert.ok(smsRecoveryFunction, '缺少找回密码短信发送动作')
assert.doesNotMatch(
  smsRecoveryFunction,
  /\bcountdown\.value\s*=/,
  '短信找回不得复用手机号登录倒计时',
)

console.log('Password recovery contracts passed: explicit gate, email/SMS capabilities, dedicated endpoints and timers')
