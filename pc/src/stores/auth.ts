import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { StorageSerializers, useStorage } from '@vueuse/core'
import { changeAuthPassword, completeWechatScan, loadAuthProfile, loginUser, loginUserByMobile, logoutAuthSession, registerUser, updateUserProfile, type LoginResult } from '@/services/ecomDesign'
import { resolveTenantSn, tenantStorageKey } from '@/lib/tenant'

export interface RegisterPayload {
  account?: string
  email?: string
  mobile?: string
  password: string
  nickname: string
  agreementAccepted: boolean
  emailCode?: string
  smsCode?: string
  captcha?: { token: string; code: string }
}
export interface SessionUser {
  email: string
  account?: string
  mobile?: string
  sn?: string
  avatar?: string
  nickname: string
}
export type AuthResult = { ok: true } | { ok: false; error: string }

const LEGACY_TOKEN_KEY = 'ecom_design_token'
const LEGACY_USER_KEY = 'ecom_design_session_user'

function migrateLegacySession(activeTenant: string) {
  if (!activeTenant) return
  // Legacy sessions did not record the tenant that issued the token. They cannot be
  // migrated safely because SessionUser.sn is the user SN, not the tenant SN.
  window.localStorage.removeItem(LEGACY_TOKEN_KEY)
  window.localStorage.removeItem(LEGACY_USER_KEY)
}

export const useAuthStore = defineStore('auth', () => {
  const activeTenant = resolveTenantSn()
  migrateLegacySession(activeTenant)
  const tokenKey = tenantStorageKey(LEGACY_TOKEN_KEY, activeTenant)
  const userKey = tenantStorageKey(LEGACY_USER_KEY, activeTenant)
  const token = tokenKey ? useStorage(tokenKey, '') : ref('')
  const currentUser = userKey
    ? useStorage<SessionUser | null>(userKey, null, undefined, { serializer: StorageSerializers.object })
    : ref<SessionUser | null>(null)
  const restoring = ref(false)
  const isLoggedIn = computed(() => Boolean(String(token.value || '').trim()))

  const modalOpen = ref(false)
  const modalMode = ref<'login' | 'register'>('login')

  function openLogin() {
    modalMode.value = 'login'
    modalOpen.value = true
  }
  function openRegister() {
    modalMode.value = 'register'
    modalOpen.value = true
  }

  function applySession(user: LoginResult) {
    const sessionToken = String(user.token || '').trim()
    if (!sessionToken) throw new Error('登录接口未返回token')
    token.value = sessionToken
    currentUser.value = {
      email: user.email || '',
      account: user.account || '',
      mobile: user.mobile || '',
      sn: user.sn || '',
      avatar: user.avatar || '',
      nickname: user.nickname || user.account || user.mobile || user.email || '用户',
    }
  }

  async function login(payload: { identity: string; password: string; captcha?: { token: string; code: string } }): Promise<AuthResult> {
    const identity = payload.identity.trim()
    try {
      const user = await loginUser(identity, payload.password, payload.captcha)
      applySession(user)
      return { ok: true }
    } catch (error) {
      return { ok: false, error: error instanceof Error ? error.message : '登录失败，请稍后重试' }
    }
  }

  async function register(payload: RegisterPayload): Promise<AuthResult> {
    try {
      const user = await registerUser({
        account: payload.account?.trim(),
        email: payload.email?.trim().toLowerCase(),
        mobile: payload.mobile?.trim(),
        nickname: payload.nickname.trim(),
        password: payload.password,
        agreement_accepted: payload.agreementAccepted,
        email_code: payload.emailCode,
        sms_code: payload.smsCode,
        captcha_token: payload.captcha?.token,
        captcha_code: payload.captcha?.code,
      })
      applySession(user)
      return { ok: true }
    } catch (error) {
      return { ok: false, error: error instanceof Error ? error.message : '注册失败，请稍后重试' }
    }
  }

  async function restoreSession() {
    const sessionToken = String(token.value || '').trim()
    if (!sessionToken || restoring.value) return
    restoring.value = true
    try {
      const user = await loadAuthProfile(sessionToken)
      applySession(user)
    } catch {
      clearSession()
    } finally {
      restoring.value = false
    }
  }

  async function updateProfile(payload: { nickname: string; email: string; avatar?: string; current_password?: string; email_code?: string }): Promise<AuthResult> {
    try {
      const user = await updateUserProfile(payload, token.value)
      applySession(user)
      return { ok: true }
    } catch (error) {
      return { ok: false, error: error instanceof Error ? error.message : '资料保存失败，请稍后重试' }
    }
  }

  async function changePassword(payload: { oldPassword: string; password: string; passwordConfirm: string }): Promise<AuthResult> {
    try {
      const user = await changeAuthPassword({
        old_password: payload.oldPassword,
        password: payload.password,
        password_confirm: payload.passwordConfirm,
      }, token.value)
      applySession(user)
      return { ok: true }
    } catch (error) {
      return { ok: false, error: error instanceof Error ? error.message : '密码修改失败，请稍后重试' }
    }
  }

  async function loginWithPhone(phone: string, code: string): Promise<AuthResult> {
    try {
      applySession(await loginUserByMobile(phone, code))
      return { ok: true }
    } catch (error) {
      return { ok: false, error: error instanceof Error ? error.message : '手机号登录失败' }
    }
  }

  async function loginWithWechat(code: string, state: string): Promise<AuthResult> {
    try {
      applySession(await completeWechatScan(code, state))
      return { ok: true }
    } catch (error) {
      return { ok: false, error: error instanceof Error ? error.message : '微信扫码登录失败' }
    }
  }

  function clearSession() {
    token.value = ''
    currentUser.value = null
  }

  async function logout(): Promise<AuthResult> {
    try {
      await logoutAuthSession(token.value)
      clearSession()
      return { ok: true }
    } catch (error) {
      return { ok: false, error: error instanceof Error ? error.message : '退出登录失败，请稍后重试' }
    }
  }

  return {
    token,
    currentUser,
    restoring,
    isLoggedIn,
    modalOpen,
    modalMode,
    openLogin,
    openRegister,
    register,
    login,
    restoreSession,
    updateProfile,
    changePassword,
    loginWithPhone,
    loginWithWechat,
    clearSession,
    logout,
  }
})
