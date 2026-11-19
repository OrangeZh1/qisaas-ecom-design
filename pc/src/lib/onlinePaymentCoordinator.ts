export type OnlinePayWayId = 2 | 3

export interface OnlinePaymentCoordinatorOptions {
  canSelect: () => boolean
  select: (payWay: OnlinePayWayId) => void
  prepare: () => Promise<boolean>
  start: (payWay: OnlinePayWayId) => Promise<void>
}

export interface OnlinePaymentCoordinator {
  request: (payWay: OnlinePayWayId) => Promise<void>
  reset: () => void
}

export interface FailedProviderSelectionRecovery {
  hasQrCode: () => boolean
  unlock: () => void
  reset: () => void
}

/**
 * A failed provider attempt must not leave the payment choices permanently
 * locked. A rendered QR code is the boundary after which the provider stays
 * fixed; before that boundary the user may safely retry/select another way.
 */
export function recoverFailedProviderSelection(options: FailedProviderSelectionRecovery): boolean {
  if (options.hasQrCode()) return false
  options.unlock()
  options.reset()
  return true
}

/**
 * Shares the order/payment-method preparation request while allowing the user
 * to change their preferred online provider. Once preparation finishes, only
 * the most recently selected provider is started.
 */
export function createOnlinePaymentCoordinator(options: OnlinePaymentCoordinatorOptions): OnlinePaymentCoordinator {
  let requestedPayWay: OnlinePayWayId | 0 = 0
  let epoch = 0
  let sharedStart: { epoch: number, promise: Promise<void> } | undefined

  async function request(payWay: OnlinePayWayId): Promise<void> {
    if (!options.canSelect()) return

    const requestEpoch = epoch
    requestedPayWay = payWay
    options.select(payWay)
    if (sharedStart?.epoch === requestEpoch) {
      await sharedStart.promise
      return
    }

    const start = (async () => {
      if (!(await options.prepare())) return
      if (requestEpoch !== epoch) return
      const latestPayWay = requestedPayWay
      if (latestPayWay && requestEpoch === epoch) await options.start(latestPayWay)
    })()
    sharedStart = { epoch: requestEpoch, promise: start }
    try {
      await start
    } finally {
      if (sharedStart?.promise === start) sharedStart = undefined
    }
  }

  function reset(): void {
    epoch += 1
    requestedPayWay = 0
    sharedStart = undefined
  }

  return { request, reset }
}
