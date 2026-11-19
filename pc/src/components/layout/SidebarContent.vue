<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { useColorMode } from '@vueuse/core'
import { navSections } from '@/data/nav'
import { usePcHomeDecoration } from '@/composables/usePcHomeDecoration'
import { resolveContentImage } from '@/services/ecomDesign'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { gsap, prefersReducedMotion } from '@/lib/motion'
import { normalizeNavigationLink } from '@/lib/safeUrl'

const emit = defineEmits<{ navigate: [] }>()

const route = useRoute()
const auth = useAuthStore()
const notify = useNotificationsStore()
const { decoration, decorationReady } = usePcHomeDecoration()
const sidebarContent = computed(() => decoration.value.data.find((item) => item.name === 'pc-sidebar')?.content || {})
function safeLink(value: unknown, fallback = ''): string {
  return normalizeNavigationLink(value, fallback)
}

const DEFAULT_NAV_BADGE_COLOR = '#ef4444'
function safeBadgeColor(value: unknown): string {
  const color = String(value || '').trim()
  return /^#(?:[\da-f]{3}|[\da-f]{4}|[\da-f]{6}|[\da-f]{8})$/i.test(color) ? color : DEFAULT_NAV_BADGE_COLOR
}

const sidebarNavSections = computed(() => {
  const items = sidebarContent.value.nav_items
  if (!Array.isArray(items) || !items.length) {
    return navSections.map((section) => ({
      ...section,
      items: section.items.map((item) => ({
        ...item,
        badge: '',
        badgeColor: DEFAULT_NAV_BADGE_COLOR,
        external: false,
      })),
    }))
  }
  return [{
    items: items
      .map((value: unknown) => {
        const item = value && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, unknown> : {}
        const to = safeLink(item.link)
        return {
          label: String(item.label || '').trim(),
          to,
          icon: String(item.icon || 'i-heroicons-link'),
          badge: String(item.badge || '').trim().slice(0, 8),
          badgeColor: safeBadgeColor(item.badge_color),
          external: /^https?:\/\//i.test(to),
          enabled: Number(item.enabled ?? 1) === 1,
        }
      })
      .filter((item) => item.enabled && item.label && item.to),
  }]
})
function materialImage(value: unknown): string {
  if (Array.isArray(value)) return resolveContentImage(String(value[0]?.url || value[0] || ''))
  if (value && typeof value === 'object') return resolveContentImage(String((value as { url?: unknown }).url || ''))
  return resolveContentImage(String(value || ''))
}
const brandLogo = computed(() => materialImage(sidebarContent.value.brand_logo))
const brandLink = computed(() => safeLink(sidebarContent.value.brand_link, '/'))
const brandExternal = computed(() => /^https?:\/\//i.test(brandLink.value))

// PC 与租户后台部署在同一域名下，不能继续共用 VueUse 默认的
// `vueuse-color-scheme`，否则任一端切换主题都会污染另一端。
const colorMode = useColorMode({
  storageKey: 'ecom-design-pc-color-scheme',
})
const isDark = computed(() => colorMode.value === 'dark')
function toggleTheme() {
  colorMode.value = isDark.value ? 'light' : 'dark'
}

function activeNavIcon(icon: string) {
  return icon.startsWith('i-heroicons-') && !icon.endsWith('-solid') ? `${icon}-solid` : icon
}

function isActive(to: string) {
  if (!to.startsWith('/')) return false
  if (to === '/') return route.path === '/'
  return route.path === to || route.path.startsWith(`${to}/`)
}

// —— 激活态滑动指示器：橙色短条随路由在导航项间滑动 ——
const navRef = ref<HTMLElement | null>(null)
const indicatorRef = ref<HTMLElement | null>(null)

function positionIndicator(animate: boolean) {
  const nav = navRef.value
  const indicator = indicatorRef.value
  if (!nav || !indicator) return
  const active = nav.querySelector<HTMLElement>('[aria-current="page"]')
  if (!active) {
    gsap.to(indicator, { autoAlpha: 0, duration: animate ? 0.2 : 0 })
    return
  }
  // 指示器与图标区（py-2 顶部的 size-5 图标）对齐，短条高度固定更显精致
  const barHeight = 20
  const top = active.offsetTop + 8
  const vars = { autoAlpha: 1, y: top, height: barHeight }
  if (animate && !prefersReducedMotion()) {
    gsap.to(indicator, { ...vars, duration: 0.45, ease: 'brand', overwrite: true })
  } else {
    gsap.set(indicator, vars)
  }
}

watch(
  () => route.path,
  () => nextTick(() => positionIndicator(true)),
)
// 登录态切换会改变底栏项数 → my-auto 居中的导航整体位移，指示器需重定位
watch(
  () => auth.isLoggedIn,
  () => nextTick(() => positionIndicator(false)),
)
// resize 高频触发且回调含布局读写，rAF 合并到每帧一次
let resizeRaf = 0
function onResize() {
  if (resizeRaf) return
  resizeRaf = requestAnimationFrame(() => {
    resizeRaf = 0
    positionIndicator(false)
  })
}
onMounted(() => {
  nextTick(() => positionIndicator(false))
  window.addEventListener('resize', onResize)
})
onBeforeUnmount(() => {
  window.removeEventListener('resize', onResize)
  if (resizeRaf) cancelAnimationFrame(resizeRaf)
})

// 未读徽标数字增加时轻弹一下（减少时不动，避免噪音）
const badgeRef = ref<HTMLElement | null>(null)
watch(
  () => notify.unreadCount,
  (val, old) => {
    if (val > old && badgeRef.value && !prefersReducedMotion()) {
      gsap.from(badgeRef.value, { scale: 0.4, duration: 0.3, ease: 'back.out(2)' })
    }
  },
)
const badgeText = computed(() => (notify.unreadCount > 99 ? '99+' : `${notify.unreadCount}`))

// 图标栏底部按钮统一样式
const railItem =
  'flex w-full cursor-pointer select-none flex-col items-center gap-1 rounded-lg px-1 py-2 text-center text-muted transition-colors hover:bg-elevated hover:text-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2'

function go() {
  emit('navigate')
}
function openNotifications() {
  emit('navigate')
  notify.openPanel()
}
function login() {
  emit('navigate')
  auth.openLogin()
}
</script>

<template>
  <!-- 品牌 -->
  <component
    :is="brandExternal ? 'a' : RouterLink"
    :to="brandExternal ? undefined : brandLink"
    :href="brandExternal ? brandLink : undefined"
    :target="brandExternal ? '_blank' : undefined"
    :rel="brandExternal ? 'noopener noreferrer' : undefined"
    aria-label="首页"
    class="flex h-16 shrink-0 cursor-pointer select-none items-center justify-center"
    @click="go"
  >
    <span
      class="flex size-9 items-center justify-center overflow-hidden rounded-lg"
      :class="decorationReady && !brandLogo ? 'bg-primary text-inverted' : 'bg-transparent'"
    >
      <img v-if="decorationReady && brandLogo" :src="brandLogo" alt="" class="size-full object-cover" />
      <UIcon v-else-if="decorationReady" name="i-lucide-shapes" class="size-5" />
    </span>
  </component>

  <!-- 导航：图标在上、文字在下；分组用分隔线断开；隐藏滚动条滑块。
       内层 my-auto 实现「安全居中」：空间不足时退化为顶部对齐、可完整滚动
       （justify-center + overflow 会把顶部项裁切到滚动原点之外）。 -->
  <nav
    ref="navRef"
    class="relative flex flex-1 flex-col overflow-y-auto px-2 pb-32 [-ms-overflow-style:none] [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
  >
    <!-- 激活态滑动指示器（GSAP 驱动 y/height，随内容滚动） -->
    <span
      ref="indicatorRef"
      aria-hidden="true"
      class="pointer-events-none absolute left-0 top-0 w-0.5 rounded-full bg-orange-500 opacity-0 dark:bg-orange-400"
    />
    <div class="my-auto flex flex-col gap-1">
      <template v-for="(section, si) in sidebarNavSections" :key="si">
        <USeparator v-if="si > 0" class="my-1.5" />
        <component
          v-for="item in section.items"
          :key="item.to"
          :is="item.external ? 'a' : RouterLink"
          :to="item.external ? undefined : item.to"
          :href="item.external ? item.to : undefined"
          :target="item.external ? '_blank' : undefined"
          :rel="item.external ? 'noopener noreferrer' : undefined"
          :aria-current="isActive(item.to) ? 'page' : undefined"
          class="flex cursor-pointer select-none flex-col items-center gap-1 rounded-lg px-1 py-2 text-center transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
          :class="
            isActive(item.to)
              ? 'text-primary hover:bg-elevated/60'
              : 'text-muted hover:bg-elevated hover:text-default'
          "
          @click="go"
        >
          <!-- 单图标切换避免线性 / 填充图标轮廓叠加形成黑色阴影。 -->
          <span class="relative size-5 shrink-0">
            <UIcon
              :name="isActive(item.to) ? activeNavIcon(item.icon) : item.icon"
              class="size-5 transition-transform duration-300 ease-[cubic-bezier(0.16,1,0.3,1)] [filter:none]"
              :class="isActive(item.to) ? 'scale-100' : 'scale-95'"
            />
            <span
              v-if="item.badge"
              class="absolute -right-3.5 -top-2 min-w-4 rounded-full px-1 text-[9px] font-semibold leading-4 text-white shadow-sm ring-2 ring-muted"
              :style="{ backgroundColor: item.badgeColor }"
            >{{ item.badge }}</span>
          </span>
          <span class="line-clamp-2 text-[11px] leading-tight">{{ item.label }}</span>
        </component>
      </template>
    </div>
  </nav>

  <!-- 底部：账户 / 通知 / 主题；登录固定在最下方 -->
  <div class="mt-auto space-y-1 p-2">
    <template v-if="auth.isLoggedIn">
      <!-- 主题：置于底部菜单第一个 -->
      <button v-if="Number(sidebarContent.show_theme ?? 1) === 1" type="button" aria-label="切换主题" :class="railItem" @click="toggleTheme">
        <UIcon :name="isDark ? 'i-lucide-moon' : 'i-lucide-sun'" class="size-5" />
        <span class="text-[11px] leading-none">主题</span>
      </button>
      <button
        type="button"
        :aria-label="notify.unreadCount > 0 ? `通知，${notify.unreadCount} 条未读` : '通知'"
        :class="railItem"
        @click="openNotifications"
      >
        <span class="relative">
          <UIcon name="i-lucide-bell" class="size-5" />
          <span
            v-if="notify.unreadCount > 0"
            ref="badgeRef"
            class="absolute -right-2 -top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-error px-1 text-[10px] font-medium text-inverted"
          >
            {{ badgeText }}
          </span>
        </span>
        <span class="text-[11px] leading-none">通知</span>
      </button>
      <RouterLink to="/account" :class="railItem" @click="go">
        <UAvatar :src="auth.currentUser?.avatar" :alt="auth.currentUser?.nickname" size="2xs" />
        <span class="w-full truncate text-[11px] leading-none">我的</span>
      </RouterLink>
    </template>

    <template v-else>
      <button v-if="Number(sidebarContent.show_theme ?? 1) === 1" type="button" aria-label="切换主题" :class="railItem" @click="toggleTheme">
        <UIcon :name="isDark ? 'i-lucide-moon' : 'i-lucide-sun'" class="size-5" />
        <span class="text-[11px] leading-none">主题</span>
      </button>
      <!-- 登录：固定最下方 -->
      <button type="button" aria-label="登录" :class="railItem" @click="login">
        <UIcon name="i-lucide-log-in" class="size-5" />
        <span class="text-[11px] leading-none">登录</span>
      </button>
    </template>
  </div>
</template>
