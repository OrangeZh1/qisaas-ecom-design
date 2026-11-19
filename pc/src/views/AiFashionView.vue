<script setup lang="ts">
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useToast } from '@nuxt/ui/composables'
import PromptAssistant from '@/components/studio/PromptAssistant.vue'
import { useAuthStore } from '@/stores/auth'
import {
  createGenerationTask,
  loadGenerationHistory,
  loadGenerationTask,
  loadPublicContent,
  reuseGenerationResult,
  uploadAnalysisImage,
  type GenerationCreatePayload,
  type GenerationTaskResult,
} from '@/services/ecomDesign'

type ToolMode = 'fashion_try_on' | 'model_background' | 'pose_variation'
type GarmentCategory = 'top' | 'bottom' | 'dress' | 'outerwear' | 'shoes'
type AssetSlot = 'model' | 'background' | `garment:${GarmentCategory}`
interface AssetValue {
  storagePath: string
  previewUrl: string
  fileName: string
}
interface WorkItem {
  id: number
  url: string
  taskType: string
  createdAt: string
}
interface TrackedTask {
  id: number
  taskNo: string
  mode: ToolMode
  count: number
  ratio: string
  status: string
  message: string
  results: GenerationTaskResult[]
}

const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuthStore()

const modes: Array<{
  code: ToolMode
  label: string
  short: string
  description: string
  icon: string
}> = [
  {
    code: 'fashion_try_on',
    label: 'AI 换装',
    short: '换装',
    description: '上传模特与单件或整套服装',
    icon: 'i-lucide-shirt',
  },
  {
    code: 'model_background',
    label: '模特换背景',
    short: '背景',
    description: '保持人物与穿搭，只重建环境',
    icon: 'i-lucide-image-up',
  },
  {
    code: 'pose_variation',
    label: '动作裂变',
    short: '动作',
    description: '保持人物与服装，生成自然姿态',
    icon: 'i-lucide-person-standing',
  },
]
const garmentOptions: Array<{ code: GarmentCategory; label: string }> = [
  { code: 'top', label: '上衣' },
  { code: 'bottom', label: '下装' },
  { code: 'dress', label: '连衣裙' },
  { code: 'outerwear', label: '外套' },
  { code: 'shoes', label: '鞋履' },
]
const garmentCategoryItems = garmentOptions.map((item) => ({ label: item.label, value: item.code }))
const ratioOptions = [
  { value: '1:1', label: '方形' },
  { value: '3:4', label: '竖版' },
  { value: '4:3', label: '横版' },
  { value: '9:16', label: '全屏' },
]
const backgroundPresets = [
  ['white_studio', '纯白影棚'],
  ['gray_studio', '高级灰棚拍'],
  ['city_street', '城市街拍'],
  ['fashion_runway', '时装秀场'],
  ['beach', '阳光海滩'],
  ['cafe', '质感咖啡馆'],
  ['home_interior', '现代室内'],
  ['nature', '自然户外'],
] as const
const posePresets = [
  ['front_standing', '正面站立'],
  ['side_standing', '侧身站立'],
  ['walking', '自然行走'],
  ['seated', '自然坐姿'],
  ['turn_back', '回身看镜头'],
  ['hand_on_hip', '单手叉腰'],
  ['crossed_arms', '自然抱臂'],
  ['editorial', '杂志感姿态'],
] as const

const activeMode = ref<ToolMode>('fashion_try_on')
const enabledModes = ref<ToolMode[]>([])
const sceneCredits = ref<Partial<Record<ToolMode, number>>>({})
const configReady = ref(false)
const modelAsset = ref<AssetValue | null>(null)
const garments = reactive<Partial<Record<GarmentCategory, AssetValue>>>({})
const fashionMode = ref<'single' | 'multi'>('single')
const singleGarmentCategory = ref<GarmentCategory>('top')
const fashionPrompt = ref('')
const backgroundMode = ref<'preset' | 'prompt' | 'reference'>('preset')
const backgroundPreset = ref('white_studio')
const backgroundPrompt = ref('')
const backgroundAsset = ref<AssetValue | null>(null)
const poseCodes = ref<string[]>(['front_standing', 'walking'])
const posePrompt = ref('')
const ratio = ref('3:4')
const generateCount = ref(1)
const uploadingSlot = ref<AssetSlot | ''>('')
const activeUploads = reactive(new Set<AssetSlot>())
const uploadSequences = new Map<AssetSlot, number>()
const submitting = ref(false)
const sessionTasks = ref<TrackedTask[]>([])
const focusedTaskIdByMode = reactive<Record<ToolMode, number>>({
  fashion_try_on: 0,
  model_background: 0,
  pose_variation: 0,
})
const worksOpen = ref(false)
const worksLoading = ref(false)
const worksLoaded = ref(false)
const worksError = ref('')
const works = ref<WorkItem[]>([])
const selectingWorkId = ref(0)
const targetSlot = ref<AssetSlot>('model')
const imagePreviewOpen = ref(false)
const imagePreviewUrl = ref('')
const taskTimers = new Map<number, number>()
let authSessionVersion = 0
let pendingClientRequestId = ''
let pendingClientRequestSignature = ''

const currentMode = computed(() => modes.find((item) => item.code === activeMode.value) || modes[0])
const currentModeTasks = computed(() =>
  sessionTasks.value.filter((task) => task.mode === activeMode.value),
)
const activeTasks = computed(() =>
  sessionTasks.value.filter((task) => !['succeeded', 'failed', 'cancelled'].includes(task.status)),
)
const workingModeTasks = computed(() =>
  currentModeTasks.value.filter((task) => !['succeeded', 'failed', 'cancelled'].includes(task.status)),
)
const focusedTask = computed(
  () => currentModeTasks.value.find((task) => task.id === focusedTaskIdByMode[activeMode.value])
    || currentModeTasks.value[0]
    || null,
)
const focusedMode = computed(
  () => modes.find((item) => item.code === focusedTask.value?.mode) || currentMode.value,
)
const results = computed(() => focusedTask.value?.results || [])
const resultRatio = computed(() => focusedTask.value?.ratio || ratio.value)
const resultMode = computed(() => focusedTask.value?.mode || activeMode.value)
const effectiveCount = computed(() => generateCount.value)
const unitCredits = computed(() => sceneCredits.value[activeMode.value] ?? 6)
const estimatedCredits = computed(() => effectiveCount.value * unitCredits.value)
const visibleGarmentOptions = computed(() =>
  fashionMode.value === 'single'
    ? garmentOptions.filter((item) => item.code === singleGarmentCategory.value)
    : garmentOptions,
)
const selectedGarments = computed(() =>
  visibleGarmentOptions.value
    .filter((item) => garments[item.code])
    .map((item) => ({ category: item.code, image: garments[item.code]!.storagePath })),
)
const canSubmit = computed(() => {
  if (
    !modelAsset.value
    || !enabledModes.value.includes(activeMode.value)
    || submitting.value
    || activeUploads.size > 0
  )
    return false
  if (activeMode.value === 'fashion_try_on')
    return fashionMode.value === 'single'
      ? selectedGarments.value.length === 1
      : selectedGarments.value.length >= 2 && selectedGarments.value.length <= 4
  if (activeMode.value === 'model_background')
    return backgroundMode.value === 'preset'
      ? Boolean(backgroundPreset.value)
      : backgroundMode.value === 'prompt'
        ? Boolean(backgroundPrompt.value.trim())
        : Boolean(backgroundAsset.value)
  return poseCodes.value.length > 0 || Boolean(posePrompt.value.trim())
})

function setMode(mode: ToolMode) {
  if (!enabledModes.value.includes(mode)) return
  activeMode.value = mode
  generateCount.value = mode === 'pose_variation' ? 4 : 1
  void router.replace({ query: { ...route.query, mode } })
}

function setBackgroundMode(mode: string) {
  if (mode === 'preset' || mode === 'prompt' || mode === 'reference') backgroundMode.value = mode
}

function setFashionMode(mode: 'single' | 'multi') {
  fashionMode.value = mode
}

function guardUploadClick(event: MouseEvent) {
  if (auth.isLoggedIn) return
  event.preventDefault()
  auth.openLogin()
}

function resultAspectStyle(value = ratio.value) {
  const [width, height] = value.split(':').map(Number)
  return { aspectRatio: width > 0 && height > 0 ? `${width} / ${height}` : '3 / 4' }
}

function ratioPreviewStyle(value: string) {
  const [width, height] = value.split(':').map(Number)
  const maximum = 22
  const scale = Math.min(maximum / Math.max(width, 1), maximum / Math.max(height, 1))
  return { width: `${Math.max(8, width * scale)}px`, height: `${Math.max(8, height * scale)}px` }
}

function assignAsset(slot: AssetSlot, asset: AssetValue | null) {
  if (slot === 'model') modelAsset.value = asset
  else if (slot === 'background') backgroundAsset.value = asset
  else {
    const category = slot.slice('garment:'.length) as GarmentCategory
    if (asset) garments[category] = asset
    else delete garments[category]
  }
}

function clearTaskTimers() {
  taskTimers.forEach((timer) => window.clearTimeout(timer))
  taskTimers.clear()
}

function resetAuthenticatedState() {
  authSessionVersion += 1
  clearTaskTimers()
  modelAsset.value = null
  backgroundAsset.value = null
  for (const category of garmentOptions.map((item) => item.code)) delete garments[category]
  fashionMode.value = 'single'
  singleGarmentCategory.value = 'top'
  fashionPrompt.value = ''
  backgroundMode.value = 'preset'
  backgroundPreset.value = 'white_studio'
  backgroundPrompt.value = ''
  poseCodes.value = ['front_standing', 'walking']
  posePrompt.value = ''
  ratio.value = '3:4'
  generateCount.value = activeMode.value === 'pose_variation' ? 4 : 1
  uploadingSlot.value = ''
  activeUploads.clear()
  uploadSequences.clear()
  submitting.value = false
  sessionTasks.value = []
  for (const mode of modes) focusedTaskIdByMode[mode.code] = 0
  worksOpen.value = false
  worksLoading.value = false
  worksLoaded.value = false
  worksError.value = ''
  works.value = []
  selectingWorkId.value = 0
  imagePreviewOpen.value = false
  imagePreviewUrl.value = ''
  pendingClientRequestId = ''
  pendingClientRequestSignature = ''
}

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

function clientRequestIdFor(payload: GenerationCreatePayload): string {
  const signature = JSON.stringify(payload)
  if (pendingClientRequestId && pendingClientRequestSignature === signature)
    return pendingClientRequestId
  pendingClientRequestId = createClientRequestId()
  pendingClientRequestSignature = signature
  return pendingClientRequestId
}

async function uploadAsset(slot: AssetSlot, event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file) return
  if (!auth.isLoggedIn) return auth.openLogin()
  const session = authSessionVersion
  const token = auth.token
  const sequence = (uploadSequences.get(slot) || 0) + 1
  uploadSequences.set(slot, sequence)
  activeUploads.add(slot)
  uploadingSlot.value = slot
  try {
    const uploaded = await uploadAnalysisImage(file, token)
    if (
      session !== authSessionVersion
      || token !== auth.token
      || uploadSequences.get(slot) !== sequence
    ) return
    assignAsset(slot, uploaded)
  } catch (error) {
    if (session !== authSessionVersion || token !== auth.token) return
    toast.add({
      title: error instanceof Error ? error.message : '图片上传失败',
      color: 'error',
      icon: 'i-lucide-circle-alert',
    })
  } finally {
    if (session === authSessionVersion && uploadSequences.get(slot) === sequence) {
      activeUploads.delete(slot)
      uploadingSlot.value = activeUploads.values().next().value || ''
    }
  }
}

async function openWorks(slot: AssetSlot) {
  if (!auth.isLoggedIn) return auth.openLogin()
  targetSlot.value = slot
  worksOpen.value = true
  if (worksLoaded.value) return
  if (worksLoading.value) return
  worksLoading.value = true
  worksError.value = ''
  const session = authSessionVersion
  const token = auth.token
  try {
    const response = await loadGenerationHistory('succeeded', 1, 60, token, [], 'image')
    if (session !== authSessionVersion || token !== auth.token) return
    works.value = response.tasks.flatMap((task) =>
      task.results
        .filter((result) => result.result_type === 'image' && (result.thumb_url || result.file_url))
        .map((result) => ({
          id: result.id,
          url: result.thumb_url || result.file_url,
          taskType: task.taskType,
          createdAt: task.createdAt,
        })),
    )
    worksLoaded.value = true
  } catch (error) {
    if (session !== authSessionVersion || token !== auth.token) return
    worksLoaded.value = false
    worksError.value = error instanceof Error ? error.message : '作品库加载失败'
    toast.add({ title: worksError.value, color: 'error' })
  } finally {
    if (session === authSessionVersion) worksLoading.value = false
  }
}

async function selectWork(work: WorkItem) {
  const session = authSessionVersion
  const token = auth.token
  const slot = targetSlot.value
  selectingWorkId.value = work.id
  try {
    const asset = await reuseGenerationResult(work.id, token)
    if (session !== authSessionVersion || token !== auth.token) return
    assignAsset(slot, {
      storagePath: asset.storagePath,
      previewUrl: asset.previewUrl || asset.storagePath,
      fileName: asset.fileName,
    })
    worksOpen.value = false
    toast.add({ title: '作品已作为受控素材加入', color: 'success', icon: 'i-lucide-circle-check' })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '作品复用失败', color: 'error' })
  } finally {
    if (session === authSessionVersion) selectingWorkId.value = 0
  }
}

function updateTrackedTask(taskId: number, patch: Partial<TrackedTask>) {
  sessionTasks.value = sessionTasks.value.map((task) =>
    task.id === taskId ? { ...task, ...patch } : task,
  )
}

function focusTrackedTask(taskId: number) {
  const task = sessionTasks.value.find((item) => item.id === taskId)
  if (!task || task.mode !== activeMode.value) return
  focusedTaskIdByMode[task.mode] = taskId
}

function isWorkingTask(task: TrackedTask): boolean {
  return !['succeeded', 'failed', 'cancelled'].includes(task.status)
}

function stopTaskTracking(taskId: number) {
  const timer = taskTimers.get(taskId)
  if (timer !== undefined) window.clearTimeout(timer)
  taskTimers.delete(taskId)
}

function scheduleTaskPoll(taskId: number, delay = 2500) {
  const pending = taskTimers.get(taskId)
  if (pending !== undefined) window.clearTimeout(pending)
  taskTimers.set(
    taskId,
    window.setTimeout(() => void pollTask(taskId), delay),
  )
}

async function pollTask(taskId: number) {
  const tracked = sessionTasks.value.find((task) => task.id === taskId)
  if (!tracked || !auth.token) return
  const session = authSessionVersion
  const token = auth.token
  try {
    const task = await loadGenerationTask(taskId, token)
    if (session !== authSessionVersion || token !== auth.token) return
    if (!sessionTasks.value.some((item) => item.id === taskId)) return
    updateTrackedTask(taskId, {
      status: task.status,
      message: task.fail_reason || task.summary || '任务处理中',
    })
    if (task.status === 'succeeded') {
      stopTaskTracking(taskId)
      updateTrackedTask(taskId, { results: task.results || [] })
      works.value = []
      worksLoaded.value = false
      toast.add({
        title: `${tracked.taskNo} 已生成完成`,
        description: '作品已保存到作品库',
        color: 'success',
        icon: 'i-lucide-circle-check',
      })
      return
    }
    if (task.status === 'failed' || task.status === 'cancelled') {
      stopTaskTracking(taskId)
      toast.add({
        title:
          task.status === 'cancelled' ? `${tracked.taskNo} 已取消` : `${tracked.taskNo} 生成失败`,
        description: task.fail_reason || task.summary || '可前往作品库查看任务详情',
        color: task.status === 'cancelled' ? 'warning' : 'error',
        icon: 'i-lucide-circle-alert',
      })
      return
    }
    scheduleTaskPoll(taskId)
  } catch (error) {
    if (session !== authSessionVersion || token !== auth.token) return
    updateTrackedTask(taskId, {
      message: error instanceof Error ? error.message : '任务状态查询失败',
    })
    scheduleTaskPoll(taskId, 5000)
  }
}

function openImagePreview(result: GenerationTaskResult) {
  const url = result.file_url || result.thumb_url
  if (!url) return
  imagePreviewUrl.value = url
  imagePreviewOpen.value = true
}

function validateGarments(): string {
  const categories = selectedGarments.value.map((item) => item.category)
  if (categories.includes('dress') && (categories.includes('top') || categories.includes('bottom')))
    return '连衣裙不能与上衣或下装同时使用'
  if (fashionMode.value === 'single' && categories.length !== 1) return '单件上身请选择 1 件服装'
  if (fashionMode.value === 'multi' && (categories.length < 2 || categories.length > 4))
    return '多件上身请选择 2–4 件服装'
  return ''
}

async function submit() {
  if (!auth.isLoggedIn) return auth.openLogin()
  if (!modelAsset.value) return toast.add({ title: '请先上传模特图片', color: 'warning' })
  if (activeMode.value === 'fashion_try_on') {
    const message = validateGarments()
    if (message) return toast.add({ title: message, color: 'warning' })
  }
  const session = authSessionVersion
  const token = auth.token
  submitting.value = true
  const submittedMode = activeMode.value
  const submittedCount = effectiveCount.value
  const submittedRatio = ratio.value
  try {
    const payload: GenerationCreatePayload = {
      skill_code: activeMode.value,
      scene_code: activeMode.value,
      model_code: 'builtin_image',
      material_type: activeMode.value,
      platform_code: '',
      industry_code: '',
      language_codes: ['zh'],
      ratio: ratio.value,
      generate_count: effectiveCount.value,
      model_image: modelAsset.value.storagePath,
    }
    if (activeMode.value === 'fashion_try_on') {
      payload.fashion_mode = fashionMode.value
      payload.fashion_prompt = fashionPrompt.value.trim()
      payload.garments = selectedGarments.value
    } else if (activeMode.value === 'model_background') {
      payload.background = {
        mode: backgroundMode.value,
        preset_code: backgroundMode.value === 'preset' ? backgroundPreset.value : '',
        prompt: backgroundPrompt.value.trim(),
        reference_image:
          backgroundMode.value === 'reference' ? backgroundAsset.value?.storagePath : '',
      }
    } else {
      payload.pose = { preset_codes: poseCodes.value, prompt: posePrompt.value.trim() }
    }
    const clientRequestId = clientRequestIdFor(payload)
    payload.client_request_id = clientRequestId
    const created = await createGenerationTask(payload, token)
    if (session !== authSessionVersion || token !== auth.token) return
    const createdTaskId = Number(created.task_id)
    if (!Number.isInteger(createdTaskId) || createdTaskId <= 0)
      throw new Error('任务已提交，但服务端未返回有效任务编号')
    if (pendingClientRequestId === clientRequestId) {
      pendingClientRequestId = ''
      pendingClientRequestSignature = ''
    }
    sessionTasks.value = [
      {
        id: createdTaskId,
        taskNo: created.task_no || `任务 #${createdTaskId}`,
        mode: submittedMode,
        count: submittedCount,
        ratio: submittedRatio,
        status: created.status || 'queued',
        message: created.message || '任务已进入生成队列',
        results: [],
      },
      ...sessionTasks.value,
    ]
    focusedTaskIdByMode[submittedMode] = createdTaskId
    scheduleTaskPoll(createdTaskId, 300)
    toast.add({
      title: '任务已提交，可继续创建下一任务',
      description: '进度与结果会同步到作品库',
      color: 'success',
      icon: 'i-lucide-layers',
    })
  } catch (error) {
    if (session !== authSessionVersion || token !== auth.token) return
    const message = error instanceof Error ? error.message : '任务提交失败'
    toast.add({ title: message, color: 'error', icon: 'i-lucide-circle-alert' })
  } finally {
    if (session === authSessionVersion) submitting.value = false
  }
}

function togglePose(code: string) {
  poseCodes.value = poseCodes.value.includes(code)
    ? poseCodes.value.filter((item) => item !== code)
    : [...poseCodes.value, code]
}

function downloadResult(result: GenerationTaskResult) {
  if (!result.file_url) return
  const anchor = document.createElement('a')
  anchor.href = result.file_url
  anchor.download = `AI-${activeMode.value}-${result.id}.png`
  anchor.rel = 'noopener'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
}

async function initialize() {
  try {
    const config = await loadPublicContent(true)
    const available = new Set((config.material_types || []).map((item) => item.code))
    enabledModes.value = modes.map((item) => item.code).filter((code) => available.has(code))
    sceneCredits.value = Object.fromEntries(
      modes.map((mode) => {
        const scene = (config.scene_assignments || []).find((item) => item.code === mode.code)
        const credits = Number(scene?.model_credit_rules?.builtin_image?.base_credits)
        return [mode.code, Number.isFinite(credits) && credits >= 0 ? credits : 6]
      }),
    )
    const requested = String(route.query.mode || '') as ToolMode
    activeMode.value = enabledModes.value.includes(requested)
      ? requested
      : enabledModes.value[0] || 'fashion_try_on'
    configReady.value = true
    await reuseRouteResult()
  } catch (error) {
    configReady.value = true
    toast.add({
      title: error instanceof Error ? error.message : '工具配置加载失败',
      color: 'error',
    })
  }
}

async function reuseRouteResult() {
  const resultId = Number(route.query.result_id || 0)
  if (!configReady.value || resultId <= 0 || !auth.token) return
  const session = authSessionVersion
  const token = auth.token
  try {
    const asset = await reuseGenerationResult(resultId, token)
    if (session !== authSessionVersion || token !== auth.token) return
    modelAsset.value = asset
    await router.replace({ query: { mode: activeMode.value } })
  } catch (error) {
    if (session !== authSessionVersion || token !== auth.token) return
    toast.add({ title: error instanceof Error ? error.message : '作品复用失败', color: 'error' })
  }
}

watch(
  () => route.query.mode,
  (value) => {
    const requested = String(value || '') as ToolMode
    if (enabledModes.value.includes(requested)) activeMode.value = requested
  },
)
watch(
  () => route.query.result_id,
  (value, previous) => {
    if (value !== previous) void reuseRouteResult()
  },
)
watch(activeMode, (mode) => {
  if (mode === 'pose_variation' && generateCount.value === 1) generateCount.value = 4
})
watch(
  () => auth.token,
  (token, previous) => {
    if (token === previous) return
    resetAuthenticatedState()
    if (token) void reuseRouteResult()
  },
)

onMounted(() => void initialize())
onUnmounted(() => {
  authSessionVersion += 1
  clearTaskTimers()
})
</script>

<template>
  <div class="fashion-studio-shell flex min-h-0 flex-col lg:h-dvh lg:flex-row">
    <aside
      class="fashion-panel flex w-full shrink-0 flex-col border-default bg-default lg:w-[408px] lg:border-r"
    >
      <header class="relative overflow-hidden border-b border-default px-5 py-5">
        <div
          class="pointer-events-none absolute -right-8 -top-10 size-32 rounded-full bg-primary/10 blur-2xl"
        />
        <div class="relative flex items-start gap-3">
          <span
            class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary text-inverted shadow-sm"
          >
            <UIcon :name="currentMode.icon" class="size-5" />
          </span>
          <div class="min-w-0 flex-1">
            <div
              class="mb-1 flex items-center gap-2 text-[10px] font-semibold uppercase tracking-[0.2em] text-dimmed"
            >
              <span>AI Fashion Studio</span><span class="size-1 rounded-full bg-orange-500" />
            </div>
            <h1 class="truncate text-lg font-semibold tracking-tight text-highlighted">
              {{ currentMode.label }}
            </h1>
            <p class="mt-1 line-clamp-2 text-xs leading-5 text-muted">
              {{ currentMode.description }}
            </p>
          </div>
          <UButton
            to="/works"
            color="neutral"
            variant="ghost"
            size="sm"
            icon="i-lucide-images"
            aria-label="打开作品库"
          />
        </div>
      </header>

      <nav
        class="grid grid-cols-3 gap-1 border-b border-default bg-muted/35 p-3"
        aria-label="AI 换装模式"
      >
        <UButton
          v-for="item in modes"
          :key="item.code"
          :color="activeMode === item.code ? 'primary' : 'neutral'"
          :variant="activeMode === item.code ? 'solid' : 'ghost'"
          :icon="item.icon"
          size="sm"
          class="justify-center"
          :disabled="!enabledModes.includes(item.code)"
          :aria-pressed="activeMode === item.code"
          @click="setMode(item.code)"
        >
          <span>{{ item.short }}</span>
        </UButton>
      </nav>

      <div
        v-if="configReady && !enabledModes.length"
        class="flex flex-1 flex-col items-center justify-center px-8 py-16 text-center"
      >
        <span
          class="flex size-14 items-center justify-center rounded-2xl bg-muted ring-1 ring-default"
        >
          <UIcon name="i-lucide-toggle-left" class="size-7 text-dimmed" />
        </span>
        <h2 class="mt-4 font-semibold text-highlighted">AI 换装工具暂未启用</h2>
        <p class="mt-2 text-sm leading-6 text-muted">
          管理员可在后台“内容运营 → 工具开关”中启用需要的能力。
        </p>
      </div>

      <template v-else>
        <div class="fashion-form-scroll flex-1 space-y-5 overflow-y-auto p-4 lg:min-h-0">
          <div class="flex items-center gap-2" role="separator" aria-label="输入素材">
            <span aria-hidden="true" class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400" />
            <span class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
              >输入素材</span
            >
            <USeparator class="flex-1" />
          </div>

          <UFormField
            label="模特图片"
            help="建议使用清晰的正面或全身照片；点击图片区域即可上传或替换"
          >
            <div class="space-y-2.5">
              <div
                class="group relative min-h-32 overflow-hidden rounded-xl border border-dashed border-default bg-muted/35 transition hover:border-primary/60 hover:bg-primary/5"
              >
                <label
                  class="absolute inset-0 flex cursor-pointer items-center justify-center p-3 text-center focus-within:ring-2 focus-within:ring-inset focus-within:ring-primary"
                  @click="guardUploadClick"
                >
                  <img
                    v-if="modelAsset"
                    :src="modelAsset.previewUrl"
                    alt="模特图片"
                    class="size-full object-contain"
                  />
                  <span v-else class="flex items-center gap-3 text-left">
                    <span
                      class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary"
                      ><UIcon
                        :name="
                          activeUploads.has('model')
                            ? 'i-lucide-loader-circle'
                            : 'i-lucide-user-round'
                        "
                        class="size-5"
                        :class="activeUploads.has('model') ? 'animate-spin' : ''"
                    /></span>
                    <span
                      ><strong class="block text-xs font-medium text-highlighted">{{
                        activeUploads.has('model') ? '正在上传模特图…' : '点击上传模特图片'
                      }}</strong
                      ><small class="mt-1 block text-[11px] text-dimmed"
                        >JPG、PNG 或 WebP</small
                      ></span
                    >
                  </span>
                  <input
                    type="file"
                    class="sr-only"
                    accept="image/jpeg,image/png,image/webp"
                    :disabled="Boolean(uploadingSlot)"
                    @change="uploadAsset('model', $event)"
                  />
                </label>
                <UButton
                  v-if="modelAsset"
                  class="absolute right-2 top-2 z-10"
                  icon="i-lucide-x"
                  color="neutral"
                  variant="solid"
                  size="xs"
                  aria-label="移除模特图片"
                  @click="assignAsset('model', null)"
                />
              </div>
              <UButton
                block
                color="neutral"
                variant="soft"
                icon="i-lucide-images"
                @click="openWorks('model')"
                >从作品库选择</UButton
              >
            </div>
          </UFormField>

          <section
            v-if="activeMode === 'fashion_try_on'"
            class="space-y-3 border-t border-default pt-5"
          >
            <div class="flex items-center gap-2" role="separator" aria-label="换装设置">
              <span aria-hidden="true" class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400" />
              <span class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
                >换装设置</span
              >
              <USeparator class="flex-1" />
            </div>
            <UFormField label="穿搭方式" hint="单件 1 件，整套搭配 2–4 件">
              <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="穿搭方式">
                <UButton
                  color="neutral"
                  :variant="fashionMode === 'single' ? 'solid' : 'outline'"
                  class="justify-center"
                  :aria-pressed="fashionMode === 'single'"
                  @click="setFashionMode('single')"
                  >单件上身</UButton
                >
                <UButton
                  color="neutral"
                  :variant="fashionMode === 'multi' ? 'solid' : 'outline'"
                  class="justify-center"
                  :aria-pressed="fashionMode === 'multi'"
                  @click="setFashionMode('multi')"
                  >多件穿搭</UButton
                >
              </div>
            </UFormField>
            <UFormField v-if="fashionMode === 'single'" label="服装类型">
              <USelect
                v-model="singleGarmentCategory"
                :items="garmentCategoryItems"
                class="w-full"
              />
            </UFormField>
            <UFormField
              :label="fashionMode === 'single' ? '服装图片' : '服装组合'"
              :help="
                fashionMode === 'single'
                  ? '点击图片区域上传；也可从作品库选择'
                  : '分别添加 2–4 件服装；连衣裙不能与上衣或下装同时使用'
              "
            >
              <div
                class="grid gap-2"
                :class="fashionMode === 'single' ? 'grid-cols-1' : 'grid-cols-2'"
              >
                <div
                  v-for="item in visibleGarmentOptions"
                  :key="item.code"
                  class="group relative min-h-24 overflow-hidden rounded-xl border border-dashed border-default bg-muted/35 transition hover:border-primary/60 hover:bg-primary/5"
                  :class="fashionMode === 'single' ? 'min-h-32' : ''"
                >
                  <label
                    class="absolute inset-0 flex cursor-pointer items-center justify-center p-2 focus-within:ring-2 focus-within:ring-inset focus-within:ring-primary"
                    @click="guardUploadClick"
                  >
                    <img
                      v-if="garments[item.code]"
                      :src="garments[item.code]!.previewUrl"
                      :alt="item.label"
                      class="size-full object-contain"
                    />
                    <span v-else class="flex flex-col items-center gap-2 text-xs text-muted"
                      ><UIcon name="i-lucide-shirt" class="size-5 text-dimmed" />点击上传{{
                        item.label
                      }}</span
                    >
                    <input
                      type="file"
                      class="sr-only"
                      accept="image/jpeg,image/png,image/webp"
                      @change="uploadAsset(`garment:${item.code}`, $event)"
                    />
                  </label>
                  <span
                    class="pointer-events-none absolute left-2 top-2 rounded-md bg-default/90 px-2 py-1 text-[10px] font-medium text-muted shadow-sm ring-1 ring-default"
                    >{{ item.label }}</span
                  >
                  <div class="absolute bottom-2 right-2 z-10 flex gap-1">
                    <UButton
                      size="xs"
                      color="neutral"
                      variant="solid"
                      icon="i-lucide-images"
                      :aria-label="`从作品库选择${item.label}`"
                      @click="openWorks(`garment:${item.code}`)"
                    />
                    <UButton
                      v-if="garments[item.code]"
                      size="xs"
                      color="neutral"
                      variant="solid"
                      icon="i-lucide-x"
                      :aria-label="`移除${item.label}`"
                      @click="assignAsset(`garment:${item.code}`, null)"
                    />
                  </div>
                </div>
              </div>
            </UFormField>
            <UFormField label="穿搭要求" hint="选填，不填写也可直接生成">
              <UTextarea
                v-model="fashionPrompt"
                maxlength="500"
                :rows="3"
                class="w-full"
                placeholder="例如：衣摆自然贴合，保持面料垂坠感与原有层次"
              />
              <PromptAssistant
                v-model="fashionPrompt"
                :show-clone="false"
                :max-length="500"
                material-type="AI 换装"
                :ratio="ratio"
              />
            </UFormField>
            <p v-if="validateGarments() && selectedGarments.length" class="text-xs text-warning">
              {{ validateGarments() }}
            </p>
          </section>

          <section
            v-else-if="activeMode === 'model_background'"
            class="space-y-3 border-t border-default pt-5"
          >
            <div class="flex items-center gap-2" role="separator" aria-label="背景设置">
              <span
                aria-hidden="true"
                class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400"
              /><span
                class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
                >背景设置</span
              ><USeparator class="flex-1" />
            </div>
            <UFormField label="背景来源" hint="预设、文字或参考图任选一种"
              ><div class="grid grid-cols-3 gap-2">
                <UButton
                  v-for="item in ['preset', 'prompt', 'reference']"
                  :key="item"
                  color="neutral"
                  :variant="backgroundMode === item ? 'solid' : 'outline'"
                  class="justify-center"
                  size="sm"
                  @click="setBackgroundMode(item)"
                  >{{
                    item === 'preset' ? '场景预设' : item === 'prompt' ? '文字描述' : '参考图'
                  }}</UButton
                >
              </div></UFormField
            >
            <UFormField v-if="backgroundMode === 'preset'" label="场景预设"
              ><div class="grid grid-cols-2 gap-2">
                <UButton
                  v-for="item in backgroundPresets"
                  :key="item[0]"
                  color="neutral"
                  :variant="backgroundPreset === item[0] ? 'solid' : 'outline'"
                  class="justify-center"
                  size="sm"
                  @click="backgroundPreset = item[0]"
                  >{{ item[1] }}</UButton
                >
              </div></UFormField
            >
            <UFormField
              :label="backgroundMode === 'preset' ? '补充背景要求' : '背景描述'"
              :hint="backgroundMode === 'prompt' ? '必填' : '选填'"
            >
              <UTextarea
                v-model="backgroundPrompt"
                maxlength="500"
                :rows="3"
                class="w-full"
                placeholder="描述光线、环境、氛围等要求"
              />
              <PromptAssistant
                v-model="backgroundPrompt"
                :show-clone="false"
                :max-length="500"
                material-type="模特换背景"
                :ratio="ratio"
              />
            </UFormField>
            <UFormField v-if="backgroundMode === 'reference'" label="参考背景"
              ><div class="space-y-2">
                <label
                  class="flex min-h-24 w-full cursor-pointer items-center justify-center gap-3 rounded-xl border border-dashed border-default bg-muted/35 p-3 transition hover:border-primary/60 hover:bg-primary/5"
                  @click="guardUploadClick"
                  ><img
                    v-if="backgroundAsset"
                    :src="backgroundAsset.previewUrl"
                    class="h-20 w-24 rounded-lg object-cover"
                    alt="背景参考图" /><span class="text-xs text-muted">{{
                    backgroundAsset ? '点击替换参考背景' : '点击上传参考背景'
                  }}</span
                  ><input
                    type="file"
                    class="sr-only"
                    accept="image/jpeg,image/png,image/webp"
                    @change="uploadAsset('background', $event)" /></label
                ><UButton
                  block
                  color="neutral"
                  variant="soft"
                  icon="i-lucide-images"
                  @click="openWorks('background')"
                  >从作品库选择</UButton
                >
              </div></UFormField
            >
          </section>

          <section v-else class="space-y-3 border-t border-default pt-5">
            <div class="flex items-center gap-2" role="separator" aria-label="动作设置">
              <span
                aria-hidden="true"
                class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400"
              /><span
                class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
                >动作设置</span
              ><USeparator class="flex-1" />
            </div>
            <UFormField label="动作方向" hint="可多选"
              ><div class="grid grid-cols-2 gap-2">
                <UButton
                  v-for="item in posePresets"
                  :key="item[0]"
                  color="neutral"
                  :variant="poseCodes.includes(item[0]) ? 'solid' : 'outline'"
                  class="justify-center"
                  size="sm"
                  @click="togglePose(item[0])"
                  >{{ item[1] }}</UButton
                >
              </div></UFormField
            >
            <UFormField label="自定义动作" hint="选填，可与动作方向组合">
              <UTextarea
                v-model="posePrompt"
                maxlength="500"
                :rows="3"
                class="w-full"
                placeholder="补充动作、视线或镜头要求"
              />
              <PromptAssistant
                v-model="posePrompt"
                :show-clone="false"
                :max-length="500"
                material-type="动作裂变"
                :ratio="ratio"
              />
            </UFormField>
          </section>

          <section class="space-y-3 border-t border-default pt-5">
            <div class="flex items-center gap-2" role="separator" aria-label="输出设置">
              <span
                aria-hidden="true"
                class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400"
              /><span
                class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
                >输出设置</span
              ><USeparator class="flex-1" />
            </div>
            <UFormField label="图片比例" :hint="`每张结果 ${unitCredits} 积分`"
              ><div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="输出比例">
                <button
                  v-for="item in ratioOptions"
                  :key="item.value"
                  type="button"
                  role="radio"
                  :aria-checked="ratio === item.value"
                  class="flex min-h-14 items-center gap-3 rounded-lg border px-3 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  :class="
                    ratio === item.value
                      ? 'border-primary bg-primary/10 text-primary'
                      : 'border-default bg-default text-muted hover:border-primary/50 hover:text-highlighted'
                  "
                  @click="ratio = item.value"
                >
                  <span
                    class="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted/70 ring-1 ring-inset ring-default"
                    ><span
                      class="block rounded-[2px] border-2 border-current bg-default/80"
                      :style="ratioPreviewStyle(item.value)" /></span
                  ><span
                    ><strong class="block text-sm tabular-nums">{{ item.value }}</strong
                    ><small class="text-[11px] opacity-75">{{ item.label }}</small></span
                  >
                </button>
              </div></UFormField
            >
          </section>
        </div>

        <footer class="space-y-3 border-t border-default bg-default/95 p-4 backdrop-blur">
          <div class="flex items-center justify-between text-sm">
            <span class="text-muted">生成数量</span
            ><UBadge color="primary" variant="subtle" class="rounded-full tabular-nums"
              >{{ effectiveCount }} 张</UBadge
            >
          </div>
          <USlider v-model="generateCount" :min="1" :max="10" :step="1" />
          <div
            class="grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-default bg-default sm:grid-cols-4"
          >
            <div class="bg-muted/45 px-3 py-2">
              <span class="block text-[10px] text-dimmed">输出</span
              ><strong class="text-xs tabular-nums text-highlighted"
                >{{ effectiveCount }} 张</strong
              >
            </div>
            <div class="bg-muted/45 px-3 py-2">
              <span class="block text-[10px] text-dimmed">规格</span
              ><strong class="text-xs tabular-nums text-highlighted">{{ ratio }}</strong>
            </div>
            <div class="bg-muted/45 px-3 py-2">
              <span class="block text-[10px] text-dimmed">本次额度</span
              ><strong class="text-xs tabular-nums text-highlighted"
                >{{ effectiveCount }} 次</strong
              >
            </div>
            <div class="bg-muted/45 px-3 py-2">
              <span class="block text-[10px] text-dimmed">积分预估</span
              ><strong class="text-xs tabular-nums text-highlighted"
                >{{ estimatedCredits }} 积分</strong
              >
            </div>
          </div>
          <p
            v-if="!auth.isLoggedIn"
            class="mb-3 flex items-center gap-2 rounded-xl bg-warning/10 px-3 py-2 text-xs text-warning"
          >
            <UIcon name="i-lucide-lock-keyhole" class="size-4" />登录后可上传素材并保存作品
          </p>
          <UButton
            block
            size="lg"
            icon="i-lucide-sparkles"
            :loading="submitting"
            :disabled="!canSubmit"
            @click="submit"
          >
            {{
              submitting
                ? '正在提交…'
                : activeTasks.length
                  ? `继续生成 · ${activeTasks.length} 个任务进行中`
                  : `生成 ${effectiveCount} 张 · 预计 ${estimatedCredits} 积分`
            }}
          </UButton>
        </footer>
      </template>
    </aside>

    <main class="fashion-canvas flex min-h-[560px] min-w-0 flex-1 flex-col">
      <header
        class="flex min-h-20 flex-wrap items-center gap-3 border-b border-default bg-default/80 px-4 py-3 backdrop-blur sm:px-6"
      >
        <div class="min-w-0 flex-1">
          <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-dimmed">
            Creation canvas
          </p>
          <h2 class="mt-1 truncate text-base font-semibold text-highlighted">
            {{ focusedMode.label }}结果
          </h2>
        </div>
        <UBadge color="neutral" variant="subtle" icon="i-lucide-ratio" class="rounded-full">{{
          focusedTask?.ratio || ratio
        }}</UBadge>
        <UBadge color="neutral" variant="subtle" icon="i-lucide-layers" class="rounded-full"
          >{{ focusedTask?.count || effectiveCount }} 张</UBadge
        >
        <UButton to="/works" color="neutral" variant="outline" size="sm" icon="i-lucide-images"
          >作品库</UButton
        >
      </header>

      <div class="canvas-grid flex flex-1 flex-col overflow-y-auto p-4 sm:p-6">
        <section
          v-if="currentModeTasks.length"
          class="mx-auto mb-4 flex w-full max-w-6xl flex-wrap items-center gap-2 rounded-xl border border-default bg-default/75 px-3 py-2 shadow-sm"
          aria-live="polite"
        >
          <span class="mr-1 inline-flex items-center gap-2 text-xs font-medium text-muted"
            ><UIcon
              :name="workingModeTasks.length ? 'i-lucide-loader-circle' : 'i-lucide-layers'"
              class="size-4 text-primary"
              :class="workingModeTasks.length ? 'animate-spin' : ''"
            />{{ currentModeTasks.length }} 个{{ currentMode.short }}任务<span
              v-if="workingModeTasks.length"
              >，{{ workingModeTasks.length }} 个处理中</span
            ></span
          >
          <button
            v-for="task in currentModeTasks"
            :key="task.id"
            type="button"
            class="flex min-w-0 items-center gap-2 rounded-lg px-2.5 py-1.5 text-left ring-1 transition"
            :class="
              focusedTask?.id === task.id
                ? 'bg-primary/10 text-primary ring-primary/35'
                : 'bg-elevated text-highlighted ring-default hover:bg-muted hover:ring-primary/25'
            "
            :aria-pressed="focusedTask?.id === task.id"
            :aria-label="`切换到任务 ${task.taskNo}`"
            @click="focusTrackedTask(task.id)"
          >
            <span
              class="size-1.5 shrink-0 rounded-full ring-4"
              :class="
                task.status === 'succeeded'
                  ? 'bg-success ring-success/10'
                  : task.status === 'failed' || task.status === 'cancelled'
                    ? 'bg-error ring-error/10'
                    : 'bg-primary ring-primary/10'
              "
            />
            <span class="max-w-44 truncate text-[11px] font-medium">{{ task.taskNo }}</span>
          </button>
          <UButton
            class="ml-auto"
            to="/works"
            color="neutral"
            variant="ghost"
            size="xs"
            icon="i-lucide-images"
            >在作品库查看</UButton
          >
        </section>

        <div
          v-if="focusedTask && isWorkingTask(focusedTask)"
          class="mx-auto my-auto flex min-h-[500px] w-full max-w-5xl items-center justify-center py-4"
        >
          <section
            class="generation-focus-card grid w-full overflow-hidden rounded-[1.75rem] bg-default shadow-xl shadow-black/[0.05] ring-1 ring-default md:grid-cols-[minmax(0,1.02fr)_minmax(340px,0.98fr)]"
            aria-live="polite"
          >
            <div
              class="canvas-grid relative flex min-h-[390px] items-center justify-center overflow-hidden border-b border-default bg-muted/55 p-8 md:border-b-0 md:border-r"
            >
              <div
                class="absolute left-6 top-5 flex items-center gap-2 text-[10px] font-semibold uppercase tracking-[0.2em] text-dimmed"
              >
                <span class="size-1 bg-orange-500 dark:bg-orange-400" />Live generation
              </div>
              <div class="relative flex h-[320px] w-full max-w-sm items-center justify-center">
                <USkeleton
                  v-for="item in Math.min(focusedTask.count, 3)"
                  :key="item"
                  class="absolute w-44 rounded-[1.4rem] shadow-xl ring-1 ring-default transition-all duration-500"
                  :class="
                    item === Math.min(focusedTask.count, 3)
                      ? 'z-20 opacity-100'
                      : item === 1
                        ? 'z-0 -translate-x-16 -rotate-6 opacity-55'
                        : 'z-10 translate-x-16 rotate-6 opacity-70'
                  "
                  :style="resultAspectStyle(focusedTask.ratio)"
                />
                <span
                  class="relative z-30 flex size-16 items-center justify-center rounded-2xl bg-primary text-inverted shadow-2xl shadow-black/15 ring-8 ring-default/70"
                  ><UIcon name="i-lucide-loader-circle" class="size-7 animate-spin"
                /></span>
              </div>
              <div
                class="absolute inset-x-6 bottom-5 flex items-center justify-between gap-4 text-[11px] text-muted"
              >
                <span>AI 正在生成画面</span
                ><span class="tabular-nums"
                  >{{ focusedTask.count }} 张 · {{ focusedTask.ratio }}</span
                >
              </div>
            </div>

            <div class="flex min-h-[390px] flex-col justify-center p-6 sm:p-8">
              <div class="flex items-center justify-between gap-3">
                <span class="text-[10px] font-semibold uppercase tracking-[0.22em] text-primary"
                  >Processing task</span
                >
                <UBadge
                  color="primary"
                  variant="subtle"
                  icon="i-lucide-sparkles"
                  class="rounded-full"
                  >生成中</UBadge
                >
              </div>
              <h3 class="mt-4 text-2xl font-semibold tracking-tight text-highlighted">
                {{ focusedMode.label }}正在生成
              </h3>
              <p class="mt-2 min-h-10 text-sm leading-6 text-muted">
                {{ focusedTask.message || '任务已进入生成队列，请稍候…' }}
              </p>

              <dl class="mt-6 grid grid-cols-2 gap-3">
                <div class="rounded-xl border border-default bg-muted/45 p-3">
                  <dt class="text-[10px] text-dimmed">任务编号</dt>
                  <dd
                    class="mt-1 truncate text-xs font-medium text-highlighted"
                    :title="focusedTask.taskNo"
                  >
                    {{ focusedTask.taskNo }}
                  </dd>
                </div>
                <div class="rounded-xl border border-default bg-muted/45 p-3">
                  <dt class="text-[10px] text-dimmed">创作模式</dt>
                  <dd class="mt-1 text-xs font-medium text-highlighted">{{ focusedMode.label }}</dd>
                </div>
                <div class="rounded-xl border border-default bg-muted/45 p-3">
                  <dt class="text-[10px] text-dimmed">输出数量</dt>
                  <dd class="mt-1 text-xs font-medium tabular-nums text-highlighted">
                    {{ focusedTask.count }} 个作品
                  </dd>
                </div>
                <div class="rounded-xl border border-default bg-muted/45 p-3">
                  <dt class="text-[10px] text-dimmed">输出规格</dt>
                  <dd class="mt-1 text-xs font-medium tabular-nums text-highlighted">
                    {{ focusedTask.ratio }}
                  </dd>
                </div>
              </dl>

              <div
                class="mt-5 flex items-start gap-2 rounded-xl bg-primary/[0.07] px-3 py-2.5 text-xs leading-5 text-muted"
              >
                <UIcon name="i-lucide-layers" class="mt-0.5 size-4 shrink-0 text-primary" /><span
                  >任务会在后台继续运行。你可以点击上方任务编号切换查看，也可以在左侧继续创建下一组。</span
                >
              </div>
              <UButton
                class="mt-5 self-start"
                to="/works"
                color="neutral"
                variant="outline"
                size="sm"
                icon="i-lucide-images"
                >前往作品库</UButton
              >
            </div>
          </section>
        </div>

        <div
          v-else-if="results.length"
          class="mx-auto grid w-full max-w-6xl gap-4 sm:grid-cols-2 2xl:grid-cols-3"
        >
          <article
            v-for="(result, index) in results"
            :key="result.id"
            class="group relative overflow-hidden rounded-2xl bg-default shadow-sm ring-1 ring-default transition hover:shadow-lg"
          >
            <button
              type="button"
              class="flex w-full items-center justify-center bg-muted"
              :style="resultAspectStyle(resultRatio)"
              :aria-label="`查看方案 ${index + 1} 大图`"
              @click="openImagePreview(result)"
            >
              <img
                :src="result.file_url || result.thumb_url"
                class="size-full object-contain"
                alt="AI 生成作品"
              />
            </button>
            <div class="flex items-center gap-3 border-t border-default bg-default px-3 py-2.5">
              <span class="min-w-0 flex-1 truncate text-xs text-muted"
                >方案 {{ index + 1 }} · {{ resultRatio }} ·
                {{ modes.find((item) => item.code === resultMode)?.short }}</span
              ><UButton
                size="xs"
                color="neutral"
                variant="ghost"
                icon="i-lucide-download"
                aria-label="下载作品"
                @click="downloadResult(result)"
              />
            </div>
          </article>
        </div>

        <section
          v-else-if="focusedTask"
          class="mx-auto my-auto flex min-h-80 w-full max-w-xl flex-col items-center justify-center rounded-3xl border border-default bg-default/75 p-8 text-center"
        >
          <span class="flex size-16 items-center justify-center rounded-2xl bg-error/10 text-error">
            <UIcon name="i-lucide-circle-alert" class="size-7" />
          </span>
          <h3 class="mt-5 text-xl font-semibold text-highlighted">
            {{ focusedTask.status === 'cancelled' ? '任务已取消' : '任务生成失败' }}
          </h3>
          <p class="mt-2 text-sm leading-6 text-muted">
            {{ focusedTask.message || '请调整素材或参数后重新生成。' }}
          </p>
          <UButton class="mt-5" to="/works" color="neutral" variant="outline" icon="i-lucide-images">
            查看作品库
          </UButton>
        </section>

        <section
          v-else
          class="mx-auto my-auto flex min-h-80 w-full max-w-3xl flex-col items-center justify-center text-center"
        >
          <span
            class="relative flex size-20 items-center justify-center rounded-[1.5rem] bg-primary text-inverted shadow-xl shadow-black/10"
            ><span
              class="absolute -right-2 -top-2 flex size-7 items-center justify-center rounded-full bg-primary text-[10px] font-bold text-inverted ring-4 ring-muted"
              >AI</span
            ><UIcon :name="currentMode.icon" class="size-7"
          /></span>
          <span class="mt-6 text-[10px] font-semibold uppercase tracking-[0.24em] text-primary"
            >Ready for production</span
          >
          <h3 class="mt-2 text-2xl font-semibold tracking-tight text-highlighted">
            {{ currentMode.label }}
          </h3>
          <p class="mt-1.5 max-w-sm text-sm text-muted">
            {{
              modelAsset
                ? `继续完成左侧${currentMode.short}设置，然后开始生成。`
                : '在左侧添加清晰模特图和创作素材，然后开始生成。'
            }}
          </p>
          <div class="mt-6 grid w-full max-w-xl grid-cols-3 gap-2 text-left">
            <div class="rounded-xl border border-default bg-default/70 p-3">
              <span class="text-[10px] text-dimmed">01 / SOURCE</span>
              <p class="mt-1 text-xs text-muted">添加模特与创作素材</p>
            </div>
            <div class="rounded-xl border border-default bg-default/70 p-3">
              <span class="text-[10px] text-dimmed">02 / CONTROL</span>
              <p class="mt-1 text-xs text-muted">确认模式与输出规格</p>
            </div>
            <div class="rounded-xl border border-default bg-default/70 p-3">
              <span class="text-[10px] text-dimmed">03 / DELIVER</span>
              <p class="mt-1 text-xs text-muted">生成、下载并复用作品</p>
            </div>
          </div>
        </section>
      </div>
    </main>

    <div
      v-if="worksOpen"
      class="fixed inset-0 z-[90] flex items-center justify-center bg-black/55 p-4 backdrop-blur-sm"
      role="dialog"
      aria-modal="true"
      aria-label="从作品库选择"
    >
      <section
        class="max-h-[86vh] w-full max-w-5xl overflow-hidden rounded-3xl bg-default shadow-2xl ring-1 ring-default"
      >
        <header class="flex items-center justify-between border-b border-default px-5 py-4">
          <div>
            <h2 class="font-semibold text-highlighted">从作品库选择</h2>
            <p class="mt-1 text-xs text-muted">选择后会复制为当前账号的受控素材</p>
          </div>
          <button class="rounded-full p-2 hover:bg-elevated" @click="worksOpen = false">
            <UIcon name="i-lucide-x" />
          </button>
        </header>
        <div class="max-h-[68vh] overflow-y-auto p-4">
          <div v-if="worksLoading" class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <USkeleton v-for="item in 8" :key="item" class="aspect-[3/4] rounded-2xl" />
          </div>
          <div v-else-if="worksError" class="flex flex-col items-center py-16 text-center">
            <UIcon name="i-lucide-circle-alert" class="size-8 text-error" />
            <p class="mt-3 text-sm text-muted">{{ worksError }}</p>
            <UButton
              class="mt-4"
              color="neutral"
              variant="outline"
              icon="i-lucide-refresh-cw"
              @click="openWorks(targetSlot)"
            >
              重新加载
            </UButton>
          </div>
          <div v-else-if="works.length" class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <button
              v-for="work in works"
              :key="work.id"
              class="group overflow-hidden rounded-2xl bg-elevated text-left ring-1 ring-default hover:ring-primary"
              :disabled="Boolean(selectingWorkId)"
              @click="selectWork(work)"
            >
              <img :src="work.url" class="aspect-[3/4] w-full object-cover" alt="作品库图片" /><span
                class="block truncate px-3 py-2 text-xs text-muted"
                >{{
                  selectingWorkId === work.id ? '正在加入…' : work.taskType || work.createdAt
                }}</span
              >
            </button>
          </div>
          <p v-else class="py-16 text-center text-sm text-muted">作品库中还没有可用图片</p>
        </div>
      </section>
    </div>

    <UModal v-model:open="imagePreviewOpen" :ui="{ content: 'sm:max-w-[min(96vw,1280px)]' }">
      <template #content>
        <section class="flex h-[min(92vh,960px)] min-h-0 flex-col overflow-hidden bg-default">
          <header class="flex items-center justify-between border-b border-default px-4 py-3">
            <h2 class="text-sm font-semibold text-highlighted">AI 生成作品</h2>
            <UButton
              icon="i-lucide-x"
              color="neutral"
              variant="ghost"
              size="sm"
              aria-label="关闭大图预览"
              @click="imagePreviewOpen = false"
            />
          </header>
          <div class="min-h-0 flex-1 overflow-auto bg-[#101114] p-3 sm:p-5">
            <img
              v-if="imagePreviewUrl"
              :src="imagePreviewUrl"
              alt="AI 生成作品大图"
              class="mx-auto block h-auto max-w-full rounded-lg bg-white shadow-2xl"
            />
          </div>
          <footer class="flex justify-end gap-2 border-t border-default px-4 py-3">
            <UButton
              color="neutral"
              variant="outline"
              icon="i-lucide-external-link"
              :href="imagePreviewUrl"
              target="_blank"
              rel="noopener noreferrer"
              >打开原图</UButton
            ><UButton @click="imagePreviewOpen = false">完成</UButton>
          </footer>
        </section>
      </template>
    </UModal>
  </div>
</template>

<style scoped>
.fashion-studio-shell {
  background:
    radial-gradient(
      circle at 72% 8%,
      color-mix(in srgb, var(--ui-primary) 8%, transparent),
      transparent 28%
    ),
    var(--ui-bg-muted, #f4f4f5);
}
.fashion-panel {
  z-index: 2;
  box-shadow: 14px 0 40px rgb(15 23 42 / 3.5%);
}
.fashion-canvas {
  background: var(--ui-bg-muted, #f4f4f5);
}
.fashion-form-scroll {
  scrollbar-color: var(--app-scrollbar-thumb) var(--app-scrollbar-track);
  scrollbar-gutter: stable;
  scrollbar-width: thin;
}
.fashion-form-scroll::-webkit-scrollbar {
  width: 8px;
}
.fashion-form-scroll::-webkit-scrollbar-track {
  background: var(--app-scrollbar-track);
}
.fashion-form-scroll::-webkit-scrollbar-thumb {
  border: 2px solid transparent;
  border-radius: 999px;
  background: var(--app-scrollbar-thumb);
  background-clip: content-box;
}
@media (max-width: 1023px) {
  .fashion-form-scroll {
    overflow: visible;
  }
  .fashion-panel {
    box-shadow: none;
  }
  .fashion-canvas {
    border-top: 1px solid var(--ui-border);
  }
}
</style>
