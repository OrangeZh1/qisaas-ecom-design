<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import HeroBackdrop from '@/components/home/HeroBackdrop.vue'
import AnnouncementRail from '@/components/home/AnnouncementRail.vue'
import SectionHeading from '@/components/home/SectionHeading.vue'
import StatsStrip from '@/components/home/StatsStrip.vue'
import HomeFooter from '@/components/home/HomeFooter.vue'
import { platformMap } from '@/data/platforms'
import { categoryGroups, categoryMap } from '@/data/categories'
import { buildCreationTools, loadPublicContent, loadShowcaseCases, resolveContentImage, type CreationTool } from '@/services/ecomDesign'
import { PC_HOME_STAT_DEFINITIONS, PC_HOME_WIDGET_NAMES, type PcHomeDecoration, type PcHomeWidget } from '@/data/homeDecoration'
import { usePcHomeDecoration } from '@/composables/usePcHomeDecoration'
import { useCategoryStore } from '@/stores/category'
import type { HomeStat, PlatformSpec, ShowcaseCase } from '@/types'
import { Flip, fontsReady, gsap, prefersReducedMotion, scrollTo, SplitText } from '@/lib/motion'
import { normalizeNavigationLink } from '@/lib/safeUrl'

// ── 选择类目开启创作 ────────────────────────────────────────────────────────
const router = useRouter()
const route = useRoute()
const categoryStore = useCategoryStore()

// 类目固定内置在 PC 应用，避免基础创作入口依赖后台内容配置。
const groupedCategories = ref(
  categoryGroups.map((group) => ({
    ...group,
    items: group.codes.map((code) => categoryMap[code]).filter(Boolean),
  })),
)
const showcaseCases = ref<ShowcaseCase[]>([])
const homeStats = ref<HomeStat[]>([])
const platformLookup = ref<Record<string, PlatformSpec>>({ ...platformMap })
const tools = ref<Array<Pick<CreationTool, 'code' | 'label' | 'icon' | 'to'>>>([])

const { decoration, applyDecoration: applySharedDecoration, loadDecoration } = usePcHomeDecoration()
const isDecorateMode = route.query.mode === 'decorate'
const trustedParentOrigin = (() => {
  if (!isDecorateMode || window.parent === window || !document.referrer) return ''
  try {
    const referrer = new URL(document.referrer)
    return referrer.origin === window.location.origin ? referrer.origin : ''
  } catch {
    return ''
  }
})()
const widgets = computed(() => decoration.value.data)
const pageMeta = computed(() => decoration.value.meta?.[0]?.content || {})
const announcementRailRef = ref<InstanceType<typeof AnnouncementRail> | null>(null)
const setAnnouncementRailRef = (instance: unknown) => {
  const candidate = instance as InstanceType<typeof AnnouncementRail> | null
  announcementRailRef.value = candidate && typeof candidate.move === 'function' ? candidate : null
}
const FIXED_DECORATION_WIDGETS = new Set(['pc-sidebar', 'pc-footer'])
const decorationDragSourceIndex = ref(-1)
const decorationSortActive = ref(false)
const decorationDropTargetIndex = ref(-1)
const decorationDropAfter = ref(false)
let decorationPointerId: number | undefined
let decorationPointerStartX = 0
let decorationPointerStartY = 0
let decorationPointerCurrentX = 0
let decorationGesture: 'pending' | 'sort' | 'announcement' | undefined
let decorationGestureWidgetName = ''

function isRecord(value: unknown): value is Record<string, unknown> {
  return Boolean(value && typeof value === 'object' && !Array.isArray(value))
}

function isDecorationWidgetPayload(value: unknown): value is PcHomeWidget[] {
  return Array.isArray(value)
    && value.length <= 50
    && value.every((item) => (
      isRecord(item)
      && PC_HOME_WIDGET_NAMES.has(String(item.name || ''))
      && isRecord(item.content)
      && (item.styles === undefined || isRecord(item.styles))
    ))
}

function isDecorationMetaPayload(value: unknown): value is PcHomeDecoration['meta'][number] {
  return isRecord(value) && typeof value.name === 'string' && isRecord(value.content)
}

function postDecorationMessage(message: Record<string, unknown>) {
  if (!trustedParentOrigin || window.parent === window) return
  window.parent.postMessage(message, trustedParentOrigin)
}

const widgetByName = (name: string) => widgets.value.find((item) => item.name === name)
const widgetContent = (name: string) => widgetByName(name)?.content || {}
const widgetText = (name: string, key: string) => String(widgetContent(name)[key] || '')
const widgetIndex = (name: string) => widgets.value.findIndex((item) => item.name === name)
const widgetPosition = (widget: PcHomeWidget) => widgets.value.indexOf(widget)
const widgetEnabled = (name: string) => {
  const widget = widgetByName(name)
  return Boolean(widget && Number(widget.content?.enabled ?? 1) === 1)
}
const widgetAttrs = (target: string | PcHomeWidget) => {
  const widget = typeof target === 'string' ? widgetByName(target) : target
  const name = widget?.name || String(target)
  const index = widget ? widgetPosition(widget) : widgetIndex(name)
  const canDrag = isDecorateMode && index >= 0 && !FIXED_DECORATION_WIDGETS.has(name)
  return {
    class: {
      'diy-component-item': isDecorateMode,
      'diy-component-is-dragging': decorationSortActive.value && decorationDragSourceIndex.value === index,
      'diy-component-drop-before': decorationDropTargetIndex.value === index && !decorationDropAfter.value,
      'diy-component-drop-after': decorationDropTargetIndex.value === index && decorationDropAfter.value,
    },
    'data-index': isDecorateMode ? index : undefined,
    style: { order: Math.max(0, index) },
    onPointerdown: canDrag ? (event: PointerEvent) => beginDecorationGesture(event, index, name) : undefined,
    onPointermove: canDrag ? onDecorationPointerMove : undefined,
    onPointerup: canDrag ? onDecorationPointerUp : undefined,
    onPointercancel: canDrag ? onDecorationPointerCancel : undefined,
  }
}
const genericWidgets = computed(() => widgets.value.filter((item) => item.name.startsWith('pc-') && ![
  'pc-sidebar', 'pc-footer', 'pc-hero', 'pc-stats', 'pc-category-nav', 'pc-capability-grid', 'pc-creation-tools', 'pc-skill-tools', 'pc-showcase',
].includes(item.name) && Number(item.content?.enabled ?? 1) === 1))

const applyDecoration = (value: unknown) => {
  if (!applySharedDecoration(value)) return false
  if (!tabs.value.some((item) => item.value === tab.value)) tab.value = 'all'
  return true
}

function resetDecorationGesture() {
  decorationPointerId = undefined
  decorationGesture = undefined
  decorationGestureWidgetName = ''
  decorationDragSourceIndex.value = -1
  decorationSortActive.value = false
  decorationDropTargetIndex.value = -1
  decorationDropAfter.value = false
}

function beginDecorationGesture(event: PointerEvent, index: number, name: string) {
  if (!isDecorateMode || index < 0 || FIXED_DECORATION_WIDGETS.has(name) || event.isPrimary === false) return
  if (event.pointerType === 'mouse' && event.button !== 0) return
  if (name === 'pc-announcement' && event.target !== event.currentTarget) return
  decorationPointerId = event.pointerId
  decorationPointerStartX = event.clientX
  decorationPointerStartY = event.clientY
  decorationPointerCurrentX = event.clientX
  decorationGesture = 'pending'
  decorationGestureWidgetName = name
  decorationDragSourceIndex.value = index
  ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
}

function onDecorationPointerMove(event: PointerEvent) {
  if (decorationPointerId !== event.pointerId || decorationDragSourceIndex.value < 0) return
  const deltaX = event.clientX - decorationPointerStartX
  const deltaY = event.clientY - decorationPointerStartY
  decorationPointerCurrentX = event.clientX

  if (decorationGesture === 'pending') {
    if (Math.max(Math.abs(deltaX), Math.abs(deltaY)) < 8) return
    if (decorationGestureWidgetName === 'pc-announcement' && Math.abs(deltaX) > Math.abs(deltaY) * 1.15) {
      decorationGesture = 'announcement'
    } else if (Math.abs(deltaY) > Math.abs(deltaX)) {
      decorationGesture = 'sort'
      decorationSortActive.value = true
    } else {
      return
    }
  }

  if (decorationGesture === 'announcement') {
    event.preventDefault()
    return
  }
  if (decorationGesture !== 'sort') return

  event.preventDefault()
  const hit = document.elementFromPoint(event.clientX, event.clientY) as HTMLElement | null
  const target = hit?.closest?.('.diy-component-item[data-index]') as HTMLElement | null
  const targetIndex = Number(target?.dataset.index)
  const targetName = Number.isInteger(targetIndex) ? widgets.value[targetIndex]?.name : ''
  if (
    !target
    || !Number.isInteger(targetIndex)
    || targetIndex === decorationDragSourceIndex.value
    || FIXED_DECORATION_WIDGETS.has(targetName)
  ) {
    decorationDropTargetIndex.value = -1
    return
  }
  const rect = target.getBoundingClientRect()
  decorationDropTargetIndex.value = targetIndex
  decorationDropAfter.value = event.clientY > rect.top + rect.height / 2

  if (event.clientY < 72) window.scrollBy({ top: -20, behavior: 'auto' })
  else if (event.clientY > window.innerHeight - 72) window.scrollBy({ top: 20, behavior: 'auto' })
}

function finishDecorationGesture(event: PointerEvent, cancelled: boolean) {
  if (decorationPointerId !== event.pointerId || decorationDragSourceIndex.value < 0) return
  const sourceIndex = decorationDragSourceIndex.value
  const targetIndex = decorationDropTargetIndex.value
  const insertAfter = decorationDropAfter.value
  const gesture = decorationGesture
  const horizontalDistance = decorationPointerCurrentX - decorationPointerStartX
  const target = event.currentTarget as HTMLElement
  if (target.hasPointerCapture?.(event.pointerId)) target.releasePointerCapture(event.pointerId)

  if (!cancelled && gesture === 'announcement' && Math.abs(horizontalDistance) >= 40) {
    announcementRailRef.value?.move(horizontalDistance < 0 ? 1 : -1)
  }

  if (!cancelled && gesture === 'sort' && targetIndex >= 0 && targetIndex !== sourceIndex) {
    let destination = targetIndex + (insertAfter ? 1 : 0)
    if (sourceIndex < destination) destination -= 1
    destination = Math.max(0, Math.min(widgets.value.length - 1, destination))
    if (destination !== sourceIndex) {
      const nextWidgets = JSON.parse(JSON.stringify(widgets.value)) as PcHomeWidget[]
      const [moved] = nextWidgets.splice(sourceIndex, 1)
      nextWidgets.splice(destination, 0, moved)
      applyDecoration({ data: nextWidgets, meta: decoration.value.meta })
      window.setTimeout(() => {
        postDecorationMessage({ type: 'diy-sort', value: nextWidgets, index: destination })
      }, 0)
    }
  }

  resetDecorationGesture()
}

function onDecorationPointerUp(event: PointerEvent) {
  finishDecorationGesture(event, false)
}

function onDecorationPointerCancel(event: PointerEvent) {
  finishDecorationGesture(event, true)
}

const onDecorationMessage = (event: MessageEvent) => {
  if (!isDecorateMode || !trustedParentOrigin || event.source !== window.parent || event.origin !== trustedParentOrigin) return
  if (!isRecord(event.data) || event.data.type !== 'diy-update' || !isDecorationWidgetPayload(event.data.components)) return
  if (event.data.meta !== undefined && !isDecorationMetaPayload(event.data.meta)) return
  applyDecoration({ data: event.data.components, meta: event.data.meta ? [event.data.meta] : [] })
}

onMounted(async () => {
  window.addEventListener('message', onDecorationMessage)
  try {
    await loadDecoration()
  } catch (error) {
    console.warn('[ecom_design] PC 首页装修加载失败，继续使用固定首页。', error)
  } finally {
    if (isDecorateMode) postDecorationMessage({ type: 'diy-init' })
  }
})

onMounted(async () => {
  try {
    const config = await loadPublicContent()
    if (Array.isArray(config.stats)) homeStats.value = config.stats
    if (Array.isArray(config.platforms) && config.platforms.length) {
      platformLookup.value = Object.fromEntries(config.platforms.map((item) => [item.code, item]))
    }
    if (Array.isArray(config.pc_categories) && config.pc_categories.length) {
      groupedCategories.value = config.pc_categories.map((group) => ({
        key: group.code,
        label: group.name,
        icon: group.icon,
        image: resolveContentImage(group.cover),
        codes: group.children.map((item) => item.code),
        items: group.children.map((item) => ({
          code: item.code,
          name: item.name,
          desc: item.description,
          icon: item.icon,
          industry: item.industry_code || undefined,
        })),
      }))
      categoryStore.setCatalog(groupedCategories.value.flatMap((group) => group.items))
    }
    const creationTools = buildCreationTools(config)
    tools.value = creationTools
      .slice(0, 7)
      .map((item) => ({ code: item.code, label: item.label, icon: item.icon, to: item.to }))
    if (creationTools.length > 7) {
      tools.value.push({ code: 'more', label: '更多', icon: 'i-lucide-ellipsis', to: '/tools' })
    }
  } catch (error) {
    tools.value = []
    console.warn('[ecom_design] 公共配置加载失败，为避免显示客户已关闭的功能，本次不展示首页工具入口。', error)
  }
})

function chooseCategory(code: string) {
  categoryStore.select(code)
  router.push('/studio/image')
}

function safeLink(value: unknown): string {
  return normalizeNavigationLink(value)
}

function followLink(value: unknown) {
  const link = safeLink(value)
  if (!link) return
  if (link.startsWith('#')) scrollTo(link, 12)
  else if (link.startsWith('/')) router.push(link)
  else window.open(link, '_blank', 'noopener,noreferrer')
}

function widgetImage(value: unknown): string {
  if (Array.isArray(value)) return resolveContentImage(String(value[0]?.url || value[0] || ''))
  if (value && typeof value === 'object') return resolveContentImage(String((value as { url?: unknown }).url || ''))
  return resolveContentImage(String(value || ''))
}

// 四大能力入口（背景图：public/home/entries/）
const entries = [
  {
    key: 'main',
    label: 'AI 主图',
    desc: '多角度成套商品主图',
    image: '/home/entries/main.png',
    to: '/studio/image',
  },
  {
    key: 'detail',
    label: 'AI 详情页',
    desc: '分段拼接详情长图',
    image: '/home/entries/detail.png',
    to: '/studio/detail',
  },
  {
    key: 'analysis',
    label: '页面分析打分',
    desc: '结构 / 转化 / 品牌六维诊断',
    image: '/home/entries/analysis.png',
    to: '/analysis',
  },
  {
    key: 'replica',
    label: 'AI 竞品复刻',
    desc: '参考图上传接口待接入',
    image: '/home/entries/replica.png',
    to: '/studio/replica',
  },
]

// ── Hero 滚动词（签名动效）──────────────────────────────────────────────────
// 词表：卖家最常要的五类物料；首词兼任 reduced-motion 下的静态展示
const rotatorWords = computed(() => {
  const words = widgetContent('pc-hero').words
  return Array.isArray(words) && words.length ? words.slice(0, 12) : ['爆款主图']
})
const currentRotatorIndex = ref(0)
const currentRotatorWord = computed(() => rotatorWords.value[currentRotatorIndex.value % rotatorWords.value.length])
let rotatorTimer: number | undefined
function startRotator() {
  if (rotatorTimer || prefersReducedMotion()) return
  rotatorTimer = window.setInterval(() => {
    currentRotatorIndex.value = (currentRotatorIndex.value + 1) % rotatorWords.value.length
  }, 2400)
}

// ── Hero 入场（SplitText 依赖字体度量，须等 fontsReady 后创建） ────────────
const heroRef = ref<HTMLElement | null>(null)
let heroCtx: gsap.Context | undefined

onMounted(async () => {
  const heroEl = heroRef.value
  if (!heroEl) return
  const heroTargets = heroEl.querySelectorAll(
    '.hero-badge, .hero-lead, .hero-title, .hero-sub, .hero-cta',
  )
  // 首帧前同步预隐藏：否则慢网络下 hero 以回退字体完整可见数秒，
  // 字体兑现后又被 from() 置零重播，出现「已读内容闪没再入场」
  if (!prefersReducedMotion()) gsap.set(heroTargets, { opacity: 0 })
  // 字体最多等 800ms：SplitText 需要字体度量，但标题以中文为主（Inter 不含 CJK），
  // 超时后用回退字体度量入场，代价可忽略；不能让 hero 一直隐藏等字体
  await Promise.race([fontsReady(), new Promise((r) => setTimeout(r, 800))])
  // 等字体期间可能已切走路由（unmount 后模板 ref 置 null）
  if (!heroRef.value) return
  heroCtx = gsap.context(() => {
    const mm = gsap.matchMedia()
    mm.add('(prefers-reduced-motion: no-preference)', () => {
      // 预隐藏交还给 from() 的 immediateRender 接管（from 的终值取当前值，须先复原）
      gsap.set(heroTargets, { clearProps: 'opacity' })
      // 主行只拆静态文字：滚动词容器自带 overflow 遮罩、走整体滑入，不参与字符级拆分
      const split = SplitText.create('.hero-title-static', { type: 'chars', mask: 'chars' })
      const tl = gsap.timeline({
        onComplete: () => {
          // 播完还原 DOM，避免残留 span 影响文本选中/换行；随后开启单节点文字轮播
          split.revert()
          startRotator()
        },
      })
      tl.from('.hero-badge', { autoAlpha: 0, y: 8, duration: 0.5 })
        .from('.hero-lead', { autoAlpha: 0, y: 10, duration: 0.5 }, '-=0.3')
        .from(split.chars, { yPercent: 110, duration: 0.4, stagger: 0.035 }, '-=0.25')
      tl.from('.hero-rotator', { yPercent: 110, autoAlpha: 0, duration: 0.5 }, '-=0.2').from(
        '.hero-underline',
        { scaleX: 0, transformOrigin: 'left center', duration: 0.5 },
        '<0.1',
      )
      tl.from('.hero-sub', { autoAlpha: 0, y: 8, duration: 0.5 }, '-=0.3').from(
        '.hero-cta',
        { autoAlpha: 0, y: 8, duration: 0.5 },
        '-=0.35',
      )
      // 中途卸载/媒体条件变化时兜底还原（已 revert 过则为无害空操作）
      return () => split.revert()
    })
    // 等待期间系统切到 reduced-motion：解除预隐藏，Hero 静态直接可见（固定显示首词，不循环）
    mm.add('(prefers-reduced-motion: reduce)', () => {
      gsap.set(heroTargets, { clearProps: 'opacity' })
    })
  }, heroRef.value)
})

onUnmounted(() => {
  window.removeEventListener('message', onDecorationMessage)
  heroCtx?.revert()
  if (rotatorTimer) window.clearInterval(rotatorTimer)
})

// ── 光标聚光 spotlight：能力卡 / 工具卡跟随光标的径向高光（仅精准指针设备）──
const entriesGridRef = ref<HTMLElement | null>(null)
const toolsGridRef = ref<HTMLElement | null>(null)
let fxCtx: gsap.Context | undefined

/**
 * 在网格容器上委托 pointermove，把光标相对卡片的坐标写进卡片的 --mx/--my。
 * quickSetter 按卡缓存，规避高频 move 里的重复创建；返回解绑函数供 matchMedia 清理。
 */
function attachSpotlight(container: HTMLElement): () => void {
  const setters = new WeakMap<HTMLElement, { x: (v: number) => void; y: (v: number) => void }>()
  const onMove = (e: PointerEvent) => {
    const card = (e.target as HTMLElement | null)?.closest<HTMLElement>('[data-spotlight]')
    if (!card || !container.contains(card)) return
    let s = setters.get(card)
    if (!s) {
      s = {
        x: gsap.quickSetter(card, '--mx', 'px') as (v: number) => void,
        y: gsap.quickSetter(card, '--my', 'px') as (v: number) => void,
      }
      setters.set(card, s)
    }
    const rect = card.getBoundingClientRect()
    s.x(e.clientX - rect.left)
    s.y(e.clientY - rect.top)
  }
  container.addEventListener('pointermove', onMove)
  return () => container.removeEventListener('pointermove', onMove)
}

onMounted(() => {
  fxCtx = gsap.context(() => {
    const mm = gsap.matchMedia()
    // 只在 (pointer:fine) 生效：触屏没有「跟随光标」概念，也省掉无谓监听
    mm.add('(pointer: fine)', () => {
      const containers = [entriesGridRef.value, toolsGridRef.value].filter(
        (c): c is HTMLElement => !!c,
      )
      const cleanups = containers.map(attachSpotlight)
      return () => cleanups.forEach((fn) => fn())
    })
  })
})

onUnmounted(() => {
  fxCtx?.revert()
})

// ── 精选案例 ───────────────────────────────────────────────────────────────
const allTabs = [
  { label: '商品主图', value: 'main' },
  { label: '详情页', value: 'detail' },
  { label: '营销海报', value: 'poster' },
  { label: '活动 Banner', value: 'banner' },
  { label: '社媒配图', value: 'social' },
  { label: '视频封面', value: 'video_cover' },
]
const tabs = computed(() => {
  const selected = widgetContent('pc-showcase').case_types
  const visibleTabs = Array.isArray(selected) && selected.length
    ? allTabs.filter((item) => selected.includes(item.value))
    : allTabs
  return [{ label: '全部', value: 'all' }, ...visibleTabs]
})
const tab = ref('all')
const tablistRef = ref<HTMLElement | null>(null)
function onTabKeydown(e: KeyboardEvent, index: number) {
  if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') return
  e.preventDefault()
  const dir = e.key === 'ArrowRight' ? 1 : -1
  const next = (index + dir + tabs.value.length) % tabs.value.length
  setTab(tabs.value[next].value)
  const btns = tablistRef.value?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
  btns?.[next]?.focus()
}

const platformFilter = ref('all')
const showcaseDisplayMode = computed(() => (
  widgetContent('pc-showcase').display_mode === 'waterfall' ? 'waterfall' : 'normal'
))
const showcasePage = ref(0)
const showcaseTotal = ref(0)
const showcaseHasMore = ref(true)
const showcaseLoading = ref(false)
const showcaseError = ref('')
const showcaseAvailablePlatformCodes = ref<string[]>([])
const showcaseSentinelRef = ref<HTMLElement | null>(null)
const WATERFALL_PAGE_SIZE = 12
let showcaseRequestVersion = 0
let showcaseAbortController: AbortController | undefined
let showcaseObserver: IntersectionObserver | undefined

const allowedShowcaseCaseTypes = computed(() => {
  const selected = widgetContent('pc-showcase').case_types
  return Array.isArray(selected) ? selected.map(String).filter(Boolean) : []
})
const allowedShowcasePlatformCodes = computed(() => {
  const selected = widgetContent('pc-showcase').platform_codes
  return Array.isArray(selected) ? selected.map(String).filter(Boolean) : []
})
const normalShowcaseLimit = computed(() => (
  Math.max(1, Math.min(30, Number(widgetContent('pc-showcase').limit || 20)))
))
const showcaseQueryKey = computed(() => JSON.stringify({
  mode: showcaseDisplayMode.value,
  limit: normalShowcaseLimit.value,
  allowedTypes: allowedShowcaseCaseTypes.value,
  type: tab.value,
  allowedPlatforms: allowedShowcasePlatformCodes.value,
  platform: platformFilter.value,
}))

// 平台筛选项由分页接口返回的轻量聚合字段提供，不再依赖 init 下载全量案例。
const filterPlatforms = computed(() => ['all', ...showcaseAvailablePlatformCodes.value])
watch(filterPlatforms, (platforms) => {
  if (!platforms.includes(platformFilter.value)) platformFilter.value = 'all'
})

const gallery = computed(() => showcaseCases.value)

function disconnectShowcaseObserver() {
  showcaseObserver?.disconnect()
  showcaseObserver = undefined
}

function connectShowcaseObserver() {
  disconnectShowcaseObserver()
  if (
    showcaseDisplayMode.value !== 'waterfall'
    || !showcaseSentinelRef.value
    || !showcaseHasMore.value
    || showcaseError.value
  ) return
  showcaseObserver = new IntersectionObserver((entries) => {
    if (entries.some((entry) => entry.isIntersecting)) void loadNextShowcasePage()
  }, { rootMargin: '600px 0px' })
  showcaseObserver.observe(showcaseSentinelRef.value)
}

async function loadNextShowcasePage() {
  const isWaterfall = showcaseDisplayMode.value === 'waterfall'
  if (
    showcaseLoading.value
    || (isWaterfall && !showcaseHasMore.value)
  ) return
  const version = showcaseRequestVersion
  showcaseLoading.value = true
  showcaseError.value = ''
  disconnectShowcaseObserver()
  showcaseAbortController = new AbortController()
  try {
    const result = await loadShowcaseCases({
      pageNo: isWaterfall ? showcasePage.value + 1 : 1,
      pageSize: isWaterfall ? WATERFALL_PAGE_SIZE : normalShowcaseLimit.value,
      caseTypes: allowedShowcaseCaseTypes.value,
      type: tab.value === 'all' ? undefined : tab.value,
      platformCodes: allowedShowcasePlatformCodes.value,
      platform: platformFilter.value === 'all' ? undefined : platformFilter.value,
    }, showcaseAbortController.signal)
    if (version !== showcaseRequestVersion) return
    showcaseAvailablePlatformCodes.value = result.availablePlatformCodes
    if (isWaterfall) {
      const existing = new Set(showcaseCases.value.map((item) => item.code))
      showcaseCases.value.push(...result.lists.filter((item) => !existing.has(item.code)))
    } else {
      showcaseCases.value = result.lists
    }
    showcasePage.value = result.pageNo
    showcaseTotal.value = result.count
    showcaseHasMore.value = result.more
  } catch (error) {
    if (error instanceof DOMException && error.name === 'AbortError') return
    if (version !== showcaseRequestVersion) return
    showcaseError.value = error instanceof Error ? error.message : '案例加载失败'
  } finally {
    if (version === showcaseRequestVersion) showcaseLoading.value = false
    await nextTick()
    if (version === showcaseRequestVersion) {
      connectShowcaseMasonry()
      connectShowcaseObserver()
    }
  }
}

function resetShowcase() {
  showcaseRequestVersion += 1
  showcaseAbortController?.abort()
  disconnectShowcaseObserver()
  showcaseCases.value = []
  showcasePage.value = 0
  showcaseTotal.value = 0
  showcaseHasMore.value = true
  showcaseLoading.value = false
  showcaseError.value = ''
  void loadNextShowcasePage()
}

watch(showcaseQueryKey, resetShowcase, { flush: 'post' })

onMounted(() => {
  resetShowcase()
})

onUnmounted(() => {
  showcaseRequestVersion += 1
  showcaseAbortController?.abort()
  disconnectShowcaseObserver()
  disconnectShowcaseMasonry()
})

function caseDetailTarget(item: ShowcaseCase) {
  return { name: 'case-detail', params: { code: item.code } }
}

const visibleStats = computed(() => {
  const content = widgetContent('pc-stats')
  const rawKeys = content.metric_keys
  const selectedKeys = Array.isArray(rawKeys)
    ? [...new Set(rawKeys.map(String))]
    : PC_HOME_STAT_DEFINITIONS.map((item) => item.key)
  const rawSettings = isRecord(content.metric_settings) ? content.metric_settings : {}
  return selectedKeys
    .map((key) => {
      const definitionIndex = PC_HOME_STAT_DEFINITIONS.findIndex((item) => item.key === key)
      if (definitionIndex < 0) return null
      const definition = PC_HOME_STAT_DEFINITIONS[definitionIndex]
      const automatic = homeStats.value[definitionIndex] || {
        label: definition.label, value: 0, suffix: '', unit: definition.unit,
      }
      const candidate = rawSettings[key]
      const setting = isRecord(candidate) ? candidate : {}
      const customValue = Number(setting.value)
      return {
        ...automatic,
        label: String(setting.label || automatic.label || definition.label).trim().slice(0, 24) || definition.label,
        value: setting.mode === 'custom' && Number.isFinite(customValue)
          ? Math.max(0, Math.min(999999999, Math.round(customValue)))
          : Number(automatic.value || 0),
        unit: typeof setting.unit === 'string' ? setting.unit.trim().slice(0, 8) : automatic.unit,
      } satisfies HomeStat
    })
    .filter((item): item is HomeStat => Boolean(item))
    .slice(0, 4)
})

const visibleCategoryGroups = computed(() => {
  const selected = widgetContent('pc-category-nav').category_codes
  if (!Array.isArray(selected) || !selected.length) return groupedCategories.value
  return selected
    .map((code) => groupedCategories.value.find((group) => group.key === code))
    .filter((group): group is (typeof groupedCategories.value)[number] => Boolean(group))
})

const visibleEntries = computed(() => {
  const content = widgetContent('pc-capability-grid')
  const settings: Record<string, unknown> = isRecord(content.entry_settings)
    ? content.entry_settings
    : {}
  const selected = widgetContent('pc-capability-grid').entry_keys
  const keys = Array.isArray(selected) && selected.length ? selected : entries.map((entry) => entry.key)
  return keys
    .map((key) => entries.find((entry) => entry.key === key))
    .filter((entry): entry is (typeof entries)[number] => Boolean(entry))
    .map((entry) => {
      const candidate = settings[entry.key]
      const setting = isRecord(candidate) ? candidate : {}
      return {
        ...entry,
        image: widgetImage(setting.image) || widgetImage(entry.image),
        categoryCode: String(setting.category_code || ''),
      }
    })
})

function openCapability(entry: (typeof visibleEntries.value)[number]) {
  if (entry.categoryCode) categoryStore.select(entry.categoryCode)
  router.push(entry.to)
}

const visibleTools = computed(() => {
  const content = widgetContent('pc-creation-tools')
  const selected = content.tool_codes
  const list = Array.isArray(selected) && selected.length
    ? selected
        .map((code) => tools.value.find((tool) => tool.code === code))
        .filter((tool): tool is (typeof tools.value)[number] => Boolean(tool))
    : tools.value
  return list.slice(0, Math.max(1, Math.min(16, Number(content.limit || 8))))
})

// ── 筛选切换 Flip 过渡（absolute 接管定位，离场/入场交叉淡化） ───────────
const galleryRef = ref<HTMLElement | null>(null)
const showcaseMasonryCards = new Set<HTMLElement>()
let showcaseMasonryObserver: ResizeObserver | undefined
let showcaseMasonryResizeFrame: number | undefined

function updateShowcaseMasonryCard(card: HTMLElement) {
  if (showcaseDisplayMode.value !== 'waterfall') return
  const image = card.querySelector<HTMLImageElement>('img')
  if (!image?.naturalWidth) {
    if (!card.style.gridRowEnd) card.style.gridRowEnd = 'span 28'
    return
  }
  const naturalDisplayHeight = card.clientWidth * image.naturalHeight / image.naturalWidth
  const maxPreviewHeight = Math.min(520, Math.max(360, window.innerHeight * .62))
  const isLongPreview = naturalDisplayHeight > maxPreviewHeight
  const imageHeight = isLongPreview ? maxPreviewHeight : naturalDisplayHeight
  image.style.height = isLongPreview ? `${Math.round(maxPreviewHeight)}px` : ''
  image.style.objectFit = isLongPreview ? 'cover' : ''
  image.style.objectPosition = isLongPreview ? 'top' : ''
  card.classList.toggle('is-long-preview', isLongPreview)
  const span = Math.max(1, Math.ceil((imageHeight + 16) / 8))
  const next = `span ${span}`
  if (card.style.gridRowEnd !== next) card.style.gridRowEnd = next
}

function disconnectShowcaseMasonry() {
  showcaseMasonryObserver?.disconnect()
  showcaseMasonryObserver = undefined
  showcaseMasonryCards.forEach((card) => {
    card.style.gridRowEnd = ''
    card.classList.remove('is-long-preview')
    const image = card.querySelector<HTMLImageElement>('img')
    if (image) {
      image.style.height = ''
      image.style.objectFit = ''
      image.style.objectPosition = ''
    }
  })
  showcaseMasonryCards.clear()
}

function connectShowcaseMasonry() {
  disconnectShowcaseMasonry()
  if (showcaseDisplayMode.value !== 'waterfall' || !galleryRef.value) return
  showcaseMasonryObserver = new ResizeObserver((entries) => {
    entries.forEach((entry) => updateShowcaseMasonryCard(entry.target as HTMLElement))
  })
  galleryRef.value.querySelectorAll<HTMLElement>('.pc-showcase-waterfall-card').forEach((card) => {
    showcaseMasonryCards.add(card)
    showcaseMasonryObserver?.observe(card)
    updateShowcaseMasonryCard(card)
  })
}

function onShowcaseImageLoad(event: Event) {
  const card = (event.currentTarget as HTMLElement).closest<HTMLElement>('.pc-showcase-waterfall-card')
  if (card) updateShowcaseMasonryCard(card)
}

function onShowcaseViewportResize() {
  if (showcaseMasonryResizeFrame !== undefined) window.cancelAnimationFrame(showcaseMasonryResizeFrame)
  showcaseMasonryResizeFrame = window.requestAnimationFrame(() => {
    showcaseMasonryResizeFrame = undefined
    showcaseMasonryCards.forEach(updateShowcaseMasonryCard)
  })
}

onMounted(() => window.addEventListener('resize', onShowcaseViewportResize, { passive: true }))
onUnmounted(() => {
  window.removeEventListener('resize', onShowcaseViewportResize)
  if (showcaseMasonryResizeFrame !== undefined) window.cancelAnimationFrame(showcaseMasonryResizeFrame)
})

watch(
  [() => gallery.value.length, showcaseDisplayMode, () => Number(widgetContent('pc-showcase').columns || 5)],
  async () => {
    await nextTick()
    connectShowcaseMasonry()
  },
  { flush: 'post' },
)

async function flipGallery(mutate: () => void) {
  const container = galleryRef.value
  if (!container || prefersReducedMotion() || showcaseDisplayMode.value === 'waterfall') {
    mutate()
    return
  }
  const state = Flip.getState(Array.from(container.children))
  // absolute:true 期间全部卡片脱离文档流，grid 容器会塌为 0 高——文档高度骤减
  // 会让页底的滚动位置被钳制跳动，动画期间锁定容器高度
  container.style.minHeight = `${container.offsetHeight}px`
  mutate()
  await nextTick()
  Flip.from(state, {
    targets: Array.from(container.children),
    duration: 0.5,
    ease: 'power2.inOut',
    absolute: true,
    // tab 切换时两组卡片不相交，实际只走 onEnter/onLeave 交叉淡化
    onEnter: (els) =>
      gsap.fromTo(els, { autoAlpha: 0 }, { autoAlpha: 1, duration: 0.5, ease: 'power2.out' }),
    onLeave: (els) => gsap.to(els, { autoAlpha: 0, duration: 0.35, ease: 'power2.out' }),
    onComplete: () => {
      container.style.minHeight = ''
    },
  })
}

function setTab(v: string) {
  if (tab.value === v) return
  flipGallery(() => {
    tab.value = v
  })
}
function setPlatform(v: string) {
  if (platformFilter.value === v) return
  flipGallery(() => {
    platformFilter.value = v
  })
}

// ── 长图 hover 预览：transform 位移 <img>（合成层动画，替代 background-position 逐帧重绘） ──
function onCaseEnter(e: MouseEvent) {
  if (showcaseDisplayMode.value === 'waterfall' || prefersReducedMotion()) return
  const card = e.currentTarget as HTMLElement
  const img = card.querySelector('img')
  if (!img) return
  // 可滚距离 = 图片完整高度 − 卡片可视高度；图片未加载完为 0 则不动
  const dist = Math.max(0, img.scrollHeight - card.clientHeight)
  if (!dist) return
  gsap.to(img, { y: -dist, duration: 8, ease: 'none', overwrite: true })
}
function onCaseLeave(e: MouseEvent) {
  if (showcaseDisplayMode.value === 'waterfall') return
  const img = (e.currentTarget as HTMLElement).querySelector('img')
  if (!img) return
  gsap.to(img, { y: 0, duration: 0.7, ease: 'power2.out', overwrite: true })
}
</script>

<template>
  <div
    class="pc-home-surface relative isolate"
    :class="`pc-home-bg-${pageMeta.background || 'default'}`"
    :style="{ '--pc-home-width': `${Number(pageMeta.content_width || 1280)}px` }"
  >
    <HeroBackdrop v-if="pageMeta.background !== 'plain'" />

    <div class="home-decoration-flow" :class="`pc-home-gap-${pageMeta.section_gap || 'normal'}`">

    <!-- Hero：装修只影响首页内容区，不包含全局导航。 -->
    <div v-if="widgetEnabled('pc-hero')" v-bind="widgetAttrs('pc-hero')" class="pc-home-container px-4 sm:px-6">
      <!-- Hero（入场由 SplitText timeline 驱动，不再用 v-reveal 以免双动画） -->
      <section ref="heroRef" class="py-16 text-center sm:py-24">
        <div
          class="hero-badge inline-flex items-center gap-2 rounded-full border border-default bg-default/70 px-3.5 py-1.5 text-sm shadow-sm backdrop-blur"
        >
          <span
            v-if="String(widgetContent('pc-hero').badge_prefix ?? 'NEW').trim()"
            class="font-bold italic text-primary"
          >{{ String(widgetContent('pc-hero').badge_prefix ?? 'NEW').trim() }}</span>
          <span class="text-muted">{{ widgetContent('pc-hero').badge }}</span>
        </div>

        <!-- 两行式标题：小引导行 + 大字主行（主行含滚动词） -->
        <p class="hero-lead mt-8 text-lg tracking-wide text-muted">{{ widgetContent('pc-hero').lead }}</p>
        <h1
          class="hero-title mt-3 text-5xl font-bold tracking-tight text-highlighted sm:text-6xl xl:text-7xl"
        >
          <span class="hero-title-static">{{ widgetContent('pc-hero').title_prefix }}</span>
          <!-- ml 补出与静态文字的间距：模板换行空白会被 Vue condense 吃掉，不能依赖空格字符 -->
          <span
            class="hero-rotator relative ml-[0.12em] inline-grid min-w-[5.4em] overflow-hidden whitespace-nowrap align-bottom text-left text-orange-500 dark:text-orange-400"
          >
            <Transition name="hero-word" mode="out-in">
              <span :key="currentRotatorWord" aria-hidden="true" class="col-start-1 row-start-1">{{
                currentRotatorWord
              }}</span>
            </Transition>
            <!-- 底部短横（下划线细节）：宽度随容器一起补间，词换横不动 -->
            <span
              aria-hidden="true"
              class="hero-underline absolute inset-x-0 bottom-[0.04em] h-[0.05em] rounded-full bg-orange-300/70 dark:bg-orange-400/40"
            />
            <!-- 读屏用户直接听完整词表，不受视觉轮播影响 -->
            <span class="sr-only">{{ rotatorWords.join('、') }}</span>
          </span>
        </h1>

        <p class="hero-sub mx-auto mt-6 max-w-2xl text-muted">
          {{ widgetContent('pc-hero').description }}
        </p>

        <!-- CTA：主按钮滚到类目区、次按钮滚到精选案例（ScrollToPlugin 平滑锚点） -->
        <div class="hero-cta mt-9 flex flex-wrap items-center justify-center gap-3">
          <UButton
            size="xl"
            :label="widgetContent('pc-hero').primary_text || '选类目开工'"
            trailing-icon="i-lucide-arrow-down"
            @click="followLink('#pick-category')"
          />
          <UButton
            size="xl"
            color="neutral"
            variant="ghost"
            :label="widgetContent('pc-hero').secondary_text || '先看看案例'"
            @click="followLink('#case-wall')"
          />
        </div>
      </section>

    </div>

    <div v-if="widgetEnabled('pc-stats') && (isDecorateMode || visibleStats.length > 0)" v-bind="widgetAttrs('pc-stats')" class="pc-home-container px-4 sm:px-6">
      <StatsStrip v-reveal :items="visibleStats" />
    </div>

    <div class="contents">
      <!-- 选择类目（hero 主按钮的锚点目标） -->
      <section v-if="widgetEnabled('pc-category-nav')" id="pick-category" v-bind="widgetAttrs('pc-category-nav')" class="pc-home-container pc-home-section space-y-6 px-4 sm:space-y-8 sm:px-6">
        <SectionHeading
          v-reveal
          :eyebrow="widgetText('pc-category-nav', 'eyebrow')"
          :title="widgetText('pc-category-nav', 'title')"
          :desc="widgetText('pc-category-nav', 'description')"
        />

        <!-- 五个大分类（hover 展开子类目；点击直达组内首个类目，兜底触屏无 hover） -->
        <div
          v-reveal="{ stagger: 60 }"
          class="pc-dynamic-grid grid grid-cols-2 gap-3 sm:grid-cols-3"
          :style="{ '--pc-columns': Number(widgetContent('pc-category-nav').columns || 5) }"
        >
          <UPopover
            v-for="group in visibleCategoryGroups"
            :key="group.key"
            mode="hover"
            :open-delay="100"
            :ui="{ content: 'w-64 p-2 bg-default/75 backdrop-blur-md' }"
          >
            <template #default="{ open }">
              <button
                type="button"
                class="relative block aspect-[5/2] w-full overflow-hidden rounded-2xl shadow-sm ring-1 ring-black/5 transition-shadow hover:shadow-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 dark:ring-white/10"
                @click="group.items[0] && chooseCategory(group.items[0].code)"
              >
                <img
                  :src="group.image"
                  :alt="group.label"
                  class="absolute inset-0 size-full object-cover object-right saturate-[0.85]"
                />
                <span
                  class="pointer-events-none absolute inset-0 bg-white/20 backdrop-blur-md transition-opacity duration-500 ease-[cubic-bezier(0.16,1,0.3,1)]"
                  :class="open ? 'opacity-100' : 'opacity-0'"
                />
                <span
                  class="absolute bottom-3 left-3 z-10 origin-bottom-left text-lg font-normal text-neutral-900 [-webkit-text-stroke-color:currentColor] transition-all duration-500 ease-[cubic-bezier(0.16,1,0.3,1)]"
                  :class="
                    open
                      ? 'scale-150 [-webkit-text-stroke-width:0.4px] drop-shadow-md'
                      : 'scale-100 [-webkit-text-stroke-width:0px] drop-shadow-sm'
                  "
                  >{{ group.label }}</span
                >
              </button>
            </template>
            <template #content>
              <div class="grid gap-0.5">
                <button
                  v-for="c in group.items"
                  :key="c.code"
                  type="button"
                  class="group/item flex items-center gap-3 rounded-lg px-2.5 py-2 text-left transition hover:bg-elevated focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
                  @click="chooseCategory(c.code)"
                >
                  <span
                    class="flex size-8 shrink-0 items-center justify-center rounded-md bg-muted text-muted ring-1 ring-inset ring-default transition group-hover/item:text-primary"
                    ><UIcon :name="c.icon" class="size-4"
                  /></span>
                  <span class="min-w-0"
                    ><span class="block text-sm font-medium text-highlighted">{{ c.name }}</span
                    ><span class="block truncate text-xs text-muted">{{ c.desc }}</span></span
                  >
                </button>
              </div>
            </template>
          </UPopover>
        </div>
      </section>

      <!-- AI 核心能力 -->
      <section v-if="widgetEnabled('pc-capability-grid')" v-bind="widgetAttrs('pc-capability-grid')" class="pc-home-container pc-home-section space-y-6 px-4 sm:space-y-8 sm:px-6">
        <SectionHeading
          v-reveal
          :eyebrow="widgetText('pc-capability-grid', 'eyebrow')"
          :title="widgetText('pc-capability-grid', 'title')"
          :desc="widgetText('pc-capability-grid', 'description')"
        />
        <div
          ref="entriesGridRef"
          v-reveal="{ stagger: 60 }"
          class="pc-dynamic-grid grid grid-cols-1 gap-3 sm:grid-cols-2"
          :style="{ '--pc-columns': Number(widgetContent('pc-capability-grid').columns || 4) }"
        >
          <button
            v-for="e in visibleEntries"
            :key="e.label"
            type="button"
            data-spotlight
            style="--mx: 50%; --my: 50%"
            class="group relative flex aspect-[5/2] cursor-pointer flex-col overflow-hidden rounded-2xl text-left shadow-sm ring-1 ring-black/5 transition-shadow hover:shadow-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 dark:ring-white/10"
            @click="openCapability(e)"
          >
            <img
              :src="e.image"
              :alt="e.label"
              class="absolute inset-0 size-full object-cover saturate-[0.85] transition-[filter] duration-500 group-hover:saturate-100"
            />
            <!-- 左侧可读性渐变：图左留白，标题常显时保证可读 -->
            <span
              class="pointer-events-none absolute inset-0 bg-gradient-to-r from-white/85 via-white/35 to-transparent"
            />
            <!-- hover 磨砂：整图模糊 + 白纱淡入（与六大类一致） -->
            <span
              class="pointer-events-none absolute inset-0 bg-white/20 opacity-0 backdrop-blur-md transition-opacity duration-500 ease-[cubic-bezier(0.16,1,0.3,1)] group-hover:opacity-100"
            />
            <!-- 光标聚光：跟随 --mx/--my 的琥珀径向高光，hover 才显 -->
            <span
              aria-hidden="true"
              class="pointer-events-none absolute inset-0 opacity-0 transition-opacity duration-300 group-hover:opacity-100"
              style="
                background: radial-gradient(
                  140px circle at var(--mx) var(--my),
                  rgb(251 146 60 / 0.14),
                  transparent 70%
                );
              "
            />
            <!-- 文案：左上角，hover 放大 -->
            <span
              class="relative z-10 origin-top-left p-4 transition-transform duration-500 ease-[cubic-bezier(0.16,1,0.3,1)] group-hover:scale-110"
            >
              <span
                class="flex items-center gap-1 text-base font-normal text-neutral-900 [-webkit-text-stroke-color:currentColor] transition-all duration-500 ease-[cubic-bezier(0.16,1,0.3,1)] group-hover:[-webkit-text-stroke-width:0.4px]"
              >
                {{ e.label }}
                <UIcon name="i-lucide-arrow-right" class="size-4" />
              </span>
              <span class="mt-0.5 block text-xs text-neutral-600">{{ e.desc }}</span>
            </span>
          </button>
        </div>

      </section>

      <!-- 电商创作工具是业务功能入口；每个工作台内部再复用全局 Skill 完成生成。 -->
      <section v-if="widgetEnabled('pc-creation-tools') && visibleTools.length" v-bind="widgetAttrs('pc-creation-tools')" class="pc-home-container pc-home-section space-y-6 px-4 sm:px-6">
        <SectionHeading
          v-if="Number(widgetContent('pc-creation-tools').show_title) === 1"
          v-reveal
          eyebrow="ECOMMERCE TOOLS"
          title="电商创作工具"
          desc="选择一个业务功能，直接进入对应工作台"
        />
        <div
          ref="toolsGridRef"
          v-reveal="{ stagger: 40, y: 10 }"
          class="pc-dynamic-grid grid grid-cols-2 gap-2 sm:grid-cols-4"
          :style="{ '--pc-columns': Number(widgetContent('pc-creation-tools').columns || 8) }"
        >
          <RouterLink
            v-for="t in visibleTools"
            :key="t.code || t.label"
            :to="t.to"
            data-spotlight
            style="--mx: 50%; --my: 50%"
            class="group relative flex items-center gap-2 overflow-hidden rounded-2xl bg-default px-3 py-2.5 shadow-sm ring-1 ring-black/5 transition-shadow hover:shadow-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 dark:ring-white/10"
          >
            <!-- hover 背景光晕：暖色柔光，从右上角淡入 -->
            <span
              class="pointer-events-none absolute right-0 top-0 size-20 -translate-y-1/2 translate-x-1/2 rounded-full bg-orange-400/30 opacity-0 blur-2xl transition-opacity duration-500 ease-in-out group-hover:opacity-100"
            />
            <!-- 光标聚光：跟随 --mx/--my 的琥珀径向高光，hover 才显 -->
            <span
              aria-hidden="true"
              class="pointer-events-none absolute inset-0 opacity-0 transition-opacity duration-300 group-hover:opacity-100"
              style="
                background: radial-gradient(
                  140px circle at var(--mx) var(--my),
                  rgb(251 146 60 / 0.14),
                  transparent 70%
                );
              "
            />
            <UIcon
              :name="t.icon"
              class="relative z-10 size-5 shrink-0 text-muted transition-colors group-hover:text-primary"
            />
            <span class="relative z-10 truncate text-xs font-medium text-default">{{
              t.label
            }}</span>
          </RouterLink>
        </div>
      </section>

      <!-- 精选案例（hero 次按钮的锚点目标） -->
      <section v-if="widgetEnabled('pc-showcase')" id="case-wall" v-bind="widgetAttrs('pc-showcase')" class="pc-home-container pc-home-section space-y-6 px-4 sm:space-y-8 sm:px-6">
        <SectionHeading
          v-reveal
          :eyebrow="widgetText('pc-showcase', 'eyebrow')"
          :title="widgetText('pc-showcase', 'title')"
          :desc="widgetText('pc-showcase', 'description')"
        />
        <div
          v-reveal="{ delay: 60 }"
          class="flex flex-col gap-3 border-b border-default pb-3 sm:flex-row sm:items-center sm:justify-between"
        >
          <div ref="tablistRef" class="flex flex-wrap gap-1" role="tablist" aria-label="灵感分类">
            <button
              v-for="(t, i) in tabs"
              :key="t.value"
              type="button"
              role="tab"
              :aria-selected="tab === t.value"
              :aria-controls="'panel-' + t.value"
              :tabindex="tab === t.value ? 0 : -1"
              class="rounded-md px-3 py-1.5 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
              :class="
                tab === t.value ? 'bg-elevated text-highlighted' : 'text-muted hover:text-default'
              "
              @click="setTab(t.value)"
              @keydown="onTabKeydown($event, i)"
            >
              {{ t.label }}
            </button>
          </div>
          <div class="flex flex-wrap gap-1.5">
            <UButton
              v-for="pc in filterPlatforms"
              :key="pc"
              :label="pc === 'all' ? '全部平台' : platformLookup[pc]?.name"
              size="sm"
              class="rounded-full"
              :color="platformFilter === pc ? 'primary' : 'neutral'"
              :variant="platformFilter === pc ? 'solid' : 'subtle'"
              :aria-pressed="platformFilter === pc"
              @click="setPlatform(pc)"
            />
          </div>
        </div>

        <!-- 普通模式维持 2:3 等高网格；无限瀑布流保留素材原比例并按页追加。 -->
        <div
          :id="'panel-' + tab"
          ref="galleryRef"
          v-reveal="{ stagger: 40, y: 10 }"
          role="tabpanel"
          :class="showcaseDisplayMode === 'waterfall'
            ? 'pc-showcase-waterfall'
            : 'pc-dynamic-grid grid grid-cols-2 gap-4 sm:grid-cols-3'"
          :style="{ '--pc-columns': Number(widgetContent('pc-showcase').columns || 5) }"
        >
          <RouterLink
            v-for="m in gallery"
            :key="m.code"
            :to="caseDetailTarget(m)"
            class="group relative block overflow-hidden rounded-2xl bg-muted shadow-sm ring-1 ring-black/5 transition-shadow hover:shadow-lg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 dark:ring-white/10"
            :class="showcaseDisplayMode === 'waterfall' ? 'pc-showcase-waterfall-card' : 'aspect-[2/3]'"
            @mouseenter="onCaseEnter"
            @mouseleave="onCaseLeave"
          >
            <!-- 普通模式长图 hover 滚动；瀑布流保留图片比例，超长详情图仅展示顶部预览。 -->
            <img
              :src="resolveContentImage(m.image)"
              :alt="m.title"
              loading="lazy"
              draggable="false"
              class="h-auto w-full"
              :class="showcaseDisplayMode === 'waterfall' ? 'relative block' : 'absolute inset-x-0 top-0 will-change-transform'"
              @load="onShowcaseImageLoad"
            />
            <!-- 信息层：hover 底部渐变条显示素材名/平台（图上白字，与主题无关） -->
            <span
              class="pointer-events-none absolute inset-x-0 bottom-0 z-10 flex items-end justify-between gap-2 bg-gradient-to-t from-black/60 via-black/25 to-transparent px-3 pb-2.5 pt-10 opacity-0 transition-opacity duration-300 group-hover:opacity-100"
            >
              <span class="truncate text-xs font-medium text-white">{{ m.title }}</span>
              <span class="shrink-0 text-xs text-white/80">{{
                platformLookup[m.platform]?.name || m.platform
              }}</span>
            </span>
          </RouterLink>
        </div>

        <div
          v-if="showcaseDisplayMode === 'waterfall'"
          ref="showcaseSentinelRef"
          class="flex min-h-10 items-center justify-center text-center text-sm text-muted"
          aria-live="polite"
        >
          <span v-if="showcaseLoading" class="inline-flex items-center gap-2">
            <UIcon name="i-lucide-loader-circle" class="size-4 animate-spin" />
            正在加载更多案例
          </span>
          <UButton
            v-else-if="showcaseError"
            :label="`${showcaseError}，点击重试`"
            color="neutral"
            variant="subtle"
            size="sm"
            @click="loadNextShowcasePage"
          />
          <span v-else-if="showcaseHasMore">继续下滑加载更多案例</span>
          <span v-else-if="gallery.length">已展示全部 {{ showcaseTotal || gallery.length }} 个案例</span>
          <span v-else>该筛选下暂无内容</span>
        </div>

        <div
          v-if="showcaseDisplayMode === 'normal' && showcaseLoading"
          class="flex min-h-24 items-center justify-center gap-2 text-sm text-muted"
          aria-live="polite"
        >
          <UIcon name="i-lucide-loader-circle" class="size-4 animate-spin" />
          正在加载案例
        </div>

        <div
          v-if="showcaseDisplayMode === 'normal' && !gallery.length && !showcaseLoading"
          class="flex flex-col items-center gap-3 py-12 text-center"
        >
          <p class="text-sm text-muted">{{ showcaseError || '该筛选下暂无内容' }}</p>
          <UButton
            v-if="showcaseError || platformFilter !== 'all'"
            :label="showcaseError ? '重新加载' : '清除筛选'"
            color="neutral"
            variant="subtle"
            size="sm"
            @click="showcaseError ? resetShowcase() : setPlatform('all')"
          />
        </div>
      </section>

      <!-- 通用运营组件：仅渲染图片与纯文本，不注入任意 HTML。 -->
      <section
        v-for="item in genericWidgets"
        :key="`${item.name}-${widgetPosition(item)}`"
        v-bind="widgetAttrs(item)"
        class="pc-home-container pc-home-section px-4 sm:px-6"
      >
        <button
          v-if="item.name === 'pc-image-banner'"
          type="button"
          class="pc-image-banner relative block w-full overflow-hidden rounded-3xl text-left shadow-sm ring-1 ring-black/5 dark:ring-white/10"
          :style="{ height: `${Math.max(180, Math.min(560, Number(item.content.height || 320)))}px` }"
          @click="followLink(item.content.link)"
        >
          <img v-if="widgetImage(item.content.image)" :src="widgetImage(item.content.image)" alt="" class="absolute inset-0 size-full object-cover" />
          <span class="absolute inset-0 bg-neutral-950" :style="{ opacity: Math.max(0, Math.min(80, Number(item.content.overlay || 0))) / 100 }" />
          <span class="relative z-10 flex h-full max-w-3xl flex-col justify-end p-10 text-white">
            <strong class="text-4xl font-semibold">{{ item.content.title }}</strong>
            <span class="mt-3 text-base text-white/80">{{ item.content.subtitle }}</span>
          </span>
        </button>

        <div
          v-else-if="item.name === 'pc-image-text'"
          class="grid items-center gap-8 overflow-hidden rounded-3xl bg-default p-6 shadow-sm ring-1 ring-black/5 lg:grid-cols-2 dark:ring-white/10"
        >
          <img
            v-if="widgetImage(item.content.image)"
            :src="widgetImage(item.content.image)"
            alt=""
            class="aspect-[4/3] size-full rounded-2xl object-cover"
            :class="item.content.image_position === 'right' ? 'lg:order-2' : ''"
          />
          <div class="p-4" :class="item.content.image_position === 'right' ? 'lg:order-1' : ''">
            <p class="text-xs font-semibold tracking-[.16em] text-primary">{{ item.content.eyebrow }}</p>
            <h2 class="mt-3 text-3xl font-semibold text-highlighted">{{ item.content.title }}</h2>
            <p class="mt-4 leading-7 text-muted">{{ item.content.description }}</p>
            <UButton v-if="item.content.button_text" class="mt-6" :label="item.content.button_text" @click="followLink(item.content.link)" />
          </div>
        </div>

        <AnnouncementRail
          v-else-if="item.name === 'pc-announcement'"
          :ref="setAnnouncementRailRef"
          :content="item.content"
          @navigate="followLink"
        />

        <div v-else-if="item.name === 'pc-section-title'" :class="item.content.align === 'center' ? 'text-center' : 'text-left'">
          <p class="text-xs font-semibold tracking-[.16em] text-primary">{{ item.content.eyebrow }}</p>
          <h2 class="mt-3 text-3xl font-semibold text-highlighted sm:text-4xl">{{ item.content.title }}</h2>
          <p class="mt-3 text-muted">{{ item.content.description }}</p>
        </div>

        <div v-else-if="item.name === 'pc-spacer'" aria-hidden="true" :style="{ height: `${Math.max(24, Math.min(160, Number(item.content.height || 48)))}px` }" />
      </section>
    </div>
    </div>

    <!-- 首页专属页脚：编辑感收尾（品牌行 + ORANGE 水印视差） -->
    <HomeFooter
      v-if="widgetEnabled('pc-footer')"
      v-bind="widgetAttrs('pc-footer')"
      :content="widgetContent('pc-footer')"
    />
  </div>
</template>

<style scoped>
.home-decoration-flow {
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  padding: 0 0 96px;
}

.pc-home-gap-compact { gap: 32px; }
.pc-home-gap-normal { gap: 56px; }
.pc-home-gap-relaxed { gap: 88px; }

.pc-home-container {
  width: min(100%, var(--pc-home-width, 1280px));
  margin-inline: auto;
  box-sizing: border-box;
}

.pc-home-section { scroll-margin-top: 80px; }

.diy-component-item {
  transition: box-shadow .18s ease, opacity .18s ease;
}

.diy-component-item.diy-component-is-dragging { opacity: .42; }
.diy-component-item.diy-component-drop-before { box-shadow: inset 0 3px #6654ff; }
.diy-component-item.diy-component-drop-after { box-shadow: inset 0 -3px #6654ff; }

.pc-home-bg-default { background: var(--ui-bg); }
.pc-home-bg-soft { background: color-mix(in srgb, var(--ui-bg) 88%, rgb(251 146 60 / 12%)); }
.pc-home-bg-plain { background: var(--ui-bg); }

.pc-showcase-waterfall {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  grid-auto-flow: dense;
  grid-auto-rows: 8px;
  column-gap: 1rem;
}

.pc-showcase-waterfall-card {
  position: relative;
  align-self: start;
  margin-bottom: 1rem;
}

.pc-showcase-waterfall-card.is-long-preview::before {
  position: absolute;
  right: 10px;
  top: 10px;
  z-index: 12;
  padding: 4px 8px;
  border: 1px solid rgb(255 255 255 / .32);
  border-radius: 999px;
  color: #fff;
  background: rgb(17 17 19 / .72);
  box-shadow: 0 4px 14px rgb(0 0 0 / .18);
  backdrop-filter: blur(8px);
  content: '长图预览';
  font-size: 10px;
  font-weight: 600;
  letter-spacing: .04em;
  pointer-events: none;
}

@media (min-width: 1024px) {
  /* 桌面侧栏本身保持透明：只把首页背景向左延伸到侧栏下方，
     80px 内容起点与原布局不变，避免出现独立灰色栏。 */
  .pc-home-surface {
    width: calc(100% + 5rem);
    margin-left: -5rem;
    padding-left: 5rem;
  }

  .pc-dynamic-grid {
    grid-template-columns: repeat(var(--pc-columns, 4), minmax(0, 1fr));
  }

  .pc-showcase-waterfall {
    grid-template-columns: repeat(var(--pc-columns, 5), minmax(0, 1fr));
  }
}

@media (min-width: 640px) and (max-width: 1023px) {
  .pc-showcase-waterfall { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

@media (max-width: 1023px) {
  .home-decoration-flow { padding-bottom: 64px; }
  .pc-home-gap-compact { gap: 24px; }
  .pc-home-gap-normal { gap: 40px; }
  .pc-home-gap-relaxed { gap: 56px; }
}
</style>
