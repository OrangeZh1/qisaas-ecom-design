<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import PageHeader from '@/components/ui/PageHeader.vue'
import { normalizeWebResourceUrl } from '@/lib/safeUrl'
import {
  createGenerationTask,
  loadGenerationTask,
  uploadAnalysisImage,
  type BackgroundRemovalCreatePayload,
} from '@/services/ecomDesign'
import { useAuthStore } from '@/stores/auth'

type OutputFormat = 'webp' | 'png'
type BorderMode = 0 | 1 | 2
type PresetCode = 'smart_product' | 'tight_subject' | 'apparel_print'
type WorkStatus =
  | 'idle'
  | 'uploading'
  | 'creating'
  | 'queued'
  | 'processing'
  | 'persisting'
  | 'succeeded'
  | 'failed'
  | 'polling_error'

const ACCEPTED_IMAGE_TYPES = new Set(['image/jpeg', 'image/png', 'image/webp'])
const MAX_FILE_BYTES = 10 * 1024 * 1024
const MAX_IMAGE_EDGE = 8192
const MAX_IMAGE_PIXELS = 16_000_000

const borderOptions: Array<{ value: BorderMode; label: string; desc: string }> = [
  { value: 0, label: '不增强', desc: '保留自然边缘' },
  { value: 1, label: '标准增强', desc: '适合多数商品图' },
  { value: 2, label: '高度增强', desc: '强化复杂毛发与细节' },
]
const formatOptions: OutputFormat[] = ['webp', 'png']
const presetOptions: Array<{
  code: PresetCode
  label: string
  desc: string
  icon: string
  recommended?: boolean
  border: BorderMode
  crop: boolean
  stampCrop: boolean
}> = [
  { code: 'smart_product', label: '智能商品抠图', desc: '自然留白，标准边缘增强', icon: 'i-lucide-sparkles', recommended: true, border: 1, crop: false, stampCrop: false },
  { code: 'tight_subject', label: '紧贴主体', desc: '去除透明留白，适合上架', icon: 'i-lucide-scan', border: 1, crop: true, stampCrop: false },
  { code: 'apparel_print', label: '服装印花', desc: '识别图案并强化复杂边缘', icon: 'i-lucide-shirt', border: 2, crop: true, stampCrop: true },
]

const auth = useAuthStore()
const toast = useToast()
const fileInput = ref<HTMLInputElement | null>(null)
const selectedFile = ref<File | null>(null)
const sourcePreviewUrl = ref('')
const sourceWidth = ref(0)
const sourceHeight = ref(0)
const dragging = ref(false)
const validating = ref(false)
const uploadedStoragePath = ref('')

const outputFormat = ref<OutputFormat>('webp')
const crop = ref(false)
const border = ref<BorderMode>(1)
const stampCrop = ref(false)

const workStatus = ref<WorkStatus>('idle')
const taskId = ref(0)
const taskNo = ref('')
const taskProgress = ref(0)
const taskSummary = ref('')
const errorMessage = ref('')
const resultUrl = ref('')
const resultWidth = ref(0)
const resultHeight = ref(0)
const activeOutputFormat = ref<OutputFormat>('webp')
const resultOutputFormat = ref<OutputFormat>('webp')
const pendingClientRequestId = ref('')
let pollTimer: number | undefined
let pollFailures = 0
let runSequence = 0
let fileSequence = 0

const isWorking = computed(() => ['uploading', 'creating', 'queued', 'processing', 'persisting'].includes(workStatus.value))
const safeResultUrl = computed(() => normalizeWebResourceUrl(resultUrl.value))
const sourceSizeLabel = computed(() => {
  const file = selectedFile.value
  if (!file) return ''
  const megabytes = file.size / 1024 / 1024
  return `${sourceWidth.value} × ${sourceHeight.value} · ${megabytes >= 1 ? megabytes.toFixed(1) : megabytes.toFixed(2)} MB`
})
const statusMeta = computed(() => {
  switch (workStatus.value) {
    case 'uploading': return { label: '正在上传', icon: 'i-lucide-cloud-upload', color: 'text-info' }
    case 'creating': return { label: '正在创建任务', icon: 'i-lucide-loader-circle', color: 'text-info' }
    case 'queued': return { label: '排队中', icon: 'i-lucide-clock-3', color: 'text-warning' }
    case 'processing': return { label: '正在智能抠图', icon: 'i-lucide-loader-circle', color: 'text-info' }
    case 'persisting': return { label: '正在保存结果', icon: 'i-lucide-save', color: 'text-info' }
    case 'succeeded': return { label: '抠图完成', icon: 'i-lucide-circle-check', color: 'text-success' }
    case 'polling_error': return { label: '查询暂时中断', icon: 'i-lucide-wifi-off', color: 'text-warning' }
    case 'failed': return { label: '处理失败', icon: 'i-lucide-circle-x', color: 'text-error' }
    default: return { label: '等待开始', icon: 'i-lucide-scan-line', color: 'text-muted' }
  }
})
const displayedProgress = computed(() => {
  if (workStatus.value === 'uploading') return 8
  if (workStatus.value === 'creating') return 15
  if (workStatus.value === 'succeeded') return 100
  return Math.max(0, Math.min(99, taskProgress.value))
})
const activePresetCode = computed<PresetCode | 'custom'>(() => {
  const preset = presetOptions.find((item) => item.border === border.value && item.crop === crop.value && item.stampCrop === stampCrop.value)
  return preset?.code || 'custom'
})
const primaryActionLabel = computed(() => {
  if (!selectedFile.value) return '选择图片'
  if (validating.value) return '正在检查图片'
  if (isWorking.value) return statusMeta.value.label
  if (workStatus.value === 'polling_error' && taskId.value) return '继续查询原任务'
  if (safeResultUrl.value) return `下载 ${resultOutputFormat.value.toUpperCase()}`
  if (!auth.isLoggedIn) return '登录后开始抠图'
  if (workStatus.value === 'failed') return '重新尝试抠图'
  return '开始智能抠图'
})
const primaryActionIcon = computed(() => {
  if (!selectedFile.value) return 'i-lucide-image-up'
  if (workStatus.value === 'polling_error') return 'i-lucide-refresh-cw'
  if (safeResultUrl.value && !isWorking.value) return 'i-lucide-download'
  if (!auth.isLoggedIn) return 'i-lucide-log-in'
  return 'i-lucide-scan-line'
})

watch([outputFormat, crop, border, stampCrop], () => {
  // A changed option is an intentional new operation. An unchanged retry keeps
  // the previous key so a lost create response cannot reserve quota twice.
  if (!isWorking.value && taskId.value === 0) pendingClientRequestId.value = ''
})

function createClientRequestId(): string {
  const browserCrypto = globalThis.crypto
  if (typeof browserCrypto?.randomUUID === 'function') return browserCrypto.randomUUID()
  if (typeof browserCrypto?.getRandomValues !== 'function')
    throw new Error('当前浏览器无法安全生成请求标识，请升级浏览器后重试')
  const bytes = browserCrypto.getRandomValues(new Uint8Array(16))
  bytes[6] = (bytes[6]! & 0x0f) | 0x40
  bytes[8] = (bytes[8]! & 0x3f) | 0x80
  const hex = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}

function applyPreset(code: PresetCode) {
  if (isWorking.value) return
  const preset = presetOptions.find((item) => item.code === code)
  if (!preset) return
  border.value = preset.border
  crop.value = preset.crop
  stampCrop.value = preset.stampCrop
}

function handlePrimaryAction() {
  if (!selectedFile.value) fileInput.value?.click()
  else if (workStatus.value === 'polling_error' && taskId.value) resumePolling()
  else if (safeResultUrl.value && !isWorking.value) downloadResult()
  else void processImage()
}

function clearPollTimer() {
  if (pollTimer !== undefined) window.clearTimeout(pollTimer)
  pollTimer = undefined
}

function revokeSourcePreview() {
  if (sourcePreviewUrl.value.startsWith('blob:')) URL.revokeObjectURL(sourcePreviewUrl.value)
  sourcePreviewUrl.value = ''
}

function inspectImage(file: File): Promise<{ width: number; height: number }> {
  return new Promise((resolve, reject) => {
    const objectUrl = URL.createObjectURL(file)
    const image = new Image()
    image.onload = () => {
      const dimensions = { width: image.naturalWidth, height: image.naturalHeight }
      URL.revokeObjectURL(objectUrl)
      resolve(dimensions)
    }
    image.onerror = () => {
      URL.revokeObjectURL(objectUrl)
      reject(new Error('图片无法读取，请确认文件未损坏'))
    }
    image.src = objectUrl
  })
}

async function selectFile(file: File | undefined) {
  if (!file) return
  const sequence = ++fileSequence
  errorMessage.value = ''
  if (!ACCEPTED_IMAGE_TYPES.has(file.type.toLowerCase())) {
    toast.add({
      title: '图片格式不支持',
      description: '请选择 JPEG、JPG、PNG 或 WebP 图片，GIF 不支持。',
      color: 'warning',
      icon: 'i-lucide-file-warning',
    })
    return
  }
  if (file.size <= 0 || file.size > MAX_FILE_BYTES) {
    toast.add({
      title: file.size <= 0 ? '图片文件为空' : '图片超过 10MB',
      description: '请压缩图片后重新上传，单张图片最大 10MB。',
      color: 'warning',
      icon: 'i-lucide-file-warning',
    })
    return
  }

  validating.value = true
  try {
    const dimensions = await inspectImage(file)
    if (sequence !== fileSequence) return
    if (
      dimensions.width <= 0
      || dimensions.height <= 0
      || dimensions.width > MAX_IMAGE_EDGE
      || dimensions.height > MAX_IMAGE_EDGE
      || dimensions.width * dimensions.height > MAX_IMAGE_PIXELS
    ) {
      toast.add({
        title: '图片尺寸超出处理范围',
        description: '单边不能超过 8192px，图片总像素不能超过 1600 万。',
        color: 'warning',
        icon: 'i-lucide-scan-line',
      })
      return
    }

    ++runSequence
    clearPollTimer()
    revokeSourcePreview()
    selectedFile.value = file
    sourcePreviewUrl.value = URL.createObjectURL(file)
    sourceWidth.value = dimensions.width
    sourceHeight.value = dimensions.height
    uploadedStoragePath.value = ''
    pendingClientRequestId.value = ''
    taskId.value = 0
    taskNo.value = ''
    taskProgress.value = 0
    taskSummary.value = ''
    errorMessage.value = ''
    resultUrl.value = ''
    resultWidth.value = 0
    resultHeight.value = 0
    activeOutputFormat.value = outputFormat.value
    resultOutputFormat.value = outputFormat.value
    workStatus.value = 'idle'
  } catch (error) {
    if (sequence !== fileSequence) return
    toast.add({
      title: '图片读取失败',
      description: error instanceof Error ? error.message : '请更换图片后重试',
      color: 'error',
      icon: 'i-lucide-image-off',
    })
  } finally {
    if (sequence === fileSequence) validating.value = false
  }
}

function onFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  void selectFile(input.files?.[0])
  input.value = ''
}

function onDrop(event: DragEvent) {
  dragging.value = false
  if (isWorking.value) return
  void selectFile(event.dataTransfer?.files?.[0])
}

function removeFile() {
  if (isWorking.value) return
  ++fileSequence
  ++runSequence
  clearPollTimer()
  revokeSourcePreview()
  selectedFile.value = null
  uploadedStoragePath.value = ''
  pendingClientRequestId.value = ''
  sourceWidth.value = 0
  sourceHeight.value = 0
  taskId.value = 0
  taskNo.value = ''
  taskProgress.value = 0
  taskSummary.value = ''
  errorMessage.value = ''
  resultUrl.value = ''
  workStatus.value = 'idle'
}

function normalizeTaskStatus(status: string, phase: string): WorkStatus {
  const normalizedStatus = status.toLowerCase()
  const normalizedPhase = phase.toLowerCase()
  if (['succeeded', 'success', 'completed'].includes(normalizedStatus)) return 'succeeded'
  if (['failed', 'cancelled'].includes(normalizedStatus)) return 'failed'
  if (normalizedPhase === 'persisting' || normalizedStatus === 'persisting') return 'persisting'
  if (['processing', 'running', 'submitting'].includes(normalizedStatus) || ['processing', 'submitting'].includes(normalizedPhase)) return 'processing'
  return 'queued'
}

function schedulePoll(run: number) {
  clearPollTimer()
  pollTimer = window.setTimeout(() => void pollTask(run), 2800)
}

async function pollTask(run: number) {
  if (!taskId.value || run !== runSequence) return
  try {
    const task = await loadGenerationTask(taskId.value, auth.token)
    if (run !== runSequence) return
    pollFailures = 0
    taskProgress.value = Number(task.progress || 0)
    taskSummary.value = String(task.summary || '')
    workStatus.value = normalizeTaskStatus(String(task.status || ''), String(task.phase || ''))

    if (workStatus.value === 'succeeded') {
      const result = task.results?.[0]
      const safeUrl = normalizeWebResourceUrl(result?.file_url || '')
      if (!result || !safeUrl) {
        workStatus.value = 'failed'
        errorMessage.value = '任务已完成，但没有返回可用的结果图片，请联系管理员检查结果存储。'
        return
      }
      resultUrl.value = safeUrl
      resultWidth.value = Number(result.width || 0)
      resultHeight.value = Number(result.height || 0)
      resultOutputFormat.value = activeOutputFormat.value
      taskProgress.value = 100
      toast.add({ title: '背景移除完成', description: '结果已安全保存，可以对比或下载。', color: 'success', icon: 'i-lucide-circle-check' })
      return
    }
    if (workStatus.value === 'failed') {
      errorMessage.value = String(task.fail_reason || task.summary || '背景移除任务执行失败，请稍后重试。')
      return
    }
    schedulePoll(run)
  } catch (error) {
    if (run !== runSequence) return
    pollFailures += 1
    if (pollFailures < 3) {
      schedulePoll(run)
      return
    }
    clearPollTimer()
    workStatus.value = 'polling_error'
    errorMessage.value = error instanceof Error
      ? `状态查询暂时失败：${error.message}`
      : '状态查询暂时失败，任务可能仍在后台执行。'
  }
}

async function processImage() {
  if (isWorking.value || validating.value) return
  if (!auth.isLoggedIn || !auth.token) {
    auth.openLogin()
    toast.add({ title: '请先登录后再使用 AI 智能抠图', color: 'warning', icon: 'i-lucide-log-in' })
    return
  }
  const file = selectedFile.value
  if (!file) {
    toast.add({ title: '请先选择需要抠图的商品图片', color: 'warning', icon: 'i-lucide-image-up' })
    return
  }

  const run = ++runSequence
  clearPollTimer()
  pollFailures = 0
  taskId.value = 0
  taskNo.value = ''
  taskProgress.value = 0
  taskSummary.value = ''
  errorMessage.value = ''
  resultUrl.value = ''
  resultWidth.value = 0
  resultHeight.value = 0
  activeOutputFormat.value = outputFormat.value

  try {
    let storagePath = uploadedStoragePath.value
    if (!storagePath) {
      workStatus.value = 'uploading'
      taskSummary.value = '正在将图片安全上传到当前租户素材空间。'
      const uploaded = await uploadAnalysisImage(file, auth.token)
      if (run !== runSequence) return
      storagePath = uploaded.storagePath
      uploadedStoragePath.value = storagePath
    }

    workStatus.value = 'creating'
    taskSummary.value = '图片已上传，正在创建背景移除任务。'
    const clientRequestId = pendingClientRequestId.value || createClientRequestId()
    pendingClientRequestId.value = clientRequestId
    const payload: BackgroundRemovalCreatePayload = {
      skill_code: 'background_remove',
      task_type: 'background_remove',
      client_request_id: clientRequestId,
      source_image: storagePath,
      output_format: outputFormat.value,
      crop: crop.value ? 1 : 0,
      border: border.value,
      stamp_crop: stampCrop.value ? 1 : 0,
      generate_count: 1,
    }
    const created = await createGenerationTask(payload, auth.token)
    if (run !== runSequence) return
    taskId.value = Number(created.task_id || 0)
    taskNo.value = String(created.task_no || '')
    taskSummary.value = String(created.message || '任务已进入处理队列。')
    workStatus.value = 'queued'
    if (!taskId.value) throw new Error('任务创建接口未返回任务编号')
    pendingClientRequestId.value = ''
    await pollTask(run)
  } catch (error) {
    if (run !== runSequence) return
    clearPollTimer()
    workStatus.value = 'failed'
    errorMessage.value = error instanceof Error ? error.message : '背景移除任务提交失败，请稍后重试。'
  }
}

function resumePolling() {
  if (!taskId.value || workStatus.value !== 'polling_error') return
  errorMessage.value = ''
  pollFailures = 0
  workStatus.value = 'queued'
  void pollTask(runSequence)
}

function downloadResult() {
  const url = safeResultUrl.value
  if (!url) {
    toast.add({ title: '结果地址无效，已阻止下载', color: 'warning', icon: 'i-lucide-shield-alert' })
    return
  }
  const sourceName = (selectedFile.value?.name || '商品图').replace(/\.[^.]+$/, '')
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = `${sourceName}-透明背景.${resultOutputFormat.value}`
  anchor.rel = 'noopener noreferrer'
  anchor.style.display = 'none'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
}

onUnmounted(() => {
  ++fileSequence
  ++runSequence
  clearPollTimer()
  revokeSourcePreview()
})
</script>

<template>
  <div class="mx-auto max-w-7xl space-y-7 px-4 py-8 sm:px-6 sm:py-12">
    <PageHeader
      eyebrow="AI 工具"
      title="AI 智能抠图"
      description="上传商品图片，自动识别主体并移除背景，生成透明 PNG 或 WebP 文件"
      icon="i-lucide-scan-line"
    >
      <template #actions>
        <UButton to="/tools" color="neutral" variant="outline" icon="i-lucide-arrow-left">返回工具箱</UButton>
        <UButton to="/works" color="neutral" variant="ghost" icon="i-lucide-images">作品库</UButton>
      </template>
    </PageHeader>

    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_360px]">
      <section data-background-workspace class="min-w-0 overflow-hidden rounded-3xl bg-default shadow-sm ring-1 ring-default">
        <input
          ref="fileInput"
          type="file"
          class="sr-only"
          accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
          aria-label="选择需要移除背景的图片"
          @change="onFileChange"
        />

        <div class="flex flex-col gap-3 border-b border-default px-4 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-5">
          <div class="min-w-0">
            <p class="flex items-center gap-2 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed">
              <span class="inline-block size-1.5 bg-orange-500 dark:bg-orange-400" aria-hidden="true" />
              智能工作区
            </p>
            <p v-if="selectedFile" class="mt-1 truncate text-sm font-medium text-highlighted">{{ selectedFile.name }} · {{ sourceSizeLabel }}</p>
            <p v-else class="mt-1 text-sm text-muted">JPEG / PNG / WebP · 最大 10MB · 自动安全检查</p>
          </div>
          <div v-if="selectedFile" class="flex flex-wrap items-center gap-1.5">
            <UBadge color="success" variant="subtle" icon="i-lucide-shield-check">已验证</UBadge>
            <UButton size="xs" color="neutral" variant="ghost" icon="i-lucide-refresh-cw" :disabled="isWorking" @click="fileInput?.click()">更换</UButton>
            <UButton size="xs" color="neutral" variant="ghost" icon="i-lucide-trash-2" :disabled="isWorking" aria-label="移除当前图片" @click="removeFile" />
          </div>
        </div>

        <div
          v-if="workStatus !== 'idle'"
          data-compact-status
          aria-live="polite"
          class="border-b border-default bg-elevated/55 px-4 py-2.5 sm:px-5"
        >
          <div class="flex items-center gap-3">
            <UIcon :name="statusMeta.icon" class="size-4 shrink-0" :class="[statusMeta.color, isWorking && workStatus !== 'queued' ? 'animate-spin' : '']" />
            <div class="min-w-0 flex-1">
              <div class="flex items-center justify-between gap-3">
                <p class="truncate text-xs font-medium text-highlighted">{{ statusMeta.label }} · {{ errorMessage || taskSummary || '任务处理中' }}</p>
                <span v-if="isWorking" class="shrink-0 text-[11px] tabular-nums text-dimmed">{{ displayedProgress }}%</span>
              </div>
              <div v-if="isWorking" class="mt-1.5 h-1 overflow-hidden rounded-full bg-default" role="progressbar" :aria-valuenow="displayedProgress" aria-valuemin="0" aria-valuemax="100">
                <div class="h-full rounded-full bg-gradient-to-r from-orange-400 to-orange-600 transition-[width] duration-500" :style="{ width: `${displayedProgress}%` }" />
              </div>
            </div>
            <UButton v-if="workStatus === 'polling_error'" size="xs" color="warning" variant="soft" icon="i-lucide-refresh-cw" @click="resumePolling">继续查询</UButton>
            <UButton v-else-if="taskId" size="xs" color="neutral" variant="ghost" :to="`/works/${taskId}`" aria-label="查看任务详情" icon="i-lucide-external-link" />
          </div>
          <p v-if="workStatus === 'queued'" class="mt-1.5 text-[11px] leading-5 text-muted">任务已进入队列并自动查询，请勿重复提交；也可稍后从作品库查看。</p>
        </div>

        <div data-workspace-state class="transparent-grid min-h-80 sm:h-[460px]">
          <button
            v-if="!selectedFile"
            type="button"
            class="flex min-h-80 w-full flex-col items-center justify-center p-8 text-center transition hover:bg-orange-50/35 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary sm:h-[460px]"
            :class="dragging ? 'bg-orange-50/70 dark:bg-orange-400/10' : ''"
            :disabled="validating"
            @click="fileInput?.click()"
            @dragenter.prevent="dragging = true"
            @dragover.prevent="dragging = true"
            @dragleave.prevent="dragging = false"
            @drop.prevent="onDrop"
          >
            <span class="flex max-w-lg flex-col items-center rounded-2xl bg-default/90 px-6 py-5 shadow-sm ring-1 ring-inset ring-default backdrop-blur-sm">
              <span class="flex size-14 items-center justify-center rounded-2xl bg-orange-100 text-orange-600 ring-1 ring-inset ring-orange-200 dark:bg-orange-400/10 dark:text-orange-300 dark:ring-orange-400/20">
                <UIcon :name="validating ? 'i-lucide-loader-circle' : 'i-lucide-image-up'" class="size-6" :class="validating ? 'animate-spin' : ''" />
              </span>
              <strong class="mt-4 text-base font-semibold text-highlighted">{{ validating ? '正在检查图片…' : '拖入商品图片，或点击上传' }}</strong>
              <span class="mt-2 text-sm leading-6 text-muted">支持 JPEG、JPG、PNG、WebP；GIF/SVG、单边超过 8192px 或总像素超过 1600 万会在上传前拒绝。</span>
            </span>
          </button>

          <div v-else-if="safeResultUrl" data-workspace-comparison class="grid min-h-80 md:h-full md:grid-cols-2">
            <figure class="flex min-h-72 flex-col border-b border-default md:min-h-0 md:border-b-0 md:border-r">
              <div class="flex min-h-0 flex-1 items-center justify-center p-4">
                <img :src="sourcePreviewUrl" alt="背景移除前的原始图片" class="max-h-[380px] max-w-full rounded-xl object-contain shadow-md" />
              </div>
              <figcaption class="bg-default/90 px-3 py-2 text-xs font-medium text-muted">处理前 · {{ sourceWidth }} × {{ sourceHeight }}</figcaption>
            </figure>
            <figure class="flex min-h-72 flex-col md:min-h-0">
              <div class="flex min-h-0 flex-1 items-center justify-center p-4">
                <img :src="safeResultUrl" alt="背景移除后的透明图片" class="max-h-[380px] max-w-full rounded-xl object-contain shadow-md" />
              </div>
              <figcaption class="flex items-center justify-between gap-2 bg-default/90 px-3 py-2 text-xs font-medium text-highlighted">
                <span>处理后 · {{ resultWidth && resultHeight ? `${resultWidth} × ${resultHeight}` : '原尺寸' }}</span>
                <UBadge size="sm" color="success" variant="subtle">透明背景</UBadge>
              </figcaption>
            </figure>
          </div>

          <div v-else class="flex min-h-80 items-center justify-center p-4 sm:h-full">
            <img :src="sourcePreviewUrl" :alt="`待处理图片：${selectedFile.name}`" class="max-h-[420px] max-w-full rounded-2xl object-contain shadow-lg ring-1 ring-black/5 dark:ring-white/10" />
          </div>
        </div>
      </section>

      <aside class="lg:sticky lg:top-6">
        <section class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-default">
          <p class="flex items-center gap-2 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed">
            <span class="inline-block size-1.5 bg-orange-500 dark:bg-orange-400" aria-hidden="true" />
            智能场景
          </p>
          <div class="mt-4 grid gap-2" role="radiogroup" aria-label="抠图场景预设">
            <button
              v-for="preset in presetOptions"
              :key="preset.code"
              type="button"
              role="radio"
              class="flex items-center gap-3 rounded-xl px-3 py-2.5 text-left ring-1 ring-inset transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
              :class="activePresetCode === preset.code ? 'bg-orange-50 ring-orange-300 dark:bg-orange-400/10 dark:ring-orange-400/30' : 'bg-elevated ring-default hover:bg-muted'"
              :aria-checked="activePresetCode === preset.code"
              :disabled="isWorking"
              @click="applyPreset(preset.code)"
            >
              <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-default ring-1 ring-inset ring-default">
                <UIcon :name="preset.icon" class="size-4.5 text-orange-600 dark:text-orange-300" />
              </span>
              <span class="min-w-0 flex-1">
                <span class="flex items-center gap-1.5 text-sm font-medium text-highlighted">
                  {{ preset.label }}
                  <UBadge v-if="preset.recommended" size="sm" color="warning" variant="subtle">推荐</UBadge>
                </span>
                <span class="mt-0.5 block text-xs text-muted">{{ preset.desc }}</span>
              </span>
              <UIcon v-if="activePresetCode === preset.code" name="i-lucide-check" class="size-4 shrink-0 text-orange-600" />
            </button>
          </div>

          <p v-if="activePresetCode === 'custom'" class="mt-2 flex items-center gap-1.5 text-xs text-warning">
            <UIcon name="i-lucide-sliders-horizontal" class="size-3.5" />
            已在高级设置中自定义参数
          </p>

          <details data-advanced-settings class="group mt-4 rounded-xl bg-elevated ring-1 ring-inset ring-default">
            <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-3 py-2.5 text-sm font-medium text-highlighted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">
              高级设置
              <span class="flex items-center gap-2 text-xs font-normal text-muted">
                {{ outputFormat.toUpperCase() }} · 边缘 {{ border }}
                <UIcon name="i-lucide-chevron-down" class="size-4 transition group-open:rotate-180" />
              </span>
            </summary>
            <div class="space-y-4 border-t border-default px-3 py-3">
              <fieldset>
                <legend class="text-xs font-medium text-muted">输出格式</legend>
                <div class="mt-2 grid grid-cols-2 gap-1.5">
                  <button
                    v-for="format in formatOptions"
                    :key="format"
                    type="button"
                    class="rounded-lg px-2.5 py-2 text-xs font-medium ring-1 ring-inset transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    :class="outputFormat === format ? 'bg-orange-50 text-orange-700 ring-orange-300 dark:bg-orange-400/10 dark:text-orange-300' : 'bg-default text-muted ring-default'"
                    :aria-pressed="outputFormat === format"
                    :disabled="isWorking"
                    @click="outputFormat = format"
                  >
                    {{ format.toUpperCase() }}
                  </button>
                </div>
              </fieldset>
              <fieldset>
                <legend class="text-xs font-medium text-muted">边缘增强</legend>
                <div class="mt-2 grid grid-cols-3 gap-1.5">
                  <button
                    v-for="option in borderOptions"
                    :key="option.value"
                    type="button"
                    class="rounded-lg px-1.5 py-2 text-xs font-medium ring-1 ring-inset transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    :class="border === option.value ? 'bg-orange-50 text-orange-700 ring-orange-300 dark:bg-orange-400/10 dark:text-orange-300' : 'bg-default text-muted ring-default'"
                    :aria-pressed="border === option.value"
                    :title="option.desc"
                    :disabled="isWorking"
                    @click="border = option.value"
                  >
                    {{ option.label }}
                  </button>
                </div>
              </fieldset>
              <div class="grid gap-2 text-xs">
                <label class="flex cursor-pointer items-center justify-between gap-3 rounded-lg bg-default px-3 py-2 ring-1 ring-inset ring-default">
                  <span>裁切到主体边缘</span>
                  <input v-model="crop" type="checkbox" class="size-4 accent-orange-500" :disabled="isWorking" />
                </label>
                <label class="flex cursor-pointer items-center justify-between gap-3 rounded-lg bg-default px-3 py-2 ring-1 ring-inset ring-default">
                  <span>印花自动识别裁切</span>
                  <input v-model="stampCrop" type="checkbox" class="size-4 accent-orange-500" :disabled="isWorking" />
                </label>
              </div>
            </div>
          </details>

          <UAlert
            v-if="!auth.isLoggedIn"
            class="mt-4"
            color="warning"
            variant="soft"
            title="登录后使用"
            description="图片、任务与结果只保存在当前租户和当前账号下。"
            icon="i-lucide-lock-keyhole"
          />

          <div class="sticky bottom-3 mt-4 rounded-xl bg-default/95 pt-2 backdrop-blur">
            <UButton
              data-primary-action
              block
              size="lg"
              :icon="primaryActionIcon"
              :loading="isWorking"
              :disabled="validating"
              @click="handlePrimaryAction"
            >
              {{ primaryActionLabel }}
            </UButton>
            <div v-if="safeResultUrl && !isWorking" class="mt-2 flex items-center justify-center gap-3 text-xs">
              <button type="button" class="rounded text-muted hover:text-highlighted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" @click="processImage">按当前设置重新处理</button>
              <RouterLink v-if="taskId" :to="`/works/${taskId}`" class="rounded text-primary hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary">查看作品详情</RouterLink>
            </div>
            <p v-else class="mt-2 text-center text-[11px] leading-5 text-muted">仅在点击后创建计费任务；上传与安全检查不会自动提交。</p>
          </div>
        </section>
      </aside>
    </div>

  </div>
</template>

<style scoped>
.transparent-grid {
  background-color: #f8fafc;
  background-image:
    linear-gradient(45deg, rgb(148 163 184 / 18%) 25%, transparent 25%),
    linear-gradient(-45deg, rgb(148 163 184 / 18%) 25%, transparent 25%),
    linear-gradient(45deg, transparent 75%, rgb(148 163 184 / 18%) 75%),
    linear-gradient(-45deg, transparent 75%, rgb(148 163 184 / 18%) 75%);
  background-position: 0 0, 0 10px, 10px -10px, -10px 0;
  background-size: 20px 20px;
}

:global(.dark) .transparent-grid {
  background-color: #172033;
}
</style>
