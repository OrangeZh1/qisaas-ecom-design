<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import { useRoute, useRouter } from 'vue-router'
import PageHeader from '@/components/ui/PageHeader.vue'
import { useAuthStore } from '@/stores/auth'
import {
  loadGenerationHistoryTask,
  loadPublicContent,
  type GenerationHistoryStatus,
  type GenerationHistoryTask,
  type GenerationTaskResult,
} from '@/services/ecomDesign'
import type { UiColor } from '@/utils/display'
import { normalizeWebResourceUrl } from '@/lib/safeUrl'

interface StatusMeta {
  label: string
  color: UiColor
  icon: string
}

const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuthStore()

const task = ref<GenerationHistoryTask | null>(null)
const loading = ref(false)
const refreshing = ref(false)
const errorMessage = ref('')
const selectedResultId = ref(0)
const downloading = ref(false)
const skillNames = ref<Record<string, string>>({})
const materialNames = ref<Record<string, string>>({})
const platformNames = ref<Record<string, string>>({})
const industryNames = ref<Record<string, string>>({})
const languageNames = ref<Record<string, string>>({})

const statusMeta: Record<GenerationHistoryStatus, StatusMeta> = {
  queued: { label: '排队中', color: 'neutral', icon: 'i-lucide-clock-3' },
  submitting: { label: '提交中', color: 'info', icon: 'i-lucide-loader-circle' },
  processing: { label: '生成中', color: 'info', icon: 'i-lucide-loader-circle' },
  persisting: { label: '保存中', color: 'info', icon: 'i-lucide-loader-circle' },
  succeeded: { label: '已完成', color: 'success', icon: 'i-lucide-circle-check' },
  failed: { label: '生成失败', color: 'error', icon: 'i-lucide-circle-x' },
  cancelled: { label: '已取消', color: 'neutral', icon: 'i-lucide-ban' },
}

const phaseNames: Record<string, string> = {
  queued: '等待执行',
  submitting: '正在提交',
  processing: 'AI 正在生成',
  persisting: '正在保存作品',
  completed: '生成完成',
  succeeded: '生成完成',
  failed: '执行失败',
  cancelled: '已取消',
}

let loadSequence = 0
let pollTimer: number | undefined

const taskId = computed(() => Number(route.params.id || 0))
const availableResults = computed(() => task.value?.results.filter((item) => Boolean(normalizeWebResourceUrl(item.file_url))) || [])
const referenceImages = computed(() => task.value?.referenceImages.filter((item) => Boolean(normalizeWebResourceUrl(item))) || [])
const selectedResult = computed(() => (
  availableResults.value.find((item) => item.id === selectedResultId.value)
  || availableResults.value[0]
  || null
))
const isWorking = computed(() => Boolean(task.value && ['queued', 'submitting', 'processing', 'persisting'].includes(task.value.status)))
const title = computed(() => {
  const current = task.value
  if (!current) return '作品详情'
  return skillNames.value[current.skillCode]
    || materialNames.value[current.materialType]
    || current.skillCode
    || current.taskType
    || (current.kind === 'video' ? '短视频作品' : '图片作品')
})
const description = computed(() => task.value?.summary || '查看本次任务生成的全部作品与创作信息')
const currentStatus = computed(() => statusMeta[task.value?.status || 'queued'])
const studioPath = computed(() => {
  const material = task.value?.materialType || ''
  if (material === 'detail_page') return '/studio/detail'
  if (material === 'sku_image') return '/studio/sku'
  if (material === 'promo_poster') return '/studio/promo'
  if (material === 'banner') return '/studio/banner'
  if (task.value?.kind === 'video' || material.includes('video')) return '/studio/video'
  return '/studio/image'
})

function clearPollTimer() {
  if (pollTimer !== undefined) window.clearTimeout(pollTimer)
  pollTimer = undefined
}

function schedulePoll() {
  clearPollTimer()
  if (!auth.token || !isWorking.value) return
  pollTimer = window.setTimeout(() => void loadTask(true), 3500)
}

async function loadLabels() {
  try {
    const config = await loadPublicContent()
    skillNames.value = Object.fromEntries((config.skills || []).map((item) => [item.code, item.name]))
    materialNames.value = Object.fromEntries((config.material_types || []).map((item) => [item.code, item.name]))
    platformNames.value = Object.fromEntries((config.platforms || []).map((item) => [item.code, item.name]))
    industryNames.value = Object.fromEntries((config.industries || []).map((item) => [item.code, item.name]))
    languageNames.value = Object.fromEntries((config.languages || []).map((item) => [item.code, item.zh || item.native || item.code]))
  } catch {
    // 配置名称只增强可读性，不影响作品详情主流程。
  }
}

async function loadTask(silent = false) {
  clearPollTimer()
  if (!auth.token) {
    task.value = null
    errorMessage.value = ''
    loading.value = false
    return
  }
  if (!Number.isInteger(taskId.value) || taskId.value <= 0) {
    task.value = null
    errorMessage.value = '作品编号无效'
    return
  }

  const sequence = ++loadSequence
  if (!silent) loading.value = true
  errorMessage.value = ''
  try {
    const result = await loadGenerationHistoryTask(taskId.value, auth.token)
    if (sequence !== loadSequence) return
    task.value = result
    if (!result.results.some((item) => item.id === selectedResultId.value && item.file_url)) {
      selectedResultId.value = result.results.find((item) => item.file_url)?.id || 0
    }
  } catch (error) {
    if (sequence !== loadSequence) return
    errorMessage.value = error instanceof Error ? error.message : '作品详情加载失败'
    if (silent) toast.add({ title: errorMessage.value, icon: 'i-lucide-circle-alert', color: 'error' })
  } finally {
    if (sequence === loadSequence) {
      loading.value = false
      refreshing.value = false
      schedulePoll()
    }
  }
}

async function refresh() {
  if (refreshing.value || loading.value) return
  refreshing.value = true
  await loadTask(true)
}

function backToHistory() {
  router.push('/works')
}

function resultFilename(result: GenerationTaskResult): string {
  try {
    const filename = new URL(normalizeWebResourceUrl(result.file_url)).pathname.split('/').pop() || ''
    return decodeURIComponent(filename)
  } catch {
    return `作品-${result.id}`
  }
}

function triggerDownload(result: GenerationTaskResult): boolean {
  const safeUrl = normalizeWebResourceUrl(result.file_url)
  if (!safeUrl) return false
  const anchor = document.createElement('a')
  anchor.href = safeUrl
  anchor.download = resultFilename(result)
  anchor.rel = 'noopener noreferrer'
  anchor.style.display = 'none'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  return true
}

function downloadResult(result: GenerationTaskResult) {
  if (!result.file_url || downloading.value) return
  downloading.value = true
  try {
    if (!triggerDownload(result)) {
      toast.add({ title: '作品地址无效，已阻止下载', icon: 'i-lucide-shield-alert', color: 'warning' })
      return
    }
    toast.add({ title: '已开始下载', icon: 'i-lucide-download', color: 'success' })
  } finally {
    downloading.value = false
  }
}

function downloadAll() {
  if (!availableResults.value.length || downloading.value) return
  downloading.value = true
  try {
    if (availableResults.value.some((result) => !triggerDownload(result))) {
      toast.add({ title: '部分作品地址无效，已阻止下载', icon: 'i-lucide-shield-alert', color: 'warning' })
      return
    }
    toast.add({
      title: `已开始下载 ${availableResults.value.length} 个作品`,
      description: '如浏览器询问，请允许本站下载多个文件',
      icon: 'i-lucide-download',
      color: 'success',
    })
  } finally {
    downloading.value = false
  }
}

function resultMeta(result: GenerationTaskResult): string {
  const size = result.width && result.height ? `${result.width} × ${result.height}` : task.value?.ratio || ''
  const duration = result.duration ? `${result.duration} 秒` : ''
  const role = result.role === 'composite' ? '最终详情长图' : result.role === 'segment' ? (result.segment_name || `详情分段 ${result.segment_index || ''}`.trim()) : ''
  return [role || (result.result_type === 'video' ? '视频' : '图片'), size, duration].filter(Boolean).join(' · ')
}

function taskInfo(): Array<{ label: string; value: string }> {
  const current = task.value
  if (!current) return []
  return [
    { label: '任务编号', value: current.taskNo },
    { label: '供应商任务 ID', value: current.externalTaskId || (isWorking.value ? '等待 Worker 提交' : '—') },
    { label: '创作类型', value: skillNames.value[current.skillCode] || materialNames.value[current.materialType] || current.skillCode || current.taskType || '—' },
    { label: '适用平台', value: platformNames.value[current.platform] || current.platform || '通用平台' },
    { label: '行业方向', value: industryNames.value[current.industry] || current.industry || '通用行业' },
    { label: '画面比例', value: current.ratio || '—' },
    { label: '语言', value: current.languageCodes.map((code) => languageNames.value[code] || code).join('、') || '—' },
    { label: '生成时间', value: current.createdAt || '—' },
  ]
}

watch(
  [taskId, () => auth.token],
  () => {
    ++loadSequence
    selectedResultId.value = 0
    void loadTask()
  },
  { immediate: true },
)

void loadLabels()

onUnmounted(() => {
  ++loadSequence
  clearPollTimer()
})
</script>

<template>
  <div class="mx-auto max-w-7xl space-y-7 px-4 py-8 sm:px-6 sm:py-12">
    <button
      type="button"
      class="inline-flex items-center gap-2 text-sm font-medium text-muted transition-colors hover:text-highlighted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
      @click="backToHistory"
    >
      <UIcon name="i-lucide-arrow-left" class="size-4" />
      返回作品库
    </button>

    <PageHeader
      eyebrow="作品管理"
      :title="title"
      :description="description"
      icon="i-lucide-gallery-horizontal-end"
    >
      <template #actions>
        <UBadge
          v-if="task"
          :color="currentStatus.color"
          :icon="currentStatus.icon"
          variant="subtle"
          size="lg"
          :ui="{ leadingIcon: isWorking ? 'animate-spin' : '' }"
        >
          {{ currentStatus.label }}
        </UBadge>
        <UButton
          color="neutral"
          variant="ghost"
          icon="i-lucide-refresh-cw"
          :loading="refreshing"
          :disabled="!auth.isLoggedIn || loading || refreshing"
          @click="refresh"
        >
          刷新
        </UButton>
      </template>
    </PageHeader>

    <div v-if="!auth.isLoggedIn" class="rounded-3xl bg-default px-6 py-16 text-center shadow-sm ring-1 ring-default">
      <span class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-muted ring-1 ring-inset ring-default">
        <UIcon name="i-lucide-lock-keyhole" class="size-6 text-dimmed" />
      </span>
      <h2 class="mt-5 font-semibold text-highlighted">登录后查看作品详情</h2>
      <p class="mt-1 text-sm text-muted">作品仅对创建任务的当前账号可见</p>
      <UButton class="mt-5" icon="i-lucide-log-in" @click="auth.openLogin">登录账号</UButton>
    </div>

    <div v-else-if="loading" class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
      <USkeleton class="aspect-[4/3] min-h-[480px] w-full rounded-3xl" />
      <div class="space-y-4">
        <USkeleton class="h-40 w-full rounded-3xl" />
        <USkeleton class="h-80 w-full rounded-3xl" />
      </div>
    </div>

    <div v-else-if="errorMessage" class="rounded-3xl bg-default px-6 py-16 text-center shadow-sm ring-1 ring-default">
      <span class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-error/10 text-error ring-1 ring-inset ring-error/20">
        <UIcon name="i-lucide-image-off" class="size-6" />
      </span>
      <h2 class="mt-5 font-semibold text-highlighted">作品暂时无法查看</h2>
      <p class="mx-auto mt-2 max-w-md text-sm text-muted">{{ errorMessage }}</p>
      <div class="mt-6 flex flex-wrap justify-center gap-2">
        <UButton color="neutral" variant="outline" icon="i-lucide-arrow-left" @click="backToHistory">返回作品库</UButton>
        <UButton icon="i-lucide-refresh-cw" @click="loadTask()">重新加载</UButton>
      </div>
    </div>

    <template v-else-if="task">
      <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_320px] xl:grid-cols-[minmax(0,1fr)_360px]">
        <section class="min-w-0 space-y-4">
          <div class="overflow-hidden rounded-3xl bg-default shadow-sm ring-1 ring-default">
            <div class="relative flex min-h-[440px] items-center justify-center overflow-hidden bg-elevated/70 p-3 sm:min-h-[560px] sm:p-6">
              <template v-if="selectedResult">
                <video
                  v-if="selectedResult.result_type === 'video'"
                  :src="normalizeWebResourceUrl(selectedResult.file_url)"
                  :poster="normalizeWebResourceUrl(selectedResult.thumb_url) || undefined"
                  controls
                  playsinline
                  class="max-h-[72vh] max-w-full rounded-2xl bg-black shadow-lg"
                />
                <img
                  v-else
                  :src="normalizeWebResourceUrl(selectedResult.file_url)"
                  :alt="`${title} ${availableResults.findIndex((item) => item.id === selectedResult?.id) + 1}`"
                  class="max-h-[72vh] max-w-full rounded-2xl object-contain shadow-lg ring-1 ring-black/5 dark:ring-white/10"
                />
              </template>
              <div v-else class="flex max-w-sm flex-col items-center text-center">
                <span class="flex size-16 items-center justify-center rounded-2xl bg-default ring-1 ring-default">
                  <UIcon :name="isWorking ? 'i-lucide-loader-circle' : 'i-lucide-images'" class="size-7 text-dimmed" :class="isWorking ? 'animate-spin' : ''" />
                </span>
                <h2 class="mt-5 font-semibold text-highlighted">{{ isWorking ? '作品正在生成' : '该任务暂无可查看作品' }}</h2>
                <p class="mt-2 text-sm leading-6 text-muted">{{ isWorking ? (task.summary || '任务正在处理中，完成后会自动显示在这里') : task.failReason || task.summary || '任务未返回作品文件' }}</p>
              </div>
            </div>

            <div v-if="selectedResult" class="flex flex-col gap-3 border-t border-default px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
              <div>
                <p class="text-sm font-medium text-highlighted">作品 {{ availableResults.findIndex((item) => item.id === selectedResult?.id) + 1 }}</p>
                <p class="mt-0.5 text-xs text-muted">{{ resultMeta(selectedResult) }}</p>
              </div>
              <div class="flex flex-wrap gap-2">
                <UButton
                  color="neutral"
                  variant="outline"
                  icon="i-lucide-external-link"
                  :href="normalizeWebResourceUrl(selectedResult.file_url)"
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  查看原文件
                </UButton>
                <UButton icon="i-lucide-download" :loading="downloading" @click="downloadResult(selectedResult)">
                  下载作品
                </UButton>
              </div>
            </div>
          </div>

          <div v-if="availableResults.length > 1" class="rounded-3xl bg-default p-4 shadow-sm ring-1 ring-default sm:p-5">
            <div class="mb-4 flex items-center justify-between gap-4">
              <div>
                <h2 class="text-sm font-semibold text-highlighted">本次生成的全部作品</h2>
                <p class="mt-1 text-xs text-muted">共 {{ availableResults.length }} 个，点击缩略图切换查看</p>
              </div>
              <UButton size="sm" color="neutral" variant="ghost" icon="i-lucide-download" :loading="downloading" @click="downloadAll">全部下载</UButton>
            </div>
            <div class="grid grid-cols-3 gap-3 sm:grid-cols-4 md:grid-cols-5 xl:grid-cols-6">
              <button
                v-for="(result, index) in availableResults"
                :key="result.id"
                type="button"
                class="group relative aspect-square overflow-hidden rounded-2xl bg-elevated ring-1 transition hover:-translate-y-0.5 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                :class="result.id === selectedResult?.id ? 'ring-2 ring-primary' : 'ring-default'"
                :aria-label="`查看作品 ${index + 1}`"
                :aria-pressed="result.id === selectedResult?.id"
                @click="selectedResultId = result.id"
              >
                <img v-if="normalizeWebResourceUrl(result.thumb_url || result.file_url)" :src="normalizeWebResourceUrl(result.thumb_url || result.file_url)" alt="" class="size-full object-cover transition duration-300 group-hover:scale-[1.03]" />
                <span class="absolute bottom-1.5 left-1.5 rounded-md bg-black/65 px-1.5 py-0.5 text-[10px] font-medium text-white">{{ result.role === 'composite' ? '长图' : result.segment_name || index + 1 }}</span>
                <UIcon v-if="result.result_type === 'video'" name="i-lucide-circle-play" class="absolute left-1/2 top-1/2 size-7 -translate-x-1/2 -translate-y-1/2 text-white drop-shadow" />
              </button>
            </div>
          </div>
        </section>

        <aside class="space-y-4 lg:sticky lg:top-6">
          <section class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-default sm:p-6">
            <p class="flex items-center gap-2 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed">
              <span class="inline-block size-1.5 bg-orange-500 dark:bg-orange-400" aria-hidden="true" />
              任务状态
            </p>
            <div class="mt-5 flex items-center gap-3">
              <span class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-muted ring-1 ring-inset ring-default">
                <UIcon
                  :name="currentStatus.icon"
                  class="size-5"
                  :class="[
                    isWorking ? 'animate-spin' : '',
                    task.status === 'failed' ? 'text-error' : task.status === 'succeeded' ? 'text-success' : 'text-muted',
                  ]"
                />
              </span>
              <div class="min-w-0">
                <p class="font-semibold text-highlighted">{{ currentStatus.label }}</p>
                <p class="mt-0.5 text-xs text-muted">{{ phaseNames[task.phase] || task.phase || currentStatus.label }}</p>
              </div>
            </div>
            <div v-if="isWorking" class="mt-5 rounded-2xl bg-primary/5 p-3 text-xs leading-5 text-muted ring-1 ring-inset ring-primary/10">
              {{ task.summary || '任务正在处理中，完成后会自动更新作品结果。' }}
            </div>
            <div v-if="task.status === 'failed'" class="mt-5 flex items-start gap-2 rounded-2xl bg-error/5 p-3 text-xs leading-5 text-error ring-1 ring-inset ring-error/15">
              <UIcon name="i-lucide-triangle-alert" class="mt-0.5 size-4 shrink-0" />
              <p>{{ task.failReason || task.summary || '任务执行失败，后端未返回具体原因' }}</p>
            </div>
          </section>

          <section v-if="referenceImages.length" class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-default sm:p-6">
            <div class="flex items-center justify-between gap-3">
              <h2 class="text-sm font-semibold text-highlighted">本次参考图</h2>
              <UBadge color="neutral" variant="subtle">{{ referenceImages.length }} 张</UBadge>
            </div>
            <div class="mt-4 grid grid-cols-3 gap-2">
              <a
                v-for="(image, index) in referenceImages"
                :key="image"
                :href="normalizeWebResourceUrl(image)"
                target="_blank"
                rel="noopener noreferrer"
                class="group relative aspect-square overflow-hidden rounded-xl bg-elevated ring-1 ring-default focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                :aria-label="`查看参考图 ${index + 1}`"
              >
                <img :src="normalizeWebResourceUrl(image)" :alt="`参考图 ${index + 1}`" class="size-full object-cover transition duration-300 group-hover:scale-[1.03]" />
                <span class="absolute bottom-1 left-1 rounded bg-black/65 px-1.5 py-0.5 text-[10px] text-white">{{ index + 1 }}</span>
              </a>
            </div>
          </section>

          <section class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-default sm:p-6">
            <div class="flex items-center justify-between gap-3">
              <h2 class="text-sm font-semibold text-highlighted">创作信息</h2>
              <UBadge color="neutral" variant="subtle">{{ availableResults.length }} 个作品</UBadge>
            </div>
            <dl class="mt-4 divide-y divide-default border-y border-default text-sm">
              <div v-for="item in taskInfo()" :key="item.label" class="grid grid-cols-[76px_minmax(0,1fr)] gap-3 py-3">
                <dt class="text-muted">{{ item.label }}</dt>
                <dd class="break-words text-right font-medium text-highlighted" :class="item.label === '任务编号' ? 'font-mono text-xs' : ''">{{ item.value }}</dd>
              </div>
            </dl>
            <UButton class="mt-5" block color="neutral" variant="soft" trailing-icon="i-lucide-arrow-right" :to="studioPath">
              继续创作
            </UButton>
          </section>
        </aside>
      </div>
    </template>
  </div>
</template>
