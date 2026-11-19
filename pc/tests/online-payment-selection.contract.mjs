import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import {
  createOnlinePaymentCoordinator,
  recoverFailedProviderSelection,
} from '../src/lib/onlinePaymentCoordinator.ts'

function deferred() {
  let resolve
  const promise = new Promise((done) => { resolve = done })
  return { promise, resolve }
}

async function latestSelectionScenario(sequence) {
  const preparation = deferred()
  const selected = []
  const started = []
  let prepareCalls = 0
  let selectable = true
  const coordinator = createOnlinePaymentCoordinator({
    canSelect: () => selectable,
    select: (payWay) => selected.push(payWay),
    prepare: async () => {
      prepareCalls += 1
      return preparation.promise
    },
    start: async (payWay) => {
      selectable = false
      started.push(payWay)
    },
  })

  const requests = sequence.map((payWay) => coordinator.request(payWay))
  preparation.resolve(true)
  await Promise.all(requests)
  return { selected, started, prepareCalls, coordinator, setSelectable: (value) => { selectable = value } }
}

const wechatToAlipay = await latestSelectionScenario([2, 3])
assert.deepEqual(wechatToAlipay.selected, [2, 3], '微信准备期间点击支付宝必须立即更新选中态')
assert.deepEqual(wechatToAlipay.started, [3], '微信→支付宝只允许为最后选择的支付宝发起 prepay')
assert.equal(wechatToAlipay.prepareCalls, 1, '快速切换必须复用一次订单与支付方式准备')

const alipayToWechat = await latestSelectionScenario([3, 2])
assert.deepEqual(alipayToWechat.selected, [3, 2], '支付宝准备期间点击微信必须立即更新选中态')
assert.deepEqual(alipayToWechat.started, [2], '支付宝→微信只允许为最后选择的微信发起 prepay')

const repeated = await latestSelectionScenario([2, 2, 3, 2, 3])
assert.deepEqual(repeated.started, [3], '连续点击无论次数多少都只能发起一次最后渠道的 prepay')
assert.equal(repeated.prepareCalls, 1, '连续点击不得重复创建订单或加载支付方式')

const oldPreparation = deferred()
const newPreparation = deferred()
const resetStarts = []
let resetPrepareCalls = 0
const resetCoordinator = createOnlinePaymentCoordinator({
  canSelect: () => true,
  select: () => {},
  prepare: async () => {
    resetPrepareCalls += 1
    await (resetPrepareCalls === 1 ? oldPreparation.promise : newPreparation.promise)
    return true
  },
  start: async (payWay) => { resetStarts.push(payWay) },
})
const staleRequest = resetCoordinator.request(2)
resetCoordinator.reset()
const freshRequest = resetCoordinator.request(3)
assert.equal(resetPrepareCalls, 2, 'reset 后的新选择必须启动独立准备，不得挂到旧 Promise')
oldPreparation.resolve(true)
await staleRequest
assert.deepEqual(resetStarts, [], 'reset 前的旧准备完成后必须失效，不得发起任何 provider prepay')
newPreparation.resolve(true)
await freshRequest
assert.deepEqual(resetStarts, [3], '快速重开后只允许新轮次最后选择的支付宝生效')

let providerLockedAfterFailure = true
let failureResetCalls = 0
assert.equal(recoverFailedProviderSelection({
  hasQrCode: () => false,
  unlock: () => { providerLockedAfterFailure = false },
  reset: () => { failureResetCalls += 1 },
}), true, '普通 prepay/二维码生成失败必须进入可重试状态')
assert.equal(providerLockedAfterFailure, false, '普通失败后支付渠道锁必须释放')
assert.equal(failureResetCalls, 1, '普通失败后必须重置选择协调器')

let qrUnlockCalls = 0
assert.equal(recoverFailedProviderSelection({
  hasQrCode: () => true,
  unlock: () => { qrUnlockCalls += 1 },
  reset: () => { failureResetCalls += 1 },
}), false, '已有可付款二维码时不得解除 provider 锁')
assert.equal(qrUnlockCalls, 0, '已有二维码时不得切换支付渠道')

let retryProviderLocked = false
let failFirstProviderAttempt = true
const retryStarts = []
let retryCoordinator
retryCoordinator = createOnlinePaymentCoordinator({
  canSelect: () => !retryProviderLocked,
  select: () => {},
  prepare: async () => true,
  start: async (payWay) => {
    retryProviderLocked = true
    retryStarts.push(payWay)
    if (!failFirstProviderAttempt) return
    failFirstProviderAttempt = false
    recoverFailedProviderSelection({
      hasQrCode: () => false,
      unlock: () => { retryProviderLocked = false },
      reset: () => retryCoordinator.reset(),
    })
  },
})
await retryCoordinator.request(2)
assert.equal(retryProviderLocked, false, '微信 provider 普通失败后必须立即恢复可选择状态')
await retryCoordinator.request(3)
assert.deepEqual(retryStarts, [2, 3], '微信失败解锁后支付宝必须能在同一弹窗重新发起')
assert.equal(retryProviderLocked, true, '支付宝 provider 已发起后必须重新进入安全锁定状态')

const providerStarted = deferred()
const lockedSelections = []
const lockedStarts = []
let providerLocked = false
const lockedCoordinator = createOnlinePaymentCoordinator({
  canSelect: () => !providerLocked,
  select: (payWay) => lockedSelections.push(payWay),
  prepare: async () => true,
  start: async (payWay) => {
    providerLocked = true
    lockedStarts.push(payWay)
    await providerStarted.promise
  },
})
const firstStart = lockedCoordinator.request(2)
await new Promise((resolve) => setImmediate(resolve))
await lockedCoordinator.request(3)
assert.deepEqual(lockedSelections, [2], 'provider prepay 发出后不得再切换选中渠道')
assert.deepEqual(lockedStarts, [2], 'provider prepay 发出后不得生成第二个可付款码')
providerStarted.resolve()
await firstStart
await lockedCoordinator.request(3)
assert.deepEqual(lockedStarts, [2], '二维码阶段的渠道锁必须持续到显式重置支付流程')

const accountView = await readFile(new URL('../src/views/AccountView.vue', import.meta.url), 'utf8')
assert.match(accountView, /const onlineProviderLocked = ref\(false\)/, '页面缺少 provider prepay/二维码渠道锁')
assert.match(accountView, /selectedPayWay\.value = payWay[\s\S]{0,160}onlinePayError\.value = ''/, '快速切换必须即时更新选中渠道并清理旧错误')
assert.match(accountView, /onlineProviderLocked\.value = true[\s\S]{0,180}startOnlinePrepay\(/, '必须在调用 provider prepay 前锁定支付渠道')
assert.match(accountView, /reportQrPaymentFailure\(error\)[\s\S]{0,320}recoverFailedProviderSelection\(/, '普通 prepay 或二维码生成失败后没有释放渠道锁')
assert.match(accountView, /const flowVersion = payFlowVersion[\s\S]{0,520}flowVersion !== payFlowVersion/, '关闭弹窗后旧支付准备结果没有按轮次失效')
assert.equal(
  (accountView.match(/:disabled="purchaseSaving \|\| onlinePaying \|\| onlineProviderLocked \|\| Boolean\(payQrDataUrl\)"/g) || []).length,
  2,
  '微信和支付宝按钮在共用准备阶段都必须可切换，在 prepay 后都必须禁用',
)
assert.doesNotMatch(accountView, /if \(onlinePaymentStart\) return onlinePaymentStart/, '旧共享 Promise 早退不得继续吞掉用户的最后选择')

console.log('Online payment selection contract passed: last-selection-wins and provider-lock safety')
