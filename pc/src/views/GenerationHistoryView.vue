<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import { useRouter } from 'vue-router'
import PageHeader from '@/components/ui/PageHeader.vue'
import { useAuthStore } from '@/stores/auth'
import {
  deleteGenerationTask,
  loadGenerationHistory,
  loadPublicContent,
  type GenerationHistoryFilter,
  type GenerationHistoryStats,
  type GenerationHistoryTask,
  type GenerationHistoryStatus,
} from '@/services/ecomDesign'
import { normalizeWebResourceUrl } from '@/lib/safeUrl'
import type { UiColor } from '@/utils/display'

interface StatusMeta {
  label: string
  color: UiColor
  icon: string
}

const toast = useToast()
const auth = useAuthStore()
const router = useRouter()

const tasks = ref<GenerationHistoryTask[]>([])
const stats = ref<GenerationHistoryStats>({ total: 0, succeeded: 0, processing: 0, failed: 0, cancelled: 0 })
const activeFilter = ref<GenerationHistoryFilter>('all')
const activeResultType = ref('all')
const loading = ref(false)
const refreshing = ref(false)
const loadingMore = ref(false)
const hasLoaded = ref(false)
const loadError = ref('')
const pageNo = ref(1)
const hasMore = ref(false)
const skillNames = ref<Record<string, string>>({})
const materialNames = ref<Record<string, string>>({})
const platformNames = ref<Record<string, string>>({})
const deletingTaskId = ref(0)
const imagePreviewOpen = ref(false)
const imagePreviewUrl = ref('')
const imagePreviewTitle = ref('作品预览')

const filters: Array<{ value: GenerationHistoryFilter; label: string }> = [
  { value: 'all', label: '全部' },
  { value: 'succeeded', label: '已完成' },
  { value: 'processing', label: '生成中' },
  { value: 'failed', label: '生成失败' },
  { value: 'cancelled', label: '已取消' },
]

const resultTypeFilters = [
  { value: 'all', label: '全部媒介' },
  { value: 'image', label: '图片' },
  { value: 'video', label: '视频' },
  { value: 'copywriting', label: '文案' },
] as const

const summaryCards = computed(() => [
  { key: 'total', label: '全部任务', value: stats.value.total, filter: 'all' as GenerationHistoryFilter, icon: 'i-lucide-history' },
  { key: 'succeeded', label: '已完成', value: stats.value.succeeded, filter: 'succeeded' as GenerationHistoryFilter, icon: 'i-lucide-circle-check' },
  { key: 'processing', label: '生成中', value: stats.value.processing, filter: 'processing' as GenerationHistoryFilter, icon: 'i-lucide-loader-circle' },
  { key: 'failed', label: '生成失败', value: stats.value.failed, filter: 'failed' as GenerationHistoryFilter, icon: 'i-lucide-circle-x' },
])
const hasActiveFilters = computed(() => activeFilter.value !== 'all' || activeResultType.value !== 'all')

const statusMeta: Record<GenerationHistoryStatus, StatusMeta> = {
  queued: { label: '排队中', color: 'neutral', icon: 'i-lucide-clock-3' },
  submitting: { label: '提交中', color: 'info', icon: 'i-lucide-loader-circle' },
  processing: { label: '生成中', color: 'info', icon: 'i-lucide-loader-circle' },
  persisting: { label: '保存中', color: 'info', icon: 'i-lucide-loader-circle' },
  succeeded: { label: '已完成', color: 'success', icon: 'i-lucide-circle-check' },
  failed: { label: '生成失败', color: 'error', icon: 'i-lucide-circle-x' },
  cancelled: { label: '已取消', color: 'neutral', icon: 'i-lucide-ban' },
}

let loadSequence = 0
let pollTimer: number | undefined

function resetStats() {
  stats.value = { total: 0, succeeded: 0, processing: 0, failed: 0, cancelled: 0 }
}

function clearPollTimer() {
  if (pollTimer !== undefined) window.clearTimeout(pollTimer)
  pollTimer = undefined
}

function schedulePoll() {
  clearPollTimer()
  if (!auth.token || stats.value.processing <= 0) return
  pollTimer = window.setTimeout(() => void loadTasks({ reset: true, silent: true }), 3500)
}

async function loadLabels() {
  try {
    const config = await loadPublicContent()
    skillNames.value = Object.fromEntries((config.skills || []).map((item) => [item.code, item.name]))
    materialNames.value = Object.fromEntries((config.material_types || []).map((item) => [item.code, item.name]))
    platformNames.value = Object.fromEntries((config.platforms || []).map((item) => [item.code, item.name]))
  } catch {
    // 历史任务本身仍可展示，配置名称只用于增强可读性。
  }
}

async function loadTasks(options: { reset?: boolean; silent?: boolean } = {}) {
  const { reset = true, silent = false } = options
  if (!auth.token) {
    clearPollTimer()
    tasks.value = []
    resetStats()
    loadError.value = ''
    hasLoaded.value = true
    loading.value = false
    return
  }

  const sequence = ++loadSequence
  const targetPage = reset ? 1 : pageNo.value + 1
  if (reset) loading.value = !silent
  else loadingMore.value = true
  if (!silent) loadError.value = ''

  try {
    const resultType = activeResultType.value === 'all' ? '' : activeResultType.value
    const result = await loadGenerationHistory(activeFilter.value, targetPage, 20, auth.token, [], resultType)
    if (sequence !== loadSequence) return
    tasks.value = reset ? result.tasks : [...tasks.value, ...result.tasks]
    stats.value = result.stats
    pageNo.value = result.pageNo
    hasMore.value = result.more
    hasLoaded.value = true
  } catch (error) {
    if (sequence !== loadSequence) return
    const message = error instanceof Error ? error.message : '生成历史加载失败'
    if (!silent) {
      loadError.value = message
      toast.add({ title: message, icon: 'i-lucide-circle-alert', color: 'error' })
    }
  } finally {
    if (sequence === loadSequence) {
      loading.value = false
      loadingMore.value = false
      schedulePoll()
    }
  }
}

async function setFilter(value: GenerationHistoryFilter) {
  if (!auth.token) {
    auth.openLogin()
    return
  }
  if (activeFilter.value === value || loading.value || loadingMore.value || refreshing.value) return
  activeFilter.value = value
  await loadTasks({ reset: true })
}

async function setResultType(value: string) {
  if (!auth.token) return auth.openLogin()
  if (activeResultType.value === value || loading.value || loadingMore.value || refreshing.value) return
  activeResultType.value = value
  await loadTasks({ reset: true })
}

async function resetFilters() {
  if (!auth.token) return auth.openLogin()
  if (!hasActiveFilters.value || loading.value || loadingMore.value || refreshing.value) return
  activeFilter.value = 'all'
  activeResultType.value = 'all'
  await loadTasks({ reset: true })
}

async function refresh() {
  if (!auth.token) {
    auth.openLogin()
    return
  }
  if (refreshing.value || loading.value || loadingMore.value) return
  refreshing.value = true
  try {
    await loadTasks({ reset: true, silent: true })
  } finally {
    refreshing.value = false
  }
}

function taskTitle(task: GenerationHistoryTask): string {
  return skillNames.value[task.skillCode]
    || materialNames.value[task.materialType]
    || task.skillCode
    || task.taskType
    || (task.kind === 'video' ? '短视频生成' : '图片生成')
}

function taskDetails(task: GenerationHistoryTask): string[] {
  return [
    platformNames.value[task.platform] || task.platform,
    task.ratio,
    task.results.length ? `${task.results.length} 个作品` : '',
    task.createdAt,
  ].filter(Boolean)
}

function previewUrl(task: GenerationHistoryTask): string {
  const result = task.results.find((item) => item.thumb_url || item.file_url)
  return result?.thumb_url || result?.file_url || ''
}

function isWorking(task: GenerationHistoryTask): boolean {
  return ['queued', 'submitting', 'processing', 'persisting'].includes(task.status)
}

function isTerminal(task: GenerationHistoryTask): boolean {
  return ['succeeded', 'failed', 'cancelled'].includes(task.status)
}

function resultUrl(result: GenerationHistoryTask['results'][number]): string {
  return normalizeWebResourceUrl(result.file_url || result.thumb_url)
}

function openImagePreview(task: GenerationHistoryTask, result: GenerationHistoryTask['results'][number]) {
  const url = resultUrl(result)
  if (!url) return
  imagePreviewUrl.value = url
  imagePreviewTitle.value = `${taskTitle(task)} · 作品 ${result.id}`
  imagePreviewOpen.value = true
}

function downloadResult(result: GenerationHistoryTask['results'][number]) {
  const url = normalizeWebResourceUrl(result.file_url)
  if (!url) {
    toast.add({ title: '作品地址无效，已阻止下载', icon: 'i-lucide-shield-alert', color: 'warning' })
    return
  }
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = `AI-作品-${result.id}`
  anchor.rel = 'noopener noreferrer'
  anchor.style.display = 'none'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
}

function reuseResult(resultId: number) {
  void router.push({ path: '/tools/ai-fashion', query: { result_id: String(resultId) } })
}

async function removeTask(task: GenerationHistoryTask) {
  if (!isTerminal(task) || deletingTaskId.value) return
  if (!window.confirm(`确认删除“${taskTitle(task)}”及其全部作品？删除后不可恢复。`)) return
  deletingTaskId.value = task.id
  try {
    await deleteGenerationTask(task.id, auth.token)
    tasks.value = tasks.value.filter((item) => item.id !== task.id)
    stats.value = {
      ...stats.value,
      total: Math.max(0, stats.value.total - 1),
      succeeded: Math.max(0, stats.value.succeeded - (task.status === 'succeeded' ? 1 : 0)),
      processing: Math.max(0, stats.value.processing - (isTerminal(task) ? 0 : 1)),
      failed: Math.max(0, stats.value.failed - (task.status === 'failed' ? 1 : 0)),
      cancelled: Math.max(0, stats.value.cancelled - (task.status === 'cancelled' ? 1 : 0)),
    }
    toast.add({ title: '作品已删除', icon: 'i-lucide-trash-2', color: 'success' })
    await loadTasks({ reset: true, silent: true })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '作品删除失败', icon: 'i-lucide-circle-alert', color: 'error' })
  } finally {
    deletingTaskId.value = 0
  }
}

watch(
  () => auth.token,
  (token) => {
    if (token) {
      hasLoaded.value = false
      void loadTasks({ reset: true })
    } else {
      ++loadSequence
      clearPollTimer()
      tasks.value = []
      resetStats()
      activeFilter.value = 'all'
      activeResultType.value = 'all'
      loadError.value = ''
      hasLoaded.value = true
    }
  },
)

onMounted(() => {
  void loadLabels()
  void loadTasks({ reset: true })
})

onUnmounted(() => {
  ++loadSequence
  clearPollTimer()
})
</script>

<template>
  <div class="mx-auto max-w-7xl space-y-8 px-4 py-8 sm:px-6 sm:py-12">
    <PageHeader
      v-reveal
      eyebrow="作品管理"
      title="作品库"
      description="集中管理全部生成作品，可预览、下载、复用、筛选或删除终态任务"
      icon="i-lucide-images"
    >
      <template #actions>
        <UButton
          color="neutral"
          variant="ghost"
          icon="i-lucide-refresh-cw"
          :loading="refreshing"
          :disabled="!auth.isLoggedIn || loading || loadingMore || refreshing"
          @click="refresh"
        >
          刷新
        </UButton>
      </template>
    </PageHeader>

    <div v-reveal="60" class="grid grid-cols-2 gap-3 lg:grid-cols-4 lg:gap-4">
      <UCard
        v-for="card in summaryCards"
        :key="card.key"
        role="button"
        :tabindex="auth.isLoggedIn ? 0 : -1"
        :aria-pressed="activeFilter === card.filter"
        class="rounded-2xl shadow-sm transition-shadow"
        :class="[
          activeFilter === card.filter ? 'ring-1 ring-primary' : '',
          auth.isLoggedIn && !loading && !loadingMore && !refreshing ? 'cursor-pointer hover:shadow-md' : 'cursor-default opacity-80',
        ]"
        @click="setFilter(card.filter)"
        @keydown.enter.prevent="setFilter(card.filter)"
        @keydown.space.prevent="setFilter(card.filter)"
      >
        <div class="flex items-center gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 sm:size-11">
            <UIcon
              :name="card.icon"
              class="size-5 text-primary"
              :class="card.key === 'processing' && card.value > 0 ? 'animate-spin' : ''"
            />
          </span>
          <div class="min-w-0">
            <p class="text-xl font-semibold tabular-nums tracking-tight text-highlighted sm:text-2xl">{{ card.value }}</p>
            <p class="truncate text-xs text-muted">{{ card.label }}</p>
          </div>
        </div>
      </UCard>
    </div>

    <div v-reveal="100" class="works-filter-toolbar rounded-2xl bg-default p-3 shadow-sm ring-1 ring-default sm:p-4">
      <div class="works-filter-group">
        <p><UIcon name="i-lucide-list-filter" />任务状态</p>
        <div class="works-filter-options">
          <button v-for="filter in filters" :key="filter.value" type="button" class="works-filter-pill" :class="activeFilter === filter.value ? 'is-active' : ''" :aria-pressed="activeFilter === filter.value" :disabled="!auth.isLoggedIn || loading || loadingMore || refreshing" @click="setFilter(filter.value)">{{ filter.label }}</button>
        </div>
      </div>
      <div class="works-filter-group">
        <p><UIcon name="i-lucide-shapes" />作品媒介</p>
        <div class="works-filter-options">
          <button v-for="filter in resultTypeFilters" :key="filter.value" type="button" class="works-filter-pill" :class="activeResultType === filter.value ? 'is-active' : ''" :aria-pressed="activeResultType === filter.value" :disabled="!auth.isLoggedIn || loading || loadingMore || refreshing" @click="setResultType(filter.value)">{{ filter.label }}</button>
        </div>
      </div>
      <UButton v-if="hasActiveFilters" class="works-filter-reset" color="neutral" variant="ghost" size="xs" icon="i-lucide-rotate-ccw" :disabled="loading || loadingMore || refreshing" @click="resetFilters">重置</UButton>
    </div>

    <UCard class="overflow-hidden rounded-2xl shadow-sm" :ui="{ body: 'p-0 sm:p-0' }">
      <div v-if="!auth.isLoggedIn" class="flex flex-col items-center justify-center gap-3 px-6 py-16 text-center">
        <span class="flex size-14 items-center justify-center rounded-full bg-muted ring-1 ring-default">
          <UIcon name="i-lucide-lock-keyhole" class="size-6 text-dimmed" />
        </span>
        <div>
          <p class="font-medium text-default">登录后查看作品库</p>
          <p class="mt-1 text-sm text-muted">作品与失败任务按当前账号隔离保存</p>
        </div>
        <UButton icon="i-lucide-log-in" @click="auth.openLogin">登录账号</UButton>
      </div>

      <div v-else-if="loading && !hasLoaded" class="divide-y divide-default" aria-label="正在加载生成历史">
        <div v-for="index in 5" :key="index" class="flex items-center gap-4 p-4 sm:p-5">
          <USkeleton class="size-16 shrink-0 rounded-xl sm:size-20" />
          <div class="min-w-0 flex-1 space-y-2.5">
            <USkeleton class="h-4 w-52 max-w-full" />
            <USkeleton class="h-3 w-72 max-w-full" />
            <USkeleton class="h-3 w-44 max-w-full" />
          </div>
          <USkeleton class="h-7 w-20 rounded-full" />
        </div>
      </div>

      <div v-else-if="loadError" class="flex flex-col items-center justify-center gap-3 px-6 py-16 text-center">
        <span class="flex size-14 items-center justify-center rounded-full bg-error/10 ring-1 ring-error/20">
          <UIcon name="i-lucide-circle-alert" class="size-6 text-error" />
        </span>
        <div>
          <p class="font-medium text-default">作品库加载失败</p>
          <p class="mt-1 text-sm text-muted">{{ loadError }}</p>
        </div>
        <UButton color="neutral" variant="outline" icon="i-lucide-refresh-cw" @click="loadTasks({ reset: true })">
          重试
        </UButton>
      </div>

      <ul v-else-if="tasks.length" class="divide-y divide-default">
        <li v-for="task in tasks" :key="task.id" class="p-4 sm:p-5">
          <article class="flex items-start gap-4">
            <div class="relative size-16 shrink-0 overflow-hidden rounded-xl bg-elevated ring-1 ring-inset ring-default sm:size-20">
              <img
                v-if="previewUrl(task)"
                :src="previewUrl(task)"
                :alt="taskTitle(task)"
                loading="lazy"
                class="size-full object-cover"
              />
              <div v-else class="flex size-full items-center justify-center">
                <UIcon
                  :name="statusMeta[task.status].icon"
                  class="size-6"
                  :class="task.status === 'failed' ? 'text-error' : task.status === 'succeeded' ? 'text-success' : 'text-muted'"
                />
              </div>
              <span
                v-if="task.results.length > 1"
                class="absolute bottom-1 right-1 rounded-md bg-black/70 px-1.5 py-0.5 text-[10px] font-medium text-white"
              >
                +{{ task.results.length - 1 }}
              </span>
            </div>

            <div class="min-w-0 flex-1">
              <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0">
                  <h2 class="truncate font-medium text-highlighted">{{ taskTitle(task) }}</h2>
                  <p class="mt-1 truncate text-xs tabular-nums text-dimmed">{{ task.taskNo }}</p>
                </div>
                <UBadge
                  :color="statusMeta[task.status].color"
                  :icon="statusMeta[task.status].icon"
                  variant="subtle"
                  class="self-start"
                  :ui="{ leadingIcon: isWorking(task) ? 'animate-spin' : '' }"
                >
                  {{ statusMeta[task.status].label }}
                </UBadge>
              </div>

              <p class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted">
                <template v-for="(detail, index) in taskDetails(task)" :key="`${task.id}-${detail}`">
                  <span v-if="index" class="text-dimmed" aria-hidden="true">·</span>
                  <span>{{ detail }}</span>
                </template>
              </p>

              <div
                v-if="task.status === 'failed'"
                class="mt-3 flex items-start gap-2 rounded-xl bg-error/5 px-3 py-2.5 text-xs text-error ring-1 ring-inset ring-error/15"
              >
                <UIcon name="i-lucide-triangle-alert" class="mt-0.5 size-3.5 shrink-0" />
                <p class="leading-5">{{ task.failReason || task.summary || '任务执行失败，后端未返回具体原因' }}</p>
              </div>
              <p v-else-if="task.summary" class="mt-2 line-clamp-2 text-xs leading-5 text-muted">{{ task.summary }}</p>

              <div v-if="task.results.length" class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
                <article v-for="result in task.results" :key="result.id" class="group overflow-hidden rounded-xl bg-elevated ring-1 ring-default">
                  <button v-if="result.result_type === 'image' && resultUrl(result)" type="button" class="relative block aspect-square w-full overflow-hidden" :aria-label="`预览作品 ${result.id} 大图`" @click="openImagePreview(task, result)"><img :src="resultUrl(result)" alt="" loading="lazy" class="size-full object-cover transition duration-300 group-hover:scale-[1.03]" /></button>
                  <a v-else-if="result.result_type === 'video' && resultUrl(result)" :href="resultUrl(result)" target="_blank" rel="noopener noreferrer" class="relative block aspect-square overflow-hidden" :aria-label="`预览作品 ${result.id}`"><video :src="resultUrl(result)" muted preload="metadata" class="size-full object-cover" /></a>
                  <span v-else class="flex aspect-square w-full items-center justify-center text-dimmed"><UIcon name="i-lucide-image-off" class="size-5" /></span>
                  <div class="grid grid-cols-2 border-t border-default">
                    <button type="button" class="flex items-center justify-center gap-1 px-2 py-2 text-[11px] text-muted hover:text-highlighted" @click="downloadResult(result)"><UIcon name="i-lucide-download" />下载</button>
                    <button v-if="result.result_type === 'image'" type="button" class="flex items-center justify-center gap-1 border-l border-default px-2 py-2 text-[11px] text-muted hover:text-primary" @click="reuseResult(result.id)"><UIcon name="i-lucide-recycle" />复用</button>
                    <span v-else class="border-l border-default px-2 py-2 text-center text-[11px] text-dimmed">{{ result.result_type }}</span>
                  </div>
                </article>
              </div>

              <div class="mt-3 flex flex-wrap gap-2">
                <UButton
                  size="sm"
                  color="neutral"
                  variant="soft"
                  :icon="isWorking(task) ? 'i-lucide-activity' : 'i-lucide-file-search-2'"
                  :to="{ name: 'generation-detail', params: { id: task.id } }"
                >
                  {{ isWorking(task) ? '查看生成详情' : '查看任务详情' }}
                </UButton>
                <UButton v-if="isTerminal(task)" size="sm" color="error" variant="ghost" icon="i-lucide-trash-2" :loading="deletingTaskId === task.id" :disabled="Boolean(deletingTaskId)" @click="removeTask(task)">删除</UButton>
              </div>
            </div>
          </article>
        </li>
      </ul>

      <div v-else class="flex flex-col items-center justify-center gap-3 px-6 py-16 text-center">
        <span class="flex size-14 items-center justify-center rounded-full bg-muted ring-1 ring-default">
          <UIcon :name="activeFilter === 'failed' ? 'i-lucide-circle-check-big' : 'i-lucide-images'" class="size-6 text-dimmed" />
        </span>
        <div>
          <p class="font-medium text-default">{{ activeFilter === 'all' && activeResultType === 'all' ? '作品库还是空的' : '该筛选下暂无作品' }}</p>
          <p class="mt-1 text-sm text-muted">
            {{ activeFilter === 'failed' ? '目前没有失败任务' : activeFilter === 'all' ? '完成一次创作后，任务状态和作品会出现在这里' : '可以切换其他状态继续查看' }}
          </p>
        </div>
      </div>

      <div v-if="tasks.length && hasMore" class="border-t border-default p-4 text-center">
        <UButton
          color="neutral"
          variant="soft"
          icon="i-lucide-chevron-down"
          :loading="loadingMore"
          :disabled="loading || refreshing"
          @click="loadTasks({ reset: false })"
        >
          加载更多
        </UButton>
      </div>
    </UCard>

    <UModal v-model:open="imagePreviewOpen" :ui="{ content: 'sm:max-w-[min(96vw,1280px)]' }">
      <template #content>
        <section class="flex h-[min(92vh,960px)] min-h-0 flex-col overflow-hidden bg-default">
          <header class="flex shrink-0 items-center justify-between gap-4 border-b border-default px-4 py-3 sm:px-5">
            <div class="min-w-0"><h2 class="truncate text-sm font-semibold text-highlighted">{{ imagePreviewTitle }}</h2><p class="mt-0.5 text-xs text-muted">上下滚动查看完整图片</p></div>
            <UButton icon="i-lucide-x" color="neutral" variant="ghost" size="sm" aria-label="关闭大图预览" @click="imagePreviewOpen = false" />
          </header>
          <div class="min-h-0 flex-1 overflow-auto bg-[#101114] p-3 sm:p-5"><img v-if="imagePreviewUrl" :src="imagePreviewUrl" :alt="imagePreviewTitle" class="mx-auto block h-auto max-w-full rounded-lg bg-white shadow-2xl" /></div>
          <footer class="flex shrink-0 justify-end gap-2 border-t border-default px-4 py-3 sm:px-5"><UButton color="neutral" variant="outline" icon="i-lucide-external-link" :href="imagePreviewUrl" target="_blank" rel="noopener noreferrer">打开原图</UButton><UButton @click="imagePreviewOpen = false">完成</UButton></footer>
        </section>
      </template>
    </UModal>
  </div>
</template>

<style scoped>
.works-filter-toolbar { display:flex;flex-wrap:wrap;align-items:center;gap:12px 20px; }
.works-filter-group { display:flex;min-width:0;align-items:center;gap:9px; }
.works-filter-group>p { display:flex;flex:none;align-items:center;gap:5px;white-space:nowrap;font-size:11px;font-weight:600;color:var(--ui-text-muted); }
.works-filter-group>p svg { width:14px;height:14px;color:var(--ui-text-dimmed); }
.works-filter-options { display:flex;flex-wrap:wrap;gap:3px;border-radius:11px;background:var(--ui-bg-elevated);padding:3px;box-shadow:inset 0 0 0 1px var(--ui-border); }
.works-filter-pill { min-height:28px;border-radius:8px;padding:5px 10px;white-space:nowrap;color:var(--ui-text-muted);font-size:11px;transition:.18s; }
.works-filter-pill:hover:not(:disabled) { color:var(--ui-text-highlighted); }.works-filter-pill.is-active { background:var(--ui-bg);color:var(--ui-text-highlighted);font-weight:600;box-shadow:0 2px 8px rgb(15 23 42 / 8%); }.works-filter-pill:disabled { opacity:.45; }
.works-filter-reset { margin-left:auto; }
@media (max-width:767px) { .works-filter-toolbar { align-items:stretch; }.works-filter-group { flex-direction:column;align-items:stretch;gap:6px; }.works-filter-options { width:100%; }.works-filter-reset { margin-left:0;align-self:flex-start; } }
</style>
