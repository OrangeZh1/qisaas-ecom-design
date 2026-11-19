<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import { useRoute, useRouter } from 'vue-router'
import PageHeader from '@/components/ui/PageHeader.vue'
import { categories } from '@/data/categories'
import { industryMap } from '@/data/industries'
import { platformMap } from '@/data/platforms'
import { loadShowcaseCase, resolveContentImage } from '@/services/ecomDesign'
import { useCategoryStore } from '@/stores/category'
import type { ShowcaseCase } from '@/types'
import { ScrollTrigger } from '@/lib/motion'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const categoryStore = useCategoryStore()
const showcase = ref<ShowcaseCase | null>(null)
const loading = ref(true)
const errorMessage = ref('')
const detailGridRef = ref<HTMLElement | null>(null)
const detailAsideRef = ref<HTMLElement | null>(null)
let asidePin: ScrollTrigger | undefined
let desktopQuery: MediaQueryList | undefined

function destroyAsidePin() {
  asidePin?.kill()
  asidePin = undefined
}

function setupAsidePin() {
  destroyAsidePin()
  const grid = detailGridRef.value
  const aside = detailAsideRef.value
  if (!grid || !aside || !desktopQuery?.matches) return
  asidePin = ScrollTrigger.create({
    trigger: aside,
    start: 'top top+=96',
    endTrigger: grid,
    end: () => `bottom top+=${aside.offsetHeight + 96}`,
    pin: aside,
    pinSpacing: false,
    anticipatePin: 1,
    invalidateOnRefresh: true,
  })
}

function refreshAsidePin() {
  if (!asidePin) setupAsidePin()
  else ScrollTrigger.refresh()
}

const typeMeta: Record<ShowcaseCase['type'], { label: string; description: string }> = {
  main: { label: '商品主图', description: '聚焦商品主体、卖点层级和首屏点击吸引力。' },
  detail: { label: '详情长图', description: '按浏览节奏组织卖点、场景与信任信息。' },
  poster: { label: '营销海报', description: '突出活动主题、优惠信息和品牌氛围。' },
  banner: { label: '活动 Banner', description: '兼顾横向构图、活动信息与商品露出。' },
  social: { label: '社媒配图', description: '适配内容平台的视觉节奏与种草表达。' },
  video_cover: { label: '视频封面', description: '用清晰主题和高识别主体承接视频点击。' },
}

const currentType = computed(() => showcase.value ? typeMeta[showcase.value.type] : null)
const promptText = computed(() => showcase.value?.prompt?.trim() || '')
const imageUrl = computed(() => showcase.value ? resolveContentImage(showcase.value.image) : '')
const platformName = computed(() => {
  if (showcase.value?.platformName) return showcase.value.platformName
  const code = showcase.value?.platform || ''
  return platformMap[code]?.name || code || '通用平台'
})
const industryName = computed(() => {
  if (showcase.value?.industryName) return showcase.value.industryName
  const code = showcase.value?.industry || showcase.value?.category || ''
  return industryMap[code]?.name || showcase.value?.categoryName || code || '通用行业'
})

async function loadCase(code: string) {
  loading.value = true
  errorMessage.value = ''
  showcase.value = null
  try {
    showcase.value = await loadShowcaseCase(code)
  } catch (error) {
    errorMessage.value = error instanceof Error ? error.message : '案例详情加载失败'
  } finally {
    loading.value = false
  }
}

async function openStudio() {
  const item = showcase.value
  if (!item) return
  const matchedCategory = categories.find((category) => (
    category.code === item.category
    || category.industry === item.industry
    || category.industry === item.category
  ))
  if (matchedCategory) categoryStore.select(matchedCategory.code)
  await router.push({ path: item.target || '/studio/image', query: { case: item.code } })
}

async function copyPrompt() {
  if (!promptText.value) return
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(promptText.value)
    } else {
      const textarea = document.createElement('textarea')
      textarea.value = promptText.value
      textarea.style.position = 'fixed'
      textarea.style.opacity = '0'
      document.body.appendChild(textarea)
      textarea.select()
      document.execCommand('copy')
      textarea.remove()
    }
    toast.add({ title: '提示词已复制', description: '可以粘贴到自己的创作中继续修改', icon: 'i-lucide-copy-check', color: 'success' })
  } catch {
    toast.add({ title: '复制失败，请手动选择提示词', icon: 'i-lucide-circle-alert', color: 'warning' })
  }
}

function returnToShowcase() {
  router.push({ path: '/', hash: '#case-wall' })
}

watch(
  () => String(route.params.code || ''),
  (code) => loadCase(code),
  { immediate: true },
)

watch(showcase, async () => {
  await nextTick()
  setupAsidePin()
})

onMounted(() => {
  desktopQuery = window.matchMedia('(min-width: 1024px)')
  desktopQuery.addEventListener('change', setupAsidePin)
  setupAsidePin()
})

onBeforeUnmount(() => {
  desktopQuery?.removeEventListener('change', setupAsidePin)
  destroyAsidePin()
})
</script>

<template>
  <div class="mx-auto max-w-7xl px-4 py-8 sm:px-6 sm:py-12">
    <button
      type="button"
      class="mb-7 inline-flex items-center gap-2 text-sm font-medium text-muted transition-colors hover:text-highlighted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
      @click="returnToShowcase"
    >
      <UIcon name="i-lucide-arrow-left" class="size-4" />
      返回精选案例
    </button>

    <div v-if="loading" class="grid gap-8 lg:grid-cols-[minmax(0,1.45fr)_minmax(320px,0.75fr)] lg:gap-12">
      <USkeleton class="aspect-[4/3] min-h-[420px] w-full rounded-3xl" />
      <div class="space-y-5 pt-2">
        <USkeleton class="h-4 w-28" />
        <USkeleton class="h-10 w-4/5" />
        <USkeleton class="h-4 w-full" />
        <USkeleton class="h-4 w-3/4" />
        <USkeleton class="h-40 w-full rounded-2xl" />
      </div>
    </div>

    <div v-else-if="errorMessage" class="rounded-3xl bg-default px-6 py-16 text-center shadow-sm ring-1 ring-black/5 dark:ring-white/10">
      <span class="mx-auto flex size-12 items-center justify-center rounded-2xl bg-muted text-muted ring-1 ring-inset ring-default">
        <UIcon name="i-lucide-image-off" class="size-5" />
      </span>
      <h1 class="mt-5 text-xl font-bold text-highlighted">案例暂时无法查看</h1>
      <p class="mx-auto mt-2 max-w-md text-sm text-muted">{{ errorMessage }}</p>
      <UButton class="mt-6" color="neutral" variant="outline" icon="i-lucide-arrow-left" @click="returnToShowcase">
        返回案例墙
      </UButton>
    </div>

    <template v-else-if="showcase">
      <PageHeader
        class="mb-8"
        eyebrow="精选案例 · CASE STUDY"
        :title="showcase.title"
        description="查看完整案例，再进入对应工作台开始自己的创作。"
        icon="i-lucide-gallery-vertical-end"
      />

      <div ref="detailGridRef" class="grid items-start gap-8 lg:grid-cols-[minmax(0,1.45fr)_minmax(320px,0.75fr)] lg:gap-12">
        <figure class="overflow-hidden rounded-3xl bg-muted shadow-sm ring-1 ring-black/5 dark:ring-white/10">
          <img
            :src="imageUrl"
            :alt="showcase.title"
            class="block h-auto w-full"
            @load="refreshAsidePin"
          />
          <figcaption class="flex flex-wrap items-center justify-between gap-3 border-t border-default bg-default px-5 py-4 text-xs text-muted">
            <span>完整案例图</span>
            <a
              :href="imageUrl"
              target="_blank"
              rel="noopener noreferrer"
              class="inline-flex items-center gap-1.5 font-medium text-default transition-colors hover:text-highlighted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
            >
              查看原图
              <UIcon name="i-lucide-external-link" class="size-3.5" />
            </a>
          </figcaption>
        </figure>

        <aside ref="detailAsideRef" class="space-y-5">
          <section class="rounded-3xl bg-default p-6 shadow-sm ring-1 ring-black/5 dark:ring-white/10 sm:p-7">
            <p class="flex items-center gap-2 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed">
              <span class="inline-block size-1.5 bg-orange-500 dark:bg-orange-400" aria-hidden="true" />
              案例信息
            </p>
            <div class="mt-5 flex flex-wrap gap-2">
              <UBadge color="primary" variant="subtle">{{ currentType?.label }}</UBadge>
              <UBadge color="neutral" variant="subtle">{{ platformName }}</UBadge>
              <UBadge color="neutral" variant="subtle">{{ industryName }}</UBadge>
            </div>
            <p class="mt-5 text-sm leading-7 text-muted">{{ currentType?.description }}</p>

            <div class="mt-6 rounded-2xl bg-muted/70 p-4 ring-1 ring-inset ring-default">
              <div class="flex items-center justify-between gap-3">
                <h2 class="text-sm font-semibold text-highlighted">案例提示词</h2>
                <UButton
                  v-if="promptText"
                  size="xs"
                  color="neutral"
                  variant="ghost"
                  icon="i-lucide-copy"
                  @click="copyPrompt"
                >
                  复制
                </UButton>
              </div>
              <p v-if="promptText" class="mt-3 whitespace-pre-wrap text-sm leading-7 text-default">{{ promptText }}</p>
              <p v-else class="mt-3 text-sm text-dimmed">该案例暂未配置提示词。</p>
            </div>

            <dl class="mt-6 divide-y divide-default border-y border-default text-sm">
              <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-muted">创作类型</dt>
                <dd class="font-medium text-highlighted">{{ currentType?.label }}</dd>
              </div>
              <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-muted">适用平台</dt>
                <dd class="font-medium text-highlighted">{{ platformName }}</dd>
              </div>
              <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-muted">行业方向</dt>
                <dd class="font-medium text-highlighted">{{ industryName }}</dd>
              </div>
              <div class="flex items-center justify-between gap-4 py-3.5">
                <dt class="text-muted">案例编号</dt>
                <dd class="max-w-[65%] truncate font-mono text-xs text-default">{{ showcase.code }}</dd>
              </div>
            </dl>

            <UButton
              class="mt-6"
              block
              size="lg"
              color="primary"
              trailing-icon="i-lucide-arrow-right"
              @click="openStudio"
            >
              {{ promptText ? '使用此提示词创作' : '进入对应工作台' }}
            </UButton>
            <p class="mt-3 text-center text-xs leading-5 text-dimmed">
              {{ promptText ? '提示词会自动带入工作台，你仍可以按自己的商品继续修改。' : '进入工作台后，可按自己的商品填写创作要求。' }}
            </p>
          </section>

          <section class="rounded-2xl bg-muted/70 p-5 ring-1 ring-inset ring-default">
            <div class="flex items-start gap-3">
              <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-default text-muted ring-1 ring-inset ring-default">
                <UIcon name="i-lucide-lightbulb" class="size-4" />
              </span>
              <div>
                <h2 class="text-sm font-semibold text-highlighted">怎么使用这个案例</h2>
                <p class="mt-1.5 text-xs leading-6 text-muted">先观察主体比例、文字层级和留白，再进入工作台上传自己的商品素材；系统不会覆盖原案例。</p>
              </div>
            </div>
          </section>
        </aside>
      </div>
    </template>
  </div>
</template>
