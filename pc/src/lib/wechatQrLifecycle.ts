export interface WxLoginScriptLike {
  dataset: Record<string, string | undefined>
  addEventListener: (type: 'load' | 'error', listener: () => void, options?: { once?: boolean }) => void
  removeEventListener: (type: 'load' | 'error', listener: () => void) => void
  remove: () => void
}

interface WxLoginScriptLoaderOptions {
  getConstructor: () => unknown
  findScript: () => WxLoginScriptLike | null
  createScript: () => WxLoginScriptLike
  appendScript: (script: WxLoginScriptLike) => void
  schedule: (callback: () => void, delayMs: number) => unknown
  cancelSchedule: (handle: unknown) => void
  timeoutMs: number
}

const SCRIPT_STATUS_KEY = 'ecomDesignWxLoginStatus'

/**
 * Creates a single-flight, retryable loader for the external WxLogin SDK.
 * Every wait has a deadline so an already-fired script event can never leave
 * the login view pending forever.
 */
export function createWxLoginScriptLoader(options: WxLoginScriptLoaderOptions): () => Promise<void> {
  let inFlight: Promise<void> | undefined

  return function loadWxLoginScript(): Promise<void> {
    if (typeof options.getConstructor() === 'function') return Promise.resolve()
    if (inFlight) return inFlight

    const attempt = new Promise<void>((resolve, reject) => {
      let script = options.findScript()
      const existingStatus = script?.dataset[SCRIPT_STATUS_KEY]

      // A completed script without WxLogin, or a previously failed script, is unusable.
      if (script && existingStatus && existingStatus !== 'loading') {
        script.remove()
        script = null
      }

      const created = !script
      script ||= options.createScript()
      script.dataset[SCRIPT_STATUS_KEY] = 'loading'

      let settled = false

      const cleanup = () => {
        script?.removeEventListener('load', onLoad)
        script?.removeEventListener('error', onError)
        options.cancelSchedule(timeoutHandle)
      }
      const fail = (message: string) => {
        if (settled) return
        settled = true
        cleanup()
        if (script) {
          script.dataset[SCRIPT_STATUS_KEY] = 'error'
          script.remove()
        }
        reject(new Error(message))
      }
      const onLoad = () => {
        if (settled) return
        if (typeof options.getConstructor() !== 'function') {
          fail('微信二维码组件不可用，请刷新重试')
          return
        }
        settled = true
        if (script) script.dataset[SCRIPT_STATUS_KEY] = 'loaded'
        cleanup()
        resolve()
      }
      const onError = () => fail('微信二维码组件加载失败，请检查网络后重试')

      script.addEventListener('load', onLoad, { once: true })
      script.addEventListener('error', onError, { once: true })
      const timeoutHandle = options.schedule(
        () => fail('微信二维码组件加载超时，请刷新重试'),
        options.timeoutMs,
      )

      if (created) {
        try {
          options.appendScript(script)
        } catch {
          fail('微信二维码组件加载失败，请刷新重试')
        }
      }
    })

    const wrappedAttempt = attempt.finally(() => {
      if (inFlight === wrappedAttempt) inFlight = undefined
    })
    inFlight = wrappedAttempt
    return wrappedAttempt
  }
}

export interface WechatQrFrameLike {
  addEventListener: (type: 'load', listener: () => void, options?: { once?: boolean }) => void
  removeEventListener: (type: 'load', listener: () => void) => void
}

interface WechatQrReadinessOptions {
  findFrame: () => WechatQrFrameLike | null
  observeMutations: (callback: () => void) => () => void
  schedule: (callback: () => void, delayMs: number) => unknown
  cancelSchedule: (handle: unknown) => void
  isCurrent: () => boolean
  onReady: () => void
  onTimeout: () => void
  iframeInsertTimeoutMs: number
  frameLoadTimeoutMs: number
  revealDelayMs: number
}

/**
 * Waits for WxLogin to insert an iframe, then for its load event. A short
 * frame-load fallback handles cached iframes whose load event fired before the
 * listener was attached. Missing iframe insertion becomes a visible retryable
 * error instead of an endless loading mask.
 */
export function observeWechatQrReadiness(options: WechatQrReadinessOptions): () => void {
  let settled = false
  let frame: WechatQrFrameLike | null = null
  let stopObserving: (() => void) | undefined
  let insertTimer: unknown
  let loadTimer: unknown
  let revealTimer: unknown

  const cleanupResources = () => {
    stopObserving?.()
    stopObserving = undefined
    if (frame) frame.removeEventListener('load', scheduleReveal)
    if (insertTimer !== undefined) options.cancelSchedule(insertTimer)
    if (loadTimer !== undefined) options.cancelSchedule(loadTimer)
    if (revealTimer !== undefined) options.cancelSchedule(revealTimer)
    insertTimer = undefined
    loadTimer = undefined
    revealTimer = undefined
  }
  const finishReady = () => {
    if (settled || !options.isCurrent()) return
    settled = true
    cleanupResources()
    options.onReady()
  }
  const scheduleReveal = () => {
    if (settled || revealTimer !== undefined) return
    revealTimer = options.schedule(finishReady, options.revealDelayMs)
  }
  const bindFrame = () => {
    if (settled || frame || !options.isCurrent()) return
    const candidate = options.findFrame()
    if (!candidate) return
    frame = candidate
    stopObserving?.()
    stopObserving = undefined
    if (insertTimer !== undefined) options.cancelSchedule(insertTimer)
    insertTimer = undefined
    frame.addEventListener('load', scheduleReveal, { once: true })
    loadTimer = options.schedule(scheduleReveal, options.frameLoadTimeoutMs)
  }

  bindFrame()
  if (!frame) {
    stopObserving = options.observeMutations(bindFrame)
    // Close the race where insertion happened between the first lookup and observer setup.
    bindFrame()
    if (!frame) {
      insertTimer = options.schedule(() => {
        if (settled || !options.isCurrent()) return
        settled = true
        cleanupResources()
        options.onTimeout()
      }, options.iframeInsertTimeoutMs)
    }
  }

  return () => {
    if (settled) return
    settled = true
    cleanupResources()
  }
}
