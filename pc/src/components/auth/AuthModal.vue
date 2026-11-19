<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import DOMPurify from 'dompurify'
import QRCode from 'qrcode'
import { Icon } from '@iconify/vue'
import wechatIcon from '@iconify-icons/simple-icons/wechat'
import { useToast } from '@nuxt/ui/composables'
import { gsap, prefersReducedMotion } from '@/lib/motion'
import { queryRouteSearchParams } from '@/router/queryHistory'
import {
  createWxLoginScriptLoader,
  observeWechatQrReadiness,
  type WechatQrFrameLike,
  type WxLoginScriptLike,
} from '@/lib/wechatQrLifecycle'
import {
  loadAuthCaptcha,
  loadPublicContent,
  loadWechatScanStatus,
  loadWechatScanUrl,
  resetAuthPassword,
  sendAuthEmailCode,
  sendAuthSmsCode,
  sendLoginSms,
  sendPasswordRecoverySmsCode,
  type AuthEmailScene,
} from '@/services/ecomDesign'
import { useAuthStore } from '@/stores/auth'

declare global {
  interface Window {
    WxLogin?: new (options: Record<string, unknown>) => unknown
  }
}

const auth = useAuthStore()
const toast = useToast()
const router = useRouter()

const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const PHONE_RE = /^1[3-9]\d{9}$/

const mode = computed({
  get: () => auth.modalMode,
  set: (v) => {
    auth.modalMode = v
  },
})

// 同一个弹窗内的多态视图：登录/注册主面板 + 手机号 / 微信扫码 / 协议
type AuthView = 'main' | 'phone' | 'wechat' | 'forgot' | 'policy'
const view = ref<AuthView>('main')

const form = reactive({ nickname: '', account: '', email: '', emailCode: '', mobile: '', smsCode: '', password: '', confirm: '' })
const forgotForm = reactive({ email: '', emailCode: '', mobile: '', smsCode: '', password: '', confirm: '' })
const errors = reactive<Record<string, string | undefined>>({})
const forgotErrors = reactive<Record<string, string | undefined>>({})
const loading = ref(false)
const forgotLoading = ref(false)
const showPw = ref(false)
const showForgotPw = ref(false)
const emailAuthEnabled = ref(true)
const emailVerificationEnabled = ref(false)
const emailDeliveryReady = ref(false)
const passwordRecoveryEnabled = ref(false)
const passwordRecoveryEmailEnabled = ref(false)
const passwordRecoverySmsEnabled = ref(false)
const recoveryChannel = ref<'email' | 'sms'>('email')
const registerOpen = ref(true)
const registerMode = ref<'direct' | 'email' | 'sms'>('direct')
const agreementRequired = ref(true)
const agreementAccepted = ref(false)
const wechatEnabled = ref(false)
const passwordLoginEnabled = ref(true)
const phoneLoginEnabled = ref(false)
const loginCaptchaEnabled = ref(false)
const registerCaptchaEnabled = ref(false)
const captchaToken = ref('')
const captchaImage = ref('')
const captchaCode = ref('')
const captchaLoading = ref(false)
const agreements = ref<{ service: { title: string; content: string }; privacy: { title: string; content: string } }>({
  service: { title: '用户协议', content: '' },
  privacy: { title: '隐私政策', content: '' },
})
const activePolicy = ref<'service' | 'privacy'>('service')
const policyReturnView = ref<AuthView>('main')
const policyReturnMode = ref<'login' | 'register'>('login')
const activePolicyHtml = computed(() => DOMPurify.sanitize(
  agreements.value[activePolicy.value].content || '<p>站点暂未填写协议内容，请联系管理员。</p>',
  { USE_PROFILES: { html: true } },
))
const policyBackLabel = computed(() => {
  if (policyReturnView.value === 'phone') return '返回手机号登录'
  if (policyReturnView.value === 'wechat') return '返回微信登录'
  if (policyReturnView.value === 'forgot') return '返回找回密码'
  return policyReturnMode.value === 'register' ? '返回注册' : '返回登录'
})
const registerEnabled = computed(() => registerOpen.value)
const emailRegistration = computed(() => registerMode.value === 'email')
const smsRegistration = computed(() => registerMode.value === 'sms')
const currentCaptchaEnabled = computed(() => mode.value === 'login' ? loginCaptchaEnabled.value : registerCaptchaEnabled.value)
const alternativeLoginCount = computed(() => Number(wechatEnabled.value) + Number(phoneLoginEnabled.value))
const authDescription = computed(() =>
  emailAuthEnabled.value
    ? '支持用户名、手机号或邮箱登录；注册方式由后台统一配置'
    : '支持用户名或手机号登录',
)

// 手机号登录
const phoneForm = reactive({ phone: '', code: '' })
const phoneErrors = reactive<Record<string, string | undefined>>({})
const phoneLoading = ref(false)
const countdown = ref(0)
let countdownTimer: ReturnType<typeof setInterval> | undefined

const emailCountdown = reactive<Record<AuthEmailScene, number>>({ register: 0, reset_password: 0 })
const emailSending = reactive<Record<AuthEmailScene, boolean>>({ register: false, reset_password: false })
const emailTimers: Partial<Record<AuthEmailScene, ReturnType<typeof setInterval>>> = {}
const recoverySmsCountdown = ref(0)
const recoverySmsSending = ref(false)
let recoverySmsTimer: ReturnType<typeof setInterval> | undefined
const registrationSmsCountdown = ref(0)
const registrationSmsSending = ref(false)
let registrationSmsTimer: ReturnType<typeof setInterval> | undefined

// 微信扫码
const WECHAT_QR_MOUNT_ID = 'ecom-design-wechat-login'
const WECHAT_QR_LIFETIME_SECONDS = 10 * 60
const WECHAT_SCAN_REQUEST_TIMEOUT_MS = 12_000
const WECHAT_SDK_TIMEOUT_MS = 10_000
const WECHAT_IFRAME_INSERT_TIMEOUT_MS = 8_000
const WECHAT_IFRAME_LOAD_TIMEOUT_MS = 2_500
const wechatLoading = ref(false)
const wechatScanUrl = ref('')
const wechatProvider = ref<'open' | 'oa'>('open')
const wechatState = ref('')
const wechatQrDataUrl = ref('')
const wechatError = ref('')
const wechatMount = ref<HTMLElement | null>(null)
const wechatQrReady = ref(false)
const wechatRenderError = ref(false)
const wechatExpired = ref(false)
const wechatRemainingSeconds = ref(0)
let wechatPollTimer: ReturnType<typeof setInterval> | undefined
let wechatExpiryTimer: ReturnType<typeof setInterval> | undefined
let wechatPopup: Window | null = null
let wechatCallbackInFlight = false
let wechatStatusRequestInFlight = false
let wechatAttemptId = 0
let wechatRequestController: AbortController | undefined
let wechatRequestTimeout: number | undefined
let stopWechatQrReadiness: (() => void) | undefined

const highlights = ['主图 · 详情 · SKU 一次成套', '跨境 30+ 语言本地化', '爆款短视频一键复刻']

const panelTitle = computed(() => {
  switch (view.value) {
    case 'phone':
      return '手机号登录'
    case 'forgot':
      return '找回密码'
    case 'policy':
      return agreements.value[activePolicy.value].title
    default:
      return mode.value === 'login' ? '欢迎回来' : '创建账号'
  }
})
const panelSubtitle = computed(() => {
  switch (view.value) {
    case 'phone':
      return '使用后台短信通道发送的验证码登录'
    case 'forgot':
      if (passwordRecoveryEmailEnabled.value && passwordRecoverySmsEnabled.value) return '通过注册邮箱或绑定手机号验证身份'
      return passwordRecoverySmsEnabled.value
        ? '通过绑定手机号验证身份并设置新密码'
        : '通过注册邮箱验证身份并设置新密码'
    case 'policy':
      return activePolicy.value === 'service' ? '请阅读本站服务条款' : '请了解本站如何处理个人信息'
    default:
      if (mode.value === 'login') return '登录以同步项目、素材与额度'
      if (registerMode.value === 'direct') return '设置登录账号和密码即可注册，无需邮箱或手机号'
      if (registerMode.value === 'sms') return '使用手机号和短信验证码注册'
      return '使用邮箱和验证码注册'
  }
})
const wechatHint = computed(() => {
  if (wechatRenderError.value) return '二维码组件加载失败，可使用下方备用入口完成登录。'
  if (wechatExpired.value) return '二维码已过期，请原位重新生成。'
  if (!wechatQrReady.value) return '正在生成微信二维码…'
  const minutes = Math.max(1, Math.ceil(wechatRemainingSeconds.value / 60))
  return `二维码约 ${minutes} 分钟内有效，扫码确认后自动登录。`
})

function stopCountdown() {
  if (countdownTimer) {
    clearInterval(countdownTimer)
    countdownTimer = undefined
  }
  countdown.value = 0
}

function stopEmailCountdown(scene?: AuthEmailScene) {
  const scenes: AuthEmailScene[] = scene ? [scene] : ['register', 'reset_password']
  for (const current of scenes) {
    const timer = emailTimers[current]
    if (timer) clearInterval(timer)
    delete emailTimers[current]
    emailCountdown[current] = 0
  }
}

function startEmailCountdown(scene: AuthEmailScene) {
  stopEmailCountdown(scene)
  emailCountdown[scene] = 60
  emailTimers[scene] = setInterval(() => {
    emailCountdown[scene] -= 1
    if (emailCountdown[scene] <= 0) stopEmailCountdown(scene)
  }, 1000)
}

function stopRecoverySmsCountdown() {
  if (recoverySmsTimer) clearInterval(recoverySmsTimer)
  recoverySmsTimer = undefined
  recoverySmsCountdown.value = 0
}

function startRecoverySmsCountdown() {
  stopRecoverySmsCountdown()
  recoverySmsCountdown.value = 60
  recoverySmsTimer = setInterval(() => {
    recoverySmsCountdown.value -= 1
    if (recoverySmsCountdown.value <= 0) stopRecoverySmsCountdown()
  }, 1000)
}

function stopRegistrationSmsCountdown() {
  if (registrationSmsTimer) clearInterval(registrationSmsTimer)
  registrationSmsTimer = undefined
  registrationSmsCountdown.value = 0
}

function startRegistrationSmsCountdown() {
  stopRegistrationSmsCountdown()
  registrationSmsCountdown.value = 60
  registrationSmsTimer = setInterval(() => {
    registrationSmsCountdown.value -= 1
    if (registrationSmsCountdown.value <= 0) stopRegistrationSmsCountdown()
  }, 1000)
}

function clearErrors() {
  for (const k of Object.keys(errors)) delete errors[k]
}
function clearPhoneErrors() {
  for (const k of Object.keys(phoneErrors)) delete phoneErrors[k]
}
function clearForgotErrors() {
  for (const k of Object.keys(forgotErrors)) delete forgotErrors[k]
}
function reset() {
  form.nickname = ''
  form.account = ''
  form.email = ''
  form.emailCode = ''
  form.mobile = ''
  form.smsCode = ''
  form.password = ''
  form.confirm = ''
  showPw.value = false
  loading.value = false
  clearErrors()

  forgotForm.email = ''
  forgotForm.emailCode = ''
  forgotForm.mobile = ''
  forgotForm.smsCode = ''
  forgotForm.password = ''
  forgotForm.confirm = ''
  forgotLoading.value = false
  showForgotPw.value = false
  clearForgotErrors()
  emailSending.register = false
  emailSending.reset_password = false
  recoverySmsSending.value = false
  registrationSmsSending.value = false
  stopEmailCountdown()
  stopRecoverySmsCountdown()
  stopRegistrationSmsCountdown()

  view.value = 'main'
  phoneForm.phone = ''
  phoneForm.code = ''
  phoneLoading.value = false
  clearPhoneErrors()
  stopCountdown()

  wechatLoading.value = false
  wechatScanUrl.value = ''
  wechatProvider.value = 'open'
  wechatState.value = ''
  wechatQrDataUrl.value = ''
  wechatError.value = ''
  wechatQrReady.value = false
  wechatRenderError.value = false
  wechatExpired.value = false
  wechatRemainingSeconds.value = 0
  stopWechatSession()
  agreementAccepted.value = false
  captchaToken.value = ''
  captchaImage.value = ''
  captchaCode.value = ''
}

async function syncEmailAuthSetting() {
  try {
    const config = await loadPublicContent()
    emailAuthEnabled.value = config.email_auth_enabled !== false
    registerOpen.value = config.auth_config?.register_open !== false
    registerMode.value = config.auth_config?.register_mode || 'direct'
    const loginWays = config.auth_config?.login_ways || [1]
    passwordLoginEnabled.value = loginWays.includes(1)
    phoneLoginEnabled.value = loginWays.includes(2)
    loginCaptchaEnabled.value = config.auth_config?.login_captcha === true
    registerCaptchaEnabled.value = config.auth_config?.register_captcha === true
    emailVerificationEnabled.value = registerMode.value === 'email' && config.auth_config?.email_verification === true
    emailDeliveryReady.value = config.auth_config?.email_delivery_ready === true
    passwordRecoveryEmailEnabled.value = config.auth_config?.password_recovery_email_enabled === true
    passwordRecoverySmsEnabled.value = config.auth_config?.password_recovery_sms_enabled === true
    passwordRecoveryEnabled.value = config.auth_config?.password_recovery_enabled === true
      && (passwordRecoveryEmailEnabled.value || passwordRecoverySmsEnabled.value)
    if (passwordRecoveryEmailEnabled.value) recoveryChannel.value = 'email'
    else if (passwordRecoverySmsEnabled.value) recoveryChannel.value = 'sms'
    agreementRequired.value = config.auth_config?.login_agreement !== false
    wechatEnabled.value = config.auth_config?.wechat_auth === true
    agreements.value = {
      service: { title: config.agreements?.service?.title || '用户协议', content: config.agreements?.service?.content || '' },
      privacy: { title: config.agreements?.privacy?.title || '隐私政策', content: config.agreements?.privacy?.content || '' },
    }
  } catch {
    emailAuthEnabled.value = true
    registerMode.value = 'direct'
    emailVerificationEnabled.value = false
    emailDeliveryReady.value = false
    passwordRecoveryEnabled.value = false
    passwordRecoveryEmailEnabled.value = false
    passwordRecoverySmsEnabled.value = false
  }
  if (!registerEnabled.value && mode.value === 'register') mode.value = 'login'
  if (!passwordRecoveryEnabled.value && view.value === 'forgot') view.value = 'main'
  if (mode.value === 'login' && !passwordLoginEnabled.value && phoneLoginEnabled.value) view.value = 'phone'
  if (currentCaptchaEnabled.value) void refreshCaptcha()
}

// —— 打开时的一次性入场编排（品牌面板标题 + 卖点逐条揭示） ——
// 弹窗内容随 open 挂载/卸载，context 挂在内容根元素上，每次打开重建、关闭即回收
const contentRoot = ref<HTMLElement | null>(null)
const brandTitle = ref<HTMLElement | null>(null)
const brandList = ref<HTMLElement | null>(null)
let motionCtx: gsap.Context | null = null

function playIntro() {
  if (prefersReducedMotion()) return
  const targets: Element[] = []
  if (brandTitle.value) targets.push(brandTitle.value)
  if (brandList.value) targets.push(...Array.from(brandList.value.children))
  if (!targets.length) return
  // from 补间：即使被中途 revert 也回到原始可见态，不会留下隐藏元素
  gsap.from(targets, {
    y: 8,
    autoAlpha: 0,
    stagger: 0.06,
    duration: 0.35,
    ease: 'power2.out',
    clearProps: 'transform,opacity,visibility',
  })
}

watch(
  () => auth.modalOpen,
  (open) => {
    if (!open) {
      motionCtx?.revert()
      motionCtx = null
      reset()
      return
    }
    void syncEmailAuthSetting()
    nextTick(() => {
      // nextTick 期间可能已被再次关闭
      if (!auth.modalOpen || !contentRoot.value) return
      motionCtx?.revert()
      motionCtx = gsap.context(playIntro, contentRoot.value)
    })
  },
)
watch(mode, () => {
  clearErrors()
  captchaCode.value = ''
  if (currentCaptchaEnabled.value) void refreshCaptcha()
  else {
    captchaToken.value = ''
    captchaImage.value = ''
  }
})
onUnmounted(() => {
  stopCountdown()
  stopEmailCountdown()
  stopRecoverySmsCountdown()
  stopRegistrationSmsCountdown()
  stopWechatSession()
  motionCtx?.revert()
  motionCtx = null
})

// 输入 / 修改某字段时立即清掉该字段的红字（首次提交仍做整表校验）
function clearFieldError(field: string) {
  if (errors[field]) delete errors[field]
  if (errors.form) delete errors.form
}
watch(
  () => form.nickname,
  () => clearFieldError('nickname'),
)
watch(
  () => form.email,
  () => clearFieldError('email'),
)
watch(
  () => form.emailCode,
  () => clearFieldError('emailCode'),
)
watch(
  () => form.password,
  () => clearFieldError('password'),
)
watch(
  () => form.confirm,
  () => clearFieldError('confirm'),
)
for (const field of ['email', 'emailCode', 'mobile', 'smsCode', 'password', 'confirm'] as const) {
  watch(
    () => forgotForm[field],
    () => {
      if (forgotErrors[field]) delete forgotErrors[field]
      if (forgotErrors.form) delete forgotErrors.form
    },
  )
}
watch(recoveryChannel, clearForgotErrors)
watch(
  () => phoneForm.phone,
  () => {
    if (phoneErrors.phone) delete phoneErrors.phone
    if (phoneErrors.form) delete phoneErrors.form
  },
)
watch(
  () => phoneForm.code,
  () => {
    if (phoneErrors.code) delete phoneErrors.code
    if (phoneErrors.form) delete phoneErrors.form
  },
)
// 登录 / 注册 分段切换：方向键切换并让焦点跟随选中项
const loginTab = ref<HTMLButtonElement | null>(null)
const registerTab = ref<HTMLButtonElement | null>(null)
function onSegKeydown(e: KeyboardEvent) {
  if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) {
    e.preventDefault()
    mode.value = mode.value === 'login' ? 'register' : 'login'
    nextTick(() => {
      const el = (mode.value === 'login' ? loginTab : registerTab).value
      el?.focus()
    })
  }
}

function validate(): boolean {
  clearErrors()
  let ok = true
  if (mode.value === 'register' && !form.nickname.trim()) {
    errors.nickname = '请输入昵称'
    ok = false
  }
  if (mode.value === 'login') {
    if (!passwordLoginEnabled.value) {
      errors.form = '后台已关闭账号密码登录，请使用手机号验证码登录'
      ok = false
    }
    if (!form.email.trim()) {
      errors.email = emailAuthEnabled.value ? '请输入用户名、手机号或邮箱' : '请输入用户名或手机号'
      ok = false
    } else if (!emailAuthEnabled.value && EMAIL_RE.test(form.email.trim())) {
      errors.email = '邮箱登录已关闭，请使用用户名或手机号'
      ok = false
    }
  } else if (registerMode.value === 'direct') {
    if (!/^[A-Za-z][A-Za-z0-9_]{3,31}$/.test(form.account.trim())) {
      errors.account = '账号须为4-32位，以字母开头，仅可包含字母、数字和下划线'
      ok = false
    }
  } else if (registerMode.value === 'email') {
    if (!emailAuthEnabled.value) {
      errors.form = '邮箱登录已关闭，无法使用邮箱验证码注册'
      ok = false
    } else if (!EMAIL_RE.test(form.email.trim())) {
      errors.email = '请输入有效的邮箱'
      ok = false
    }
  } else {
    if (!PHONE_RE.test(form.mobile.trim())) {
      errors.mobile = '请输入有效的手机号'
      ok = false
    }
    if (!/^\d{4}$/.test(form.smsCode.trim())) {
      errors.smsCode = '请输入4位短信验证码'
      ok = false
    }
  }
  if (mode.value === 'register' && emailRegistration.value) {
    if (!emailDeliveryReady.value) {
      errors.form = '邮箱验证码服务尚未配置，请联系管理员启用 SMTP 邮件服务'
      ok = false
    } else if (!/^\d{6}$/.test(form.emailCode.trim())) {
      errors.emailCode = '请输入6位邮箱验证码'
      ok = false
    }
  }
  if (form.password.length < 6) {
    errors.password = '密码至少 6 位'
    ok = false
  } else if (mode.value === 'register' && !/^(?![0-9]+$)(?![a-z]+$)(?![A-Z]+$).{6,20}$/.test(form.password)) {
    errors.password = '密码须为6-20位，且不能是纯数字或纯字母'
    ok = false
  }
  if (mode.value === 'register' && form.confirm !== form.password) {
    errors.confirm = '两次输入的密码不一致'
    ok = false
  }
  if (mode.value === 'register' && agreementRequired.value && !agreementAccepted.value) {
    errors.form = '请先阅读并同意服务协议和隐私政策'
    ok = false
  }
  if (currentCaptchaEnabled.value && !/^[2-9A-HJ-NP-Z]{4}$/i.test(captchaCode.value.trim())) {
    errors.captcha = '请输入4位图文验证码'
    ok = false
  }
  return ok
}

async function submit() {
  if (!validate()) return
  loading.value = true
  const res =
    mode.value === 'login'
      ? await auth.login({ identity: form.email, password: form.password, captcha: currentCaptchaEnabled.value ? { token: captchaToken.value, code: captchaCode.value } : undefined })
      : await auth.register({
          account: registerMode.value === 'direct' ? form.account : undefined,
          email: registerMode.value === 'email' ? form.email : undefined,
          emailCode: registerMode.value === 'email' ? form.emailCode : undefined,
          mobile: registerMode.value === 'sms' ? form.mobile : undefined,
          smsCode: registerMode.value === 'sms' ? form.smsCode : undefined,
          password: form.password,
          nickname: form.nickname,
          agreementAccepted: agreementAccepted.value,
          captcha: currentCaptchaEnabled.value ? { token: captchaToken.value, code: captchaCode.value } : undefined,
        })
  loading.value = false

  if (!res.ok) {
    errors.form = res.error
    if (currentCaptchaEnabled.value) void refreshCaptcha()
    return
  }
  toast.add({
    title: mode.value === 'login' ? '登录成功' : '注册成功',
    description: `欢迎，${auth.currentUser?.nickname}`,
    color: 'success',
    icon: 'i-lucide-circle-check',
  })
  auth.modalOpen = false
}

async function refreshCaptcha() {
  captchaLoading.value = true
  captchaCode.value = ''
  if (errors.captcha) delete errors.captcha
  try {
    const captcha = await loadAuthCaptcha(mode.value)
    captchaToken.value = captcha.token
    captchaImage.value = captcha.image
  } catch (error) {
    captchaToken.value = ''
    captchaImage.value = ''
    errors.form = error instanceof Error ? error.message : '验证码加载失败'
  } finally {
    captchaLoading.value = false
  }
}

// ——— 视图切换（out-in）容器高度补间：只消除前后内容高度差带来的跳动 ———
const viewsWrap = ref<HTMLElement | null>(null)

function onViewBeforeLeave() {
  const wrap = viewsWrap.value
  if (!wrap || prefersReducedMotion()) return
  // 快速连续切换时可能有上一次高度补间在跑：先杀掉再按当前实际高度固定
  gsap.killTweensOf(wrap, 'height')
  gsap.set(wrap, { height: wrap.offsetHeight, overflow: 'hidden' })
}

function onViewEnter() {
  const wrap = viewsWrap.value
  // before-leave 未固定过高度（reduced-motion 等）则无事可做
  if (!wrap || !wrap.style.height) return
  if (prefersReducedMotion()) {
    gsap.set(wrap, { clearProps: 'height,overflow' })
    return
  }
  // 新内容已插入：临时放开高度测目标值（enter-from 只有 transform/opacity，不影响布局测量）
  const fixed = wrap.style.height
  wrap.style.height = 'auto'
  const target = wrap.offsetHeight
  wrap.style.height = fixed
  const tween = () =>
    gsap.to(wrap, {
      height: target,
      duration: 0.25,
      ease: 'power2.inOut',
      overwrite: 'auto',
      onComplete: () => gsap.set(wrap, { clearProps: 'height,overflow' }),
    })
  // 纳入弹窗 context，关闭时随 revert 一并回收
  if (motionCtx) motionCtx.add(tween)
  else tween()
}

// ——— 视图切换 ———
function openPhone() {
  view.value = 'phone'
}
function openWechat() {
  view.value = 'wechat'
  void refreshWechatCode()
}
function openForgot() {
  if (!passwordRecoveryEnabled.value) return
  clearForgotErrors()
  const identity = form.email.trim()
  recoveryChannel.value = passwordRecoveryEmailEnabled.value ? 'email' : 'sms'
  forgotForm.email = EMAIL_RE.test(identity) ? identity.toLowerCase() : ''
  forgotForm.emailCode = ''
  forgotForm.mobile = PHONE_RE.test(identity) ? identity : ''
  forgotForm.smsCode = ''
  forgotForm.password = ''
  forgotForm.confirm = ''
  showForgotPw.value = false
  view.value = 'forgot'
}
function backToMain(targetMode: 'login' | 'register' = 'login') {
  stopWechatSession()
  wechatLoading.value = false
  view.value = 'main'
  mode.value = targetMode
}
function handleSubViewBack() {
  if (view.value === 'policy') {
    view.value = policyReturnView.value
    mode.value = policyReturnMode.value
    if (view.value === 'wechat') void refreshWechatCode()
    return
  }
  backToMain('login')
}

function openPolicy(type: 'service' | 'privacy') {
  policyReturnView.value = view.value
  policyReturnMode.value = mode.value
  if (view.value === 'wechat') {
    stopWechatSession()
    wechatLoading.value = false
  }
  activePolicy.value = type
  view.value = 'policy'
}

async function requestEmailCode(scene: AuthEmailScene) {
  if (scene === 'reset_password' && !passwordRecoveryEmailEnabled.value) return
  const targetForm = scene === 'register' ? form : forgotForm
  const targetErrors = scene === 'register' ? errors : forgotErrors
  const email = targetForm.email.trim().toLowerCase()
  if (!EMAIL_RE.test(email)) {
    targetErrors.email = '请输入有效的邮箱'
    return
  }
  if (emailCountdown[scene] > 0 || emailSending[scene]) return

  if (targetErrors.email) delete targetErrors.email
  if (targetErrors.form) delete targetErrors.form
  emailSending[scene] = true
  try {
    const message = await sendAuthEmailCode(email, scene)
    startEmailCountdown(scene)
    toast.add({
      title: scene === 'register' ? '注册验证码已发送' : '找回验证码已发送',
      description: message,
      color: 'success',
      icon: 'i-lucide-mail-check',
    })
  } catch (error) {
    targetErrors.form = error instanceof Error ? error.message : '邮箱验证码发送失败'
  } finally {
    emailSending[scene] = false
  }
}

async function requestRegistrationSmsCode() {
  if (!smsRegistration.value) return
  const mobile = form.mobile.trim()
  if (!PHONE_RE.test(mobile)) {
    errors.mobile = '请输入有效的手机号'
    return
  }
  if (registrationSmsCountdown.value > 0 || registrationSmsSending.value) return
  delete errors.mobile
  delete errors.form
  registrationSmsSending.value = true
  try {
    const message = await sendAuthSmsCode(mobile, 'register')
    startRegistrationSmsCountdown()
    toast.add({
      title: '注册验证码已发送',
      description: message,
      color: 'success',
      icon: 'i-lucide-message-square-check',
    })
  } catch (error) {
    errors.form = error instanceof Error ? error.message : '短信验证码发送失败'
  } finally {
    registrationSmsSending.value = false
  }
}

async function requestRecoverySmsCode() {
  if (!passwordRecoverySmsEnabled.value) return
  const mobile = forgotForm.mobile.trim()
  if (!PHONE_RE.test(mobile)) {
    forgotErrors.mobile = '请输入有效的手机号'
    return
  }
  if (recoverySmsCountdown.value > 0 || recoverySmsSending.value) return

  if (forgotErrors.mobile) delete forgotErrors.mobile
  if (forgotErrors.form) delete forgotErrors.form
  recoverySmsSending.value = true
  try {
    const message = await sendPasswordRecoverySmsCode(mobile)
    startRecoverySmsCountdown()
    toast.add({
      title: '找回验证码已发送',
      description: message,
      color: 'success',
      icon: 'i-lucide-message-square-check',
    })
  } catch (error) {
    forgotErrors.form = error instanceof Error ? error.message : '短信验证码发送失败'
  } finally {
    recoverySmsSending.value = false
  }
}

async function submitPasswordReset() {
  clearForgotErrors()
  const channelEnabled = recoveryChannel.value === 'email'
    ? passwordRecoveryEmailEnabled.value
    : passwordRecoverySmsEnabled.value
  if (!passwordRecoveryEnabled.value || !channelEnabled) {
    forgotErrors.form = '当前找回密码通道不可用，请联系管理员'
    return
  }
  let ok = true
  const email = forgotForm.email.trim().toLowerCase()
  const mobile = forgotForm.mobile.trim()
  if (recoveryChannel.value === 'email') {
    if (!EMAIL_RE.test(email)) {
      forgotErrors.email = '请输入有效的邮箱'
      ok = false
    }
    if (!/^\d{6}$/.test(forgotForm.emailCode.trim())) {
      forgotErrors.emailCode = '请输入6位邮箱验证码'
      ok = false
    }
  } else {
    if (!PHONE_RE.test(mobile)) {
      forgotErrors.mobile = '请输入有效的手机号'
      ok = false
    }
    if (!/^\d{4}$/.test(forgotForm.smsCode.trim())) {
      forgotErrors.smsCode = '请输入4位短信验证码'
      ok = false
    }
  }
  if (!/^(?![0-9]+$)(?![a-z]+$)(?![A-Z]+$).{6,20}$/.test(forgotForm.password)) {
    forgotErrors.password = '密码须为6-20位，且不能是纯数字或纯字母'
    ok = false
  }
  if (forgotForm.confirm !== forgotForm.password) {
    forgotErrors.confirm = '两次输入的密码不一致'
    ok = false
  }
  if (!ok) return

  forgotLoading.value = true
  try {
    if (recoveryChannel.value === 'email') {
      await resetAuthPassword({
        channel: 'email',
        email,
        email_code: forgotForm.emailCode.trim(),
        password: forgotForm.password,
        password_confirm: forgotForm.confirm,
      })
    } else {
      await resetAuthPassword({
        channel: 'sms',
        mobile,
        sms_code: forgotForm.smsCode.trim(),
        password: forgotForm.password,
        password_confirm: forgotForm.confirm,
      })
    }
    toast.add({
      title: '密码已重置',
      description: '请使用新密码重新登录',
      color: 'success',
      icon: 'i-lucide-circle-check',
    })
    form.email = recoveryChannel.value === 'email' ? email : mobile
    form.password = ''
    backToMain('login')
  } catch (error) {
    forgotErrors.form = error instanceof Error ? error.message : '密码重置失败'
  } finally {
    forgotLoading.value = false
  }
}

// ——— 手机号登录 ———
async function sendCode() {
  if (!PHONE_RE.test(phoneForm.phone.trim())) {
    phoneErrors.phone = '请输入有效的手机号'
    return
  }
  if (phoneErrors.phone) delete phoneErrors.phone
  try {
    await sendLoginSms(phoneForm.phone.trim())
    countdown.value = 60
    countdownTimer = setInterval(() => {
      countdown.value -= 1
      if (countdown.value <= 0) stopCountdown()
    }, 1000)
    toast.add({ title: '验证码已发送', color: 'success', icon: 'i-lucide-message-square-check' })
  } catch (error) {
    phoneErrors.form = error instanceof Error ? error.message : '短信验证码发送失败'
  }
}

async function loginByPhone() {
  clearPhoneErrors()
  let ok = true
  if (!PHONE_RE.test(phoneForm.phone.trim())) {
    phoneErrors.phone = '请输入有效的手机号'
    ok = false
  }
  if (!/^\d{4}$/.test(phoneForm.code.trim())) {
    phoneErrors.code = '请输入 4 位验证码'
    ok = false
  }
  if (!ok) return

  phoneLoading.value = true
  const res = await auth.loginWithPhone(phoneForm.phone.trim(), phoneForm.code.trim())
  phoneLoading.value = false
  if (!res.ok) {
    phoneErrors.form = res.error
    return
  }
  toast.add({
    title: '登录成功',
    description: `欢迎，${auth.currentUser?.nickname}`,
    color: 'success',
    icon: 'i-lucide-circle-check',
  })
  auth.modalOpen = false
}

// ——— 微信扫码 ———
function stopWechatPolling() {
  if (wechatPollTimer) clearInterval(wechatPollTimer)
  wechatPollTimer = undefined
  if (wechatExpiryTimer) clearInterval(wechatExpiryTimer)
  wechatExpiryTimer = undefined
  if (wechatPopup && !wechatPopup.closed) wechatPopup.close()
  wechatPopup = null
}

function cancelWechatAttempt() {
  wechatAttemptId += 1
  wechatRequestController?.abort()
  wechatRequestController = undefined
  if (wechatRequestTimeout) window.clearTimeout(wechatRequestTimeout)
  wechatRequestTimeout = undefined
  stopWechatQrReadiness?.()
  stopWechatQrReadiness = undefined
}

function stopWechatSession() {
  stopWechatPolling()
  cancelWechatAttempt()
}

function startWechatCountdown() {
  if (wechatExpiryTimer) clearInterval(wechatExpiryTimer)
  wechatRemainingSeconds.value = WECHAT_QR_LIFETIME_SECONDS
  wechatExpired.value = false
  wechatExpiryTimer = setInterval(() => {
    wechatRemainingSeconds.value = Math.max(0, wechatRemainingSeconds.value - 1)
    if (wechatRemainingSeconds.value > 0) return
    if (wechatExpiryTimer) clearInterval(wechatExpiryTimer)
    wechatExpiryTimer = undefined
    if (wechatPollTimer) clearInterval(wechatPollTimer)
    wechatPollTimer = undefined
    wechatExpired.value = true
  }, 1000)
}

function getWechatCssHref(): string {
  const css = [
    'html,body{width:200px;height:200px;margin:0;padding:0;overflow:hidden;background:transparent}',
    '.impowerBox{position:relative;width:200px;height:200px;overflow:hidden;line-height:1.4}',
    '.impowerBox .title,.impowerBox .info,.impowerBox .status,.impowerBox .status_icon{display:none}',
    '.impowerBox .qrcode{position:absolute;top:50%;left:50%;width:180px;height:180px;margin:0;border:0;transform:translate(-50%,-50%)}',
    '.impowerBox .qrcode img{display:block;width:180px;height:180px}',
  ].join('')
  return `data:text/css;base64,${window.btoa(css)}`
}

const loadWxLoginScript = createWxLoginScriptLoader({
  getConstructor: () => window.WxLogin,
  findScript: () => {
    const existing = document.querySelector<HTMLScriptElement>('script[data-ecom-design-wx-login]')
    if (!existing) return null
    if (!existing.dataset.ecomDesignWxLoginStatus) {
      const legacyReadyState = (existing as HTMLScriptElement & { readyState?: string }).readyState
      const resourceLoaded = typeof performance !== 'undefined'
        && performance.getEntriesByName(existing.src, 'resource').length > 0
      if (legacyReadyState === 'loaded' || legacyReadyState === 'complete' || resourceLoaded) {
        existing.dataset.ecomDesignWxLoginStatus = 'loaded'
      }
    }
    return existing as unknown as WxLoginScriptLike
  },
  createScript: () => {
    const script = document.createElement('script')
    script.src = 'https://res.wx.qq.com/connect/zh_CN/htmledition/js/wxLogin.js'
    script.async = true
    script.dataset.ecomDesignWxLogin = '1'
    return script as unknown as WxLoginScriptLike
  },
  appendScript: (script) => document.head.appendChild(script as unknown as HTMLScriptElement),
  schedule: (callback, delayMs) => window.setTimeout(callback, delayMs),
  cancelSchedule: (handle) => window.clearTimeout(handle as number),
  timeoutMs: WECHAT_SDK_TIMEOUT_MS,
})

function parseWechatAuthUrl(url: string) {
  const parsed = new URL(url)
  return {
    appid: parsed.searchParams.get('appid') || '',
    redirectUri: parsed.searchParams.get('redirect_uri') || '',
    scope: parsed.searchParams.get('scope') || 'snsapi_login',
    state: parsed.searchParams.get('state') || '',
  }
}

function revealWechatQrWhenReady(mount: HTMLElement, attemptId: number) {
  stopWechatQrReadiness?.()
  stopWechatQrReadiness = observeWechatQrReadiness({
    findFrame: () => mount.querySelector('iframe') as unknown as WechatQrFrameLike | null,
    observeMutations: (callback) => {
      const observer = new MutationObserver(callback)
      observer.observe(mount, { childList: true, subtree: true })
      return () => observer.disconnect()
    },
    schedule: (callback, delayMs) => window.setTimeout(callback, delayMs),
    cancelSchedule: (handle) => window.clearTimeout(handle as number),
    isCurrent: () => attemptId === wechatAttemptId,
    onReady: () => {
      wechatQrReady.value = true
    },
    onTimeout: () => {
      wechatRenderError.value = true
      wechatQrReady.value = true
      wechatError.value = '微信二维码生成超时，请刷新重试或使用备用入口'
      stopWechatPolling()
    },
    iframeInsertTimeoutMs: WECHAT_IFRAME_INSERT_TIMEOUT_MS,
    frameLoadTimeoutMs: WECHAT_IFRAME_LOAD_TIMEOUT_MS,
    revealDelayMs: 180,
  })
}

async function renderWechatQr(attemptId: number): Promise<boolean> {
  await nextTick()
  const mount = wechatMount.value
  if (attemptId !== wechatAttemptId || !mount || !wechatScanUrl.value) return false
  mount.innerHTML = ''
  wechatQrReady.value = false
  wechatRenderError.value = false
  wechatQrDataUrl.value = ''
  try {
    if (wechatProvider.value === 'oa') {
      wechatQrDataUrl.value = await QRCode.toDataURL(wechatScanUrl.value, {
        width: 200,
        margin: 0,
        errorCorrectionLevel: 'M',
      })
      if (attemptId !== wechatAttemptId) return false
      wechatQrReady.value = true
      return true
    }
    const { appid, redirectUri, scope, state } = parseWechatAuthUrl(wechatScanUrl.value)
    if (!appid || !redirectUri) throw new Error('微信登录地址参数不完整')
    await loadWxLoginScript()
    if (attemptId !== wechatAttemptId) return false
    if (!window.WxLogin) throw new Error('微信二维码组件不可用')
    new window.WxLogin({
      self_redirect: false,
      id: WECHAT_QR_MOUNT_ID,
      appid,
      scope,
      redirect_uri: encodeURIComponent(redirectUri),
      state,
      style: 'black',
      href: encodeURIComponent(getWechatCssHref()),
    })
    if (attemptId !== wechatAttemptId) return false
    revealWechatQrWhenReady(mount, attemptId)
    return true
  } catch (error) {
    if (attemptId !== wechatAttemptId) return false
    wechatRenderError.value = true
    wechatQrReady.value = true
    wechatError.value = error instanceof Error ? error.message : '微信二维码组件加载失败'
    return false
  }
}

async function refreshWechatCode() {
  stopWechatSession()
  const attemptId = wechatAttemptId
  const requestController = new AbortController()
  wechatRequestController = requestController
  wechatRequestTimeout = window.setTimeout(() => requestController.abort(), WECHAT_SCAN_REQUEST_TIMEOUT_MS)
  wechatLoading.value = true
  wechatError.value = ''
  wechatScanUrl.value = ''
  wechatState.value = ''
  wechatQrDataUrl.value = ''
  wechatQrReady.value = false
  wechatRenderError.value = false
  wechatExpired.value = false
  wechatRemainingSeconds.value = 0
  try {
    // 首次打开时同时加载扫码地址与微信 SDK，避免两段网络请求串行叠加等待。
    // 先捕获 SDK 异常，确保扫码地址失败时后台预热不会产生未处理的 Promise rejection。
    const sdkErrorPromise = loadWxLoginScript().then(
      () => null,
      (error: unknown) => error,
    )
    const scanSession = await loadWechatScanUrl(requestController.signal)
    if (attemptId !== wechatAttemptId) return
    if (wechatRequestTimeout) window.clearTimeout(wechatRequestTimeout)
    wechatRequestTimeout = undefined
    wechatRequestController = undefined
    wechatScanUrl.value = scanSession.url
    wechatProvider.value = scanSession.provider
    wechatState.value = scanSession.state
    if (scanSession.provider === 'open') {
      const sdkError = await sdkErrorPromise
      if (sdkError) throw sdkError
    }
    if (attemptId !== wechatAttemptId) return
    const rendered = await renderWechatQr(attemptId)
    if (!rendered || attemptId !== wechatAttemptId) return
    startWechatCountdown()
    wechatPollTimer = setInterval(checkWechatCallback, 1000)
  } catch (error) {
    if (attemptId !== wechatAttemptId) return
    wechatError.value = error instanceof DOMException && error.name === 'AbortError'
      ? '微信扫码地址获取超时，请刷新重试'
      : error instanceof Error ? error.message : '微信扫码地址获取失败'
  } finally {
    if (attemptId === wechatAttemptId) {
      if (wechatRequestTimeout) window.clearTimeout(wechatRequestTimeout)
      wechatRequestTimeout = undefined
      wechatRequestController = undefined
      wechatLoading.value = false
    }
  }
}

function openWechatPopup() {
  if (!wechatScanUrl.value) return
  wechatPopup = window.open(wechatScanUrl.value, 'ecom-design-wechat-login', 'popup,width=520,height=650')
  if (wechatPopup) {
    try {
      wechatPopup.opener = null
    } catch {
      // Some browsers expose a non-writable opener; URL validation still applies.
    }
  }
  if (!wechatPopup) wechatError.value = '浏览器阻止了登录窗口，请允许本站打开弹窗后重试'
}

function callbackSearchParams(): URLSearchParams | null {
  const qrFrame = wechatMount.value?.querySelector<HTMLIFrameElement>('iframe')
  for (const target of [qrFrame?.contentWindow, wechatPopup]) {
    if (!target) continue
    try {
      const location = target.location
      if (location.origin !== window.location.origin) continue
      const params = queryRouteSearchParams(location.search)
      if (params.has('code')) return params
    } catch {
      // 微信授权页跨域期间不可读取；跳回本站后会自动变为可读。
    }
  }
  return null
}

async function completeWechatCallback(code: string, state: string): Promise<boolean> {
  if (wechatLoading.value || wechatCallbackInFlight) return false
  wechatCallbackInFlight = true
  stopWechatSession()
  wechatLoading.value = true
  const res = await auth.loginWithWechat(code, state)
  wechatLoading.value = false
  wechatCallbackInFlight = false
  if (!res.ok) {
    wechatError.value = res.error
    return false
  }
  toast.add({
    title: '登录成功',
    description: `欢迎，${auth.currentUser?.nickname}`,
    color: 'success',
    icon: 'i-lucide-circle-check',
  })
  auth.modalOpen = false
  return true
}

async function checkWechatCallback() {
  const params = callbackSearchParams()
  if (params) {
    const code = params.get('code') || ''
    const state = params.get('state') || ''
    if (code && state) {
      await completeWechatCallback(code, state)
      return
    }
  }
  if (!wechatState.value || wechatStatusRequestInFlight || wechatCallbackInFlight) return
  const attemptId = wechatAttemptId
  const state = wechatState.value
  wechatStatusRequestInFlight = true
  try {
    const status = await loadWechatScanStatus(state)
    if (attemptId !== wechatAttemptId || state !== wechatState.value) return
    if (status.status === 'ready' && status.code) {
      await completeWechatCallback(status.code, status.state)
    } else if (status.status === 'completed') {
      stopWechatSession()
    }
  } catch (error) {
    if (attemptId === wechatAttemptId && !wechatExpired.value) {
      wechatError.value = error instanceof Error ? error.message : '微信扫码状态获取失败'
    }
  } finally {
    wechatStatusRequestInFlight = false
  }
}

async function checkWechatPageCallback() {
  // iframe / 备用弹窗由父窗口轮询接管，避免同一个一次性 code 被两个页面同时消费。
  if (window.self !== window.top || window.name === WECHAT_QR_MOUNT_ID) return
  const params = queryRouteSearchParams(window.location.search)
  if (params.get('wechat_callback') !== '1') return
  const code = params.get('code') || ''
  const state = params.get('state') || ''
  if (!code || !state) return

  auth.modalOpen = true
  view.value = 'wechat'
  const ok = await completeWechatCallback(code, state)
  await router.replace('/')
  if (!ok) {
    view.value = 'main'
    toast.add({ title: wechatError.value || '微信扫码登录失败，请重新扫码', color: 'error', icon: 'i-lucide-circle-alert' })
  }
}

onMounted(() => void checkWechatPageCallback())
</script>

<template>
  <UModal
    v-model:open="auth.modalOpen"
    title="登录 / 注册"
    :description="authDescription"
    :dismissible="false"
    :ui="{ content: 'max-h-[calc(100dvh-2rem)] overflow-x-hidden overflow-y-auto sm:max-w-3xl' }"
  >
    <template #content>
      <div ref="contentRoot" class="relative grid sm:grid-cols-2">
        <UButton
          icon="i-lucide-x"
          color="neutral"
          variant="ghost"
          size="sm"
          aria-label="关闭"
          class="absolute right-2 top-2 z-10"
          @click="auth.modalOpen = false"
        />

        <!-- 左：品牌面板（移动端隐藏） -->
        <div class="relative hidden flex-col justify-between bg-neutral-900 p-7 text-white sm:flex">
          <div>
            <div class="flex items-center gap-2">
              <span class="flex size-9 items-center justify-center rounded-lg bg-white/15">
                <UIcon name="i-lucide-shapes" class="size-5" />
              </span>
              <span class="font-semibold">AI 电商设计</span>
            </div>
            <h2 ref="brandTitle" class="mt-10 text-2xl font-semibold leading-snug tracking-tight">
              从一张商品图，<br />到整套电商物料
            </h2>
          </div>
          <ul ref="brandList" class="space-y-3 text-sm text-white/85">
            <li v-for="h in highlights" :key="h" class="flex items-center gap-2">
              <UIcon name="i-lucide-check" class="size-4 shrink-0" />
              {{ h }}
            </li>
          </ul>
        </div>

        <!-- 右：表单（多态切换） -->
        <div ref="viewsWrap" class="p-6 sm:p-7">
          <Transition
            name="auth-fade"
            mode="out-in"
            @before-leave="onViewBeforeLeave"
            @enter="onViewEnter"
          >
            <div :key="view">
              <!-- 子流程返回 -->
              <button
                v-if="view !== 'main' && view !== 'wechat'"
                type="button"
                class="mb-3 inline-flex items-center gap-1 rounded text-sm text-muted transition-colors hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
                @click="handleSubViewBack"
              >
                <UIcon name="i-lucide-arrow-left" class="size-4" />
                {{ view === 'policy' ? policyBackLabel : '返回登录' }}
              </button>

              <h3 v-if="view !== 'wechat'" class="text-xl font-semibold tracking-tight text-highlighted">
                {{ panelTitle }}
              </h3>
              <p v-if="view !== 'wechat'" class="mt-1 text-sm text-muted">{{ panelSubtitle }}</p>

              <!-- ============ 主面板：登录 / 注册 ============ -->
              <template v-if="view === 'main'">
                <div
                  class="mt-5 inline-flex w-full rounded-lg border border-default p-1"
                  role="radiogroup"
                  aria-label="登录或注册"
                  @keydown="onSegKeydown"
                >
                  <button
                    ref="loginTab"
                    type="button"
                    role="radio"
                    :aria-checked="mode === 'login'"
                    :tabindex="mode === 'login' ? 0 : -1"
                    class="flex-1 rounded-md px-3 py-1.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                    :class="
                      mode === 'login'
                        ? 'bg-primary text-inverted'
                        : 'text-muted hover:text-default'
                    "
                    @click="mode = 'login'"
                  >
                    登录
                  </button>
                  <button
                    v-if="registerEnabled"
                    ref="registerTab"
                    type="button"
                    role="radio"
                    :aria-checked="mode === 'register'"
                    :tabindex="mode === 'register' ? 0 : -1"
                    class="flex-1 rounded-md px-3 py-1.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                    :class="
                      mode === 'register'
                        ? 'bg-primary text-inverted'
                        : 'text-muted hover:text-default'
                    "
                    @click="mode = 'register'"
                  >
                    注册
                  </button>
                </div>

                <form class="mt-4 space-y-3.5" @submit.prevent="submit">
                  <UFormField v-if="mode === 'register'" label="昵称" :error="errors.nickname">
                    <UInput
                      v-model="form.nickname"
                      placeholder="给自己起个名字"
                      icon="i-lucide-user"
                      class="w-full"
                    />
                  </UFormField>
                  <UFormField
                    v-if="mode === 'login'"
                    :label="emailAuthEnabled ? '用户名 / 手机号 / 邮箱' : '用户名 / 手机号'"
                    :error="errors.email"
                  >
                    <UInput
                      v-model="form.email"
                      type="text"
                      :placeholder="emailAuthEnabled ? '请输入用户名、手机号或邮箱' : '请输入用户名或手机号'"
                      icon="i-lucide-user-round"
                      autocomplete="username"
                      class="w-full"
                    />
                  </UFormField>
                  <UFormField v-if="mode === 'register' && registerMode === 'direct'" label="登录账号" :error="errors.account">
                    <UInput
                      v-model="form.account"
                      placeholder="4-32位，以字母开头"
                      icon="i-lucide-at-sign"
                      autocomplete="username"
                      class="w-full"
                    />
                  </UFormField>
                  <UFormField v-if="mode === 'register' && emailRegistration" label="邮箱" :error="errors.email">
                    <UInput v-model="form.email" type="email" placeholder="you@example.com" icon="i-lucide-mail" autocomplete="email" class="w-full" />
                  </UFormField>
                  <UFormField v-if="mode === 'register' && emailRegistration" label="邮箱验证码" :error="errors.emailCode">
                    <div class="flex items-stretch gap-2">
                      <UInput
                        v-model="form.emailCode"
                        inputmode="numeric"
                        maxlength="6"
                        autocomplete="one-time-code"
                        placeholder="6 位验证码"
                        icon="i-lucide-mail-check"
                        class="min-w-0 flex-1"
                      />
                      <UButton
                        type="button"
                        color="neutral"
                        variant="outline"
                        class="shrink-0"
                        :loading="emailSending.register"
                        :disabled="emailCountdown.register > 0 || !emailDeliveryReady"
                        @click="requestEmailCode('register')"
                      >
                        {{ emailCountdown.register > 0 ? `${emailCountdown.register}s 后重发` : '获取验证码' }}
                      </UButton>
                    </div>
                  </UFormField>
                  <UAlert
                    v-if="mode === 'register' && emailRegistration && !emailDeliveryReady"
                    color="warning"
                    variant="soft"
                    title="邮箱服务尚未配置"
                    description="请管理员先在系统设置 / 消息管理 / 邮箱配置中启用 SMTP，配置完成后才能发送验证码并注册。"
                    icon="i-lucide-mail-warning"
                  />
                  <UFormField v-if="mode === 'register' && smsRegistration" label="手机号" :error="errors.mobile">
                    <UInput v-model="form.mobile" type="tel" inputmode="numeric" maxlength="11" placeholder="请输入11位手机号" icon="i-lucide-smartphone" autocomplete="tel" class="w-full" />
                  </UFormField>
                  <UFormField v-if="mode === 'register' && smsRegistration" label="短信验证码" :error="errors.smsCode">
                    <div class="flex items-stretch gap-2">
                      <UInput v-model="form.smsCode" inputmode="numeric" maxlength="4" autocomplete="one-time-code" placeholder="4 位验证码" icon="i-lucide-message-square-code" class="min-w-0 flex-1" />
                      <UButton
                        type="button"
                        color="neutral"
                        variant="outline"
                        class="shrink-0"
                        :loading="registrationSmsSending"
                        :disabled="registrationSmsCountdown > 0"
                        @click="requestRegistrationSmsCode"
                      >
                        {{ registrationSmsCountdown > 0 ? `${registrationSmsCountdown}s 后重发` : '获取验证码' }}
                      </UButton>
                    </div>
                  </UFormField>
                  <UFormField label="密码" :error="errors.password">
                    <UInput
                      v-model="form.password"
                      :type="showPw ? 'text' : 'password'"
                      placeholder="至少 6 位"
                      icon="i-lucide-lock"
                      class="w-full"
                    >
                      <template #trailing>
                        <button
                          type="button"
                          class="rounded text-dimmed transition-colors hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                          :aria-label="showPw ? '隐藏密码' : '显示密码'"
                          @click="showPw = !showPw"
                        >
                          <UIcon
                            :name="showPw ? 'i-lucide-eye-off' : 'i-lucide-eye'"
                            class="size-4"
                          />
                        </button>
                      </template>
                    </UInput>
                  </UFormField>
                  <div v-if="mode === 'login' && passwordRecoveryEnabled" class="-mt-1 flex justify-end">
                    <button
                      type="button"
                      class="rounded text-xs font-medium text-primary transition-colors hover:text-primary/80 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
                      @click="openForgot"
                    >
                      忘记密码？
                    </button>
                  </div>
                  <UFormField v-if="mode === 'register'" label="确认密码" :error="errors.confirm">
                    <UInput
                      v-model="form.confirm"
                      type="password"
                      placeholder="再次输入密码"
                      icon="i-lucide-lock"
                      class="w-full"
                    />
                  </UFormField>
                  <UFormField v-if="currentCaptchaEnabled" label="图文验证码" :error="errors.captcha">
                    <div class="flex items-stretch gap-2">
                      <UInput v-model="captchaCode" maxlength="4" autocomplete="off" placeholder="请输入验证码" class="min-w-0 flex-1" />
                      <button type="button" class="h-10 w-32 overflow-hidden rounded-md border border-default bg-white" aria-label="刷新图文验证码" @click="refreshCaptcha">
                        <img v-if="captchaImage" :src="captchaImage" alt="图文验证码" class="h-full w-full object-cover" />
                        <span v-else class="text-xs text-muted">{{ captchaLoading ? '加载中' : '点击刷新' }}</span>
                      </button>
                    </div>
                  </UFormField>

                  <label v-if="mode === 'register' && agreementRequired" class="flex items-start gap-2 text-xs leading-5 text-muted">
                    <input v-model="agreementAccepted" type="checkbox" class="mt-1 size-3.5 accent-primary" />
                    <span>我已阅读并同意下方《用户协议》和《隐私政策》</span>
                  </label>

                  <UAlert
                    v-if="errors.form"
                    color="error"
                    variant="soft"
                    :title="errors.form"
                    icon="i-lucide-circle-alert"
                  />

                  <UButton
                    type="submit"
                    block
                    size="lg"
                    color="primary"
                    :loading="loading"
                    :disabled="mode === 'register' && emailRegistration && !emailDeliveryReady"
                  >
                    {{ mode === 'login' ? '登录' : '注册' }}
                  </UButton>
                </form>

                <template v-if="alternativeLoginCount > 0">
                  <USeparator label="或" class="my-4" />
                  <div
                    class="grid gap-2"
                    :class="alternativeLoginCount === 1 ? 'mx-auto w-full max-w-40 grid-cols-1' : 'grid-cols-2'"
                  >
                    <UButton
                      v-if="wechatEnabled"
                      color="neutral"
                      variant="outline"
                      block
                      @click="openWechat"
                    >
                      <span class="inline-flex items-center gap-2">
                        <Icon :icon="wechatIcon" class="size-4.5 shrink-0 text-[#07C160]" aria-hidden="true" />
                        <span>微信扫码</span>
                      </span>
                    </UButton>
                    <UButton
                      v-if="phoneLoginEnabled"
                      color="neutral"
                      variant="outline"
                      block
                      icon="i-lucide-smartphone"
                      @click="openPhone"
                      >手机号登录</UButton
                    >
                  </div>
                </template>

                <p class="mt-4 text-center text-xs text-muted">登录信息仅保存在本设备</p>
              </template>

              <!-- ============ 手机号登录 ============ -->
              <template v-else-if="view === 'phone'">
                <form class="mt-5 space-y-3.5" @submit.prevent="loginByPhone">
                  <UFormField label="手机号" :error="phoneErrors.phone">
                    <UInput
                      v-model="phoneForm.phone"
                      type="tel"
                      inputmode="numeric"
                      maxlength="11"
                      placeholder="请输入手机号"
                      icon="i-lucide-smartphone"
                      autofocus
                      class="w-full"
                    />
                  </UFormField>
                  <UFormField label="验证码" :error="phoneErrors.code">
                    <div class="flex items-stretch gap-2">
                      <UInput
                        v-model="phoneForm.code"
                        inputmode="numeric"
                        maxlength="4"
                        placeholder="4 位验证码"
                        icon="i-lucide-shield-check"
                        class="flex-1"
                      />
                      <UButton
                        type="button"
                        color="neutral"
                        variant="outline"
                        :disabled="countdown > 0"
                        class="shrink-0"
                        @click="sendCode"
                      >
                        {{ countdown > 0 ? `${countdown}s 后重发` : '获取验证码' }}
                      </UButton>
                    </div>
                  </UFormField>

                  <UAlert
                    v-if="phoneErrors.form"
                    color="error"
                    variant="soft"
                    :title="phoneErrors.form"
                    icon="i-lucide-circle-alert"
                  />

                  <UButton type="submit" block size="lg" color="primary" :loading="phoneLoading">
                    登录
                  </UButton>
                </form>
                <p class="mt-4 text-center text-xs text-muted">验证码由本站后台短信通道发送，5分钟内有效</p>
              </template>

              <!-- ============ 找回密码 ============ -->
              <template v-else-if="view === 'forgot'">
                <div
                  v-if="passwordRecoveryEmailEnabled && passwordRecoverySmsEnabled"
                  class="mt-5 grid grid-cols-2 gap-1 rounded-xl bg-muted p-1"
                  role="tablist"
                  aria-label="选择找回方式"
                >
                  <button
                    type="button"
                    role="tab"
                    :aria-selected="recoveryChannel === 'email'"
                    class="rounded-lg px-3 py-2 text-sm font-medium transition-colors"
                    :class="recoveryChannel === 'email' ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
                    @click="recoveryChannel = 'email'"
                  >
                    <UIcon name="i-lucide-mail" class="mr-1 inline size-4 align-text-bottom" />
                    邮箱找回
                  </button>
                  <button
                    type="button"
                    role="tab"
                    :aria-selected="recoveryChannel === 'sms'"
                    class="rounded-lg px-3 py-2 text-sm font-medium transition-colors"
                    :class="recoveryChannel === 'sms' ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
                    @click="recoveryChannel = 'sms'"
                  >
                    <UIcon name="i-lucide-smartphone" class="mr-1 inline size-4 align-text-bottom" />
                    短信找回
                  </button>
                </div>

                <form :class="passwordRecoveryEmailEnabled && passwordRecoverySmsEnabled ? 'mt-4' : 'mt-5'" class="space-y-3.5" @submit.prevent="submitPasswordReset">
                  <template v-if="recoveryChannel === 'email'">
                    <UFormField label="注册邮箱" :error="forgotErrors.email">
                      <UInput
                        v-model="forgotForm.email"
                        type="email"
                        placeholder="you@example.com"
                        icon="i-lucide-mail"
                        autocomplete="email"
                        autofocus
                        class="w-full"
                      />
                    </UFormField>
                    <UFormField label="邮箱验证码" :error="forgotErrors.emailCode">
                      <div class="flex items-stretch gap-2">
                        <UInput
                          v-model="forgotForm.emailCode"
                          inputmode="numeric"
                          maxlength="6"
                          autocomplete="one-time-code"
                          placeholder="6 位验证码"
                          icon="i-lucide-mail-check"
                          class="min-w-0 flex-1"
                        />
                        <UButton
                          type="button"
                          color="neutral"
                          variant="outline"
                          class="shrink-0"
                          :loading="emailSending.reset_password"
                          :disabled="emailCountdown.reset_password > 0"
                          @click="requestEmailCode('reset_password')"
                        >
                          {{ emailCountdown.reset_password > 0 ? `${emailCountdown.reset_password}s 后重发` : '获取验证码' }}
                        </UButton>
                      </div>
                    </UFormField>
                  </template>

                  <template v-else>
                    <UFormField label="绑定手机号" :error="forgotErrors.mobile">
                      <UInput
                        v-model="forgotForm.mobile"
                        type="tel"
                        inputmode="numeric"
                        maxlength="11"
                        placeholder="请输入11位手机号"
                        icon="i-lucide-smartphone"
                        autocomplete="tel"
                        autofocus
                        class="w-full"
                      />
                    </UFormField>
                    <UFormField label="短信验证码" :error="forgotErrors.smsCode">
                      <div class="flex items-stretch gap-2">
                        <UInput
                          v-model="forgotForm.smsCode"
                          inputmode="numeric"
                          maxlength="4"
                          autocomplete="one-time-code"
                          placeholder="4 位验证码"
                          icon="i-lucide-message-square-code"
                          class="min-w-0 flex-1"
                        />
                        <UButton
                          type="button"
                          color="neutral"
                          variant="outline"
                          class="shrink-0"
                          :loading="recoverySmsSending"
                          :disabled="recoverySmsCountdown > 0"
                          @click="requestRecoverySmsCode"
                        >
                          {{ recoverySmsCountdown > 0 ? `${recoverySmsCountdown}s 后重发` : '获取验证码' }}
                        </UButton>
                      </div>
                    </UFormField>
                  </template>

                  <UFormField label="新密码" :error="forgotErrors.password">
                    <UInput
                      v-model="forgotForm.password"
                      :type="showForgotPw ? 'text' : 'password'"
                      placeholder="6-20 位，不能为纯数字或纯字母"
                      icon="i-lucide-lock-keyhole"
                      autocomplete="new-password"
                      class="w-full"
                    >
                      <template #trailing>
                        <button
                          type="button"
                          class="rounded text-dimmed transition-colors hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                          :aria-label="showForgotPw ? '隐藏密码' : '显示密码'"
                          @click="showForgotPw = !showForgotPw"
                        >
                          <UIcon :name="showForgotPw ? 'i-lucide-eye-off' : 'i-lucide-eye'" class="size-4" />
                        </button>
                      </template>
                    </UInput>
                  </UFormField>
                  <UFormField label="确认新密码" :error="forgotErrors.confirm">
                    <UInput
                      v-model="forgotForm.confirm"
                      type="password"
                      placeholder="再次输入新密码"
                      icon="i-lucide-lock"
                      autocomplete="new-password"
                      class="w-full"
                    />
                  </UFormField>

                  <UAlert
                    v-if="forgotErrors.form"
                    color="error"
                    variant="soft"
                    :title="forgotErrors.form"
                    icon="i-lucide-circle-alert"
                  />

                  <UButton type="submit" block size="lg" color="primary" :loading="forgotLoading">
                    重置密码
                  </UButton>
                </form>
                <p class="mt-4 text-center text-xs text-muted">
                  {{ recoveryChannel === 'email' ? '邮箱' : '短信' }}验证码5分钟内有效，重置后旧登录会话将失效
                </p>
              </template>

              <!-- ============ 微信扫码 ============ -->
              <template v-else-if="view === 'wechat'">
                <div class="flex flex-col">
                  <button
                    type="button"
                    data-wechat-back
                    class="mb-2 inline-flex w-fit items-center gap-1 rounded px-1 py-0.5 text-xs text-muted transition-colors hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
                    @click="handleSubViewBack"
                  >
                    <UIcon name="i-lucide-arrow-left" class="size-3.5" />
                    返回其他登录方式
                  </button>

                  <div class="flex min-h-[300px] items-center justify-center overflow-hidden py-2 text-center">
                    <div class="flex w-[254px] flex-col items-center justify-center gap-2.5">
                      <div
                        data-wechat-qr-frame
                        :class="['wechat-qr-frame relative overflow-hidden rounded-2xl border border-default bg-white p-3 shadow-md', { ready: wechatQrReady }]"
                        :aria-busy="!wechatQrReady && !wechatRenderError"
                        aria-label="微信登录二维码"
                      >
                        <div
                          :id="WECHAT_QR_MOUNT_ID"
                          ref="wechatMount"
                          class="flex size-[200px] items-center justify-center overflow-hidden rounded-lg bg-muted"
                        >
                          <img
                            v-if="wechatProvider === 'oa' && wechatQrDataUrl"
                            :src="wechatQrDataUrl"
                            width="200"
                            height="200"
                            alt="微信公众号登录二维码"
                            class="block size-[200px]"
                          >
                        </div>
                        <div v-if="wechatExpired" class="absolute inset-3 flex flex-col items-center justify-center gap-2 rounded-lg bg-white/95 text-center text-sm text-default backdrop-blur-sm">
                          <UIcon name="i-lucide-clock-3" class="size-6 text-warning" />
                          <span class="font-medium">二维码已过期</span>
                          <UButton size="xs" color="warning" variant="soft" icon="i-lucide-refresh-cw" @click="refreshWechatCode">重新生成</UButton>
                        </div>
                        <div v-else-if="wechatRenderError" class="absolute inset-3 flex flex-col items-center justify-center gap-2 rounded-lg bg-white text-center text-xs text-muted" role="alert">
                          <UIcon name="i-lucide-triangle-alert" class="size-6 text-warning" />
                          <span>二维码组件加载失败</span>
                        </div>
                        <div v-else-if="!wechatQrReady" class="absolute inset-3 flex flex-col items-center justify-center gap-2 rounded-lg bg-muted text-xs font-medium text-green-600" role="status" aria-live="polite" aria-atomic="true">
                          <Icon :icon="wechatIcon" class="size-7" aria-hidden="true" />
                          <span>二维码生成中</span>
                        </div>
                      </div>

                      <UButton
                        size="xs"
                        color="neutral"
                        variant="soft"
                        icon="i-lucide-refresh-cw"
                        :loading="wechatLoading"
                        @click="refreshWechatCode"
                      >
                        刷新二维码
                      </UButton>
                      <UButton
                        v-if="wechatRenderError"
                        size="sm"
                        color="primary"
                        variant="link"
                        icon="i-lucide-external-link"
                        :disabled="!wechatScanUrl"
                        @click="openWechatPopup"
                      >
                        打开微信登录页面
                      </UButton>
                      <p class="text-xs text-muted" :class="wechatExpired ? 'text-warning' : ''" aria-live="polite">{{ wechatHint }}</p>
                    </div>
                  </div>
                  <UAlert v-if="wechatError && !wechatRenderError" class="mt-2 w-full text-left" color="error" variant="soft" :title="wechatError" icon="i-lucide-circle-alert" />
                </div>
              </template>
              <template v-else-if="view === 'policy'">
                <div class="mt-5">
                  <div class="policy-content max-h-80 overflow-y-auto rounded-lg border border-default bg-muted/30 p-4 text-sm leading-7 text-default" v-html="activePolicyHtml" />
                  <UButton class="mt-4" block color="neutral" variant="outline" @click="handleSubViewBack">{{ policyBackLabel }}</UButton>
                </div>
              </template>
              <div v-if="view !== 'policy'" class="sticky bottom-0 mt-4 border-t border-default bg-default/95 pt-3 text-center text-xs text-muted backdrop-blur">
                登录或注册即表示你已阅读
                <button type="button" class="font-medium text-primary hover:underline" @click="openPolicy('service')">《{{ agreements.service.title }}》</button>
                和
                <button type="button" class="font-medium text-primary hover:underline" @click="openPolicy('privacy')">《{{ agreements.privacy.title }}》</button>
              </div>
            </div>
          </Transition>
        </div>
      </div>
    </template>
  </UModal>
</template>

<style scoped>
.auth-fade-enter-active,
.auth-fade-leave-active {
  transition:
    opacity 0.18s ease,
    transform 0.18s ease;
}
.auth-fade-enter-from {
  opacity: 0;
  transform: translateY(6px);
}
.auth-fade-leave-to {
  opacity: 0;
  transform: translateY(-6px);
}
.policy-content :deep(p),
.policy-content :deep(ul),
.policy-content :deep(ol) {
  margin: 0 0 0.75rem;
}
.policy-content :deep(a) {
  color: var(--ui-primary);
  text-decoration: underline;
}

/* WxLogin 会在 mount 内注入默认 300×400 的外层 iframe；必须在父页收敛尺寸，
   iframe 内的 wechat-login.css 只能处理微信页自身的重复文案和滚动。 */
.wechat-qr-frame :deep(iframe) {
  width: 200px;
  height: 200px;
  border: 0;
  opacity: 0;
  transition: opacity 0.18s ease;
}

.wechat-qr-frame.ready :deep(iframe) {
  opacity: 1;
}
</style>
