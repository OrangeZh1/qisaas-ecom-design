<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterView, useRoute, useRouter } from 'vue-router'
import { useMediaQuery } from '@vueuse/core'
import type { CommandPaletteGroup, CommandPaletteItem } from '@nuxt/ui'
import AppSidebar from '@/components/layout/AppSidebar.vue'
import PageScrollRail from '@/components/layout/PageScrollRail.vue'
import SidebarContent from '@/components/layout/SidebarContent.vue'
import AuthModal from '@/components/auth/AuthModal.vue'
import { useUiStore } from '@/stores/ui'
import { useNotificationsStore } from '@/stores/notifications'
import { useAuthStore } from '@/stores/auth'
import { navSections } from '@/data/nav'
import { usePcHomeDecoration } from '@/composables/usePcHomeDecoration'
import { buildCreationTools, loadPublicContent, resolveContentImage, type CreationTool } from '@/services/ecomDesign'
import type { AppNotification, NotificationType } from '@/data/notifications'
import {
  consumePendingScrollTop,
  createSmoother,
  gsap,
  killSmoother,
  prefersReducedMotion,
  refreshMotion,
  scrollTopImmediate,
  ScrollTrigger,
} from '@/lib/motion'

const ui = useUiStore()
const notify = useNotificationsStore()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const { decoration, loadDecoration } = usePcHomeDecoration()
const sidebarContent = computed(() => decoration.value.data.find((item) => item.name === 'pc-sidebar')?.content || {})
const sidebarEnabled = computed(() => Number(sidebarContent.value.enabled ?? 1) === 1)
const isDesktop = useMediaQuery('(min-width: 1024px)')

function materialImage(value: unknown): string {
  if (Array.isArray(value)) return resolveContentImage(String(value[0]?.url || value[0] || ''))
  if (value && typeof value === 'object') return resolveContentImage(String((value as { url?: string }).url || ''))
  return resolveContentImage(String(value || ''))
}

const initialFavicon = document.querySelector<HTMLLinkElement>('link[rel~="icon"]')?.href || '/pc/ecom_design/favicon.ico'
const browserIcon = computed(() => materialImage(sidebarContent.value.browser_icon) || materialImage(sidebarContent.value.brand_logo))
watch(browserIcon, (icon) => {
  let link = document.querySelector<HTMLLinkElement>('link[rel~="icon"]')
  if (!link) {
    link = document.createElement('link')
    link.rel = 'icon'
    document.head.appendChild(link)
  }
  link.href = icon || initialFavicon
}, { immediate: true })

// 路由切换或进入桌面断点时收起移动端抽屉
watch(
  () => route.path,
  () => ui.closeMobileNav(),
)
watch(isDesktop, (desktop) => {
  if (desktop) ui.closeMobileNav()
})

// —— 全局搜索 / 命令面板（单例，挂在根；侧栏只负责唤起 ui.searchOpen） ——
const searchSelected = ref<CommandPaletteItem | undefined>()
const searchTools = ref<CreationTool[]>([])
function goto(to: string) {
  ui.searchOpen = false
  searchSelected.value = undefined
  if (route.fullPath !== to) router.push(to)
}
const searchGroups = computed<CommandPaletteGroup<CommandPaletteItem>[]>(() => [
  {
    id: 'links',
    label: '快捷入口',
    items: navSections.flatMap((section) =>
      section.items
        .filter((item) => item.to !== '/tools' || searchTools.value.length > 0)
        .filter((item) => item.to !== '/analysis' || searchTools.value.some((tool) => tool.to === '/analysis'))
        .map((item) => ({
          label: item.label,
          icon: item.icon,
          onSelect: () => goto(item.to),
        })),
    ),
  },
  {
    id: 'tools',
    label: '创作工具',
    items: searchTools.value.map((item) => ({
      label: item.label,
      icon: item.icon,
      suffix: item.desc,
      onSelect: () => goto(item.to),
    })),
  },
])
function onSearchHotkey(e: KeyboardEvent) {
  if ((e.metaKey || e.ctrlKey) && (e.key === 'k' || e.key === 'K')) {
    e.preventDefault()
    ui.searchOpen = true
  }
}

// —— 平滑滚动（GSAP ScrollSmoother，窗口级滚动） ——
// 内容高度变化（图片加载、列表增减）后校准 ScrollTrigger 触发位置
let resizeObserver: ResizeObserver | undefined
let lastContentHeight = 0
let refreshTimer: ReturnType<typeof setTimeout> | undefined
let notificationTimer: ReturnType<typeof setInterval> | undefined

// 移动端浮动菜单按钮：下滑收起、上滑/回顶恢复（抽屉打开时强制显示）
const mobileFabRef = ref<HTMLElement | null>(null)
let fabTrigger: ScrollTrigger | undefined

function setFabVisible(visible: boolean) {
  const el = mobileFabRef.value
  if (!el) return
  gsap.to(el, {
    autoAlpha: visible ? 1 : 0,
    y: visible ? 0 : -12,
    duration: 0.25,
    ease: 'brand',
    overwrite: true,
  })
}
watch(
  () => ui.mobileNavOpen,
  (open) => {
    if (open) setFabVisible(true)
  },
)

onMounted(() => {
  void auth.restoreSession()
  loadDecoration().catch((error) => console.warn('[ecom_design] PC 装修加载失败，继续使用默认全局区域。', error))
  loadPublicContent()
    .then((config) => { searchTools.value = buildCreationTools(config) })
    .catch((error) => {
      searchTools.value = []
      console.warn('[ecom_design] 工具配置加载失败，本次不在全局搜索中展示工具入口。', error)
    })
  window.addEventListener('keydown', onSearchHotkey)
  document.addEventListener('visibilitychange', onNotificationVisibility)
  notificationTimer = setInterval(() => refreshNotifications(true), 30_000)
  createSmoother()

  const content = document.getElementById('smooth-content')
  if (content && typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver((entries) => {
      const h = entries[0]?.contentRect.height ?? 0
      if (Math.abs(h - lastContentHeight) < 1) return
      lastContentHeight = h
      clearTimeout(refreshTimer)
      refreshTimer = setTimeout(() => ScrollTrigger.refresh(), 200)
    })
    resizeObserver.observe(content)
  }

  if (!prefersReducedMotion()) {
    // ScrollTrigger.refresh() 也会触发 onUpdate（direction 恒为 1），不能依赖 direction：
    // 自记上次滚动位置，只有真实滚动增量才切换显隐
    let lastFabScroll = 0
    fabTrigger = ScrollTrigger.create({
      start: 80,
      end: 'max',
      onUpdate(self) {
        const y = self.scroll()
        const delta = y - lastFabScroll
        lastFabScroll = y
        if (ui.mobileNavOpen) return
        if (y <= 80) return setFabVisible(true)
        if (Math.abs(delta) < 2) return
        setFabVisible(delta < 0)
      },
      onLeaveBack: () => setFabVisible(true),
    })
  }
})
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onSearchHotkey)
  document.removeEventListener('visibilitychange', onNotificationVisibility)
  clearInterval(notificationTimer)
  resizeObserver?.disconnect()
  clearTimeout(refreshTimer)
  fabTrigger?.kill()
  killSmoother()
})

// —— 页面过渡 ——
// 离场淡出在 router.beforeEach 里顺序编排（见 src/router/index.ts）；
// 这里只负责进场：瞬时归顶/恢复历史位置 → 下移淡入 → 校准动效。
function onPageEnter(el: Element, done: () => void) {
  // 后退/前进恢复历史滚动位置，前进导航归顶（router.scrollBehavior 记录）
  scrollTopImmediate(consumePendingScrollTop())
  if (prefersReducedMotion()) {
    refreshMotion()
    return done()
  }
  gsap.fromTo(
    el,
    { autoAlpha: 0, y: 16 },
    {
      autoAlpha: 1,
      y: 0,
      duration: 0.5,
      ease: 'brand',
      clearProps: 'transform,opacity,visibility',
      onComplete: () => {
        done()
        refreshMotion()
      },
    },
  )
}

// —— 通知类型图标/配色 ——
const typeMeta: Record<NotificationType, { icon: string; class: string }> = {
  success: { icon: 'i-lucide-circle-check', class: 'text-success' },
  info: { icon: 'i-lucide-info', class: 'text-info' },
  warning: { icon: 'i-lucide-triangle-alert', class: 'text-warning' },
  error: { icon: 'i-lucide-circle-x', class: 'text-error' },
}

function refreshNotifications(silent = false) {
  const token = String(auth.token || '').trim()
  if (!token) {
    notify.reset()
    return
  }
  void notify.refresh(token, silent)
}

function onNotificationVisibility() {
  if (document.visibilityState === 'visible') refreshNotifications(true)
}

async function onNotificationClick(notification: AppNotification) {
  const marked = await notify.markRead(notification.id, String(auth.token || ''))
  if (!marked) return
  if (!notification.actionUrl) return
  notify.closePanel()
  if (route.fullPath !== notification.actionUrl) await router.push(notification.actionUrl)
}

watch(
  () => String(auth.token || ''),
  (token) => {
    if (token) refreshNotifications()
    else notify.reset()
  },
  { immediate: true },
)

watch(
  () => notify.panelOpen,
  (open) => {
    if (open && auth.isLoggedIn) refreshNotifications()
  },
)
</script>

<template>
  <UApp>
    <div class="app-grain text-default">
      <AppSidebar />
      <PageScrollRail />
      <!-- ScrollSmoother 结构：窗口滚动，content 做平滑位移；fixed 元素一律放在 wrapper 外 -->
      <div id="smooth-wrapper">
        <div id="smooth-content">
          <main class="min-h-dvh min-w-0 max-lg:pt-14" :class="sidebarEnabled ? 'lg:pl-20' : ''">
            <RouterView v-slot="{ Component, route }">
              <Transition :css="false" appear @enter="onPageEnter">
                <component :is="Component" :key="route.path" />
              </Transition>
            </RouterView>
          </main>
        </div>
      </div>
    </div>

    <!-- 移动端（<lg）：浮动菜单按钮唤起抽屉侧栏（已无顶栏）；
         下滑阅读时收起、上滑或回顶时恢复（fixed 元素位于 smooth-content 外） -->
    <div v-if="sidebarEnabled" ref="mobileFabRef" class="fixed left-3 top-3 z-30 lg:hidden">
      <UButton
        icon="i-lucide-menu"
        color="neutral"
        variant="solid"
        size="md"
        class="shadow-md"
        aria-label="打开导航菜单"
        @click="ui.openMobileNav()"
      />
    </div>

    <!-- 移动端抽屉侧栏（宽度与桌面 rail w-20 一致） -->
    <USlideover
      v-if="sidebarEnabled"
      v-model:open="ui.mobileNavOpen"
      side="left"
      title="导航菜单"
      :ui="{ content: 'w-20' }"
    >
      <template #content>
        <div class="flex h-full flex-col bg-muted dark:bg-[#0b1120]">
          <SidebarContent @navigate="ui.closeMobileNav()" />
        </div>
      </template>
    </USlideover>

    <!-- 全局搜索命令面板 -->
    <UModal v-model:open="ui.searchOpen" :ui="{ content: 'sm:max-w-2xl' }">
      <template #content>
        <UCommandPalette
          v-model="searchSelected"
          :groups="searchGroups"
          placeholder="搜索页面或创作工具…"
          close
          class="h-[28rem]"
          @update:open="ui.searchOpen = $event"
        >
          <template #empty>
            <div class="flex flex-col items-center gap-1 py-6 text-center">
              <UIcon name="i-lucide-search-x" class="size-6 text-dimmed" />
              <p class="text-sm text-muted">没有匹配的结果</p>
              <p class="text-xs text-dimmed">试试页面名或工具名称</p>
            </div>
          </template>
        </UCommandPalette>
      </template>
    </UModal>

    <!-- 通知面板（单例，从右侧滑出） -->
    <USlideover
      v-model:open="notify.panelOpen"
      side="right"
      title="通知"
      :ui="{ content: 'w-96 max-w-[90vw]' }"
    >
      <template #content>
        <div class="flex h-full flex-col bg-default">
          <header class="flex items-center justify-between border-b border-default px-4 py-3">
            <div class="flex items-center gap-2">
              <p class="text-sm font-semibold text-highlighted">通知</p>
              <UBadge
                v-if="notify.unreadCount > 0"
                :label="`${notify.unreadCount} 未读`"
                color="primary"
                variant="subtle"
                size="sm"
              />
            </div>
            <div class="flex items-center gap-1">
              <UButton
                v-if="notify.unreadCount > 0"
                label="全部已读"
                icon="i-lucide-check-check"
                color="neutral"
                variant="ghost"
                size="xs"
                :loading="notify.mutating"
                :disabled="notify.loading"
                @click="notify.markAllRead(String(auth.token || ''))"
              />
              <UButton
                icon="i-lucide-x"
                color="neutral"
                variant="ghost"
                size="xs"
                aria-label="关闭"
                @click="notify.closePanel()"
              />
            </div>
          </header>

          <div v-if="notify.error" class="flex items-start gap-2 border-b border-error/20 bg-error/5 px-4 py-2.5">
            <UIcon name="i-lucide-circle-alert" class="mt-0.5 size-4 shrink-0 text-error" />
            <p class="min-w-0 flex-1 text-xs leading-5 text-error">{{ notify.error }}</p>
            <UButton
              label="重试"
              color="error"
              variant="ghost"
              size="xs"
              :loading="notify.loading"
              @click="notify.refresh(String(auth.token || ''))"
            />
          </div>

          <div v-if="notify.items.length" class="flex-1 divide-y divide-default overflow-y-auto">
            <button
              v-for="n in notify.items"
              :key="n.id"
              type="button"
              class="flex w-full items-start gap-3 px-4 py-3 text-left transition hover:bg-elevated focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-default"
              :class="!n.read && 'bg-elevated/40'"
              :disabled="notify.markingId === n.id"
              @click="onNotificationClick(n)"
            >
              <UIcon
                :name="typeMeta[n.type].icon"
                class="mt-0.5 size-5 shrink-0"
                :class="typeMeta[n.type].class"
              />
              <div class="min-w-0 flex-1">
                <p class="text-sm font-medium text-highlighted">{{ n.title }}</p>
                <p class="mt-0.5 text-sm text-muted">{{ n.desc }}</p>
                <p class="mt-1 text-xs text-dimmed">{{ n.time }}</p>
              </div>
              <span v-if="!n.read" class="mt-1.5 size-2 shrink-0 rounded-full bg-primary" />
            </button>
          </div>
          <div v-else-if="notify.loading" class="flex flex-1 flex-col items-center justify-center gap-2 text-center">
            <UIcon name="i-lucide-loader-circle" class="size-8 animate-spin text-dimmed" />
            <p class="text-sm text-muted">正在加载通知…</p>
          </div>
          <div v-else-if="!auth.isLoggedIn" class="flex flex-1 flex-col items-center justify-center gap-3 px-6 text-center">
            <UIcon name="i-lucide-bell" class="size-8 text-dimmed" />
            <div>
              <p class="text-sm font-medium text-highlighted">登录后查看通知</p>
              <p class="mt-1 text-xs text-muted">生成、分析和导出任务完成后会在这里提醒你</p>
            </div>
            <UButton label="登录" color="neutral" variant="solid" size="sm" @click="auth.openLogin()" />
          </div>
          <div v-else class="flex flex-1 flex-col items-center justify-center gap-2 text-center">
            <UIcon name="i-lucide-bell-off" class="size-8 text-dimmed" />
            <p class="text-sm text-muted">暂无通知</p>
          </div>
        </div>
      </template>
    </USlideover>

    <AuthModal />
  </UApp>
</template>
