import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { transform } from 'esbuild'

const lifecycleSource = await readFile(new URL('../src/lib/wechatQrLifecycle.ts', import.meta.url), 'utf8')
const transpiled = await transform(lifecycleSource, { loader: 'ts', format: 'esm', target: 'es2022' })
const lifecycle = await import(`data:text/javascript;base64,${Buffer.from(transpiled.code).toString('base64')}`)
const { createWxLoginScriptLoader, observeWechatQrReadiness } = lifecycle

class FakeScheduler {
  nextId = 1
  tasks = new Map()

  schedule = (callback, delayMs) => {
    const id = this.nextId++
    this.tasks.set(id, { callback, delayMs })
    return id
  }

  cancel = (id) => this.tasks.delete(id)

  runDelay(delayMs) {
    const matches = [...this.tasks.entries()].filter(([, task]) => task.delayMs === delayMs)
    for (const [id, task] of matches) {
      if (!this.tasks.delete(id)) continue
      task.callback()
    }
  }
}

class FakeEventTarget {
  dataset = {}
  removed = false
  listeners = { load: new Set(), error: new Set() }

  addEventListener(type, listener) {
    this.listeners[type].add(listener)
  }

  removeEventListener(type, listener) {
    this.listeners[type].delete(listener)
  }

  remove() {
    this.removed = true
  }

  emit(type) {
    for (const listener of this.listeners[type]) listener()
  }
}

function createLoaderHarness(existingScript = null) {
  const scheduler = new FakeScheduler()
  const state = { constructor: undefined, current: existingScript, appended: [] }
  const load = createWxLoginScriptLoader({
    getConstructor: () => state.constructor,
    findScript: () => state.current && !state.current.removed ? state.current : null,
    createScript: () => new FakeEventTarget(),
    appendScript: (script) => {
      state.current = script
      state.appended.push(script)
    },
    schedule: scheduler.schedule,
    cancelSchedule: scheduler.cancel,
    timeoutMs: 100,
  })
  return { load, scheduler, state }
}

// Cold load is single-flight and resolves only after the SDK constructor exists.
{
  const { load, state } = createLoaderHarness()
  const first = load()
  const duplicate = load()
  assert.equal(first, duplicate, '同时刷新必须共用同一个 SDK 加载 Promise')
  assert.equal(state.appended.length, 1, '冷加载只能插入一个 SDK script')
  state.constructor = function WxLogin() {}
  state.current.emit('load')
  await first
  assert.equal(state.current.dataset.ecomDesignWxLoginStatus, 'loaded')
}

// An already-completed script is resolved synchronously from the existing constructor.
{
  const existing = new FakeEventTarget()
  existing.dataset.ecomDesignWxLoginStatus = 'loaded'
  const { load, state } = createLoaderHarness(existing)
  state.constructor = function WxLogin() {}
  await load()
  assert.equal(state.appended.length, 0, '已有可用 SDK 时不得重复插入 script')
}

// Existing failed/loaded-but-unusable scripts are replaced, while a loading script is reused.
for (const status of ['error', 'loaded']) {
  const existing = new FakeEventTarget()
  existing.dataset.ecomDesignWxLoginStatus = status
  const { load, state } = createLoaderHarness(existing)
  const promise = load()
  assert.equal(existing.removed, true, `${status} script 必须被替换`)
  assert.equal(state.appended.length, 1)
  state.constructor = function WxLogin() {}
  state.current.emit('load')
  await promise
}
{
  const loading = new FakeEventTarget()
  loading.dataset.ecomDesignWxLoginStatus = 'loading'
  const { load, state } = createLoaderHarness(loading)
  const promise = load()
  assert.equal(state.appended.length, 0, '仍在加载的现有 script 必须复用')
  state.constructor = function WxLogin() {}
  loading.emit('load')
  await promise
}

// Network error and missed/already-fired events reject within a deadline and remain retryable.
for (const failure of ['error', 'timeout']) {
  const { load, scheduler, state } = createLoaderHarness()
  const failed = load()
  if (failure === 'error') state.current.emit('error')
  else scheduler.runDelay(100)
  await assert.rejects(failed, /失败|超时/)
  const retry = load()
  assert.equal(state.appended.length, 2, `${failure} 后必须能创建新 script 重试`)
  state.constructor = function WxLogin() {}
  state.current.emit('load')
  await retry
}

function createReadinessHarness(initialFrame = null) {
  const scheduler = new FakeScheduler()
  const state = {
    frame: initialFrame,
    current: true,
    ready: 0,
    timeout: 0,
    observer: undefined,
    observerStopped: 0,
  }
  const cancel = observeWechatQrReadiness({
    findFrame: () => state.frame,
    observeMutations: (callback) => {
      state.observer = callback
      return () => { state.observerStopped += 1 }
    },
    schedule: scheduler.schedule,
    cancelSchedule: scheduler.cancel,
    isCurrent: () => state.current,
    onReady: () => { state.ready += 1 },
    onTimeout: () => { state.timeout += 1 },
    iframeInsertTimeoutMs: 800,
    frameLoadTimeoutMs: 250,
    revealDelayMs: 18,
  })
  return { cancel, scheduler, state }
}

// Late iframe insertion followed by load reveals exactly once.
{
  const { scheduler, state } = createReadinessHarness()
  state.frame = new FakeEventTarget()
  state.observer()
  state.frame.emit('load')
  scheduler.runDelay(18)
  assert.equal(state.ready, 1)
  assert.equal(state.timeout, 0)
  scheduler.runDelay(250)
  scheduler.runDelay(800)
  assert.equal(state.ready, 1, 'load 与兜底计时器竞态不得重复显示')
}

// A cached iframe with a missed load event is revealed by the bounded fallback.
{
  const frame = new FakeEventTarget()
  const { scheduler, state } = createReadinessHarness(frame)
  scheduler.runDelay(250)
  scheduler.runDelay(18)
  assert.equal(state.ready, 1)
  assert.equal(state.timeout, 0)
}

// No iframe becomes a retryable timeout instead of a permanent loading mask.
{
  const { scheduler, state } = createReadinessHarness()
  scheduler.runDelay(800)
  assert.equal(state.ready, 0)
  assert.equal(state.timeout, 1)
}

// Cancellation/refresh invalidates the old round; its late events cannot reveal the new QR.
{
  const old = createReadinessHarness()
  const oldFrame = new FakeEventTarget()
  old.state.frame = oldFrame
  old.state.observer()
  old.cancel()
  oldFrame.emit('load')
  old.scheduler.runDelay(18)
  old.scheduler.runDelay(250)
  old.scheduler.runDelay(800)
  assert.equal(old.state.ready, 0)
  assert.equal(old.state.timeout, 0)

  const freshFrame = new FakeEventTarget()
  const fresh = createReadinessHarness(freshFrame)
  freshFrame.emit('load')
  fresh.scheduler.runDelay(18)
  assert.equal(fresh.state.ready, 1, '刷新后的新轮次必须正常显示')
}

console.log('WeChat QR lifecycle contracts passed: SDK races, bounded iframe readiness, retries and stale-round cancellation')
