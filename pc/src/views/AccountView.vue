<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import QRCode from 'qrcode'
import { useToast } from '@nuxt/ui/composables'
import PageHeader from '@/components/ui/PageHeader.vue'
import {
  loadAccountOverview,
  createOnlinePackageOrder,
  loadOnlinePayStatus,
  loadOnlinePayWays,
  purchasePackageWithBalance,
  redeemPackageCard,
  resolveContentImage,
  sendProfileEmailCode,
  startOnlinePrepay,
  uploadUserAvatar,
} from '@/services/ecomDesign'
import type { OnlinePackageOrder, OnlinePayWay } from '@/services/ecomDesign'
import { useAuthStore } from '@/stores/auth'
import type { AccountOverview, Plan } from '@/types'
import type { UiColor } from '@/utils/display'
import { gsap, ScrollTrigger, prefersReducedMotion } from '@/lib/motion'
import { createOnlinePaymentCoordinator, recoverFailedProviderSelection } from '@/lib/onlinePaymentCoordinator'
import type { OnlinePayWayId } from '@/lib/onlinePaymentCoordinator'

const toast = useToast()
const auth = useAuthStore()

const profile = reactive({ name: '未登录', account: '', email: '登录后可查看账户资料', avatar: '' })
watch(
  () => auth.currentUser,
  (user) => {
    if (!user) {
      profile.name = '未登录'
      profile.account = ''
      profile.email = '登录后可查看账户资料'
      profile.avatar = ''
      return
    }
    profile.name = user.nickname || user.account || user.email || '用户'
    profile.account = user.account || ''
    profile.email = user.email || ''
    profile.avatar = user.avatar || ''
  },
  { immediate: true, deep: true },
)

const accountOverview = ref<AccountOverview | null>(null)
const accountLoading = ref(false)
const accountError = ref('')
const plans = computed(() => accountOverview.value?.plans || [])
const creditPlans = computed(() => accountOverview.value?.creditPlans || [])
const hasPackageOffers = computed(() => plans.value.length > 0)
const hasCreditOffers = computed(() => creditPlans.value.length > 0)
const hasAvailableOffers = computed(() => hasPackageOffers.value || hasCreditOffers.value)
const offerType = ref<'package' | 'credit'>('package')
const displayedPlans = computed(() => offerType.value === 'credit' ? creditPlans.value : plans.value)
const offerSectionTitle = computed(() => {
  if (hasPackageOffers.value && hasCreditOffers.value) return '套餐与积分方案'
  return hasCreditOffers.value ? '积分方案' : '套餐方案'
})
const offerSectionDescription = computed(() => hasPackageOffers.value
  ? '套餐额度优先使用，额度不足时自动从积分余额结算'
  : '按需购买积分，到账后可直接用于创作',
)

watch(
  [hasPackageOffers, hasCreditOffers],
  ([hasPackages, hasCredits]) => {
    if (!hasPackages && hasCredits) offerType.value = 'credit'
    if (hasPackages && !hasCredits) offerType.value = 'package'
  },
  { immediate: true },
)
const currentPlan = computed(() => accountOverview.value?.currentPlan || null)
const currentPlanCode = computed(() => currentPlan.value?.code || '')
const hasActivePlan = computed(() => accountOverview.value?.assignmentStatus === 'active' && Boolean(currentPlan.value))
const showUsageSection = computed(() => accountLoading.value || hasActivePlan.value)
const invoices = computed(() => accountOverview.value?.invoices || [])
const enabledPayWays = computed(() => accountOverview.value?.enabledPayWays || [])
const balancePayEnabled = computed(() => enabledPayWays.value.includes(1))
const wechatPayEnabled = computed(() => enabledPayWays.value.includes(2))
const alipayEnabled = computed(() => enabledPayWays.value.includes(3))
const enabledPayWayCount = computed(() => enabledPayWays.value.filter((payWay) => [1, 2, 3].includes(payWay)).length)

async function loadOverview(showToast = true) {
  if (!auth.isLoggedIn) {
    accountOverview.value = null
    accountError.value = '请先登录后查看真实套餐、积分、用量与账单'
    return
  }
  accountLoading.value = true
  accountError.value = ''
  try {
    accountOverview.value = await loadAccountOverview(auth.token)
  } catch (error) {
    accountOverview.value = null
    accountError.value = error instanceof Error ? error.message : '账户套餐加载失败，请稍后重试'
    if (showToast) {
      toast.add({ title: accountError.value, icon: 'i-lucide-circle-alert', color: 'error' })
    }
  } finally {
    accountLoading.value = false
  }
}

watch(
  () => auth.token,
  (token, previous) => {
    if (!token) {
      accountOverview.value = null
      accountError.value = '请先登录后查看真实套餐、积分、用量与账单'
      return
    }
    if (token !== previous || !accountOverview.value) void loadOverview(previous !== undefined)
  },
  { immediate: true },
)

const usageBars = computed(() => {
  const usage = accountOverview.value?.usage
  if (!usage) return []
  return [
    {
      key: 'image',
      label: '图片配额',
      used: usage.generationUsed,
      total: usage.generationQuota,
      unit: '张',
      color: (usage.generationUsed > usage.generationQuota ? 'warning' : 'primary') as UiColor,
    },
    {
      key: 'video',
      label: '视频配额',
      used: usage.videoUsed,
      total: usage.videoQuota,
      unit: '条',
      color: (usage.videoUsed > usage.videoQuota ? 'warning' : 'secondary') as UiColor,
    },
    {
      key: 'analysis',
      label: '分析配额',
      used: usage.analysisUsed,
      total: usage.analysisQuota,
      unit: '次',
      color: (usage.analysisUsed > usage.analysisQuota ? 'warning' : 'success') as UiColor,
    },
  ]
})

const pct = (used: number, total: number) => (total ? Math.round((used / total) * 100) : 0)

// —— 用量条进场动效：首次进入视口后由 0 补间到真实值，百分比同步 count-up ——
const rootEl = ref<HTMLElement | null>(null)
const usageEl = ref<HTMLElement | null>(null)
const plansEl = ref<HTMLElement | null>(null)
const displayUsage = reactive<Record<string, number>>({ image: 0, video: 0, analysis: 0 })
let usageEntered = false
let ctx: gsap.Context | undefined

function syncUsage(animate: boolean) {
  usageBars.value.forEach((bar, i) => {
    if (!animate) {
      displayUsage[bar.key] = bar.used
      return
    }
    gsap.to(displayUsage, {
      [bar.key]: bar.used,
      duration: 0.8,
      ease: 'power2.out',
      delay: i * 0.1,
      snap: { [bar.key]: 1 },
    })
  })
}

// 数据变化（如降级改额度）时展示值跟随，保证关键信息不滞留旧值
watch(usageBars, () => {
  if (usageEntered) syncUsage(!prefersReducedMotion())
})

onMounted(() => {
  // reduced-motion（或异常拿不到容器）：关键数字/进度直接呈现真实值
  if (prefersReducedMotion() || !rootEl.value) {
    usageEntered = true
    syncUsage(false)
    return
  }
  ctx = gsap.context((self) => {
    if (usageEl.value) {
      ScrollTrigger.create({
        trigger: usageEl.value,
        // 不用 clamp（钳到 0 后在滚动恒为 0 时永不触发）；负值 start 创建时即触发
        start: 'top 88%',
        once: true,
        onEnter: () => {
          usageEntered = true
          syncUsage(true)
        },
      })
    } else {
      usageEntered = true
      syncUsage(false)
    }
    // 「推荐」徽标在套餐卡落定后再淡入一拍（不触发则保持默认可见，无不可见残留路径）
    if (plansEl.value) {
      ScrollTrigger.create({
        trigger: plansEl.value,
        start: 'top 88%',
        once: true,
        onEnter: () => {
          self.add(() => {
            gsap.from('.plan-badge', {
              autoAlpha: 0,
              y: -4,
              duration: 0.4,
              delay: 0.25,
              ease: 'brand',
              clearProps: 'transform,opacity,visibility',
            })
          })
        },
      })
    }
  }, rootEl.value)
})

onUnmounted(() => {
  ctx?.revert()
  gsap.killTweensOf(displayUsage)
  releaseAvatarPreview()
  stopPayPolling()
  stopProfileEmailCountdown()
})

// 编辑资料 ------------------------------------------------------------------
const editOpen = ref(false)
const editName = ref(profile.name)
const editEmail = ref(profile.email)
const editAvatarPreview = ref(profile.avatar)
const editAvatarFile = ref<File | null>(null)
const editAvatarUploadedPath = ref('')
const avatarInput = ref<HTMLInputElement | null>(null)
const profileSaving = ref(false)
const editEmailCode = ref('')
const editCurrentPassword = ref('')
const profileEmailSending = ref(false)
const profileEmailCountdown = ref(0)
const profileEmailRecipient = ref('')
let profileEmailTimer: number | undefined
let avatarPreviewObjectUrl = ''

const emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const emailError = computed(() => {
  const v = editEmail.value.trim()
  if (!v) return '请输入邮箱'
  if (v.length > 255) return '邮箱长度不能超过255个字符'
  return emailPattern.test(v) ? undefined : '邮箱格式不正确'
})
const nameError = computed(() => {
  const value = editName.value.trim()
  if (!value) return '请输入昵称'
  return Array.from(value).length > 32 ? '昵称长度不能超过32个字符' : undefined
})
const emailChanged = computed(() => editEmail.value.trim().toLowerCase() !== profile.email.trim().toLowerCase())
const emailVerificationReady = computed(() => !emailChanged.value || (/^\d{6}$/.test(editEmailCode.value.trim()) && Boolean(editCurrentPassword.value)))
const canSave = computed(() => auth.isLoggedIn && !emailError.value && !nameError.value && emailVerificationReady.value && !profileSaving.value)

function stopProfileEmailCountdown() {
  if (profileEmailTimer !== undefined) window.clearInterval(profileEmailTimer)
  profileEmailTimer = undefined
  profileEmailCountdown.value = 0
}

function startProfileEmailCountdown() {
  stopProfileEmailCountdown()
  profileEmailCountdown.value = 60
  profileEmailTimer = window.setInterval(() => {
    profileEmailCountdown.value -= 1
    if (profileEmailCountdown.value <= 0) stopProfileEmailCountdown()
  }, 1000)
}

function resetProfileEmailVerification() {
  editEmailCode.value = ''
  editCurrentPassword.value = ''
  profileEmailRecipient.value = ''
  stopProfileEmailCountdown()
}

async function requestProfileEmailCode() {
  if (emailError.value || !emailChanged.value || profileEmailSending.value || profileEmailCountdown.value > 0) return
  const recipient = editEmail.value.trim().toLowerCase()
  profileEmailSending.value = true
  try {
    await sendProfileEmailCode(recipient, auth.token)
    if (editEmail.value.trim().toLowerCase() !== recipient) {
      resetProfileEmailVerification()
      toast.add({ title: '邮箱已变化，请重新发送验证码', icon: 'i-lucide-circle-alert', color: 'warning' })
      return
    }
    profileEmailRecipient.value = recipient
    startProfileEmailCountdown()
    toast.add({ title: '验证码已发送至新邮箱', icon: 'i-lucide-mail-check', color: 'success' })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '验证码发送失败', icon: 'i-lucide-circle-alert', color: 'error' })
  } finally {
    profileEmailSending.value = false
  }
}

function releaseAvatarPreview() {
  if (avatarPreviewObjectUrl) URL.revokeObjectURL(avatarPreviewObjectUrl)
  avatarPreviewObjectUrl = ''
}

function openEdit() {
  if (!auth.isLoggedIn) {
    auth.openLogin()
    return
  }
  releaseAvatarPreview()
  editName.value = profile.name
  editEmail.value = profile.email
  editAvatarPreview.value = profile.avatar
  editAvatarFile.value = null
  editAvatarUploadedPath.value = ''
  resetProfileEmailVerification()
  editOpen.value = true
}

function chooseAvatar() {
  if (profileSaving.value) return
  avatarInput.value?.click()
}

function onAvatarSelected(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  if (file.size <= 0) {
    toast.add({ title: '头像图片不能为空', icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  if (!['image/jpeg', 'image/png', 'image/gif', 'image/webp'].includes(file.type)) {
    toast.add({ title: '请选择 JPG、PNG、GIF 或 WebP 图片', icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  if (file.size > 5 * 1024 * 1024) {
    toast.add({ title: '头像图片不能超过 5 MB', icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  releaseAvatarPreview()
  avatarPreviewObjectUrl = URL.createObjectURL(file)
  editAvatarPreview.value = avatarPreviewObjectUrl
  editAvatarFile.value = file
  editAvatarUploadedPath.value = ''
  resetProfileEmailVerification()
}

function cancelEdit() {
  editOpen.value = false
  editAvatarFile.value = null
  editAvatarUploadedPath.value = ''
  releaseAvatarPreview()
}

async function saveProfile() {
  if (!canSave.value) return
  profileSaving.value = true
  try {
    let avatarPath = editAvatarUploadedPath.value || undefined
    if (editAvatarFile.value && !avatarPath) {
      const uploaded = await uploadUserAvatar(editAvatarFile.value, auth.token)
      avatarPath = uploaded.storagePath
      editAvatarUploadedPath.value = uploaded.storagePath
    }
    const result = await auth.updateProfile({
      nickname: editName.value.trim(),
      email: editEmail.value.trim().toLowerCase(),
      ...(avatarPath ? { avatar: avatarPath } : {}),
      ...(emailChanged.value ? {
        current_password: editCurrentPassword.value,
        email_code: editEmailCode.value.trim(),
      } : {}),
    })
    if (!result.ok) throw new Error(result.error)
    const user = auth.currentUser
    profile.name = user?.nickname || editName.value.trim()
    profile.email = user?.email || editEmail.value.trim().toLowerCase()
    profile.avatar = user?.avatar || profile.avatar
    editOpen.value = false
    editAvatarFile.value = null
    editAvatarUploadedPath.value = ''
    resetProfileEmailVerification()
    releaseAvatarPreview()
    toast.add({ title: '资料已更新', description: avatarPath ? '新头像已同步保存' : undefined, icon: 'i-lucide-check', color: 'success' })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '资料保存失败', icon: 'i-lucide-circle-alert', color: 'error' })
  } finally {
    profileSaving.value = false
  }
}

watch(editOpen, (open) => {
  if (open) return
  editAvatarFile.value = null
  editAvatarUploadedPath.value = ''
  resetProfileEmailVerification()
  releaseAvatarPreview()
  editAvatarPreview.value = profile.avatar
})

watch(editEmail, (email) => {
  if (profileEmailRecipient.value && email.trim().toLowerCase() !== profileEmailRecipient.value) {
    resetProfileEmailVerification()
  }
})

// 账户安全 ------------------------------------------------------------------
const passwordOpen = ref(false)
const passwordSaving = ref(false)
const passwordSubmitted = ref(false)
const passwordFormError = ref('')
const passwordForm = reactive({ current: '', next: '', confirm: '' })
const passwordTouched = reactive({ current: false, next: false, confirm: false })
const showCurrentPassword = ref(false)
const showNextPassword = ref(false)
const showConfirmPassword = ref(false)
const logoutOpen = ref(false)
const logoutLoading = ref(false)
const passwordRule = /^(?![0-9]+$)(?![a-z]+$)(?![A-Z]+$).{6,20}$/u

const currentPasswordError = computed(() => {
  if (!passwordSubmitted.value && !passwordTouched.current) return undefined
  return passwordForm.current ? undefined : '请输入当前密码'
})
const nextPasswordError = computed(() => {
  if (!passwordSubmitted.value && !passwordTouched.next) return undefined
  if (!passwordForm.next) return '请输入新密码'
  if (!passwordRule.test(passwordForm.next)) return '新密码须为6-20位，且不能是纯数字或纯字母'
  if (passwordForm.current && passwordForm.next === passwordForm.current) return '新密码不能与当前密码相同'
  return undefined
})
const confirmPasswordError = computed(() => {
  if (!passwordSubmitted.value && !passwordTouched.confirm) return undefined
  if (!passwordForm.confirm) return '请再次输入新密码'
  return passwordForm.confirm === passwordForm.next ? undefined : '两次输入的新密码不一致'
})
const passwordFormValid = computed(() => Boolean(
  passwordForm.current
  && passwordRule.test(passwordForm.next)
  && passwordForm.next !== passwordForm.current
  && passwordForm.confirm === passwordForm.next,
))
const canChangePassword = computed(() => auth.isLoggedIn && passwordFormValid.value && !passwordSaving.value)

function resetPasswordForm() {
  passwordForm.current = ''
  passwordForm.next = ''
  passwordForm.confirm = ''
  passwordTouched.current = false
  passwordTouched.next = false
  passwordTouched.confirm = false
  passwordSubmitted.value = false
  passwordFormError.value = ''
  showCurrentPassword.value = false
  showNextPassword.value = false
  showConfirmPassword.value = false
}

function openPasswordChange() {
  if (!auth.isLoggedIn) {
    auth.openLogin()
    return
  }
  resetPasswordForm()
  passwordOpen.value = true
}

async function submitPasswordChange() {
  passwordSubmitted.value = true
  passwordTouched.current = true
  passwordTouched.next = true
  passwordTouched.confirm = true
  passwordFormError.value = ''
  if (!canChangePassword.value) return
  passwordSaving.value = true
  try {
    const result = await auth.changePassword({
      oldPassword: passwordForm.current,
      password: passwordForm.next,
      passwordConfirm: passwordForm.confirm,
    })
    if (!result.ok) throw new Error(result.error)
    passwordOpen.value = false
    resetPasswordForm()
    toast.add({
      title: '密码已修改',
      description: '其他设备的旧会话已失效，本设备已安全续签。',
      icon: 'i-lucide-shield-check',
      color: 'success',
    })
  } catch (error) {
    passwordFormError.value = error instanceof Error ? error.message : '密码修改失败，请稍后重试'
  } finally {
    passwordSaving.value = false
  }
}

function openLogoutConfirm() {
  if (!auth.isLoggedIn) return
  logoutOpen.value = true
}

async function confirmLogout() {
  if (logoutLoading.value) return
  logoutLoading.value = true
  try {
    const result = await auth.logout()
    if (!result.ok) throw new Error(result.error)
    logoutOpen.value = false
    toast.add({ title: '已安全退出', description: '当前设备的登录会话已失效。', icon: 'i-lucide-log-out', color: 'success' })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '退出登录失败', icon: 'i-lucide-circle-alert', color: 'error' })
  } finally {
    logoutLoading.value = false
  }
}

watch(passwordOpen, (open) => {
  if (!open && !passwordSaving.value) resetPasswordForm()
})

// 套餐与积分购买只以后端真实支付结果为准，前端不直接修改账户权益。
const upgradeOpen = ref(false)
const selectedPlan = ref<Plan | null>(null)
const purchaseSaving = ref(false)
const purchaseRequestKey = ref('')
const onlineOrder = ref<OnlinePackageOrder | null>(null)
const onlinePayWays = ref<OnlinePayWay[]>([])
const selectedPayWay = ref(0)
const onlinePreparing = ref(false)
const onlinePaying = ref(false)
const payQrDataUrl = ref('')
const payStatusText = ref('')
const onlinePayError = ref('')
let payPollTimer: ReturnType<typeof setInterval> | undefined
let payPollInFlight = false
let payFlowVersion = 0
const onlineProviderLocked = ref(false)
let recoveryFailureToastShown = false
const cardOpen = ref(false)
const cardCode = ref('')
const cardRedeeming = ref(false)

const onlinePaymentCoordinator = createOnlinePaymentCoordinator({
  canSelect: () => !purchaseSaving.value && !onlinePaying.value && !onlineProviderLocked.value && !payQrDataUrl.value,
  select: (payWay) => {
    selectedPayWay.value = payWay
    payStatusText.value = ''
    onlinePayError.value = ''
  },
  prepare: prepareOnlinePayment,
  start: startSelectedOnlinePayment,
})

function isCurrentPlan(plan: Plan): boolean {
  return plan.productType === 'package' && Boolean(currentPlanCode.value && plan.code === currentPlanCode.value)
}

function safeTagColor(value = ''): string {
  return /^#[0-9a-f]{6}$/i.test(value) ? value : '#6654FF'
}

function planImage(plan: Plan): string {
  return plan.icon ? resolveContentImage(plan.icon) : ''
}

const selectedIsCurrentPlan = computed(() => Boolean(selectedPlan.value && isCurrentPlan(selectedPlan.value)))

function openPlanChange(plan: Plan) {
  if (!auth.isLoggedIn) {
    auth.openLogin()
    return
  }
  selectedPlan.value = plan
  purchaseRequestKey.value = newPurchaseRequestKey()
  resetOnlinePayment()
  upgradeOpen.value = true
}

function newPurchaseRequestKey(): string {
  const id = typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
    ? crypto.randomUUID()
    : `${Date.now()}-${Math.random().toString(16).slice(2)}`
  return `pc:${id}`.slice(0, 64)
}

async function confirmBalancePurchase() {
  const plan = selectedPlan.value
  if (!plan || !plan.canPurchase || purchaseSaving.value || onlinePreparing.value || onlinePaying.value || payQrDataUrl.value) return
  selectedPayWay.value = 1
  onlinePayError.value = ''
  purchaseSaving.value = true
  try {
    const result = await purchasePackageWithBalance(plan.code, purchaseRequestKey.value, auth.token)
    await loadOverview(false)
    upgradeOpen.value = false
    toast.add({
      title: result.idempotent ? '该订单已处理' : (plan.productType === 'credit' ? '积分购买成功' : '套餐购买成功'),
      description: plan.productType === 'credit'
        ? `${result.packageName || plan.name} · 已到账 ${result.creditAmount || plan.creditAmount || 0} 积分`
        : `${result.packageName || plan.name} · 余额 ¥${result.balance.toFixed(2)}`,
      icon: 'i-lucide-circle-check',
      color: 'success',
    })
  } catch (error) {
    toast.add({
      title: error instanceof Error ? error.message : '方案购买失败',
      description: '未收到后端成功结果，不会变更套餐或积分。',
      icon: 'i-lucide-circle-alert',
      color: 'error',
    })
  } finally {
    purchaseSaving.value = false
  }
}

function stopPayPolling() {
  if (payPollTimer) clearInterval(payPollTimer)
  payPollTimer = undefined
}

function resetOnlinePayment() {
  payFlowVersion += 1
  onlinePreparing.value = false
  payPollInFlight = false
  recoveryFailureToastShown = false
  stopPayPolling()
  onlinePaymentCoordinator.reset()
  onlineOrder.value = null
  onlinePayWays.value = []
  selectedPayWay.value = 0
  onlineProviderLocked.value = false
  payQrDataUrl.value = ''
  payStatusText.value = ''
  onlinePayError.value = ''
}

function onlinePayName(payWay: number): string {
  return payWay === 2 ? '微信支付' : '支付宝'
}

function isPaymentRecoveryFailure(message: string): boolean {
  return message.includes('为避免重复扣款已停止重建')
    || /[（(](?:RECOVERY(?:_[A-Z0-9]+)*_FAILED|QUERY_FAILED)[）)]\s*$/.test(message)
}

function reportQrPaymentFailure(error: unknown) {
  const message = error instanceof Error ? error.message : '付款码生成失败'
  payStatusText.value = ''
  onlinePayError.value = message
  if (!isPaymentRecoveryFailure(message)) {
    toast.add({ title: message, icon: 'i-lucide-circle-alert', color: 'error' })
    return
  }

  // 只停止并保留当前旧订单；新购买意图使用新的 request_key 创建独立订单，
  // 不让 RECOVERY_QUERY_FAILED 锁住整个购买入口。
  releaseCurrentOnlineOrderForNewAttempt(`${message}；旧订单已保留供核对，可重新选择支付方式创建新订单`)
  if (recoveryFailureToastShown) return
  recoveryFailureToastShown = true
  toast.add({
    id: 'ecom-design-payment-recovery-failed',
    title: '原支付状态待核对',
    description: '旧订单已停止重复查询并保留供核对，你仍可重新选择支付方式创建新订单。',
    icon: 'i-lucide-shield-alert',
    color: 'warning',
  })
}

function releaseCurrentOnlineOrderForNewAttempt(message: string) {
  payFlowVersion += 1
  payPollInFlight = false
  stopPayPolling()
  onlinePaymentCoordinator.reset()
  onlineOrder.value = null
  onlinePayWays.value = []
  selectedPayWay.value = 0
  onlineProviderLocked.value = false
  payQrDataUrl.value = ''
  purchaseRequestKey.value = newPurchaseRequestKey()
  payStatusText.value = ''
  onlinePayError.value = message
}

async function prepareOnlinePayment(): Promise<boolean> {
  const plan = selectedPlan.value
  if (!plan || onlinePaying.value || onlineProviderLocked.value || payQrDataUrl.value) return false
  const flowVersion = payFlowVersion
  onlinePreparing.value = true
  payStatusText.value = ''
  onlinePayError.value = ''
  try {
    const order = onlineOrder.value || await createOnlinePackageOrder(plan.code, `${purchaseRequestKey.value}:online`.slice(0, 64), auth.token)
    if (flowVersion !== payFlowVersion) return false
    const ways = onlinePayWays.value.length ? onlinePayWays.value : await loadOnlinePayWays(order.orderId, auth.token)
    if (flowVersion !== payFlowVersion) return false
    if (ways.length === 0) throw new Error('当前站点未启用 PC 在线支付方式，请在后台支付设置中配置')
    onlineOrder.value = order
    onlinePayWays.value = ways
    return true
  } catch (error) {
    if (flowVersion !== payFlowVersion) return false
    onlinePayError.value = error instanceof Error ? error.message : '在线支付准备失败'
    toast.add({ title: onlinePayError.value, icon: 'i-lucide-circle-alert', color: 'error' })
    return false
  } finally {
    if (flowVersion === payFlowVersion) onlinePreparing.value = false
  }
}

async function startSelectedOnlinePayment(payWay: OnlinePayWayId) {
  if (!onlinePayWays.value.some((item) => item.payWay === payWay)) {
    onlinePayError.value = `当前站点未启用${onlinePayName(payWay)}，请在后台支付设置中配置`
    toast.add({ title: onlinePayError.value, icon: 'i-lucide-circle-alert', color: 'error' })
    return
  }
  await startQrPayment(payWay)
}

async function startQrPayment(payWay: OnlinePayWayId) {
  const order = onlineOrder.value
  if (!order || onlinePaying.value || onlineProviderLocked.value || payQrDataUrl.value) return
  selectedPayWay.value = payWay
  onlineProviderLocked.value = true
  onlinePaying.value = true
  stopPayPolling()
  payQrDataUrl.value = ''
  payStatusText.value = '正在生成付款码…'
  onlinePayError.value = ''
  try {
    const result = await startOnlinePrepay(order.orderId, payWay, auth.token)
    if (result.orderId > 0 && result.orderId !== order.orderId) {
      onlineOrder.value = {
        ...order,
        orderId: result.orderId,
        orderNo: result.orderNo || order.orderNo,
        payStatus: result.payStatus,
        fulfillmentStatus: result.fulfillmentStatus,
        idempotent: false,
      }
    }
    if (result.payStatus === 1) {
      payStatusText.value = '支付已确认，正在核对权益状态……'
      await pollOnlinePayment()
      return
    }
    const raw = result.payWay === 3 && result.config && typeof result.config === 'object'
      ? String((result.config as Record<string, unknown>).qr_code || '')
      : String(result.config || '')
    if (!raw) throw new Error('支付接口未返回付款码')
    payQrDataUrl.value = await QRCode.toDataURL(raw, { width: 260, margin: 1, errorCorrectionLevel: 'M' })
    payStatusText.value = result.payWay === 2 ? '请使用微信扫码支付' : '请使用支付宝扫码支付'
    payPollTimer = setInterval(() => void pollOnlinePayment(), 5000)
  } catch (error) {
    reportQrPaymentFailure(error)
    recoverFailedProviderSelection({
      hasQrCode: () => Boolean(payQrDataUrl.value),
      unlock: () => { onlineProviderLocked.value = false },
      reset: () => onlinePaymentCoordinator.reset(),
    })
  } finally {
    onlinePaying.value = false
  }
}

async function beginOnlinePayment(payWay: 2 | 3) {
  await onlinePaymentCoordinator.request(payWay)
}

async function pollOnlinePayment() {
  if (payPollInFlight) return
  const order = onlineOrder.value
  if (!order) return stopPayPolling()
  const flowVersion = payFlowVersion
  payPollInFlight = true
  try {
    const payment = await loadOnlinePayStatus(order.orderId, auth.token)
    if (flowVersion !== payFlowVersion) return
    if (payment.payStatus === 3) {
      stopPayPolling()
      payQrDataUrl.value = ''
      onlineOrder.value = null
      onlinePayWays.value = []
      selectedPayWay.value = 0
      onlineProviderLocked.value = false
      onlinePaymentCoordinator.reset()
      purchaseRequestKey.value = newPurchaseRequestKey()
      payStatusText.value = '原付款码已关闭，请重新选择支付方式生成新付款码'
      toast.add({
        title: '原付款码已失效',
        description: '支付平台已确认旧订单关闭，可以安全重新发起支付。',
        icon: 'i-lucide-refresh-cw',
        color: 'warning',
      })
      return
    }
    if (payment.providerStatus === 'manual_review') {
      releaseCurrentOnlineOrderForNewAttempt(
        `该订单需要管理员核对${payment.providerState ? `（${payment.providerState}）` : ''}；旧订单已保留，可创建新订单`,
      )
      toast.add({
        title: '支付状态需要核对',
        description: '旧订单已保留供管理员核对，你仍可创建新的独立订单。',
        icon: 'i-lucide-circle-alert',
        color: 'warning',
      })
      return
    }
    if (payment.payStatus !== 1) return
    if (payment.fulfillmentStatus === 'pending') {
      payStatusText.value = '支付已确认，权益正在发放中……'
      return
    }
    stopPayPolling()
    if (payment.fulfillmentStatus === 'manual_review') {
      payStatusText.value = '支付已确认，订单需要人工处理，请联系站点管理员'
      await loadOverview(false)
      toast.add({ title: '支付已确认', description: '权益暂未自动到账，订单已进入人工处理队列', icon: 'i-lucide-circle-alert', color: 'warning' })
      return
    }
    payStatusText.value = onlineOrder.value?.productType === 'credit' ? '支付成功，积分已到账' : '支付成功，套餐已生效'
    await loadOverview(false)
    toast.add({ title: '支付成功', description: order.productType === 'credit' ? `${order.creditAmount} 积分已到账` : `${order.packageName} 已生效`, icon: 'i-lucide-circle-check', color: 'success' })
    setTimeout(() => { upgradeOpen.value = false }, 500)
  } catch {
    // 网络波动时继续下一轮；后端回调和套餐发放不依赖前端轮询。
  } finally {
    if (flowVersion === payFlowVersion) payPollInFlight = false
  }
}

watch(upgradeOpen, (open) => {
  if (!open) resetOnlinePayment()
})

function openCardRedeem() {
  if (!auth.isLoggedIn) {
    auth.openLogin()
    return
  }
  cardCode.value = ''
  cardOpen.value = true
}

async function confirmCardRedeem() {
  const code = cardCode.value.trim().toUpperCase()
  if (!code || cardRedeeming.value) return
  cardRedeeming.value = true
  try {
    const result = await redeemPackageCard(code, auth.token)
    await loadOverview(false)
    cardOpen.value = false
    toast.add({
      title: result.idempotent ? '该卡密已兑换' : '卡密兑换成功',
      description: result.productType === 'credit' ? `${result.creditAmount} 积分已到账` : `${result.packageName || '套餐'} 已生效`,
      icon: 'i-lucide-ticket-check',
      color: 'success',
    })
  } catch (error) {
    toast.add({
      title: error instanceof Error ? error.message : '卡密兑换失败',
      description: '兑换失败不会创建已支付订单，也不会变更套餐或积分。',
      icon: 'i-lucide-circle-alert',
      color: 'error',
    })
  } finally {
    cardRedeeming.value = false
  }
}

function invoiceColor(statusCode: number): UiColor {
  if (statusCode === 1) return 'success'
  if (statusCode === 0) return 'warning'
  return 'neutral'
}
</script>

<template>
  <div ref="rootEl" class="mx-auto max-w-7xl space-y-8 px-4 py-8 sm:px-6 sm:py-12">
    <PageHeader
      v-reveal
      eyebrow="账户"
      title="套餐与积分"
      description="管理账户资料、套餐额度、积分余额与购买记录"
      icon="i-lucide-credit-card"
    />

    <!-- ① 账户信息 -->
    <UCard v-reveal="60" class="rounded-2xl shadow-sm transition-shadow hover:shadow-md">
      <div v-if="auth.isLoggedIn" class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(390px,0.9fr)]">
        <div class="flex min-w-0 items-center gap-4 rounded-2xl border border-default bg-default/70 p-4 sm:gap-5 sm:p-5">
          <UAvatar :src="profile.avatar" :alt="profile.name" size="xl" class="shrink-0 ring-4 ring-primary/10" />
          <div class="min-w-0 flex-1">
            <div class="flex flex-wrap items-center gap-2">
              <span class="truncate text-xl font-semibold tracking-tight text-highlighted">{{ profile.name }}</span>
              <UBadge v-if="currentPlan" color="primary" variant="subtle">
                {{ currentPlan.name }}
              </UBadge>
            </div>
            <div class="mt-2 space-y-1 text-sm">
              <p class="flex min-w-0 items-center gap-2" aria-label="当前登录账号">
                <UIcon name="i-lucide-user-round" class="size-4 shrink-0 text-primary" />
                <span class="shrink-0 text-dimmed">登录账号</span>
                <strong class="truncate font-medium text-default select-all">{{ profile.account || '暂未生成' }}</strong>
              </p>
              <p class="flex min-w-0 items-center gap-2 text-muted">
                <UIcon name="i-lucide-mail" class="size-4 shrink-0 text-dimmed" />
                <span class="truncate">{{ profile.email || '尚未绑定邮箱' }}</span>
              </p>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs text-muted">
              <span v-if="currentPlan" class="inline-flex items-center gap-1.5">
                <UIcon name="i-lucide-calendar-clock" class="size-4 text-dimmed" />
                {{ accountOverview?.renewAt ? `到期 ${accountOverview.renewAt}` : '套餐长期有效' }}
              </span>
              <span class="inline-flex items-center gap-1.5">
                <UIcon name="i-lucide-shield-check" class="size-4 text-success" />
                登录会话已加密保护
              </span>
            </div>
          </div>
        </div>

        <div class="rounded-2xl border border-default bg-muted/25 p-3 sm:p-4">
          <div v-if="accountOverview" class="grid grid-cols-2 gap-2" aria-label="账户资产概览">
            <RouterLink
              :to="{ name: 'account-balance' }"
              class="group min-h-24 rounded-xl border border-default bg-default px-4 py-3.5 transition hover:border-primary/40 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
              aria-label="查看账户余额明细"
            >
              <div class="flex items-center justify-between gap-2 text-xs font-medium text-muted">
                <span>账户余额</span>
                <span class="flex items-center gap-1">
                  <UIcon name="i-lucide-wallet-cards" class="size-4 text-primary" />
                  <UIcon name="i-lucide-chevron-right" class="size-3.5 text-dimmed transition-transform group-hover:translate-x-0.5 group-hover:text-primary" />
                </span>
              </div>
              <strong class="mt-2 block text-2xl font-semibold tracking-tight tabular-nums text-highlighted">
                ¥{{ accountOverview.balance.toFixed(2) }}
              </strong>
              <span class="mt-1 block text-xs text-dimmed group-hover:text-muted">点击查看收支明细</span>
            </RouterLink>
            <RouterLink
              :to="{ name: 'account-credits' }"
              class="group min-h-24 rounded-xl border border-default bg-default px-4 py-3.5 transition hover:border-warning/50 hover:shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-warning"
              aria-label="查看积分余额明细"
            >
              <div class="flex items-center justify-between gap-2 text-xs font-medium text-muted">
                <span>积分余额</span>
                <span class="flex items-center gap-1">
                  <UIcon name="i-lucide-coins" class="size-4 text-warning" />
                  <UIcon name="i-lucide-chevron-right" class="size-3.5 text-dimmed transition-transform group-hover:translate-x-0.5 group-hover:text-warning" />
                </span>
              </div>
              <strong class="mt-2 block text-2xl font-semibold tracking-tight tabular-nums text-highlighted">
                {{ accountOverview.creditAccount.balance.toLocaleString() }}
              </strong>
              <span class="mt-1 block text-xs text-dimmed group-hover:text-muted">点击查看获取与消耗</span>
            </RouterLink>
          </div>
          <div v-else class="grid grid-cols-2 gap-2" aria-label="正在加载账户资产">
            <USkeleton class="h-24 w-full rounded-xl" />
            <USkeleton class="h-24 w-full rounded-xl" />
          </div>

          <div class="mt-3 grid gap-2 border-t border-default pt-3 sm:grid-cols-[1fr_1fr_auto]">
            <UButton block size="lg" color="neutral" variant="outline" icon="i-lucide-user-pen" class="min-h-11" @click="openEdit">
              编辑资料
            </UButton>
            <UButton block size="lg" color="neutral" variant="outline" icon="i-lucide-key-round" class="min-h-11" @click="openPasswordChange">
              修改密码
            </UButton>
            <UButton size="lg" color="error" variant="subtle" icon="i-lucide-log-out" class="min-h-11 justify-center sm:ml-2" @click="openLogoutConfirm">
              退出
            </UButton>
          </div>
        </div>
      </div>
      <div v-else class="flex flex-col gap-4 sm:flex-row sm:items-center">
        <div class="flex min-w-0 flex-1 items-center gap-4">
          <UAvatar :src="profile.avatar" :alt="profile.name" size="lg" />
          <div class="min-w-0">
            <p class="font-semibold text-highlighted">登录后管理账户安全与资产</p>
            <p class="mt-1 text-sm text-muted">查看真实套餐、积分、用量和账单记录</p>
          </div>
        </div>
        <UButton size="lg" color="primary" icon="i-lucide-log-in" class="min-h-11" @click="auth.openLogin">登录账户</UButton>
      </div>
    </UCard>

    <!-- ② 用量 -->
    <UCard v-if="showUsageSection" v-reveal="120" class="rounded-2xl shadow-sm transition-shadow hover:shadow-md">
      <template #header>
        <h2 class="text-lg font-semibold tracking-tight text-highlighted">资源用量</h2>
      </template>
      <div v-if="accountLoading" class="space-y-5" aria-label="正在加载资源用量">
        <USkeleton v-for="item in 3" :key="item" class="h-10 w-full rounded-lg" />
      </div>
      <div v-else ref="usageEl" class="space-y-5">
        <div v-for="bar in usageBars" :key="bar.key" class="space-y-2">
          <div class="flex items-center justify-between text-sm">
            <span class="text-muted">{{ bar.label }}</span>
            <span class="tabular-nums text-highlighted">
              {{ bar.used }} / {{ bar.total }} {{ bar.unit }}
              <span :class="bar.used > bar.total ? 'font-medium text-warning' : 'text-muted'">
                （{{ pct(displayUsage[bar.key], bar.total) }}%）
              </span>
            </span>
          </div>
          <!-- 条本身最多画满 100%，超额事实由 warning 色 + 真实百分比呈现 -->
          <UProgress
            :model-value="Math.min(displayUsage[bar.key], bar.total)"
            :max="Math.max(bar.total, 1)"
            :color="bar.color"
          />
        </div>
      </div>
    </UCard>

    <!-- ③ 套餐 / 积分方案 -->
    <section v-if="accountLoading || hasAvailableOffers" class="space-y-4">
      <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h2 v-reveal class="text-lg font-semibold tracking-tight text-highlighted">{{ offerSectionTitle }}</h2>
          <p class="mt-1 text-xs text-muted">{{ offerSectionDescription }}</p>
        </div>
        <div class="flex w-full items-center gap-3 sm:w-auto">
          <span class="hidden text-xs text-muted sm:inline">图片、角标与权益来自后台实时配置</span>
          <UButton
            v-if="accountOverview?.cardRedeemEnabled"
            color="primary"
            variant="solid"
            size="md"
            icon="i-lucide-ticket-check"
            class="w-full justify-center shadow-sm sm:w-auto"
            @click="openCardRedeem"
          >
            使用卡密兑换
          </UButton>
        </div>
      </div>

      <div class="inline-flex rounded-xl border border-default bg-muted/35 p-1" role="tablist" aria-label="方案类型">
        <button
          v-if="hasPackageOffers"
          type="button"
          role="tab"
          :aria-selected="offerType === 'package'"
          class="flex min-w-24 items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-medium transition-all"
          :class="offerType === 'package' ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
          @click="offerType = 'package'"
        >
          <UIcon name="i-lucide-package-check" class="size-4" />
          套餐
        </button>
        <button
          v-if="hasCreditOffers"
          type="button"
          role="tab"
          :aria-selected="offerType === 'credit'"
          class="flex min-w-24 items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-medium transition-all"
          :class="offerType === 'credit' ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
          @click="offerType = 'credit'"
        >
          <UIcon name="i-lucide-coins" class="size-4" />
          积分
        </button>
      </div>

      <div v-if="accountLoading" class="grid gap-4 md:grid-cols-3" aria-label="正在加载方案">
        <USkeleton v-for="item in 3" :key="item" class="h-80 w-full rounded-2xl" />
      </div>
      <div v-else-if="displayedPlans.length > 0" ref="plansEl" v-reveal="{ stagger: 70 }" class="grid gap-4 md:grid-cols-3">
        <!-- 推荐卡以 ring-2 + 更深投影抬起一层，与普通卡拉开明确层次 -->
        <UCard
          v-for="plan in displayedPlans"
          :key="plan.code"
          :class="[
            'relative h-full rounded-2xl transition-shadow',
            plan.highlight
              ? 'ring-2 ring-primary shadow-lg shadow-black/5 hover:shadow-xl dark:shadow-black/40'
              : 'shadow-sm hover:shadow-md',
          ]"
        >
          <UBadge
            v-if="plan.tag"
            color="primary"
            class="plan-badge absolute right-4 top-4 border-0 text-white"
            icon="i-lucide-star"
            :style="{ backgroundColor: safeTagColor(plan.tagColor) }"
          >
            {{ plan.tag }}
          </UBadge>
          <div class="flex h-full flex-col gap-4">
            <div class="flex items-start gap-4 pr-14">
              <div class="grid size-16 shrink-0 place-items-center overflow-hidden rounded-xl border border-default bg-muted/45">
                <img v-if="planImage(plan)" :src="planImage(plan)" :alt="`${plan.name}方案图片`" class="size-full object-cover" />
                <UIcon v-else :name="plan.productType === 'credit' ? 'i-lucide-coins' : 'i-lucide-package-open'" class="size-7 text-dimmed" />
              </div>
              <div class="min-w-0">
                <p class="truncate font-semibold tracking-tight text-highlighted">{{ plan.name }}</p>
                <p class="mt-1 whitespace-nowrap">
                  <span class="text-3xl font-bold tracking-tight tabular-nums text-highlighted">¥{{ plan.price }}</span>
                  <span class="text-sm text-muted"> {{ plan.period }}</span>
                </p>
                <p class="mt-1 text-sm font-medium" :style="{ color: plan.productType === 'credit' ? safeTagColor(plan.tagColor) : undefined }">{{ plan.quota }}</p>
              </div>
            </div>
            <USeparator />
            <ul class="flex-1 space-y-2 text-sm">
              <li v-if="plan.productType === 'credit'" class="flex items-start gap-2">
                <UIcon name="i-lucide-circle-dollar-sign" class="mt-0.5 shrink-0" :style="{ color: safeTagColor(plan.tagColor) }" />
                <span class="text-default">购买后立即到账，积分长期累加</span>
              </li>
              <li v-for="f in plan.features" :key="f" class="flex items-start gap-2">
                <UIcon name="i-lucide-check" class="mt-0.5 shrink-0 text-primary" />
                <span class="text-default">{{ f }}</span>
              </li>
              <li v-if="plan.features.length === 0 && plan.productType === 'package'" class="text-muted">暂无权益说明</li>
            </ul>
            <UButton
              v-if="isCurrentPlan(plan) && !plan.canPurchase"
              block
              color="neutral"
              variant="subtle"
              disabled
            >
              当前套餐
            </UButton>
            <UButton
              v-else-if="plan.canPurchase && accountOverview?.purchaseEnabled"
              block
              color="primary"
              variant="solid"
              icon="i-lucide-credit-card"
              @click="openPlanChange(plan)"
            >
              {{ plan.productType === 'credit' ? '购买积分' : (isCurrentPlan(plan) ? '续费套餐' : '购买套餐') }}
            </UButton>
            <UButton v-else block color="neutral" variant="subtle" disabled>
              {{ plan.purchaseText || '暂不可购买' }}
            </UButton>
          </div>
        </UCard>
      </div>
    </section>

    <!-- ④ 账单记录 -->
    <UCard class="rounded-2xl shadow-sm transition-shadow hover:shadow-md">
      <template #header>
        <div class="flex items-center justify-between gap-3">
          <h2 class="text-lg font-semibold tracking-tight text-highlighted">账单记录</h2>
          <span v-if="accountOverview" class="text-xs text-muted">共 {{ accountOverview.orderCount }} 笔</span>
        </div>
      </template>
      <div v-if="accountLoading" class="space-y-3">
        <USkeleton v-for="item in 3" :key="item" class="h-10 w-full rounded-lg" />
      </div>
      <div v-else-if="accountError" class="py-7 text-center text-sm text-muted">账户数据加载失败，暂无可展示账单。</div>
      <div v-else-if="invoices.length === 0" class="flex flex-col items-center gap-2 py-7 text-center">
        <UIcon name="i-lucide-receipt-text" class="size-7 text-dimmed" />
        <p class="font-medium text-highlighted">暂无账单记录</p>
        <p class="text-sm text-muted">这里只展示当前账户在本租户下的真实套餐与积分订单。</p>
      </div>
      <ul v-else v-reveal="{ stagger: 40, y: 8 }" class="divide-y divide-default">
        <li
          v-for="inv in invoices"
          :key="inv.id"
          class="flex items-center gap-2 py-3 text-sm sm:gap-4"
        >
          <UIcon name="i-lucide-receipt" class="shrink-0 text-dimmed" />
          <span class="w-20 shrink-0 tabular-nums text-muted sm:w-24">{{ inv.date }}</span>
          <span class="min-w-0 flex-1">
            <span class="flex items-center gap-2">
              <span class="block truncate text-default">{{ inv.plan }}</span>
              <UBadge :color="inv.productType === 'credit' ? 'warning' : 'neutral'" variant="subtle" size="sm">
                {{ inv.productType === 'credit' ? `${inv.creditAmount}积分` : '套餐' }}
              </UBadge>
            </span>
            <span class="block truncate text-xs text-dimmed">{{ inv.orderNo }}</span>
          </span>
          <span class="font-medium tabular-nums text-highlighted">¥{{ inv.amount }}</span>
          <UBadge :color="invoiceColor(inv.statusCode)" variant="subtle">
            {{ inv.status }}
          </UBadge>
        </li>
      </ul>
    </UCard>

    <!-- 编辑资料弹窗 -->
    <UModal v-model:open="editOpen" title="编辑资料" :dismissible="!profileSaving">
      <template #body>
        <div class="space-y-4">
          <UFormField label="头像">
            <div class="flex items-center gap-4">
              <button
                type="button"
                :disabled="profileSaving"
                class="group relative overflow-hidden rounded-full focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
                aria-label="选择新头像"
                @click="chooseAvatar"
              >
                <UAvatar :src="editAvatarPreview" :alt="editName || '用户头像'" size="xl" />
                <span class="absolute inset-0 flex items-center justify-center bg-black/55 text-white opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100">
                  <UIcon name="i-lucide-camera" class="size-5" />
                </span>
              </button>
              <div class="min-w-0">
                <UButton color="neutral" variant="outline" icon="i-lucide-image-up" size="sm" :disabled="profileSaving" @click="chooseAvatar">
                  选择图片
                </UButton>
                <p class="mt-2 text-xs leading-5 text-dimmed">推荐正方形图片，支持 JPG、PNG、GIF、WebP，最大 5 MB。</p>
              </div>
              <input
                ref="avatarInput"
                type="file"
                accept="image/jpeg,image/png,image/gif,image/webp"
                :disabled="profileSaving"
                class="hidden"
                @change="onAvatarSelected"
              />
            </div>
          </UFormField>
          <UFormField label="登录账号" help="这是注册时生成或填写的登录账号，不会随昵称修改。">
            <UInput :model-value="profile.account || '暂未生成'" class="w-full" readonly />
          </UFormField>
          <UFormField label="昵称" :error="nameError">
            <UInput v-model="editName" placeholder="昵称" class="w-full" :disabled="profileSaving" />
          </UFormField>
          <UFormField label="邮箱" :error="emailError">
            <UInput v-model="editEmail" type="email" placeholder="you@example.com" class="w-full" :disabled="profileSaving" />
          </UFormField>
          <template v-if="emailChanged">
            <UAlert
              color="warning"
              variant="soft"
              title="更换邮箱需要重新验证身份"
              description="验证码会发送到新邮箱；保存后其他登录会话将失效。"
              icon="i-lucide-shield-check"
            />
            <UFormField label="新邮箱验证码">
              <div class="flex gap-2">
                <UInput v-model="editEmailCode" inputmode="numeric" maxlength="6" placeholder="6 位验证码" class="min-w-0 flex-1" :disabled="profileSaving" />
                <UButton
                  type="button"
                  color="neutral"
                  variant="outline"
                  class="shrink-0"
                  :loading="profileEmailSending"
                  :disabled="Boolean(emailError) || profileEmailCountdown > 0 || profileSaving"
                  @click="requestProfileEmailCode"
                >
                  {{ profileEmailCountdown > 0 ? `${profileEmailCountdown}s 后重发` : '获取验证码' }}
                </UButton>
              </div>
            </UFormField>
            <UFormField label="当前密码">
              <UInput v-model="editCurrentPassword" type="password" autocomplete="current-password" placeholder="用于确认本人操作" class="w-full" :disabled="profileSaving" />
            </UFormField>
          </template>
        </div>
      </template>
      <template #footer>
        <div class="flex justify-end gap-2">
          <UButton color="neutral" variant="ghost" :disabled="profileSaving" @click="cancelEdit">取消</UButton>
          <UButton color="primary" :disabled="!canSave" :loading="profileSaving" @click="saveProfile">保存</UButton>
        </div>
      </template>
    </UModal>

    <!-- 修改密码：校验当前密码，成功后让旧会话全部失效并续签本设备 -->
    <UModal v-model:open="passwordOpen" title="修改登录密码" :dismissible="!passwordSaving">
      <template #body>
        <form class="space-y-4" @submit.prevent="submitPasswordChange">
          <div class="flex items-start gap-3 rounded-xl border border-primary/20 bg-primary/5 px-4 py-3">
            <span class="grid size-9 shrink-0 place-items-center rounded-full bg-primary/10 text-primary">
              <UIcon name="i-lucide-shield-check" class="size-5" />
            </span>
            <div>
              <p class="text-sm font-medium text-highlighted">修改后自动保护全部登录设备</p>
              <p class="mt-1 text-xs leading-5 text-muted">其他设备的旧会话会立即失效，当前设备将自动续签，无需再次登录。</p>
            </div>
          </div>

          <UFormField label="当前密码" :error="currentPasswordError">
            <UInput
              v-model="passwordForm.current"
              :type="showCurrentPassword ? 'text' : 'password'"
              size="lg"
              class="w-full"
              autocomplete="current-password"
              placeholder="请输入当前登录密码"
              icon="i-lucide-lock-keyhole"
              :disabled="passwordSaving"
              @blur="passwordTouched.current = true"
            >
              <template #trailing>
                <button
                  type="button"
                  class="grid size-8 place-items-center rounded-md text-dimmed transition-colors hover:bg-muted hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  :aria-label="showCurrentPassword ? '隐藏当前密码' : '显示当前密码'"
                  :disabled="passwordSaving"
                  @click="showCurrentPassword = !showCurrentPassword"
                >
                  <UIcon :name="showCurrentPassword ? 'i-lucide-eye-off' : 'i-lucide-eye'" class="size-4" />
                </button>
              </template>
            </UInput>
          </UFormField>

          <UFormField label="新密码" help="6-20 位，不能是纯数字或纯字母。" :error="nextPasswordError">
            <UInput
              v-model="passwordForm.next"
              :type="showNextPassword ? 'text' : 'password'"
              size="lg"
              class="w-full"
              autocomplete="new-password"
              placeholder="设置新的登录密码"
              icon="i-lucide-key-round"
              :disabled="passwordSaving"
              @blur="passwordTouched.next = true"
            >
              <template #trailing>
                <button
                  type="button"
                  class="grid size-8 place-items-center rounded-md text-dimmed transition-colors hover:bg-muted hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  :aria-label="showNextPassword ? '隐藏新密码' : '显示新密码'"
                  :disabled="passwordSaving"
                  @click="showNextPassword = !showNextPassword"
                >
                  <UIcon :name="showNextPassword ? 'i-lucide-eye-off' : 'i-lucide-eye'" class="size-4" />
                </button>
              </template>
            </UInput>
          </UFormField>

          <UFormField label="确认新密码" :error="confirmPasswordError">
            <UInput
              v-model="passwordForm.confirm"
              :type="showConfirmPassword ? 'text' : 'password'"
              size="lg"
              class="w-full"
              autocomplete="new-password"
              placeholder="再次输入新密码"
              icon="i-lucide-lock"
              :disabled="passwordSaving"
              @blur="passwordTouched.confirm = true"
            >
              <template #trailing>
                <button
                  type="button"
                  class="grid size-8 place-items-center rounded-md text-dimmed transition-colors hover:bg-muted hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  :aria-label="showConfirmPassword ? '隐藏确认密码' : '显示确认密码'"
                  :disabled="passwordSaving"
                  @click="showConfirmPassword = !showConfirmPassword"
                >
                  <UIcon :name="showConfirmPassword ? 'i-lucide-eye-off' : 'i-lucide-eye'" class="size-4" />
                </button>
              </template>
            </UInput>
          </UFormField>

          <UAlert
            v-if="passwordFormError"
            color="error"
            variant="soft"
            icon="i-lucide-circle-alert"
            :title="passwordFormError"
          />
        </form>
      </template>
      <template #footer>
        <div class="flex w-full flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <UButton size="lg" color="neutral" variant="ghost" :disabled="passwordSaving" @click="passwordOpen = false">取消</UButton>
          <UButton size="lg" color="primary" icon="i-lucide-shield-check" :disabled="!canChangePassword" :loading="passwordSaving" @click="submitPasswordChange">
            确认修改
          </UButton>
        </div>
      </template>
    </UModal>

    <!-- 退出登录属于安全操作，二次确认后才使服务端当前会话失效 -->
    <UModal v-model:open="logoutOpen" title="退出登录" :dismissible="!logoutLoading">
      <template #body>
        <div class="flex items-start gap-4">
          <span class="grid size-11 shrink-0 place-items-center rounded-full bg-error/10 text-error">
            <UIcon name="i-lucide-log-out" class="size-5" />
          </span>
          <div>
            <p class="font-medium text-highlighted">确定退出当前账号吗？</p>
            <p class="mt-2 text-sm leading-6 text-muted">退出后当前设备需要重新登录，但不会删除你的作品、套餐、积分或账单记录。</p>
          </div>
        </div>
      </template>
      <template #footer>
        <div class="flex w-full flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <UButton size="lg" color="neutral" variant="ghost" :disabled="logoutLoading" @click="logoutOpen = false">继续使用</UButton>
          <UButton size="lg" color="error" icon="i-lucide-log-out" :loading="logoutLoading" @click="confirmLogout">确认退出</UButton>
        </div>
      </template>
    </UModal>

    <!-- 购买二次确认：余额、微信、支付宝同层直达，成功状态只以后端结果为准 -->
    <UModal
      v-model:open="upgradeOpen"
      :title="selectedPlan?.productType === 'credit' ? '确认购买积分' : (selectedIsCurrentPlan ? '确认续费套餐' : '确认购买套餐')"
      :dismissible="!purchaseSaving && !onlinePreparing && !onlinePaying"
    >
      <template #body>
        <div v-if="selectedPlan" class="space-y-4">
          <div class="flex items-baseline justify-between gap-2">
            <span class="text-base font-semibold text-highlighted">{{ selectedPlan.name }}</span>
            <span>
              <span class="text-2xl font-bold tracking-tight tabular-nums text-highlighted"
                >¥{{ selectedPlan.price }}</span
              >
              <span class="text-sm text-muted"> {{ selectedPlan.period }}</span>
            </span>
          </div>
          <p class="text-sm text-muted">{{ selectedPlan.quota }}</p>
          <USeparator />
          <ul class="space-y-2 text-sm">
            <li v-for="f in selectedPlan.features" :key="f" class="flex items-start gap-2">
              <UIcon name="i-lucide-check" class="mt-0.5 shrink-0 text-primary" />
              <span class="text-default">{{ f }}</span>
            </li>
          </ul>
          <div class="space-y-3 rounded-xl border border-default bg-muted/25 p-3">
            <div class="flex items-center justify-between gap-3">
              <p class="text-sm font-medium text-highlighted">选择支付方式</p>
              <span class="text-xs text-muted">应付 ¥{{ selectedPlan.price.toFixed(2) }}</span>
            </div>
            <div
              v-if="enabledPayWayCount > 0"
              class="grid gap-2"
              :class="{ 'sm:grid-cols-2': enabledPayWayCount === 2, 'sm:grid-cols-3': enabledPayWayCount >= 3 }"
            >
              <button
                v-if="balancePayEnabled"
                type="button"
                class="flex min-h-20 items-center gap-3 rounded-xl border px-3 py-3 text-left transition-all disabled:cursor-not-allowed disabled:opacity-50"
                :class="selectedPayWay === 1 ? 'border-primary bg-primary/10 shadow-sm' : 'border-default bg-default hover:border-primary/50'"
                :disabled="!selectedPlan.balanceSufficient || purchaseSaving || onlinePreparing || onlinePaying || Boolean(payQrDataUrl)"
                @click="confirmBalancePurchase"
              >
                <span class="grid size-9 shrink-0 place-items-center rounded-full bg-primary/10 text-primary">
                  <UIcon name="i-lucide-wallet" class="size-5" />
                </span>
                <span class="min-w-0">
                  <strong class="block text-sm text-highlighted">余额支付</strong>
                  <span class="block truncate text-xs text-muted">
                    {{ selectedPlan.balanceSufficient ? `可用 ¥${(accountOverview?.balance || 0).toFixed(2)}` : `余额不足 ¥${(accountOverview?.balance || 0).toFixed(2)}` }}
                  </span>
                </span>
              </button>
              <button
                v-if="wechatPayEnabled"
                type="button"
                class="flex min-h-20 items-center gap-3 rounded-xl border px-3 py-3 text-left transition-all disabled:cursor-not-allowed disabled:opacity-50"
                :class="selectedPayWay === 2 ? 'border-emerald-500 bg-emerald-500/10 shadow-sm' : 'border-default bg-default hover:border-emerald-500/60'"
                :disabled="purchaseSaving || onlinePaying || onlineProviderLocked || Boolean(payQrDataUrl)"
                @click="beginOnlinePayment(2)"
              >
                <span class="grid size-9 shrink-0 place-items-center rounded-full bg-emerald-500/15 text-emerald-500">
                  <UIcon name="i-lucide-message-circle" class="size-5" />
                </span>
                <span>
                  <strong class="block text-sm text-highlighted">微信支付</strong>
                  <span class="block text-xs text-muted">微信扫码付款</span>
                </span>
              </button>
              <button
                v-if="alipayEnabled"
                type="button"
                class="flex min-h-20 items-center gap-3 rounded-xl border px-3 py-3 text-left transition-all disabled:cursor-not-allowed disabled:opacity-50"
                :class="selectedPayWay === 3 ? 'border-sky-500 bg-sky-500/10 shadow-sm' : 'border-default bg-default hover:border-sky-500/60'"
                :disabled="purchaseSaving || onlinePaying || onlineProviderLocked || Boolean(payQrDataUrl)"
                @click="beginOnlinePayment(3)"
              >
                <span class="grid size-9 shrink-0 place-items-center rounded-full bg-sky-500/15 text-sky-500">
                  <UIcon name="i-lucide-qr-code" class="size-5" />
                </span>
                <span>
                  <strong class="block text-sm text-highlighted">支付宝</strong>
                  <span class="block text-xs text-muted">支付宝扫码付款</span>
                </span>
              </button>
            </div>
            <div v-else class="flex items-start gap-2 rounded-lg bg-warning/10 px-3 py-2 text-sm text-warning">
              <UIcon name="i-lucide-circle-alert" class="mt-0.5 shrink-0" />
              <span>当前站点未启用 PC 支付方式，请联系管理员在后台支付设置中开启。</span>
            </div>
            <div v-if="purchaseSaving || onlinePreparing || onlinePaying" class="flex items-center gap-2 rounded-lg bg-primary/10 px-3 py-2 text-sm text-primary">
              <UIcon name="i-lucide-loader-circle" class="size-4 animate-spin" />
              <span>{{ purchaseSaving ? '正在使用余额支付…' : (onlinePreparing ? `正在连接${onlinePayName(selectedPayWay)}…` : '正在生成付款码…') }}</span>
            </div>
            <div v-else-if="onlinePayError" class="flex items-start gap-2 rounded-lg bg-error/10 px-3 py-2 text-sm text-error">
              <UIcon name="i-lucide-circle-alert" class="mt-0.5 shrink-0" />
              <span>{{ onlinePayError }}</span>
            </div>
            <div v-if="payQrDataUrl" class="flex flex-col items-center rounded-xl bg-white p-4 text-center">
              <img :src="payQrDataUrl" :alt="`${onlinePayName(selectedPayWay)}二维码`" class="size-56" />
              <p class="mt-2 text-sm font-medium text-slate-800">{{ payStatusText }}</p>
              <p class="mt-1 text-xs text-slate-500">付款码生成后本订单不再切换支付渠道</p>
            </div>
          </div>
          <div class="flex items-start gap-2 rounded-lg bg-warning/10 px-3 py-2 text-sm text-warning">
            <UIcon name="i-lucide-shield-check" class="mt-0.5 shrink-0" />
            <span>余额扣款或第三方支付确认成功后，套餐与积分才会自动到账。</span>
          </div>
        </div>
      </template>
      <template #footer>
        <div class="flex justify-end">
          <UButton color="neutral" variant="ghost" :disabled="purchaseSaving || onlinePreparing || onlinePaying" @click="upgradeOpen = false">关闭</UButton>
        </div>
      </template>
    </UModal>

    <UModal v-model:open="cardOpen" title="兑换方案卡密" :dismissible="!cardRedeeming">
      <template #body>
        <div class="space-y-4">
          <UFormField label="卡密" help="卡密只会在后端校验通过并成功发放套餐或积分后标记为已使用。">
            <UInput
              v-model="cardCode"
              class="w-full"
              placeholder="请输入当前租户发放的卡密"
              autocomplete="off"
              :disabled="cardRedeeming"
              @keyup.enter="confirmCardRedeem"
            />
          </UFormField>
          <div class="flex items-center gap-2 rounded-lg bg-muted/45 px-3 py-2 text-sm text-muted">
            <UIcon name="i-lucide-info" class="size-4 shrink-0" />
            <span class="leading-5">{{ accountOverview?.cardRedeemNotice || '仅支持未使用且未过期的当前租户卡密。' }}</span>
          </div>
        </div>
      </template>
      <template #footer>
        <div class="flex justify-end gap-2">
          <UButton color="neutral" variant="ghost" :disabled="cardRedeeming" @click="cardOpen = false">取消</UButton>
          <UButton color="primary" icon="i-lucide-ticket-check" :disabled="!cardCode.trim()" :loading="cardRedeeming" @click="confirmCardRedeem">
            确认兑换
          </UButton>
        </div>
      </template>
    </UModal>
  </div>
</template>
