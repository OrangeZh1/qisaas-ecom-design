<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import { useRoute, useRouter } from 'vue-router'
import type { DetailSegment, Industry, LanguageItem, MaterialKind, MaterialType, MaterialTypeCode, PlatformSpec, RatioSpec, SellingPoint, Skill } from '@/types'
import { industries, industryMap, industryOptions, mergeIndustryOptions } from '@/data/industries'
import { useCategoryStore } from '@/stores/category'
import { useAuthStore } from '@/stores/auth'
import { domesticPlatforms, overseasPlatforms } from '@/data/platforms'
import { languages } from '@/data/languages'
import { materialTypeMap, materialTypes } from '@/data/materialTypes'
import { ratiosFor } from '@/data/specs'
import { detailSegments, negativePresets, sellingPoints } from '@/data/styles'
import { cancelGenerationTask, createGenerationTask, loadGenerationHistory, loadGenerationTask, loadPublicContent, loadShowcaseCase, previewGeneration, uploadAnalysisImage, uploadSourceVideo, type AiModelOption, type AiSceneAssignment, type GenerationCreatePayload, type GenerationHistoryTask, type GenerationTaskDetail, type GenerationTaskResult } from '@/services/ecomDesign'
import { Flip, gsap, prefersReducedMotion, scrollTo } from '@/lib/motion'
import { normalizeWebResourceUrl } from '@/lib/safeUrl'
import PromptAssistant from '@/components/studio/PromptAssistant.vue'

type StudioMode = 'standard' | 'detail' | 'sku' | 'video'

const toast = useToast()
const categoryStore = useCategoryStore()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const props = withDefaults(
  defineProps<{
    title: string
    description: string
    icon: string
    kind: MaterialKind
    materialTypeCodes: MaterialTypeCode[]
    initialMaterialType?: MaterialTypeCode
    mode?: StudioMode
    simpleFlow?: boolean
  }>(),
  { mode: 'standard', simpleFlow: false },
)

const simpleMainImage = computed(
  () => props.simpleFlow && props.kind === 'image' && props.mode === 'standard',
)

// ── 选项 ──────────────────────────────────────────────────────────────────
const industrySource = ref<Industry[]>(industryOptions)
const platformSource = ref<PlatformSpec[]>([...domesticPlatforms, ...overseasPlatforms])
const languageSource = ref<LanguageItem[]>(languages)
const materialTypeSource = ref<MaterialType[]>(materialTypes)
type StudioRatioSpec = RatioSpec & { code?: string; name?: string }
const specSource = ref<StudioRatioSpec[]>([...ratiosFor('image'), ...ratiosFor('video')])
const detailSegmentSource = ref<DetailSegment[]>(detailSegments)
const sellingPointSource = ref<SellingPoint[]>(sellingPoints)
const negativePresetSource = ref<string[]>(negativePresets)
const skillSource = ref<Skill[]>([])
const modelSource = ref<AiModelOption[]>([])
const sceneSource = ref<AiSceneAssignment[]>([])
const model = ref('')
const studioConfigStatus = ref<'loading' | 'ready' | 'failed'>('loading')

const industryItems = computed(() => industrySource.value.map((item) => ({ label: item.name, value: item.code, icon: item.icon })))
const platformItems = computed(() => [
  platformSource.value.filter((item) => item.region === 'domestic').map((item) => ({ label: item.name, value: item.code, type: 'item' as const })),
  platformSource.value.filter((item) => item.region === 'overseas').map((item) => ({ label: item.name, value: item.code, type: 'item' as const })),
])
const languageItems = computed(() => languageSource.value.map((item) => ({ label: `${item.flag || ''} ${item.zh}`.trim(), value: item.code })))
const materialTypeItems = computed(() =>
  materialTypeSource.value.filter((item) =>
    item.kind === props.kind && (props.materialTypeCodes.includes(item.code) || item.route === route.path),
  ),
)
const materialSkillFallback: Record<string, string> = {
  main_image: 'main_image',
  long_image: 'long_image',
  detail_page: 'detail_seg',
  sku_image: 'sku_recolor',
  size_chart: 'size_chart',
  param_image: 'param_image',
  ad_image: 'ad_image',
  banner: 'banner_gen',
  campaign: 'banner_gen',
  product_video: 'product_video',
  viral_video_remix: 'viral_remix',
  custom_material: 'main_image',
}
const currentSkillCode = computed(() => {
  if (route.path === '/studio/replica') return 'reference_clone'
  const exact = skillSource.value.find((item) => item.code === materialType.value)
  if (exact) return exact.code
  const byTask = skillSource.value.find((item) => item.taskType === materialType.value)
  return byTask?.code || materialSkillFallback[materialType.value] || materialType.value
})
const currentScene = computed(() => {
  const candidates = sceneSource.value.filter((item) => item.scene_type === props.kind && (
    item.skill_code === currentSkillCode.value || item.task_type === materialType.value || item.material_type === materialType.value
  ))
  return candidates.find((item) => item.platform_code === platform.value)
    || candidates.find((item) => !item.platform_code)
    || candidates[0]
})
function modelOptionLabel(item: AiModelOption) {
  return String(item.name || '').trim() || '生成能力'
}
const scenePrimaryModelCode = computed(() => String(currentScene.value?.model_code || '').trim())
const scenePrimaryModel = computed(() => {
  const primaryCode = scenePrimaryModelCode.value
  if (!primaryCode) return undefined
  const primaryModel = modelSource.value.find((item) => item.code === primaryCode)
  if (!primaryModel) return undefined
  return primaryModel.model_type === props.kind || primaryModel.model_type === 'multimodal'
    ? primaryModel
    : undefined
})
const currentModel = computed(() => modelSource.value.find((item) => item.code === model.value
  && (item.model_type === props.kind || item.model_type === 'multimodal')))
const modelItems = computed(() => {
  const configured = currentScene.value?.selectable_model_codes || []
  const allowedCodes = new Set(configured.length
    ? configured
    : [currentScene.value?.model_code, currentScene.value?.fallback_model_code].filter(Boolean) as string[])
  return modelSource.value
    .filter((item) => (item.model_type === props.kind || item.model_type === 'multimodal')
      && (!configured.length || allowedCodes.has(item.code)))
    .map((item) => ({
      label: item.code === scenePrimaryModelCode.value
        ? `${modelOptionLabel(item)} · 默认`
        : modelOptionLabel(item),
      value: item.code,
    }))
})

/**
 * 规格来源优先级：后台场景分配 spec_codes → 当前平台支持比例 → 按物料类型安全兜底。
 * ed_spec 是全局规格字典，不能直接整表展示，否则商品主图会混入详情切片和 Banner 比例。
 */
const safeRatiosByMaterial: Record<string, string[]> = {
  main_image: ['1:1', '3:4'],
  long_image: ['3:4'],
  detail_page: ['slice', '3:4', '16:9'],
  sku_image: ['1:1'],
  size_chart: ['3:4', '1:1'],
  param_image: ['1:1', '4:3'],
  ad_image: ['1:1', '3:4', '16:9'],
  banner: ['16:9'],
  campaign: ['16:9'],
  product_video: ['9:16', '16:9', '1:1'],
  viral_video_remix: ['9:16', '16:9'],
  custom_material: ['1:1', '3:4', '4:3', '4:5', '16:9'],
}

function orderedSpecsByRatios(specs: StudioRatioSpec[], ratios: string[]) {
  const byRatio = new Map(specs.map((item) => [item.ratio, item]))
  return ratios.map((value) => byRatio.get(value)).filter(Boolean) as StudioRatioSpec[]
}

const availableRatioSpecs = computed<StudioRatioSpec[]>(() => {
  const kindSpecs = specSource.value.filter((item) => item.kind === props.kind)
  const byCode = new Map(kindSpecs.filter((item) => item.code).map((item) => [item.code as string, item]))
  const sceneCodes = currentScene.value?.spec_codes?.filter(Boolean) || []
  const safeRatios = safeRatiosByMaterial[materialType.value]
    || [materialTypeItems.value.find((item) => item.code === materialType.value)?.defaultRatio || '1:1']

  // 后台场景明确分配了规格时严格使用分配结果；未分配时从当前已启用规格中按物料安全兜底。
  let materialSpecs: StudioRatioSpec[]
  if (sceneCodes.length) {
    materialSpecs = sceneCodes.map((code) => byCode.get(code)).filter(Boolean) as StudioRatioSpec[]
  } else {
    materialSpecs = orderedSpecsByRatios(kindSpecs, safeRatios)
  }

  // slice 是详情页语义规格，不是普通图片比例，只能出现在详情工作台。
  materialSpecs = materialSpecs.filter((item) => item.ratio !== 'slice' || materialType.value === 'detail_page')

  // 场景负责业务授权，已核验模型再收敛到真实可执行比例。
  const selectedModel = currentModel.value
  const modelRatios = selectedModel?.capability_profile?.output?.business_ratios || []
  const sliceRatios = currentScene.value?.detail_slice_ratio_by_model
  materialSpecs = materialSpecs.filter((item) => {
    if (item.ratio === 'slice' && sliceRatios && selectedModel) {
      return Boolean(sliceRatios[selectedModel.code])
    }
    return !selectedModel?.capability_profile?.verified || !modelRatios.length || modelRatios.includes(item.ratio)
  })

  // 场景 spec_codes 是租户后台的最终授权，不再被平台内置比例表二次裁剪。
  if (sceneCodes.length) return materialSpecs

  // 未显式分配时，物料类型的安全规格是兜底授权；平台比例只用于提示推荐，不能把
  // Banner/推广图等业务必需规格过滤成空列表。
  return materialSpecs
})

const ratioItems = computed(() => availableRatioSpecs.value.map((item) => ({
  label: item.scene ? `${item.ratio} · ${item.scene}` : item.ratio,
  ratio: item.ratio,
  scene: item.scene,
  value: item.ratio,
})))
const ratioHint = computed(() => {
  if (studioConfigStatus.value === 'loading') return '正在匹配后台可用规格'
  if (studioConfigStatus.value === 'failed') return '配置接口异常，已使用物料安全规格'
  const platformName = currentPlatform.value?.name || '当前平台'
  return `${platformName} · 可用 ${ratioItems.value.length} 种`
})
const skuPalette = [
  { name: '米白', hex: '#F5F0E6' },
  { name: '雾蓝', hex: '#A9C4D4' },
  { name: '燕麦', hex: '#E3D9C6' },
  { name: '炭黑', hex: '#2B2B2B' },
  { name: '砖红', hex: '#B4533A' },
  { name: '橄榄', hex: '#6E7A4F' },
  { name: '藕粉', hex: '#E4B7C0' },
  { name: '雾灰', hex: '#B7B7B2' },
]

// ── 表单状态 ──────────────────────────────────────────────────────────────
const productName = ref('')
const productDesc = ref('')
// 进入工作台时按当前类目预选行业（无映射则回退首个行业）
const mappedIndustry = categoryStore.current.industry
const industry = ref<string | undefined>(
  mappedIndustry && industryMap[mappedIndustry] ? mappedIndustry : industries[0].code,
)
const platform = ref<string>(domesticPlatforms[0].code)
const language = ref<string[]>(['zh'])
const initialMaterialType = props.initialMaterialType && props.materialTypeCodes.includes(props.initialMaterialType)
  ? props.initialMaterialType
  : props.materialTypeCodes[0]
const materialType = ref<MaterialTypeCode>(initialMaterialType)
const ratio = ref<string>(materialTypeMap[initialMaterialType]?.defaultRatio || '1:1')
const selectedPoints = ref<string[]>([])
const selectedPointHints = computed(() => sellingPointSource.value.filter((item) => selectedPoints.value.includes(item.code)))
const prompt = ref('')
const negative = ref('')
const DETAIL_SEGMENT_MAX = 20
// 所有创作页统一从 1 份结果开始，用户需要批量生成时再主动增加。
const count = ref(1)
const segments = ref<string[]>(detailSegments.filter((s) => s.enabled).map((s) => s.code).slice(0, DETAIL_SEGMENT_MAX))
const colors = ref<string[]>(['米白', '雾蓝'])
const videoQuality = ref('')
const videoDuration = ref('')
const sourceImageInput = ref<HTMLInputElement | null>(null)
type StudioSourceImage = {
  storagePath: string
  previewUrl: string
  bytes: number
  mimeType: string
  extension: string
}
const sourceImages = ref<StudioSourceImage[]>([])
const uploadingSourceImages = ref(false)
const sourceVideoInput = ref<HTMLInputElement | null>(null)
type StudioSourceVideo = {
  storagePath: string
  previewUrl: string
  fileName: string
  bytes: number
  mimeType: string
  extension: string
  durationSeconds: number
}
const sourceVideos = ref<StudioSourceVideo[]>([])
const uploadingSourceVideos = ref(false)
const isViralVideoMode = computed(() => props.kind === 'video' && materialType.value === 'viral_video_remix')

const referenceImageCapability = computed(() => currentModel.value?.capability_profile?.inputs?.reference_images)
const maxSourceImages = computed(() => {
  const capability = referenceImageCapability.value
  if (!capability?.supported) return 0
  const declaredMax = Math.max(0, Math.floor(Number(capability.max_count || 0)))
  return capability.multiple ? declaredMax : Math.min(1, declaredMax)
})
const maxSourceImageBytes = computed(() => Math.max(0, Number(referenceImageCapability.value?.max_bytes || 0)))
const acceptedSourceImageTypes = computed(() => new Set(referenceImageCapability.value?.mime_types || []))
const acceptedSourceImageExtensions = computed(() => referenceImageCapability.value?.extensions || [])
const sourceImageSlots = computed(() => Math.max(0, maxSourceImages.value - sourceImages.value.length))
const supportsSourceImages = computed(() => ['image', 'video'].includes(props.kind)
  && !isViralVideoMode.value
  && Boolean(referenceImageCapability.value?.supported)
  && maxSourceImages.value > 0)
const showsSourceImageField = computed(() => ['image', 'video'].includes(props.kind) && !isViralVideoMode.value)
const sourceImageMaxMb = computed(() => Math.max(1, Math.round(maxSourceImageBytes.value / 1024 / 1024)))
const sourceImageFormats = computed(() => acceptedSourceImageExtensions.value.map((item) => item.replace(/^\./, '').toUpperCase()).join(' / '))
const sourceImageAccept = computed(() => [...acceptedSourceImageExtensions.value, ...acceptedSourceImageTypes.value].join(','))
const sourceImageCapabilityKey = computed(() => JSON.stringify({
  mode: materialType.value,
  model: model.value,
  supported: Boolean(referenceImageCapability.value?.supported),
  multiple: Boolean(referenceImageCapability.value?.multiple),
  maxCount: maxSourceImages.value,
  maxBytes: maxSourceImageBytes.value,
  mimeTypes: [...acceptedSourceImageTypes.value].sort(),
  extensions: [...acceptedSourceImageExtensions.value].sort(),
}))
const sourceImageHelp = computed(() => {
  const limit = referenceImageCapability.value?.multiple
    ? (referenceImageCapability.value?.limit_basis === 'platform_safety_cap'
        ? `模型支持多图；本平台单次最多 ${maxSourceImages.value} 张`
        : `当前模型单次最多 ${maxSourceImages.value} 张`)
    : '当前模型仅支持 1 张参考图'
  const videoMode = props.kind === 'video'
    ? (maxSourceImages.value > 1
        ? '上传 1 张自动使用图生视频，上传多张自动使用参考生视频；'
        : '上传后自动使用图生视频；')
    : ''
  return `${videoMode}${limit}，支持 ${sourceImageFormats.value || '模型声明格式'}，单张不超过 ${sourceImageMaxMb.value}MB。`
})
const sourceImageFieldHelp = computed(() => {
  if (supportsSourceImages.value) return sourceImageHelp.value
  if (currentModel.value) {
    return props.kind === 'video'
      ? '当前视频模型不支持参考图，请更换为支持图生视频或参考生视频的模型。'
      : '当前图片模型不支持参考图，请更换为支持参考图输入的模型。'
  }
  return '配置支持参考图的模型后即可上传；可上传数量、格式和大小以当前模型能力为准。'
})

const referenceVideoCapability = computed(() => currentModel.value?.capability_profile?.inputs?.reference_videos)
const maxSourceVideos = computed(() => {
  const capability = referenceVideoCapability.value
  return capability?.supported ? Math.max(0, Math.floor(Number(capability.max_count || 0))) : 0
})
const maxSourceVideoBytes = computed(() => Math.max(0, Number(referenceVideoCapability.value?.max_bytes || 0)))
const maxSourceVideoDuration = computed(() => Math.max(0, Number(referenceVideoCapability.value?.max_duration_seconds || 0)))
const acceptedSourceVideoTypes = computed(() => new Set((referenceVideoCapability.value?.mime_types || []).map((item) => item.toLowerCase())))
const acceptedSourceVideoExtensions = computed(() => (referenceVideoCapability.value?.extensions || []).map((item) => item.toLowerCase()))
const sourceVideoSlots = computed(() => Math.max(0, maxSourceVideos.value - sourceVideos.value.length))
const supportsSourceVideos = computed(() => isViralVideoMode.value
  && Boolean(referenceVideoCapability.value?.supported)
  && maxSourceVideos.value > 0
  && maxSourceVideoBytes.value > 0
  && maxSourceVideoDuration.value > 0
  && acceptedSourceVideoTypes.value.size > 0
  && acceptedSourceVideoExtensions.value.length > 0)
const sourceVideoMaxMb = computed(() => {
  const value = maxSourceVideoBytes.value / 1024 / 1024
  return Number.isInteger(value) ? String(value) : value.toFixed(1).replace(/\.0$/, '')
})
const sourceVideoFormats = computed(() => acceptedSourceVideoExtensions.value.map((item) => item.replace(/^\./, '').toUpperCase()).join(' / '))
const sourceVideoAccept = computed(() => [...acceptedSourceVideoExtensions.value, ...acceptedSourceVideoTypes.value].join(','))
const sourceVideoCapabilityKey = computed(() => JSON.stringify({
  mode: materialType.value,
  model: model.value,
  supported: Boolean(referenceVideoCapability.value?.supported),
  maxCount: maxSourceVideos.value,
  maxBytes: maxSourceVideoBytes.value,
  maxDurationSeconds: maxSourceVideoDuration.value,
  mimeTypes: [...acceptedSourceVideoTypes.value].sort(),
  extensions: [...acceptedSourceVideoExtensions.value].sort(),
}))
const sourceVideoHelp = computed(() => {
  if (!supportsSourceVideos.value) {
    return currentModel.value
      ? '爆款视频复刻必须上传参考视频；当前模型不支持该输入，请更换模型。'
      : '爆款视频复刻必须上传参考视频；选择支持该输入的模型后即可上传，具体限制以模型能力为准。'
  }
  const duration = maxSourceVideoDuration.value > 0
    ? `，单个时长不超过 ${maxSourceVideoDuration.value} 秒`
    : ''
  return `当前模型单次最多 ${maxSourceVideos.value} 个，支持 ${sourceVideoFormats.value || '模型声明格式'}，单个不超过 ${sourceVideoMaxMb.value}MB${duration}。`
})

const generating = ref(false)
const submitting = ref(false)
const activeTaskIds = ref<number[]>([])
type TrackedTaskMeta = {
  taskNo: string
  expectedCount: number
  ratio: string
  mode: StudioMode
}
const trackedTaskMeta = new Map<number, TrackedTaskMeta>()
type ResultItem = GenerationTaskResult & {
  ratio: string
}
const results = ref<ResultItem[]>([])
const selectedResultIds = ref<number[]>([])
const exportingResults = ref(false)
const downloadingResultId = ref<number | null>(null)
const activeTaskId = ref(0)
const activeTaskNo = ref('')
const activeExternalTaskId = ref('')
const estimatedCredits = ref(0)
const billingUnit = ref<'task' | 'image' | 'second'>('task')
const unitCredits = ref(0)
const billingMode = ref<'package' | 'credit' | 'mixed' | ''>('')
const taskPhase = ref('idle')
const taskMessage = ref('等待提交')
const taskError = ref('')
const recentTask = ref<GenerationHistoryTask | null>(null)
const recentLoading = ref(false)
const imagePreviewOpen = ref(false)
const imagePreviewUrl = ref('')
const imagePreviewTitle = ref('图片详情')
const imagePreviewMeta = ref('')

const activeMode = computed<StudioMode>(() => {
  if (props.mode !== 'standard') return props.mode
  if (materialType.value === 'detail_page') return 'detail'
  if (['sku_image', 'size_chart', 'param_image'].includes(materialType.value)) return 'sku'
  if (['product_video', 'viral_video_remix'].includes(materialType.value)) return 'video'
  return 'standard'
})

const currentPlatform = computed(() => platformSource.value.find((item) => item.code === platform.value))
const currentModelCreditRule = computed(() => currentScene.value?.model_credit_rules?.[model.value])
const videoCreditRules = computed(() => currentModelCreditRule.value?.video_credit_rules
  || (model.value === scenePrimaryModelCode.value ? currentScene.value?.video_credit_rules : [])
  || [])
function normalizedDeclaredOptions(values: unknown, caseInsensitive = false) {
  if (!Array.isArray(values)) return new Set<string>()
  return new Set(values
    .map((value) => String(value ?? '').trim())
    .filter(Boolean)
    .map((value) => caseInsensitive ? value.toLowerCase() : value))
}

const declaredVideoQualities = computed(() => normalizedDeclaredOptions(
  currentModel.value?.capability_profile?.output?.qualities,
  true,
))
const declaredVideoDurations = computed(() => normalizedDeclaredOptions(
  currentModel.value?.capability_profile?.output?.durations,
))
const effectiveVideoCreditRules = computed(() => videoCreditRules.value.filter((item) => {
  const resolution = String(item.resolution || '').trim()
  const duration = String(item.duration || '').trim()
  if (!resolution || !duration) return false
  if (declaredVideoQualities.value.size && !declaredVideoQualities.value.has(resolution.toLowerCase())) return false
  if (declaredVideoDurations.value.size && !declaredVideoDurations.value.has(duration)) return false
  return true
}))
const videoQualityItems = computed(() => Array.from(new Set(effectiveVideoCreditRules.value.map((item) => item.resolution))).map((value) => ({
  label: value,
  value,
})))
const videoDurationItems = computed(() => effectiveVideoCreditRules.value
  .filter((item) => item.resolution === videoQuality.value)
  .map((item) => ({
    label: `${item.duration} 秒 · ${item.credits} 积分/条`,
    value: item.duration,
  })))
const maxCount = computed(() => {
  const hardMax = props.kind === 'video' ? 4 : 10
  const configured = Number(currentScene.value?.max_count_by_model?.[model.value]
    ?? currentScene.value?.max_count)
  return Number.isInteger(configured) && configured >= 1 && configured <= hardMax ? configured : hardMax
})
const effectiveGenerationCount = computed(() => activeMode.value === 'detail' ? segments.value.length : count.value)
const focusedTaskMeta = computed(() => trackedTaskMeta.get(activeTaskId.value))
const focusedGenerationCount = computed(() => focusedTaskMeta.value?.expectedCount || effectiveGenerationCount.value)
const focusedGenerationRatio = computed(() => focusedTaskMeta.value?.ratio || ratio.value)
const focusedGenerationMode = computed(() => focusedTaskMeta.value?.mode || activeMode.value)
const creditQuoteText = computed(() => {
  if (estimatedCredits.value <= 0) return '提交前核算'
  if (billingUnit.value === 'image' && unitCredits.value > 0) {
    return `${unitCredits.value} 积分/张 · 最多 ${estimatedCredits.value} 积分`
  }
  return `最多 ${estimatedCredits.value} 积分`
})
const billingSettlementText = computed(() => {
  if (billingMode.value === 'package') return '套餐额度结算'
  if (billingMode.value === 'credit') return `积分结算 · ${creditQuoteText.value}`
  if (billingMode.value === 'mixed') {
    const perImage = billingUnit.value === 'image' && unitCredits.value > 0
      ? ` · 积分部分 ${unitCredits.value} 积分/张`
      : ''
    return `套餐额度 + 积分结算${perImage}`
  }
  return `套餐额度优先，额度不足时积分兜底 · ${creditQuoteText.value}`
})
const outputSummary = computed(() => activeMode.value === 'detail'
  ? `${segments.value.length} 段 + 1 长图`
  : `${count.value} ${props.kind === 'video' ? '条' : '张'}`)
const recentPreview = computed(() => recentTask.value?.results.find((item) => item.thumb_url || item.file_url) || null)
const recentPreviewUrl = computed(() => normalizeWebResourceUrl(recentPreview.value?.thumb_url || recentPreview.value?.file_url))
const recentPreviewIsLong = computed(() => {
  const result = recentPreview.value
  if (!result || result.result_type !== 'image') return false
  if (result.role === 'composite') return true
  return Boolean(result.width && result.height && result.height / result.width >= 2.4)
})
const recentTitle = computed(() => {
  const task = recentTask.value
  if (!task) return '上次完成的作品'
  return materialTypeSource.value.find((item) => item.code === task.materialType)?.name
    || skillSource.value.find((item) => item.code === task.skillCode)?.name
    || (task.kind === 'video' ? '上次完成的视频' : '上次完成的图片')
})
const recentStatusMeta = computed(() => {
  const status = recentTask.value?.status || 'queued'
  const phase = recentTask.value?.phase || ''
  if (phase === 'partial_failed') return { label: '部分完成', color: 'warning' as const, icon: 'i-lucide-triangle-alert' }
  if (phase === 'partial_cancelled') return { label: '部分完成并取消', color: 'warning' as const, icon: 'i-lucide-triangle-alert' }
  if (status === 'succeeded') return { label: '已交付', color: 'success' as const, icon: 'i-lucide-circle-check' }
  if (status === 'failed') return { label: '生成失败', color: 'error' as const, icon: 'i-lucide-circle-x' }
  if (status === 'cancelled') return { label: '已取消', color: 'neutral' as const, icon: 'i-lucide-ban' }
  return { label: '处理中', color: 'info' as const, icon: 'i-lucide-loader-circle' }
})
const recentDetailItems = computed(() => {
  const task = recentTask.value
  if (!task) return []
  const results = task.results || []
  const segmentCount = results.filter((item) => item.role === 'segment').length
  const compositeCount = results.filter((item) => item.role === 'composite').length
  const preview = recentPreview.value
  const dimensions = preview?.width && preview.height ? `${preview.width} × ${preview.height}` : '以原文件为准'
  const platformName = platformSource.value.find((item) => item.code === task.platform)?.name || task.platform || '通用平台'
  const industryName = industrySource.value.find((item) => item.code === task.industry)?.name || task.industry || '通用行业'
  const modelItem = modelSource.value.find((item) => item.code === task.modelCode)
  const modelName = modelItem ? modelOptionLabel(modelItem) : task.modelCode || '自动匹配模型'
  const languageNames = task.languageCodes
    .map((code) => languageSource.value.find((item) => item.code === code)?.zh || code)
    .filter(Boolean)
    .join(' / ') || '默认语言'

  return [
    {
      label: '交付结果',
      value: results.length ? `${results.length} 个作品` : '等待产出',
      note: segmentCount ? `${segmentCount} 张分段 · ${compositeCount || 1} 张长图` : task.kind === 'video' ? '视频文件' : '图片文件',
      icon: 'i-lucide-images',
    },
    {
      label: '输出规格',
      value: task.ratio || '自定义',
      note: dimensions,
      icon: 'i-lucide-scan',
    },
    {
      label: '投放方向',
      value: platformName,
      note: industryName,
      icon: 'i-lucide-store',
    },
    {
      label: '生成模型',
      value: modelName,
      note: languageNames,
      icon: 'i-lucide-cpu',
    },
  ]
})
const downloadableResults = computed(() => results.value.filter((item) => Boolean(normalizeWebResourceUrl(item.file_url))))
const selectedResults = computed(() => {
  const selected = new Set(selectedResultIds.value)
  return downloadableResults.value.filter((item) => selected.has(item.id))
})
const allResultsSelection = computed<boolean | 'indeterminate'>(() => {
  if (!downloadableResults.value.length || !selectedResults.value.length) return false
  return selectedResults.value.length === downloadableResults.value.length ? true : 'indeterminate'
})
const exportButtonLabel = computed(() => {
  const selected = selectedResults.value.length
  if (!selected) return '请选择结果'
  return selected === 1 ? '下载选中' : `下载选中(${selected})`
})
const phaseLabel = computed(() => ({
  idle: '准备就绪',
  validating: '校验配置',
  queued: '等待执行',
  submitting: '提交模型',
  processing: '模型生成中',
  persisting: '保存结果',
  completed: '生成完成',
  partial_failed: '部分完成',
  partial_cancelled: '部分完成并取消',
  billing_manual_review: '计费待核对',
  failed: '生成失败',
  cancelled: '已取消',
}[taskPhase.value] || taskPhase.value || '准备就绪'))
const partialTerminal = computed(() => ['partial_failed', 'partial_cancelled'].includes(taskPhase.value))
const billingManualReview = computed(() => taskPhase.value === 'billing_manual_review')
const phaseColor = computed(() => taskPhase.value === 'failed' ? 'error' : taskPhase.value === 'completed' ? 'success' : taskPhase.value === 'cancelled' || partialTerminal.value || billingManualReview.value ? 'warning' : 'primary')

function terminalResults(task: GenerationTaskDetail, resultRatio = ratio.value): ResultItem[] {
  return (task.results || []).map((item) => ({ ...item, ratio: resultRatio }))
}

function preservedResultCount(items: ResultItem[]): number {
  return items.filter((item) => item.status !== 'failed' && Boolean(normalizeWebResourceUrl(item.file_url))).length
}

function partialSettlementMessage(items: ResultItem[], expected: number): string {
  const kept = preservedResultCount(items)
  return `已保留 ${kept}/${Math.max(kept, expected)} 张，按实际成功张数结算`
}

function applyTerminalTask(task: GenerationTaskDetail, expected: number, resultRatio = ratio.value): void {
  const taskResults = terminalResults(task, resultRatio)
  results.value = taskResults
  selectedResultIds.value = taskResults.filter((item) => Boolean(item.file_url)).map((item) => item.id)
  generating.value = false
  activeTaskId.value = 0
  const partial = task.phase === 'partial_failed' || task.phase === 'partial_cancelled'
  const manualReview = task.phase === 'billing_manual_review'
  taskPhase.value = partial || manualReview ? task.phase : task.status
  if (manualReview) {
    const reviewMessage = task.summary || '图片已保留，计费异常已转人工核对，不会自动退款或重复扣费。'
    taskError.value = reviewMessage
    taskMessage.value = reviewMessage
    toast.add({
      title: '计费待核对',
      description: reviewMessage,
      icon: 'i-lucide-triangle-alert',
      color: 'warning',
    })
  } else if (partial) {
    const settlement = partialSettlementMessage(taskResults, expected)
    taskError.value = settlement
    taskMessage.value = settlement
    toast.add({
      title: task.phase === 'partial_cancelled' ? '任务部分完成并取消' : '任务部分完成',
      description: settlement,
      icon: 'i-lucide-triangle-alert',
      color: 'warning',
    })
  } else {
    taskError.value = task.fail_reason || task.summary || (task.status === 'cancelled' ? '任务已取消' : '任务未成功')
    taskMessage.value = task.status === 'cancelled' ? '任务已取消，结算结果以实际成功产出为准' : taskError.value
    toast.add({
      title: task.status === 'cancelled' ? '任务已取消' : '生成失败',
      description: taskMessage.value,
      icon: 'i-lucide-circle-alert',
      color: task.status === 'cancelled' ? 'warning' : 'error',
    })
  }
  void loadRecentWork()
}

const taskTimers = new Map<number, ReturnType<typeof setTimeout>>()

function stopTaskTracking(taskId: number): void {
  const pending = taskTimers.get(taskId)
  if (pending) clearTimeout(pending)
  taskTimers.delete(taskId)
  trackedTaskMeta.delete(taskId)
  activeTaskIds.value = activeTaskIds.value.filter((id) => id !== taskId)
}

function scheduleTaskPoll(taskId: number, poll: () => Promise<void>, delay: number): void {
  const previous = taskTimers.get(taskId)
  if (previous) clearTimeout(previous)
  taskTimers.set(taskId, setTimeout(() => void poll(), delay))
}

function taskButtonLabel(taskId: number): string {
  return trackedTaskMeta.get(taskId)?.taskNo || `任务 #${taskId}`
}

function openImagePreview(result: GenerationTaskResult | null | undefined, title: string, meta = '') {
  if (!result || result.result_type !== 'image') return
  const url = normalizeWebResourceUrl(result.file_url || result.thumb_url)
  if (!url) return
  imagePreviewUrl.value = url
  imagePreviewTitle.value = title
  const dimensions = result.width && result.height ? `${result.width} × ${result.height}` : ''
  imagePreviewMeta.value = [dimensions, meta].filter(Boolean).join(' · ')
  imagePreviewOpen.value = true
}

function openRecentImagePreview() {
  openImagePreview(
    recentPreview.value,
    recentTitle.value,
    recentTask.value?.summary || '上下滚动查看完整图片',
  )
}

function openResultImagePreview(result: ResultItem, index: number) {
  const label = result.role === 'composite'
    ? '最终详情长图'
    : result.role === 'segment'
      ? result.segment_name || `详情分段 ${result.segment_index || index + 1}`
      : `生成图片 ${index + 1}`
  openImagePreview(result, label, result.ratio ? `${result.ratio} · 上下滚动查看完整图片` : '上下滚动查看完整图片')
}

function applyIndustrySegments(code: string | undefined) {
  if (activeMode.value !== 'detail') return
  const item = industrySource.value.find((row) => row.code === code)
  const available = new Set(detailSegmentSource.value.map((segment) => segment.code))
  const requested = item?.detail_modules?.length
    ? item.detail_modules
    : detailSegmentSource.value.filter((segment) => segment.enabled).map((segment) => segment.code)
  segments.value = Array.from(new Set(requested.filter((value) => available.has(value)))).slice(0, DETAIL_SEGMENT_MAX)
}

function applyRequestedInitialMaterialType() {
  const requested = props.initialMaterialType && props.materialTypeCodes.includes(props.initialMaterialType)
    ? props.initialMaterialType
    : props.materialTypeCodes[0]
  if (requested && materialTypeItems.value.some((item) => item.code === requested)) {
    materialType.value = requested
  }
}

async function loadStudioConfig() {
  try {
    const config = await loadPublicContent()
    industrySource.value = mergeIndustryOptions(config.industries || [], config.pc_categories || [])
    if (config.platforms?.length) platformSource.value = config.platforms
    if (config.languages?.length) languageSource.value = config.languages
    if (config.material_types?.length) materialTypeSource.value = config.material_types
    if (config.specs?.length) specSource.value = config.specs
    if (config.detail_segments?.length) detailSegmentSource.value = config.detail_segments
    if (config.selling_points?.length) sellingPointSource.value = config.selling_points
    if (config.negative_presets?.length) negativePresetSource.value = config.negative_presets
    if (config.skills?.length) skillSource.value = config.skills
    if (config.models?.length) modelSource.value = config.models
    if (config.scene_assignments?.length) sceneSource.value = config.scene_assignments
    studioConfigStatus.value = 'ready'

    applyRequestedInitialMaterialType()
    if (!industrySource.value.some((item) => item.code === industry.value)) industry.value = industrySource.value[0]?.code
    if (!platformSource.value.some((item) => item.code === platform.value)) platform.value = platformSource.value[0]?.code || ''
    const validLanguages = language.value.filter((code) => languageSource.value.some((item) => item.code === code))
    language.value = validLanguages.length ? validLanguages : [languageSource.value.find((item) => item.default)?.code || languageSource.value[0]?.code].filter(Boolean) as string[]
    if (!materialTypeItems.value.some((item) => item.code === materialType.value)) materialType.value = materialTypeItems.value[0]?.code || ''
    const selectedMaterial = materialTypeItems.value.find((item) => item.code === materialType.value)
    const availableRatios = ratioItems.value.map((item) => item.value)
    if (!availableRatios.includes(ratio.value)) {
      ratio.value = selectedMaterial?.defaultRatio && availableRatios.includes(selectedMaterial.defaultRatio)
        ? selectedMaterial.defaultRatio
        : availableRatios[0] || '1:1'
    }
    alignModelSelection()
    alignVideoPricingSelection()
    applyIndustrySegments(industry.value)
  } catch (error) {
    studioConfigStatus.value = 'failed'
    console.warn('[ecom_design] 创作配置加载失败，继续使用内置默认值。', error)
  }
}

async function loadShowcasePreset() {
  const queryValue = Array.isArray(route.query.case) ? route.query.case[0] : route.query.case
  const caseCode = String(queryValue || '').trim()
  if (!caseCode) return
  try {
    const item = await loadShowcaseCase(caseCode)
    const casePrompt = item.prompt?.trim() || ''
    if (casePrompt) prompt.value = casePrompt
    if (item.platform && platformSource.value.some((row) => row.code === item.platform)) {
      platform.value = item.platform
    }
    const caseIndustry = item.industry || item.category
    if (caseIndustry && industrySource.value.some((row) => row.code === caseIndustry)) {
      industry.value = caseIndustry
      applyIndustrySegments(industry.value)
    }
    toast.add(casePrompt
      ? { title: `已载入「${item.title}」提示词`, description: '可继续修改商品信息与画面要求', icon: 'i-lucide-wand-sparkles', color: 'success' }
      : { title: `「${item.title}」暂未配置提示词`, description: '已载入案例的平台与行业信息', icon: 'i-lucide-circle-alert', color: 'warning' })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '案例提示词载入失败', icon: 'i-lucide-circle-alert', color: 'warning' })
  }
}

async function loadRecentWork() {
  const sessionToken = String(auth.token || '').trim()
  if (!sessionToken) {
    recentTask.value = null
    recentLoading.value = false
    return
  }
  recentLoading.value = true
  try {
    const history = await loadGenerationHistory('all', 1, 1, sessionToken)
    if (sessionToken === String(auth.token || '').trim()) {
      recentTask.value = history.tasks[0] || null
    }
  } catch (error) {
    recentTask.value = null
    console.warn('[ecom_design] 最近工作加载失败。', error)
  } finally {
    if (sessionToken === String(auth.token || '').trim()) recentLoading.value = false
  }
}

async function initializeStudio() {
  await loadStudioConfig()
  await loadShowcasePreset()
  await loadRecentWork()
}

onMounted(() => void initializeStudio())

// ── 动效 ──────────────────────────────────────────────────────────────────
// 左右两栏内部是 overflow 滚动容器，动效一律时间驱动（禁用 v-reveal/ScrollTrigger）
const rootRef = ref<HTMLElement | null>(null)
const leftPanelRef = ref<HTMLElement | null>(null)
const toolbarRef = ref<HTMLElement | null>(null)
const canvasRef = ref<HTMLElement | null>(null)
const canvasBodyRef = ref<HTMLElement | null>(null)
const resultsGridRef = ref<HTMLElement | null>(null)
const emptyIconRef = ref<HTMLElement | null>(null)

const isCompact = () => window.matchMedia('(max-width: 1023px)').matches

let ctx: gsap.Context | undefined
let mm: gsap.MatchMedia | undefined
let emptyFloat: gsap.core.Tween | undefined

onMounted(() => {
  ctx = gsap.context(() => {
    // 工作台入场编排：仅桌面执行（max-lg 已由全局页面过渡覆盖）。
    // matchMedia 在视口跨断点时会重跑 handler——入场只该播一次
    let entrancePlayed = false
    mm = gsap.matchMedia()
    mm.add('(min-width: 1024px) and (prefers-reduced-motion: no-preference)', () => {
      if (entrancePlayed) return
      entrancePlayed = true
      const left = leftPanelRef.value
      const toolbar = toolbarRef.value
      const body = canvasBodyRef.value
      if (!left || !toolbar || !body) return
      gsap
        .timeline()
        .from(left, { x: -24, autoAlpha: 0, duration: 0.55, clearProps: 'transform' })
        .from(
          Array.from(toolbar.children),
          // 时间线后段的 from 需 immediateRender 先落到隐藏态，避免轮到前闪现
          {
            y: 16,
            autoAlpha: 0,
            duration: 0.5,
            stagger: 0.06,
            immediateRender: true,
            clearProps: 'transform',
          },
          '-=0.35',
        )
        .from(
          body,
          { y: 16, duration: 0.5, immediateRender: true, clearProps: 'transform' },
          '-=0.35',
        )
    })

    // 空状态图标极轻微浮动（仅初始空状态存在时；开始生成后销毁）
    if (!prefersReducedMotion() && emptyIconRef.value) {
      emptyFloat = gsap.fromTo(
        emptyIconRef.value,
        { y: -4 },
        { y: 4, duration: 1.5, ease: 'sine.inOut', yoyo: true, repeat: -1 },
      )
    }
  }, rootRef.value ?? undefined)
})

function ensureResultVisibility() {
  const body = canvasBodyRef.value
  const grid = resultsGridRef.value
  if (!body || !grid) return
  const cards = Array.from(grid.children) as HTMLElement[]
  const targets = [body, grid, ...cards]
  gsap.killTweensOf(targets)
  for (const target of targets) {
    target.style.removeProperty('opacity')
    target.style.removeProperty('visibility')
    target.style.removeProperty('transform')
  }
}

// 后台完成、同数量任务切换和浏览器节流都必须立即显示作品。监听结果
// 身份而不是 length，且不再给异步产出的节点设置任何入场透明度或变换。
watch(
  () => results.value.map((item) => `${item.id}:${item.file_url}`).join('|'),
  async (signature) => {
    if (!signature) return
    await nextTick()
    const grid = resultsGridRef.value
    if (!grid) return
    ensureResultVisibility()
    if (isCompact()) scrollTo(grid, 12)
  },
  { flush: 'post' },
)

// 比例切换：已有结果时 Flip 重排（watch 默认 pre-flush，此刻 DOM 仍是旧布局，先取状态）
watch(ratio, () => {
  const grid = resultsGridRef.value
  if (!grid || !results.value.length || prefersReducedMotion()) return
  const state = Flip.getState(Array.from(grid.children))
  nextTick(() => {
    ctx?.add(() => {
      Flip.from(state, { duration: 0.45, ease: 'power2.inOut', stagger: 0.02 })
    })
  })
})

function alignRatioSelection() {
  const available = ratioItems.value.map((item) => item.value)
  if (available.includes(ratio.value)) return
  const preferred = materialTypeItems.value.find((row) => row.code === materialType.value)?.defaultRatio || ''
  ratio.value = preferred && available.includes(preferred) ? preferred : available[0] || ''
}

watch(availableRatioSpecs, alignRatioSelection, { immediate: true })

watch(industry, (code) => applyIndustrySegments(code))

watch(() => auth.token, () => void loadRecentWork())
watch(() => props.initialMaterialType, applyRequestedInitialMaterialType)

function alignVideoPricingSelection() {
  const qualities = videoQualityItems.value.map((item) => item.value)
  const defaults = currentModel.value?.capability_profile?.output?.defaults || {}
  if (!qualities.includes(videoQuality.value)) {
    const preferred = String(defaults.quality || defaults.resolution || '')
    videoQuality.value = qualities.includes(preferred) ? preferred : qualities[0] || ''
  }
  const durations = videoDurationItems.value.map((item) => item.value)
  if (!durations.includes(videoDuration.value)) {
    const preferred = String(defaults.duration || '')
    videoDuration.value = durations.includes(preferred) ? preferred : durations[0] || ''
  }
}

watch([currentScene, currentModel, effectiveVideoCreditRules], alignVideoPricingSelection, { immediate: true })
watch(videoQuality, alignVideoPricingSelection)

function alignModelSelection() {
  const codes = modelItems.value.map((item) => item.value)
  if (codes.includes(model.value)) return
  const defaultCode = scenePrimaryModel.value?.code || ''
  model.value = codes.includes(defaultCode) ? defaultCode : codes[0] || ''
}

watch([currentScene, modelItems], alignModelSelection, { immediate: true })
watch(maxCount, (maximum) => {
  if (count.value > maximum) count.value = maximum
}, { immediate: true })

function sourceImageMatchesCapability(image: StudioSourceImage) {
  if (!supportsSourceImages.value || image.bytes <= 0 || image.bytes > maxSourceImageBytes.value) return false
  const mimeAccepted = acceptedSourceImageTypes.value.size > 0
    && (image.mimeType === '' || acceptedSourceImageTypes.value.has(image.mimeType.toLowerCase()))
  const extensionAccepted = acceptedSourceImageExtensions.value.length > 0
    && acceptedSourceImageExtensions.value.includes(image.extension.toLowerCase())
  return mimeAccepted && extensionAccepted
}

watch(sourceImageCapabilityKey, () => {
  const limit = maxSourceImages.value
  if (limit <= 0) {
    if (sourceImages.value.length) {
      toast.add({
        title: '新模型不支持参考图',
        description: '已清空待提交的参考图，本次任务不会携图生成。',
        icon: 'i-lucide-images',
        color: 'warning',
      })
    }
    sourceImages.value = []
    return
  }
  const compatible = sourceImages.value.filter(sourceImageMatchesCapability).slice(0, limit)
  const removed = sourceImages.value.length - compatible.length
  if (removed > 0) {
    sourceImages.value = compatible
    toast.add({
      title: compatible.length ? `已按新模型保留 ${compatible.length} 张参考图` : '已清理不符合新模型能力的参考图',
      description: `${removed} 张因数量、格式或大小不符合当前模型能力，已移出本次任务。`,
      icon: 'i-lucide-images',
      color: 'warning',
    })
  }
})

function sourceVideoMatchesCapability(video: StudioSourceVideo) {
  if (!supportsSourceVideos.value || video.bytes <= 0 || video.bytes > maxSourceVideoBytes.value) return false
  if (video.durationSeconds <= 0
    || (maxSourceVideoDuration.value > 0 && video.durationSeconds > maxSourceVideoDuration.value)) return false
  const mimeAccepted = acceptedSourceVideoTypes.value.size > 0
    && (video.mimeType === '' || acceptedSourceVideoTypes.value.has(video.mimeType.toLowerCase()))
  const extensionAccepted = acceptedSourceVideoExtensions.value.length > 0
    && acceptedSourceVideoExtensions.value.includes(video.extension.toLowerCase())
  return mimeAccepted && extensionAccepted
}

watch(sourceVideoCapabilityKey, () => {
  const limit = maxSourceVideos.value
  if (!supportsSourceVideos.value || limit <= 0) {
    if (sourceVideos.value.length) {
      toast.add({
        title: '已清空参考视频',
        description: '当前模式或模型不再支持已选视频，本次任务不会携带这些素材。',
        icon: 'i-lucide-video-off',
        color: 'warning',
      })
    }
    sourceVideos.value = []
    return
  }
  const compatible = sourceVideos.value.filter(sourceVideoMatchesCapability).slice(0, limit)
  const removed = sourceVideos.value.length - compatible.length
  if (removed > 0) {
    sourceVideos.value = compatible
    toast.add({
      title: compatible.length ? `已按当前模型保留 ${compatible.length} 个参考视频` : '已清理不兼容的参考视频',
      description: `${removed} 个视频因数量、格式、大小或时长不符合当前模型能力，已移出本次任务。`,
      icon: 'i-lucide-video',
      color: 'warning',
    })
  }
})

watch(materialType, () => {
  const available = ratioItems.value.map((item) => item.value)
  const preferred = materialTypeItems.value.find((item) => item.code === materialType.value)?.defaultRatio || ''
  ratio.value = preferred && available.includes(preferred) ? preferred : available[0] || ''
  applyIndustrySegments(industry.value)
})

function toggle(list: string[], code: string) {
  const i = list.indexOf(code)
  if (i === -1) list.push(code)
  else list.splice(i, 1)
}

function toggleDetailSegment(code: string) {
  const index = segments.value.indexOf(code)
  if (index >= 0) {
    segments.value.splice(index, 1)
    return
  }
  if (segments.value.length >= DETAIL_SEGMENT_MAX) {
    toast.add({
      title: `详情长图最多选择 ${DETAIL_SEGMENT_MAX} 个段落`,
      description: '可先取消一个已选段落，再添加新的段落。',
      icon: 'i-lucide-layers',
      color: 'warning',
    })
    return
  }
  segments.value.push(code)
}

function onMaterialTypeKeydown(e: KeyboardEvent) {
  const keys = ['ArrowRight', 'ArrowDown', 'ArrowLeft', 'ArrowUp']
  if (!keys.includes(e.key)) return
  e.preventDefault()
  const group = (e.currentTarget as HTMLElement).closest('[role="radiogroup"]')
  if (!group) return
  const buttons = Array.from(group.querySelectorAll<HTMLButtonElement>('[role="radio"]'))
  const codes = materialTypeItems.value.map((m) => m.code)
  const idx = codes.indexOf(materialType.value)
  const dir = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? 1 : -1
  const next = (idx + dir + codes.length) % codes.length
  materialType.value = codes[next] as MaterialTypeCode
  buttons[next]?.focus()
}

function setAllResultsSelected(value: boolean | 'indeterminate') {
  selectedResultIds.value = value === false ? [] : downloadableResults.value.map((item) => item.id)
}

function setResultSelected(id: number, value: boolean | 'indeterminate') {
  const selected = new Set(selectedResultIds.value)
  if (value === true) selected.add(id)
  else selected.delete(id)
  selectedResultIds.value = [...selected]
}

function resultFilename(result: ResultItem): string {
  try {
    const filename = new URL(normalizeWebResourceUrl(result.file_url)).pathname.split('/').pop() || ''
    return decodeURIComponent(filename)
  } catch {
    return ''
  }
}

function triggerFileDownload(url: string, filename = ''): boolean {
  const safeUrl = normalizeWebResourceUrl(url)
  if (!safeUrl) return false
  const anchor = document.createElement('a')
  anchor.href = safeUrl
  anchor.download = filename
  anchor.rel = 'noopener noreferrer'
  anchor.style.display = 'none'
  document.body.appendChild(anchor)
  anchor.click()
  anchor.remove()
  return true
}

async function downloadResult(result: ResultItem) {
  if (!result.file_url || downloadingResultId.value !== null) return
  downloadingResultId.value = result.id
  await nextTick()
  try {
    if (!triggerFileDownload(result.file_url, resultFilename(result))) {
      toast.add({ title: '作品地址无效，已阻止下载', icon: 'i-lucide-shield-alert', color: 'warning' })
      return
    }
    toast.add({ title: '已开始下载', icon: 'i-lucide-download', color: 'success' })
  } finally {
    downloadingResultId.value = null
  }
}

async function exportSelected() {
  if (exportingResults.value) return
  const selected = selectedResults.value
  if (!selected.length) {
    toast.add({ title: '请先选择需要下载的结果', icon: 'i-lucide-info', color: 'neutral' })
    return
  }
  exportingResults.value = true
  try {
    if (selected.length === 1) {
      await downloadResult(selected[0])
      return
    }
    if (selected.some((result) => !triggerFileDownload(result.file_url, resultFilename(result)))) {
      throw new Error('部分作品地址无效，已阻止下载')
    }
    toast.add({
      title: `已开始下载 ${selected.length} 个作品`,
      description: '如浏览器询问，请允许本站下载多个文件',
      icon: 'i-lucide-download',
      color: 'success',
    })
  } catch (error) {
    toast.add({
      title: error instanceof Error ? error.message : '批量下载失败',
      icon: 'i-lucide-circle-alert',
      color: 'error',
    })
  } finally {
    exportingResults.value = false
  }
}

function appendNegative(word: string) {
  const parts = negative.value ? negative.value.split(/[，,、\s]+/).filter(Boolean) : []
  if (!parts.includes(word)) parts.push(word)
  negative.value = parts.join('、')
}

function chooseSourceImages() {
  if (!auth.token) {
    auth.openLogin()
    toast.add({ title: '登录后即可上传参考图', icon: 'i-lucide-log-in', color: 'warning' })
    return
  }
  if (!sourceImageSlots.value || uploadingSourceImages.value) return
  sourceImageInput.value?.click()
}

function removeSourceImage(index: number) {
  if (uploadingSourceImages.value) return
  sourceImages.value = sourceImages.value.filter((_, imageIndex) => imageIndex !== index)
}

async function uploadSourceImageFiles(files: File[]) {
  if (!files.length || uploadingSourceImages.value) return
  if (!auth.token) {
    auth.openLogin()
    toast.add({ title: '登录后即可上传参考图', icon: 'i-lucide-log-in', color: 'warning' })
    return
  }
  const room = sourceImageSlots.value
  if (!room) {
    toast.add({ title: `当前模型每个任务最多使用 ${maxSourceImages.value} 张参考图`, icon: 'i-lucide-images', color: 'warning' })
    return
  }
  const valid = files.filter((file) => {
    const extension = `.${file.name.split('.').pop()?.toLowerCase() || ''}`
    const accepted = acceptedSourceImageTypes.value.size > 0
      && (file.type === '' || acceptedSourceImageTypes.value.has(file.type.toLowerCase()))
      && acceptedSourceImageExtensions.value.length > 0
      && acceptedSourceImageExtensions.value.includes(extension)
    if (!accepted) {
      toast.add({ title: `${file.name} 格式不支持`, description: `当前模型仅支持 ${sourceImageFormats.value || '已声明格式'}。`, color: 'warning' })
      return false
    }
    if (file.size > maxSourceImageBytes.value) {
      toast.add({ title: `${file.name} 超过 ${sourceImageMaxMb.value}MB`, description: '请压缩后重新上传。', color: 'warning' })
      return false
    }
    return true
  })
  const selected = valid.slice(0, room)
  if (valid.length > room) {
    toast.add({ title: `本次仅上传前 ${room} 张`, description: `当前模型每个任务最多使用 ${maxSourceImages.value} 张参考图。`, color: 'warning' })
  }
  if (!selected.length) return

  uploadingSourceImages.value = true
  let failed = 0
  let firstError = ''
  const uploadedImages: StudioSourceImage[] = []
  try {
    // 上传接口按当前租户与账号校验归属；逐张上传避免并发绕过用户上传预算。
    for (const file of selected) {
      try {
        const uploaded = await uploadAnalysisImage(file, auth.token)
        uploadedImages.push({
          storagePath: uploaded.storagePath,
          previewUrl: uploaded.previewUrl || uploaded.storagePath,
          bytes: file.size,
          mimeType: file.type.toLowerCase(),
          extension: `.${file.name.split('.').pop()?.toLowerCase() || ''}`,
        })
      } catch (error) {
        failed += 1
        if (!firstError) firstError = error instanceof Error ? error.message : '请稍后重试。'
      }
    }
    if (uploadedImages.length) {
      const compatibleUploads = uploadedImages.filter(sourceImageMatchesCapability)
      sourceImages.value = [...sourceImages.value, ...compatibleUploads]
        .filter(sourceImageMatchesCapability)
        .slice(0, maxSourceImages.value)
      if (compatibleUploads.length) {
        toast.add({ title: `已上传 ${compatibleUploads.length} 张参考图`, description: '生成时会作为真实图片输入提交。', icon: 'i-lucide-image-check', color: 'success' })
      }
      if (compatibleUploads.length !== uploadedImages.length) {
        toast.add({ title: '模型能力已变化', description: '上传期间切换了模型，不符合新模型能力的图片未加入任务。', color: 'warning' })
      }
    }
    if (failed) {
      toast.add({ title: `${failed} 张图片上传失败`, description: firstError, icon: 'i-lucide-circle-alert', color: 'error' })
    }
  } finally {
    uploadingSourceImages.value = false
  }
}

async function onSourceImageChange(event: Event) {
  const input = event.target as HTMLInputElement
  await uploadSourceImageFiles(Array.from(input.files || []))
  input.value = ''
}

async function onSourceImageDrop(event: DragEvent) {
  event.preventDefault()
  await uploadSourceImageFiles(Array.from(event.dataTransfer?.files || []))
}

function chooseSourceVideos() {
  if (!auth.token) {
    auth.openLogin()
    toast.add({ title: '登录后即可上传参考视频', icon: 'i-lucide-log-in', color: 'warning' })
    return
  }
  if (!sourceVideoSlots.value || uploadingSourceVideos.value) return
  sourceVideoInput.value?.click()
}

function removeSourceVideo(index: number) {
  if (uploadingSourceVideos.value) return
  sourceVideos.value = sourceVideos.value.filter((_, videoIndex) => videoIndex !== index)
}

function readSourceVideoDuration(file: File): Promise<number> {
  const previewUrl = URL.createObjectURL(file)
  return new Promise((resolve, reject) => {
    const probe = document.createElement('video')
    const cleanup = () => {
      probe.onloadedmetadata = null
      probe.onerror = null
      probe.removeAttribute('src')
      probe.load()
      URL.revokeObjectURL(previewUrl)
    }
    probe.preload = 'metadata'
    probe.onloadedmetadata = () => {
      const duration = Number(probe.duration)
      cleanup()
      if (!Number.isFinite(duration) || duration <= 0) {
        reject(new Error('无法读取视频时长'))
        return
      }
      resolve(duration)
    }
    probe.onerror = () => {
      cleanup()
      reject(new Error('无法解析视频文件'))
    }
    probe.src = previewUrl
  })
}

function sourceVideoExtension(file: File) {
  return `.${file.name.split('.').pop()?.toLowerCase() || ''}`
}

function formatSourceVideoDuration(seconds: number) {
  const rounded = Math.max(0, Math.round(seconds))
  const minutes = Math.floor(rounded / 60)
  const remainder = String(rounded % 60).padStart(2, '0')
  return minutes > 0 ? `${minutes}:${remainder}` : `${rounded} 秒`
}

function sourceVideoFileFormatAccepted(file: File) {
  const mimeType = file.type.toLowerCase()
  return acceptedSourceVideoTypes.value.size > 0
    && (mimeType === '' || acceptedSourceVideoTypes.value.has(mimeType))
    && acceptedSourceVideoExtensions.value.length > 0
    && acceptedSourceVideoExtensions.value.includes(sourceVideoExtension(file))
}

async function uploadSourceVideoFiles(files: File[]) {
  if (!files.length || uploadingSourceVideos.value) return
  if (!auth.token) {
    auth.openLogin()
    toast.add({ title: '登录后即可上传参考视频', icon: 'i-lucide-log-in', color: 'warning' })
    return
  }
  const room = sourceVideoSlots.value
  if (!supportsSourceVideos.value || !room) {
    toast.add({ title: '当前模式或模型暂不接收更多参考视频', icon: 'i-lucide-video-off', color: 'warning' })
    return
  }

  uploadingSourceVideos.value = true
  let failed = 0
  let firstError = ''
  let compatibleCount = 0
  const uploadedVideos: StudioSourceVideo[] = []
  try {
    for (const file of files) {
      if (!supportsSourceVideos.value) break
      if (compatibleCount >= room) break
      if (!sourceVideoFileFormatAccepted(file)) {
        toast.add({ title: `${file.name} 格式不支持`, description: `当前模型支持 ${sourceVideoFormats.value || '已声明格式'}。`, color: 'warning' })
        continue
      }
      if (file.size <= 0 || file.size > maxSourceVideoBytes.value) {
        toast.add({ title: `${file.name} 大小不符合当前模型能力`, description: `单个不超过 ${sourceVideoMaxMb.value}MB。`, color: 'warning' })
        continue
      }
      let durationSeconds = 0
      try {
        durationSeconds = await readSourceVideoDuration(file)
      } catch (error) {
        toast.add({ title: `${file.name} 无法读取`, description: error instanceof Error ? error.message : '请检查视频文件。', color: 'warning' })
        continue
      }
      if (maxSourceVideoDuration.value > 0 && durationSeconds > maxSourceVideoDuration.value) {
        toast.add({ title: `${file.name} 时长不符合当前模型能力`, description: `单个时长不超过 ${maxSourceVideoDuration.value} 秒。`, color: 'warning' })
        continue
      }
      try {
        const uploaded = await uploadSourceVideo(file, auth.token)
        const video: StudioSourceVideo = {
          storagePath: uploaded.storagePath,
          previewUrl: uploaded.previewUrl || uploaded.storagePath,
          fileName: uploaded.fileName || file.name,
          bytes: file.size,
          mimeType: file.type.toLowerCase(),
          extension: sourceVideoExtension(file),
          durationSeconds,
        }
        uploadedVideos.push(video)
        if (sourceVideoMatchesCapability(video)) compatibleCount += 1
      } catch (error) {
        failed += 1
        if (!firstError) firstError = error instanceof Error ? error.message : '请稍后重试。'
      }
    }
    if (files.length > room) {
      toast.add({ title: '已按当前模型能力控制上传数量', description: `本次还可添加 ${room} 个参考视频。`, color: 'warning' })
    }
    if (uploadedVideos.length) {
      const compatibleUploads = uploadedVideos.filter(sourceVideoMatchesCapability)
      sourceVideos.value = [...sourceVideos.value, ...compatibleUploads]
        .filter(sourceVideoMatchesCapability)
        .slice(0, maxSourceVideos.value)
      if (compatibleUploads.length) {
        toast.add({ title: `已上传 ${compatibleUploads.length} 个参考视频`, description: '生成时会作为真实视频输入提交。', icon: 'i-lucide-badge-check', color: 'success' })
      }
      if (compatibleUploads.length !== uploadedVideos.length) {
        toast.add({ title: '模型或模式能力已变化', description: '上传期间不再兼容的视频未加入本次任务。', color: 'warning' })
      }
    }
    if (failed) {
      toast.add({ title: `${failed} 个参考视频上传失败`, description: firstError, icon: 'i-lucide-circle-alert', color: 'error' })
    }
  } finally {
    uploadingSourceVideos.value = false
  }
}

async function onSourceVideoChange(event: Event) {
  const input = event.target as HTMLInputElement
  await uploadSourceVideoFiles(Array.from(input.files || []))
  input.value = ''
}

async function onSourceVideoDrop(event: DragEvent) {
  event.preventDefault()
  await uploadSourceVideoFiles(Array.from(event.dataTransfer?.files || []))
}

async function generate() {
  if (submitting.value) return
  if (!auth.token) {
    auth.openLogin()
    toast.add({
      title: '请先登录后再生成',
      description: '登录成功后即可提交真实生成任务',
      icon: 'i-lucide-log-in',
      color: 'warning',
    })
    return
  }
  if (activeMode.value === 'detail' && segments.value.length < 2) {
    toast.add({
      title: '详情长图至少选择 2 个详情段落',
      description: '系统会逐段生成多张图片，再按顺序纵向拼接成长图',
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }
  if (activeMode.value === 'detail' && segments.value.length > DETAIL_SEGMENT_MAX) {
    toast.add({
      title: `详情长图最多选择 ${DETAIL_SEGMENT_MAX} 个段落`,
      description: '请减少详情段落后再提交。',
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }
  if (activeMode.value !== 'detail' && (!Number.isInteger(count.value) || count.value < 1 || count.value > maxCount.value)) {
    toast.add({
      title: `当前场景每次支持生成 1-${maxCount.value} ${props.kind === 'video' ? '条' : '张'}`,
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }
  if (!productName.value.trim() && !prompt.value.trim()) {
    toast.add({
      title: '请先填写商品名称或提示词',
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }
  if (!currentScene.value || !currentSkillCode.value) {
    toast.add({ title: '当前生成类型尚未配置可用场景', icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  if (!currentModel.value || !modelItems.value.some((item) => item.value === model.value)) {
    toast.add({
      title: `请选择可用${props.kind === 'video' ? '视频' : '图片'}模型`,
      description: '请联系管理员检查客户可选模型与接口配置。',
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }
  if (activeMode.value === 'video' && (!videoQuality.value || !videoDuration.value)) {
    toast.add({ title: '当前视频场景尚未配置可用的清晰度与时长售价', icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  if (isViralVideoMode.value && !sourceVideos.value.length) {
    toast.add({
      title: '请先上传爆款参考视频',
      description: supportsSourceVideos.value
        ? '系统会按参考视频的镜头结构与节奏进行复刻。'
        : '请先选择支持参考视频输入的模型。',
      icon: 'i-lucide-file-video',
      color: 'warning',
    })
    return
  }
  if (uploadingSourceImages.value || uploadingSourceVideos.value) {
    toast.add({ title: '参考素材仍在上传，请稍候', icon: 'i-lucide-loader-circle', color: 'warning' })
    return
  }
  submitting.value = true
  const selectedSpec = availableRatioSpecs.value.find((item) => item.ratio === ratio.value)
  const payload: GenerationCreatePayload = {
    skill_code: currentSkillCode.value,
    scene_code: currentScene.value.code,
    model_code: model.value,
    material_type: materialType.value,
    platform_code: platform.value,
    industry_code: industry.value || '',
    language_codes: [...language.value],
    ratio: ratio.value,
    spec_code: selectedSpec?.code || '',
    duration: activeMode.value === 'video' ? Number(videoDuration.value) : undefined,
    resolution: activeMode.value === 'video' ? videoQuality.value : undefined,
    detail_segments: activeMode.value === 'detail' ? [...segments.value] : [],
    selling_points: [...selectedPoints.value],
    sku_colors: activeMode.value === 'sku' ? [...colors.value] : [],
    product_name: productName.value.trim(),
    product_desc: productDesc.value.trim(),
    prompt: prompt.value.trim(),
    negative_prompt: negative.value.trim(),
    source_images: supportsSourceImages.value ? sourceImages.value.map((image) => image.storagePath) : [],
    source_videos: supportsSourceVideos.value ? sourceVideos.value.map((video) => video.storagePath) : [],
    generate_count: effectiveGenerationCount.value,
  }
  const expectedCount = payload.generate_count
  const submittedRatio = payload.ratio
  const submittedMode = activeMode.value
  const submittedModelName = currentModel.value.name || '已匹配生成能力'
  const submittedSceneName = currentScene.value.name
  try {
    const preview = await previewGeneration(payload)
    const created = await createGenerationTask(payload, auth.token)
    const taskId = Number(created.task_id)
    if (!Number.isInteger(taskId) || taskId <= 0) throw new Error('生成任务提交成功，但服务端未返回有效任务编号')
    trackedTaskMeta.set(taskId, {
      taskNo: created.task_no || `任务 #${taskId}`,
      expectedCount,
      ratio: submittedRatio,
      mode: submittedMode,
    })
    emptyFloat?.kill()
    emptyFloat = undefined
    activeTaskId.value = taskId
    if (!activeTaskIds.value.includes(taskId)) activeTaskIds.value = [...activeTaskIds.value, taskId]
    activeTaskNo.value = created.task_no || `任务 #${taskId}`
    activeExternalTaskId.value = ''
    estimatedCredits.value = Number(created.estimated_credits ?? preview.estimated_credits ?? 0)
    billingUnit.value = created.billing_unit || preview.billing_unit || 'task'
    unitCredits.value = Number(created.unit_credits ?? preview.unit_credits ?? 0)
    billingMode.value = created.billing_mode || 'package'
    taskPhase.value = created.status || 'queued'
    taskMessage.value = created.message || `${submittedModelName} · ${preview.scene_name || submittedSceneName}`
    taskError.value = ''
    results.value = []
    selectedResultIds.value = []
    generating.value = true
    submitting.value = false
    // 移动端表单在上、画布在下：任务确认入队后再把视口带到画布区。
    if (isCompact() && canvasRef.value) scrollTo(canvasRef.value, 12)
    const poll = async () => {
      if (!activeTaskIds.value.includes(taskId)) return
      try {
        const task = await loadGenerationTask(taskId, auth.token)
        // 切换、取消或另一轮轮询可能已先结束该任务，不能再次覆盖当前画布。
        if (!activeTaskIds.value.includes(taskId)) return
        const focused = activeTaskId.value === taskId
        if (focused) {
          estimatedCredits.value = Number(task.estimated_credits ?? estimatedCredits.value)
          billingUnit.value = task.billing_unit || billingUnit.value
          unitCredits.value = Number(task.unit_credits ?? unitCredits.value)
          billingMode.value = task.billing_mode || billingMode.value
          activeExternalTaskId.value = task.external_task_id || activeExternalTaskId.value
          taskPhase.value = task.phase || task.status || 'processing'
          taskMessage.value = task.summary || phaseLabel.value
        }
        if (task.status === 'succeeded') {
          stopTaskTracking(taskId)
          if (focused) {
            results.value = (task.results || []).map((item) => ({ ...item, ratio: submittedRatio }))
            selectedResultIds.value = results.value.filter((item) => Boolean(item.file_url)).map((item) => item.id)
            generating.value = false
            activeTaskId.value = 0
            taskPhase.value = 'completed'
            taskMessage.value = task.summary || '结果已保存到云存储'
          }
          void loadRecentWork()
          toast.add({ title: focused ? '生成完成' : `后台任务 ${task.task_no} 已完成`, description: task.summary || '结果已保存', icon: 'i-lucide-circle-check', color: 'success' })
          return
        }
        if (task.status === 'failed' || task.status === 'cancelled') {
          stopTaskTracking(taskId)
          if (focused) {
            applyTerminalTask(task, expectedCount, submittedRatio)
          } else {
            toast.add({
              title: task.status === 'cancelled' ? `后台任务 ${task.task_no} 已取消` : `后台任务 ${task.task_no} 未完成`,
              description: task.summary || task.fail_reason || '可在作品库查看详情',
              icon: 'i-lucide-circle-alert',
              color: task.status === 'cancelled' ? 'warning' : 'error',
            })
            void loadRecentWork()
          }
          return
        }
        scheduleTaskPoll(taskId, poll, 3000)
      } catch {
        scheduleTaskPoll(taskId, poll, 5000)
      }
    }
    scheduleTaskPoll(taskId, poll, 1000)
  } catch (error) {
    submitting.value = false
    const message = error instanceof Error ? error.message : '生成任务提交失败'
    // 提交新任务失败时保留原任务焦点与结果，避免中断仍在运行的独立轮询。
    if (!activeTaskId.value && !activeTaskIds.value.length && !results.value.length) {
      generating.value = false
      taskPhase.value = 'failed'
      taskError.value = message
      taskMessage.value = message
    }
    toast.add({ title: message, icon: 'i-lucide-circle-alert', color: 'error' })
  }
}

async function cancelActiveTask() {
  if (!activeTaskId.value) return
  const taskId = activeTaskId.value
  const meta = trackedTaskMeta.get(taskId)
  try {
    await cancelGenerationTask(taskId, auth.token)
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '取消任务失败', color: 'error' })
    return
  }
  stopTaskTracking(taskId)
  try {
    const task = await loadGenerationTask(taskId, auth.token)
    applyTerminalTask(task, meta?.expectedCount || effectiveGenerationCount.value, meta?.ratio || ratio.value)
  } catch {
    // 取消已经成功时，详情短暂不可用不能反向误报为取消失败。
    activeTaskId.value = 0
    generating.value = false
    taskPhase.value = 'cancelled'
    taskMessage.value = '任务已取消，结算结果以实际成功产出为准'
    void loadRecentWork()
    toast.add({ title: '任务已取消', description: taskMessage.value, icon: 'i-lucide-circle-alert', color: 'warning' })
  }
}

async function focusActiveTask(taskId: number) {
  if (!activeTaskIds.value.includes(taskId) || !auth.token) return
  try {
    const task = await loadGenerationTask(taskId, auth.token)
    if (!activeTaskIds.value.includes(taskId)) return
    const meta = trackedTaskMeta.get(taskId)
    if (task.status === 'succeeded') {
      stopTaskTracking(taskId)
      results.value = terminalResults(task, meta?.ratio || ratio.value)
      selectedResultIds.value = results.value.filter((item) => Boolean(item.file_url)).map((item) => item.id)
      activeTaskId.value = 0
      generating.value = false
      taskPhase.value = 'completed'
      taskMessage.value = task.summary || '结果已保存到云存储'
      taskError.value = ''
      void loadRecentWork()
      return
    }
    if (task.status === 'failed' || task.status === 'cancelled') {
      stopTaskTracking(taskId)
      applyTerminalTask(task, meta?.expectedCount || effectiveGenerationCount.value, meta?.ratio || ratio.value)
      return
    }
    activeTaskId.value = taskId
    activeTaskNo.value = task.task_no
    activeExternalTaskId.value = task.external_task_id || ''
    estimatedCredits.value = Number(task.estimated_credits || 0)
    billingUnit.value = task.billing_unit || 'task'
    unitCredits.value = Number(task.unit_credits || 0)
    billingMode.value = task.billing_mode || ''
    taskPhase.value = task.phase || task.status || 'processing'
    taskMessage.value = task.summary || '任务处理中'
    taskError.value = ''
    generating.value = !['succeeded', 'failed', 'cancelled'].includes(task.status)
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '任务状态读取失败', color: 'error' })
  }
}

// 离开页面（组件卸载）时清理生成定时器与动效，避免在已卸载组件上继续写 ref
onUnmounted(() => {
  taskTimers.forEach((pending) => clearTimeout(pending))
  taskTimers.clear()
  trackedTaskMeta.clear()
  mm?.revert()
  ctx?.revert()
})

// ── 展示辅助 ──────────────────────────────────────────────────────────────
function ratioNumbers(value: string): [number, number] {
  if (value === 'slice') return [3, 5]
  const matched = value.match(/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/)
  if (!matched) return [1, 1]
  const width = Number(matched[1])
  const height = Number(matched[2])
  return width > 0 && height > 0 ? [width, height] : [1, 1]
}
function aspectStyle(value: string) {
  const [width, height] = ratioNumbers(value)
  return { aspectRatio: `${width} / ${height}` }
}
function ratioPreviewStyle(value: string) {
  const [sourceWidth, sourceHeight] = value === 'slice' ? [3, 5] : ratioNumbers(value)
  const bound = 26
  const scale = bound / Math.max(sourceWidth, sourceHeight)
  return {
    width: `${Math.max(9, Math.round(sourceWidth * scale))}px`,
    height: `${Math.max(9, Math.round(sourceHeight * scale))}px`,
  }
}
const gridClass = computed(() =>
  ratio.value === 'slice' || ratioNumbers(ratio.value)[0] / ratioNumbers(ratio.value)[1] >= 1.6
    ? 'grid-cols-1 sm:grid-cols-2'
    : 'grid-cols-2 sm:grid-cols-3 xl:grid-cols-4',
)

</script>

<template>
  <!-- 桌面端以视口为高度基准（窗口滚动布局下父级不再限高），内部面板各自滚动 -->
  <div ref="rootRef" class="studio-shell flex min-h-0 flex-col lg:h-dvh lg:flex-row">
    <!-- ── 配置面板 ─────────────────────────────────────────────────────── -->
    <div
      ref="leftPanelRef"
      class="studio-panel flex w-full shrink-0 flex-col border-default bg-default lg:w-[408px] lg:border-r"
    >
      <div class="relative overflow-hidden border-b border-default px-5 py-5">
        <div class="pointer-events-none absolute -right-10 -top-12 size-36 rounded-full bg-primary/10 blur-2xl" />
        <div class="relative flex items-start gap-3">
        <span
          class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-primary text-inverted shadow-sm"
        >
          <UIcon :name="icon" class="size-5" />
        </span>
        <div class="min-w-0 flex-1">
          <div class="mb-1 flex items-center gap-2 text-[10px] font-semibold uppercase tracking-[0.2em] text-dimmed">
            <span>Production desk</span><span class="size-1 rounded-full bg-primary" />
            <span>{{ kind === 'video' ? 'Video' : 'Image' }}</span>
          </div>
          <h1 class="truncate text-lg font-semibold tracking-tight text-highlighted">
            {{ title }}
          </h1>
          <p class="mt-1 line-clamp-2 text-xs leading-5 text-muted">{{ description }}</p>
        </div>
        <UBadge :color="phaseColor" variant="subtle" size="sm" class="shrink-0 rounded-full">
          {{ phaseLabel }}
        </UBadge>
        </div>
      </div>
      <div
        v-if="simpleMainImage"
        class="grid grid-cols-3 border-b border-default bg-muted/40 px-4 py-3 text-center"
        aria-label="生成步骤"
      >
        <div class="space-y-1">
          <span class="mx-auto flex size-6 items-center justify-center rounded-full bg-primary text-xs font-semibold text-inverted">1</span>
          <span class="block text-[11px] font-medium text-highlighted">填写商品</span>
        </div>
        <div class="space-y-1">
          <span class="mx-auto flex size-6 items-center justify-center rounded-full bg-elevated text-xs font-semibold text-muted ring-1 ring-inset ring-default">2</span>
          <span class="block text-[11px] text-muted">选择效果</span>
        </div>
        <div class="space-y-1">
          <span class="mx-auto flex size-6 items-center justify-center rounded-full bg-elevated text-xs font-semibold text-muted ring-1 ring-inset ring-default">3</span>
          <span class="block text-[11px] text-muted">生成下载</span>
        </div>
      </div>

      <div class="studio-form-scroll flex-1 space-y-5 overflow-y-auto p-4 lg:min-h-0">
        <!-- 商品资料（首组 eyebrow：橙方块 + 小字距标题，全站统一小标眉语言） -->
        <div class="flex items-center gap-2" role="separator" aria-label="商品资料">
          <span aria-hidden="true" class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400" />
          <span class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
            >商品资料</span
          >
          <USeparator class="flex-1" />
        </div>

        <UFormField label="商品名称" hint="商品名称与提示词至少填一项">
          <UInput v-model="productName" placeholder="例如：夏季亚麻连衣裙" class="w-full" />
        </UFormField>
        <UFormField label="商品卖点 / 描述">
          <UTextarea
            v-model="productDesc"
            :rows="3"
            placeholder="简述材质、卖点、使用场景…"
            class="w-full"
          />
        </UFormField>

        <UFormField
          v-if="showsSourceImageField"
          :label="props.kind === 'video' ? '商品视频参考图（可选）' : '参考图'"
          :help="sourceImageFieldHelp"
        >
          <div v-if="supportsSourceImages" class="space-y-2.5">
            <div v-if="sourceImages.length" class="grid grid-cols-3 gap-2">
              <figure
                v-for="(image, index) in sourceImages"
                :key="`${image.storagePath}-${index}`"
                class="group relative aspect-square overflow-hidden rounded-xl border border-default bg-elevated"
              >
                <img :src="image.previewUrl" :alt="`生成参考图 ${index + 1}`" class="size-full object-cover" />
                <span class="absolute bottom-1 left-1 rounded bg-black/60 px-1.5 py-0.5 text-[10px] text-white">0{{ index + 1 }}</span>
                <UButton
                  class="absolute right-1 top-1"
                  icon="i-lucide-x"
                  color="neutral"
                  variant="solid"
                  size="xs"
                  :aria-label="`删除生成参考图 ${index + 1}`"
                  :disabled="uploadingSourceImages"
                  @click="removeSourceImage(index)"
                />
              </figure>
            </div>
            <button
              v-if="sourceImageSlots"
              type="button"
              class="flex min-h-20 w-full items-center justify-center gap-3 rounded-xl border border-dashed border-default bg-muted/35 px-3 py-3 text-left transition hover:border-primary/60 hover:bg-primary/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
              :disabled="uploadingSourceImages"
              @click="chooseSourceImages"
              @drop="onSourceImageDrop"
              @dragover.prevent
            >
              <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                <UIcon :name="uploadingSourceImages ? 'i-lucide-loader-circle' : 'i-lucide-images'" class="size-5" :class="uploadingSourceImages ? 'animate-spin' : ''" />
              </span>
              <span class="min-w-0">
                <span class="block text-xs font-medium text-highlighted">{{ uploadingSourceImages ? '正在上传参考图…' : '点击或拖入参考图' }}</span>
                <span class="mt-0.5 block text-[11px] text-dimmed">还可添加 {{ sourceImageSlots }} 张</span>
              </span>
            </button>
            <input
              ref="sourceImageInput"
              type="file"
              class="hidden"
              :accept="sourceImageAccept"
              :multiple="maxSourceImages > 1"
              @change="onSourceImageChange"
            />
          </div>
          <div
            v-else
            class="flex min-h-20 w-full items-center gap-3 rounded-xl border border-dashed border-default bg-muted/35 px-3 py-3 text-left"
            aria-disabled="true"
          >
            <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-muted text-dimmed">
              <UIcon name="i-lucide-images" class="size-5" />
            </span>
            <span class="min-w-0">
              <span class="block text-xs font-medium text-muted">配置支持参考图的模型后上传</span>
              <span class="mt-0.5 block text-[11px] leading-5 text-dimmed">当前没有可用模型时仍保留入口，模型就绪后这里会自动变为上传区域。</span>
            </span>
          </div>
        </UFormField>

        <p v-if="props.kind === 'video' && showsSourceImageField" class="-mt-2 flex items-start gap-1.5 text-[11px] leading-5 text-dimmed">
          <UIcon name="i-lucide-shield-alert" class="mt-0.5 size-3.5 shrink-0" />
          部分视频供应商会拦截疑似真人或隐私图片；商品图尽量不含人物面部，人物类素材可改用文生视频。
        </p>

        <UFormField
          v-if="isViralVideoMode"
          label="爆款参考视频"
          :help="sourceVideoHelp"
        >
          <div v-if="supportsSourceVideos" class="space-y-2.5">
            <div v-if="sourceVideos.length" class="grid grid-cols-2 gap-2">
              <figure
                v-for="(video, index) in sourceVideos"
                :key="`${video.storagePath}-${index}`"
                class="group relative overflow-hidden rounded-xl border border-default bg-elevated"
              >
                <video
                  :src="video.previewUrl"
                  :aria-label="`参考视频 ${index + 1}：${video.fileName}`"
                  class="aspect-video w-full object-cover"
                  muted
                  playsinline
                  preload="metadata"
                />
                <span class="absolute bottom-1 left-1 rounded bg-black/65 px-1.5 py-0.5 text-[10px] text-white">
                  {{ formatSourceVideoDuration(video.durationSeconds) }}
                </span>
                <UButton
                  class="absolute right-1 top-1"
                  icon="i-lucide-x"
                  color="neutral"
                  variant="solid"
                  size="xs"
                  :aria-label="`删除参考视频 ${index + 1}`"
                  :disabled="uploadingSourceVideos"
                  @click="removeSourceVideo(index)"
                />
              </figure>
            </div>
            <button
              v-if="sourceVideoSlots"
              type="button"
              class="flex min-h-20 w-full items-center justify-center gap-3 rounded-xl border border-dashed border-default bg-muted/35 px-3 py-3 text-left transition hover:border-primary/60 hover:bg-primary/5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
              :disabled="uploadingSourceVideos"
              @click="chooseSourceVideos"
              @drop="onSourceVideoDrop"
              @dragover.prevent
            >
              <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                <UIcon :name="uploadingSourceVideos ? 'i-lucide-loader-circle' : 'i-lucide-file-video'" class="size-5" :class="uploadingSourceVideos ? 'animate-spin' : ''" />
              </span>
              <span class="min-w-0">
                <span class="block text-xs font-medium text-highlighted">{{ uploadingSourceVideos ? '正在上传参考视频…' : '点击或拖入参考视频' }}</span>
                <span class="mt-0.5 block text-[11px] text-dimmed">还可添加 {{ sourceVideoSlots }} 个</span>
              </span>
            </button>
            <input
              ref="sourceVideoInput"
              type="file"
              class="hidden"
              :accept="sourceVideoAccept"
              :multiple="maxSourceVideos > 1"
              @change="onSourceVideoChange"
            />
          </div>
          <div
            v-else
            class="flex min-h-20 w-full items-center gap-3 rounded-xl border border-dashed border-default bg-muted/35 px-3 py-3 text-left"
            aria-disabled="true"
          >
            <span class="flex size-9 shrink-0 items-center justify-center rounded-xl bg-muted text-dimmed">
              <UIcon name="i-lucide-file-video" class="size-5" />
            </span>
            <span class="min-w-0">
              <span class="block text-xs font-medium text-muted">选择支持参考视频的模型后上传（必填）</span>
              <span class="mt-0.5 block text-[11px] leading-5 text-dimmed">可上传数量、格式、大小和时长以当前模型能力为准。</span>
            </span>
          </div>
        </UFormField>

        <UFormField v-if="simpleMainImage" label="想要的画面" hint="选填，不填写也可以直接生成">
          <UTextarea
            v-model="prompt"
            :rows="3"
            placeholder="例如：奶油色背景、自然侧光，突出材质和商品细节"
            class="w-full"
          />
          <PromptAssistant v-model="prompt" />
        </UFormField>

        <div v-if="!simpleMainImage" class="flex items-center gap-2 pt-1" role="separator" aria-label="投放设置">
          <span aria-hidden="true" class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400" />
          <span class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
            >投放设置</span
          >
          <USeparator class="flex-1" />
        </div>

        <!-- 物料类型 -->
        <UFormField v-if="materialTypeItems.length > 1" :label="simpleMainImage ? '选择主图效果' : '物料类型'">
          <div role="radiogroup" aria-label="物料类型" class="grid grid-cols-2 gap-2">
            <button
              v-for="mt in materialTypeItems"
              :key="mt.code"
              type="button"
              role="radio"
              :aria-checked="materialType === mt.code ? 'true' : 'false'"
              :tabindex="materialType === mt.code ? 0 : -1"
              class="group flex min-h-14 min-w-0 items-center gap-2.5 rounded-lg border px-2.5 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
              :class="
                materialType === mt.code
                  ? 'border-primary bg-primary/10 text-primary'
                  : 'border-default text-muted hover:border-primary/50 hover:text-primary'
              "
              @click="materialType = mt.code"
              @keydown="onMaterialTypeKeydown"
            >
              <span
                class="flex size-8 shrink-0 items-center justify-center rounded-md bg-muted ring-1 ring-inset ring-default transition group-hover:ring-primary/40"
              >
                <UIcon :name="mt.icon || materialTypeMap[mt.code]?.icon || 'i-lucide-image'" class="size-4" />
              </span>
              <span class="min-w-0">
                <span class="block truncate text-sm font-medium">{{ mt.name }}</span>
                <span class="mt-0.5 block truncate text-[10px] opacity-70">{{ mt.desc }}</span>
              </span>
            </button>
          </div>
        </UFormField>

        <UFormField v-if="!simpleMainImage" label="生成模型" :hint="currentScene ? `可切换 · ${currentScene.name}` : '由后台场景与计费决定可用范围'">
          <USelect
            v-if="modelItems.length"
            v-model="model"
            :items="modelItems"
            placeholder="选择生成模型"
            class="w-full"
          />
          <UAlert
            v-else
            color="warning"
            variant="soft"
            icon="i-lucide-circle-alert"
            :title="`暂无可用${kind === 'video' ? '视频' : '图片'}模型`"
            description="当前场景没有已授权且接口可执行的模型，请联系管理员配置。"
          />
        </UFormField>

        <!-- 行业 / 平台 / 语言 -->
        <UFormField v-if="!simpleMainImage" label="行业">
          <USelect
            v-model="industry"
            :items="industryItems"
            placeholder="选择行业"
            class="w-full"
          />
        </UFormField>

        <UFormField v-if="!simpleMainImage" label="投放平台">
          <USelectMenu
            v-model="platform"
            :items="platformItems"
            value-key="value"
            placeholder="选择平台"
            class="w-full"
          />
          <template #hint>
            <span class="text-xs text-muted"
              >推荐
              {{
                (kind === 'video'
                  ? currentPlatform?.videoRatios
                  : currentPlatform?.imageRatios
                )?.join(' / ')
              }}</span
            >
          </template>
        </UFormField>

        <UFormField v-if="!simpleMainImage" label="语言" hint="可多选">
          <USelect
            v-model="language"
            :items="languageItems"
            multiple
            placeholder="选择语言"
            class="w-full"
          />
        </UFormField>

        <!-- 详情段落（detail 模式） -->
        <UFormField v-if="activeMode === 'detail'" label="详情段落">
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="seg in detailSegmentSource"
              :key="seg.code"
              type="button"
              :aria-pressed="segments.includes(seg.code)"
              class="inline-flex items-center gap-1 rounded-full border px-2.5 py-1.5 text-xs transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
              :class="
                segments.includes(seg.code)
                  ? 'border-primary bg-primary/10 text-primary'
                  : 'border-default text-muted hover:border-primary/50 hover:text-primary'
              "
              @click="toggleDetailSegment(seg.code)"
            >
              <UIcon :name="seg.icon" class="size-3.5" />
              {{ seg.name }}
            </button>
          </div>
          <template #hint>
            <span class="text-xs text-muted">已选 {{ segments.length }}/{{ DETAIL_SEGMENT_MAX }} 段，将生成 {{ segments.length }} 张分段图并拼接 1 张长图</span>
          </template>
        </UFormField>

        <!-- 颜色（sku 模式） -->
        <UFormField v-if="activeMode === 'sku'" label="SKU 颜色">
          <div class="flex flex-wrap gap-2">
            <button
              v-for="c in skuPalette"
              :key="c.name"
              type="button"
              :aria-pressed="colors.includes(c.name)"
              class="flex items-center gap-1.5 rounded-full border px-2 py-1.5 text-xs transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
              :class="
                colors.includes(c.name)
                  ? 'border-primary bg-primary/10 text-primary'
                  : 'border-default text-muted hover:border-primary/50 hover:text-primary'
              "
              @click="toggle(colors, c.name)"
            >
              <span
                class="relative size-4 rounded-full ring-inset"
                :class="colors.includes(c.name) ? 'ring-2 ring-primary' : 'ring-1 ring-default'"
                :style="{ backgroundColor: c.hex }"
              >
                <UIcon
                  v-if="colors.includes(c.name)"
                  name="i-lucide-check"
                  class="absolute -right-1 -top-1 size-3 rounded-full bg-primary text-inverted"
                />
              </span>
              {{ c.name }}
            </button>
          </div>
        </UFormField>

        <!-- 视频规格与售价（video 模式） -->
        <template v-if="activeMode === 'video'">
          <UFormField label="清晰度">
            <USelect v-model="videoQuality" :items="videoQualityItems" class="w-full" placeholder="请选择清晰度" />
          </UFormField>
          <UFormField label="视频时长" hint="售价由后台按清晰度与时长组合配置">
            <USelect v-model="videoDuration" :items="videoDurationItems" class="w-full" placeholder="请选择时长" />
          </UFormField>
          <UAlert
            v-if="!effectiveVideoCreditRules.length"
            color="warning"
            variant="soft"
            :title="videoCreditRules.length ? '当前模型没有可执行的视频售价组合' : '当前视频模型尚未配置售价'"
            :description="videoCreditRules.length
              ? '模型售价与已公开能力没有交集，请联系管理员修正配置。'
              : '请联系管理员为当前模型配置清晰度、时长与积分售价。'"
          />
        </template>

        <!-- 规格 -->
        <UFormField :label="simpleMainImage ? '图片比例' : '规格 / 比例'" :hint="ratioHint">
          <div v-if="ratioItems.length" role="radiogroup" aria-label="输出比例" class="grid grid-cols-2 gap-2">
            <button
              v-for="item in ratioItems"
              :key="item.value"
              type="button"
              role="radio"
              :aria-checked="ratio === item.value ? 'true' : 'false'"
              :tabindex="ratio === item.value ? 0 : -1"
              class="flex min-h-14 min-w-0 items-center gap-3 rounded-lg border px-3 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
              :class="ratio === item.value
                ? 'border-primary bg-primary/10 text-primary'
                : 'border-default bg-default text-muted hover:border-primary/50 hover:text-highlighted'"
              @click="ratio = item.value"
            >
              <span
                class="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted/70 ring-1 ring-inset ring-default"
                aria-hidden="true"
              >
                <span
                  class="block rounded-[2px] border-2 border-current bg-default/80"
                  :style="ratioPreviewStyle(item.ratio)"
                />
              </span>
              <span class="min-w-0">
                <span class="block text-sm font-semibold tabular-nums">{{ item.ratio }}</span>
                <span class="mt-0.5 block truncate text-[11px] opacity-75">{{ item.scene }}</span>
              </span>
            </button>
          </div>
          <UAlert
            v-else
            color="warning"
            variant="soft"
            icon="i-lucide-circle-alert"
            title="当前物料暂无可用规格"
            description="请检查后台场景与计费中的规格分配。"
          />
        </UFormField>

        <details
          v-if="simpleMainImage"
          class="group overflow-hidden rounded-xl border border-default bg-muted/30"
        >
          <summary
            class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 px-3 py-2.5 text-sm font-medium text-highlighted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
          >
            <span class="flex items-center gap-2">
              <UIcon name="i-lucide-sliders-horizontal" class="size-4 text-muted" />
              高级设置
            </span>
            <span class="flex items-center gap-1 text-xs font-normal text-muted">
              已自动配置
              <UIcon name="i-lucide-chevron-down" class="size-4 transition-transform duration-200 group-open:rotate-180 motion-reduce:transition-none" />
            </span>
          </summary>
          <div class="space-y-4 border-t border-default bg-default p-3">
            <UFormField label="生成模型" :hint="currentScene ? `可切换 · ${currentScene.name}` : '由后台自动匹配'">
              <USelect
                v-if="modelItems.length"
                v-model="model"
                :items="modelItems"
                placeholder="选择生成模型"
                class="w-full"
              />
              <UAlert
                v-else
                color="warning"
                variant="soft"
                icon="i-lucide-circle-alert"
                title="暂无可用图片模型"
                description="当前场景没有已授权且接口可执行的图片模型，请联系管理员配置。"
              />
            </UFormField>
            <UFormField label="行业">
              <USelect v-model="industry" :items="industryItems" placeholder="选择行业" class="w-full" />
            </UFormField>
            <UFormField label="投放平台">
              <USelectMenu v-model="platform" :items="platformItems" value-key="value" placeholder="选择平台" class="w-full" />
            </UFormField>
            <UFormField label="语言">
              <USelect v-model="language" :items="languageItems" multiple placeholder="选择语言" class="w-full" />
            </UFormField>
            <UFormField label="卖点标签">
              <div class="flex flex-wrap gap-1.5">
                <button
                  v-for="sp in sellingPointSource"
                  :key="sp.code"
                  type="button"
                  :title="sp.description || sp.label"
                  :aria-pressed="selectedPoints.includes(sp.code)"
                  class="rounded-full border px-2.5 py-1.5 text-xs transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
                  :class="selectedPoints.includes(sp.code) ? 'border-primary bg-primary/10 text-primary' : 'border-default text-muted hover:border-primary/50 hover:text-primary'"
                  @click="toggle(selectedPoints, sp.code)"
                >
                  {{ sp.label }}
                </button>
              </div>
              <div class="mt-2 space-y-1 text-xs text-muted">
                <p>标签是发送给模型的构图与风格软指令，效果会受素材和模型影响；悬停可查看作用。</p>
                <p v-for="sp in selectedPointHints" :key="`advanced-${sp.code}`">
                  <span class="font-medium text-default">{{ sp.label }}：</span>{{ sp.description || '按该标签调整画面表现。' }}
                </p>
              </div>
            </UFormField>
            <UFormField label="不希望出现的内容">
              <UTextarea v-model="negative" :rows="2" placeholder="例如：水印、模糊、错误文字" class="w-full" />
            </UFormField>
            <UFormField v-if="activeMode !== 'detail'" :label="`生成数量 · ${count} 张`">
              <USlider v-model="count" :min="1" :max="maxCount" :step="1" />
            </UFormField>
          </div>
        </details>

        <div v-if="!simpleMainImage" class="flex items-center gap-2 pt-1" role="separator" aria-label="创意描述">
          <span aria-hidden="true" class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400" />
          <span class="shrink-0 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
            >创意描述</span
          >
          <USeparator class="flex-1" />
        </div>

        <!-- 卖点 -->
        <UFormField v-if="!simpleMainImage" label="卖点标签">
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="sp in sellingPointSource"
              :key="sp.code"
              type="button"
              :title="sp.description || sp.label"
              :aria-pressed="selectedPoints.includes(sp.code)"
              class="rounded-full border px-2.5 py-1.5 text-xs transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
              :class="
                selectedPoints.includes(sp.code)
                  ? 'border-primary bg-primary/10 text-primary'
                  : 'border-default text-muted hover:border-primary/50 hover:text-primary'
              "
              @click="toggle(selectedPoints, sp.code)"
            >
              {{ sp.label }}
            </button>
          </div>
          <div class="mt-2 space-y-1 text-xs text-muted">
            <p>标签是发送给模型的构图与风格软指令，效果会受素材和模型影响；悬停可查看作用。</p>
            <p v-for="sp in selectedPointHints" :key="`primary-${sp.code}`">
              <span class="font-medium text-default">{{ sp.label }}：</span>{{ sp.description || '按该标签调整画面表现。' }}
            </p>
          </div>
        </UFormField>

        <!-- 提示词 -->
        <UFormField v-if="!simpleMainImage" label="提示词">
          <UTextarea
            v-model="prompt"
            :rows="3"
            placeholder="描述你想要的画面、风格、构图…"
            class="w-full"
          />
          <PromptAssistant v-model="prompt" />
        </UFormField>

        <UFormField v-if="!simpleMainImage" label="负面提示词">
          <UTextarea v-model="negative" :rows="2" placeholder="不希望出现的元素…" class="w-full" />
          <div class="mt-2 flex flex-wrap gap-1.5">
            <button
              v-for="np in negativePresetSource"
              :key="np"
              type="button"
              class="rounded-full border border-default px-2 py-1.5 text-xs text-muted transition hover:border-primary hover:text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-1"
              @click="appendNegative(np)"
            >
              + {{ np }}
            </button>
          </div>
        </UFormField>
      </div>

      <!-- 生成 -->
      <div class="space-y-3 border-t border-default bg-default/95 p-4 backdrop-blur">
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ activeMode === 'detail' ? '详情输出' : '生成数量' }}</span>
          <UBadge color="primary" variant="subtle" class="rounded-full tabular-nums"
            >{{ outputSummary }}</UBadge
          >
        </div>
        <USlider v-if="activeMode !== 'detail'" v-model="count" :min="1" :max="maxCount" :step="1" />
        <div v-else class="flex items-center justify-between rounded-lg bg-muted/50 px-3 py-2 text-xs">
          <span class="text-muted">分段并发生成，完成后按顺序自动拼接</span>
          <span class="font-medium tabular-nums text-highlighted">最多 {{ DETAIL_SEGMENT_MAX }} 段</span>
        </div>
        <div class="grid grid-cols-2 gap-px overflow-hidden rounded-xl border border-default bg-default sm:grid-cols-4">
          <div class="bg-muted/45 px-3 py-2">
            <span class="block text-[10px] text-dimmed">输出</span>
            <strong class="text-xs tabular-nums text-highlighted">{{ outputSummary }}</strong>
          </div>
          <div class="bg-muted/45 px-3 py-2">
            <span class="block text-[10px] text-dimmed">规格</span>
            <strong class="text-xs tabular-nums text-highlighted">{{ ratio || '-' }}</strong>
          </div>
          <div class="bg-muted/45 px-3 py-2">
            <span class="block text-[10px] text-dimmed">本次额度</span>
            <strong class="text-xs tabular-nums text-highlighted">{{ effectiveGenerationCount }} 次</strong>
          </div>
          <div class="bg-muted/45 px-3 py-2">
            <span class="block text-[10px] text-dimmed">积分兜底</span>
            <strong class="text-xs tabular-nums text-highlighted">{{ creditQuoteText }}</strong>
          </div>
        </div>
        <UAlert
          v-if="simpleMainImage && (!model || !currentScene)"
          color="warning"
          variant="soft"
          icon="i-lucide-circle-alert"
          title="生成服务尚未准备好"
          description="请联系管理员完成图片模型和场景配置。"
        />
        <UButton
          block
          size="lg"
          color="primary"
          class="shadow-lg shadow-black/10 dark:shadow-black/40"
          :loading="submitting"
          :disabled="!model || !currentScene || !ratio || uploadingSourceImages || uploadingSourceVideos || submitting || !currentModel || (activeMode === 'video' && (!videoQuality || !videoDuration)) || (isViralVideoMode && !sourceVideos.length)"
          @click="generate"
        >
          {{ submitting ? '提交中…' : activeTaskIds.length ? `继续提交（${activeTaskIds.length} 个任务运行中）` : simpleMainImage ? '生成商品主图' : '批量生成' }}
        </UButton>
      </div>
    </div>

    <!-- ── 结果画布 ─────────────────────────────────────────────────────── -->
    <div ref="canvasRef" class="studio-canvas flex min-h-0 flex-1 flex-col bg-muted dark:bg-[#0b1120]">
      <div
        ref="toolbarRef"
        class="flex flex-wrap items-center gap-2 border-b border-default bg-default/95 px-4 py-3 backdrop-blur sm:px-6"
      >
        <div class="mr-2 hidden min-w-0 lg:block">
          <span class="block text-[10px] font-semibold uppercase tracking-[0.18em] text-dimmed">Live brief</span>
          <span class="block max-w-52 truncate text-xs font-medium text-highlighted">{{ productName || '未命名商品' }}</span>
        </div>
        <UBadge
          color="primary"
          variant="subtle"
          :icon="categoryStore.current.icon"
          class="rounded-full"
          >{{ categoryStore.current.name }}</UBadge
        >
        <UBadge color="neutral" variant="subtle" icon="i-lucide-store" class="rounded-full">{{
          currentPlatform?.name
        }}</UBadge>
        <UBadge color="neutral" variant="subtle" icon="i-lucide-ratio" class="rounded-full">{{
          ratio
        }}</UBadge>
        <UBadge v-if="!simpleMainImage" color="neutral" variant="subtle" icon="i-lucide-cpu" class="rounded-full">{{
          currentModel?.name || '未选模型'
        }}</UBadge>
        <UBadge
          v-if="!simpleMainImage"
          color="neutral"
          variant="subtle"
          icon="i-lucide-languages"
          class="rounded-full tabular-nums"
          >{{ language.length }} 语言</UBadge
        >
        <UBadge
          color="neutral"
          variant="subtle"
          icon="i-lucide-layers"
          class="rounded-full tabular-nums"
          >{{ outputSummary }}</UBadge
        >
        <div class="hidden flex-1 sm:block" />
        <div v-if="results.length" class="flex items-center gap-2">
          <UCheckbox
            :model-value="allResultsSelection"
            label="全选"
            size="sm"
            :disabled="exportingResults"
            aria-label="全选生成结果"
            @update:model-value="setAllResultsSelected"
          />
          <span class="whitespace-nowrap text-xs tabular-nums text-muted" aria-live="polite">
            已选 {{ selectedResults.length }}/{{ downloadableResults.length }}
          </span>
        </div>
        <UButton
          v-if="results.length"
          color="neutral"
          variant="outline"
          size="sm"
          icon="i-lucide-download"
          :loading="exportingResults"
          :disabled="!selectedResults.length || exportingResults"
          :aria-label="exportButtonLabel"
          @click="exportSelected"
        >
          {{ exportButtonLabel }}
        </UButton>
      </div>

      <div class="flex items-center gap-3 border-b border-default bg-default/70 px-4 py-2.5 sm:px-6" aria-live="polite">
        <span class="relative flex size-2.5 shrink-0">
          <span v-if="generating" class="absolute inline-flex size-full animate-ping rounded-full bg-primary opacity-60" />
          <span class="relative inline-flex size-2.5 rounded-full" :class="taskPhase === 'failed' ? 'bg-error' : taskPhase === 'completed' ? 'bg-success' : taskPhase === 'cancelled' || partialTerminal || billingManualReview ? 'bg-warning' : 'bg-primary'" />
        </span>
        <div class="min-w-0 flex-1">
          <span class="block truncate text-xs font-medium text-highlighted">{{ phaseLabel }}</span>
          <span class="block truncate text-[11px] text-muted">{{ taskMessage }}</span>
        </div>
        <span v-if="billingMode || estimatedCredits" class="shrink-0 text-[11px] text-muted">{{ billingSettlementText }}</span>
        <span v-if="activeExternalTaskId" class="max-w-64 shrink-0 truncate font-mono text-[11px] text-dimmed">供应商 #{{ activeExternalTaskId }}</span>
        <span v-else-if="activeTaskNo" class="max-w-64 shrink-0 truncate font-mono text-[11px] text-dimmed">{{ activeTaskNo }} · 等待供应商 ID</span>
      </div>
      <div v-if="activeTaskIds.length" class="flex flex-wrap items-center gap-2 border-b border-default bg-default/55 px-4 py-2 sm:px-6">
        <span class="text-[11px] font-medium text-muted">{{ activeTaskIds.length }} 个任务并行处理中</span>
        <UButton
          v-for="taskId in activeTaskIds"
          :key="taskId"
          size="xs"
          :color="activeTaskId === taskId ? 'primary' : 'neutral'"
          :variant="activeTaskId === taskId ? 'soft' : 'ghost'"
          :label="taskButtonLabel(taskId)"
          @click="focusActiveTask(taskId)"
        />
      </div>

      <!-- canvas-grid 点阵底纹：让结果区读作「设计画布」而非普通滚动列表 -->
      <div ref="canvasBodyRef" class="canvas-grid flex flex-1 flex-col overflow-y-auto p-4 sm:p-6">
        <UAlert
          v-if="taskError && !generating"
          class="mb-4"
          :color="partialTerminal ? 'warning' : 'error'"
          variant="soft"
          :icon="partialTerminal ? 'i-lucide-triangle-alert' : 'i-lucide-circle-alert'"
          :title="partialTerminal ? '本次任务部分完成' : '本次任务未完成'"
          :description="taskError"
        />
        <!-- 生成中 -->
        <div v-if="generating" class="space-y-4">
          <div class="flex items-center gap-3">
            <UIcon name="i-lucide-loader-circle" class="size-5 animate-spin text-primary" />
            <span class="text-sm tabular-nums text-muted"
              >{{ focusedGenerationMode === 'detail' ? `正在生成 ${focusedGenerationCount} 张详情分段图，完成后自动拼接…` : `正在生成 ${focusedGenerationCount} 张 ${focusedGenerationRatio} 物料…` }}</span
            >
            <UButton v-if="activeTaskId" class="ml-auto" size="xs" color="neutral" variant="soft" label="取消任务" @click="cancelActiveTask" />
          </div>
          <div class="grid gap-4" :class="gridClass">
            <USkeleton
              v-for="n in focusedGenerationCount"
              :key="n"
              class="w-full rounded-xl"
              :style="aspectStyle(focusedGenerationRatio)"
            />
          </div>
        </div>

        <!-- 结果 -->
        <div v-else-if="results.length" ref="resultsGridRef" class="generation-results-grid grid gap-4" :class="gridClass">
          <div
            v-for="(r, i) in results"
            :key="r.id"
            class="generation-result-card group relative overflow-hidden rounded-xl transition duration-300"
            :class="
              selectedResultIds.includes(r.id)
                ? 'shadow-lg ring-2 ring-primary'
                : 'shadow-sm ring-1 ring-default hover:shadow-lg hover:ring-primary/20'
            "
          >
            <UCheckbox
              class="absolute right-2 top-2 z-20 rounded-md bg-default/90 p-1 shadow-sm backdrop-blur"
              :model-value="selectedResultIds.includes(r.id)"
              :disabled="!r.file_url || exportingResults"
              :aria-label="`选择方案 ${i + 1}`"
              @update:model-value="setResultSelected(r.id, $event)"
            />
            <!-- 视频只使用服务端 FFmpeg 封面；前端不读取视频帧。 -->
            <div
              class="canvas-grid flex items-center justify-center bg-muted transition-transform duration-500 group-hover:scale-[1.03]"
              :class="r.result_type === 'image' && r.file_url ? 'cursor-zoom-in focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary' : ''"
              :style="aspectStyle(r.ratio)"
              :role="r.result_type === 'image' && r.file_url ? 'button' : undefined"
              :tabindex="r.result_type === 'image' && r.file_url ? 0 : undefined"
              :aria-label="r.result_type === 'image' && r.file_url ? `查看方案 ${i + 1} 大图` : undefined"
              @click="openResultImagePreview(r, i)"
              @keydown.enter.prevent="openResultImagePreview(r, i)"
              @keydown.space.prevent="openResultImagePreview(r, i)"
            >
              <img v-if="r.result_type === 'image' && normalizeWebResourceUrl(r.file_url)" :src="normalizeWebResourceUrl(r.file_url)" class="size-full object-contain" alt="生成图片" />
              <img v-else-if="r.result_type === 'video' && normalizeWebResourceUrl(r.thumb_url)" :src="normalizeWebResourceUrl(r.thumb_url)" class="size-full object-cover" alt="FFmpeg 视频封面" />
              <div v-else class="flex flex-col items-center gap-2 px-4 text-center text-sm text-muted">
                <UIcon :name="r.cover_status === 'failed' ? 'i-lucide-image-off' : icon" class="size-9 text-dimmed" />
                <span v-if="r.result_type === 'video'">{{ r.cover_status === 'failed' ? (r.cover_error || '封面生成失败') : '封面处理中' }}</span>
              </div>
              <span
                v-if="r.result_type === 'image' && r.file_url"
                class="pointer-events-none absolute inset-x-0 top-1/2 z-10 mx-auto flex w-max -translate-y-1/2 items-center gap-1.5 rounded-full bg-black/70 px-3 py-1.5 text-xs font-medium text-white opacity-0 shadow-lg backdrop-blur transition-opacity group-hover:opacity-100 group-focus-within:opacity-100"
              >
                <UIcon name="i-lucide-search" class="size-3.5" />
                查看大图
              </span>
            </div>
            <span
              class="absolute left-2 top-2 rounded bg-elevated px-1.5 py-0.5 text-xs font-medium tabular-nums text-muted ring-1 ring-inset ring-default"
            >
              {{ r.role === 'composite' ? '最终长图' : r.role === 'segment' ? (r.segment_name || `分段 ${r.segment_index || i}`) : `方案 ${i + 1}` }}
            </span>
            <div class="absolute inset-x-0 bottom-0 flex translate-y-2 items-center gap-2 border-t border-default bg-default/95 p-2 opacity-0 backdrop-blur transition-[opacity,transform] group-hover:translate-y-0 group-hover:opacity-100 group-focus-within:translate-y-0 group-focus-within:opacity-100 max-lg:translate-y-0 max-lg:opacity-100 motion-reduce:translate-y-0">
              <span class="min-w-0 flex-1 truncate px-1 text-[11px] text-muted">{{ r.role === 'composite' ? `已拼接 ${r.segment_count || segments.length} 个分段` : '已保存' }} · {{ r.ratio }}</span>
              <UTooltip text="下载">
                <UButton
                  icon="i-lucide-download"
                  color="primary"
                  size="xs"
                  :loading="downloadingResultId === r.id"
                  :disabled="!r.file_url || exportingResults || downloadingResultId !== null"
                  aria-label="下载"
                  @click="downloadResult(r)"
                />
              </UTooltip>
            </div>
          </div>
        </div>

        <div v-else-if="recentLoading" class="mx-auto my-auto grid min-h-80 w-full max-w-3xl gap-4 md:grid-cols-[minmax(0,1.2fr)_minmax(240px,0.8fr)]">
          <USkeleton class="min-h-72 rounded-3xl" />
          <div class="space-y-3 self-center">
            <USkeleton class="h-5 w-28" />
            <USkeleton class="h-8 w-52" />
            <USkeleton class="h-4 w-full" />
            <USkeleton class="h-9 w-32" />
          </div>
        </div>

        <!-- 空画布优先展示最近一次真实交付：预览、任务状态、规格与操作同屏。 -->
        <div v-else-if="recentTask" class="recent-delivery-card mx-auto my-auto grid min-h-[440px] w-full max-w-5xl overflow-hidden rounded-[1.75rem] bg-default shadow-xl shadow-black/[0.04] ring-1 ring-default md:grid-cols-[minmax(0,1.08fr)_minmax(340px,0.92fr)]">
          <div class="canvas-grid relative flex min-h-80 items-center justify-center overflow-hidden bg-muted">
            <button
              v-if="recentPreviewUrl && recentPreview?.result_type === 'image'"
              type="button"
              class="group relative flex size-full min-h-80 cursor-zoom-in items-center justify-center overflow-hidden focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-primary"
              aria-label="查看最近生成作品大图"
              @click="openRecentImagePreview"
            >
              <img
                :src="recentPreviewUrl"
                class="absolute inset-0 size-full transition duration-700 group-hover:scale-[1.025]"
                :class="recentPreviewIsLong ? 'object-cover object-top' : 'object-contain p-6'"
                alt="最近生成作品"
              />
              <span class="pointer-events-none absolute inset-x-0 bottom-0 h-32 bg-gradient-to-t from-black/70 via-black/20 to-transparent" />
              <span class="pointer-events-none absolute bottom-5 left-5 right-5 flex items-end justify-between gap-4 text-left text-white">
                <span>
                  <span class="block text-[10px] font-semibold uppercase tracking-[.18em] text-white/60">{{ recentPreviewIsLong ? 'Long image preview' : 'Image preview' }}</span>
                  <strong class="mt-1 block text-sm font-semibold">{{ recentPreview?.role === 'composite' ? '最终详情长图' : '最近生成作品' }}</strong>
                </span>
                <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-white text-black shadow-lg transition-transform group-hover:scale-105">
                  <UIcon name="i-lucide-search" class="size-4" />
                </span>
              </span>
            </button>
            <img v-else-if="recentPreviewUrl" :src="recentPreviewUrl" class="size-full object-cover" alt="最近生成作品封面" />
            <span v-else class="flex flex-col items-center gap-3 text-sm text-muted">
              <UIcon :name="['queued', 'submitting', 'processing', 'persisting'].includes(recentTask.status) ? 'i-lucide-loader-circle' : 'i-lucide-image-off'" class="size-9" :class="['queued', 'submitting', 'processing', 'persisting'].includes(recentTask.status) ? 'animate-spin text-primary' : 'text-dimmed'" />
              {{ recentTask.summary || '最近工作暂未生成可预览文件' }}
            </span>
          </div>
          <div class="flex min-w-0 flex-col p-6 text-left md:p-7 lg:p-8">
            <div class="flex items-center justify-between gap-3">
              <span class="text-[10px] font-semibold uppercase tracking-[0.24em] text-primary">Recent delivery</span>
              <UBadge :color="recentStatusMeta.color" :icon="recentStatusMeta.icon" variant="subtle" size="sm" class="rounded-full">
                {{ recentStatusMeta.label }}
              </UBadge>
            </div>
            <h3 class="mt-3 text-2xl font-semibold tracking-tight text-highlighted">{{ recentTitle }}</h3>
            <p class="mt-2 line-clamp-2 text-sm leading-6 text-muted">{{ recentTask.summary || '继续查看上一次生成工作的结果与任务信息。' }}</p>

            <div class="mt-5 grid grid-cols-2 gap-2.5">
              <div v-for="item in recentDetailItems" :key="item.label" class="min-w-0 rounded-2xl bg-muted/55 p-3 ring-1 ring-inset ring-default">
                <div class="flex items-center gap-2 text-[10px] font-medium uppercase tracking-[.12em] text-dimmed">
                  <UIcon :name="item.icon" class="size-3.5" />
                  {{ item.label }}
                </div>
                <strong class="mt-2 block truncate text-sm font-semibold text-highlighted">{{ item.value }}</strong>
                <span class="mt-1 block truncate text-[11px] text-muted">{{ item.note }}</span>
              </div>
            </div>

            <div class="mt-5 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-dimmed">
              <span class="inline-flex items-center gap-1.5 font-mono"><UIcon name="i-lucide-hash" class="size-3.5" />{{ recentTask.taskNo }}</span>
              <span aria-hidden="true" class="size-1 rounded-full bg-gray-400/50 dark:bg-gray-500/60" />
              <span v-if="recentTask.externalTaskId" class="inline-flex min-w-0 items-center gap-1.5 font-mono"><UIcon name="i-lucide-workflow" class="size-3.5" /><span class="truncate">{{ recentTask.externalTaskId }}</span></span>
              <span v-if="recentTask.externalTaskId" aria-hidden="true" class="size-1 rounded-full bg-gray-400/50 dark:bg-gray-500/60" />
              <span class="inline-flex items-center gap-1.5"><UIcon name="i-lucide-clock-3" class="size-3.5" />{{ recentTask.createdAt }}</span>
            </div>

            <div class="mt-auto flex flex-wrap gap-2 pt-6">
              <UButton
                v-if="recentPreview?.result_type === 'image' && recentPreviewUrl"
                color="primary"
                variant="solid"
                icon="i-lucide-search"
                @click="openRecentImagePreview"
              >
                查看大图
              </UButton>
              <UButton color="neutral" variant="outline" icon="i-lucide-arrow-up-right" @click="router.push(`/works/${recentTask.id}`)">
                任务详情
              </UButton>
            </div>
          </div>
        </div>

        <!-- 无历史记录时保留简洁操作引导，不再填充演示 brief。 -->
        <div v-else class="mx-auto flex h-full min-h-80 max-w-3xl flex-col items-center justify-center text-center">
          <span
            class="relative flex size-20 items-center justify-center rounded-[1.5rem] bg-primary text-inverted shadow-xl shadow-black/10"
          >
            <span class="absolute -right-2 -top-2 flex size-7 items-center justify-center rounded-full bg-primary text-[10px] font-bold text-inverted ring-4 ring-muted">AI</span>
            <span ref="emptyIconRef" class="flex items-center justify-center">
              <UIcon :name="icon" class="size-7" />
            </span>
          </span>
          <span class="mt-6 text-[10px] font-semibold uppercase tracking-[0.24em] text-primary">Ready for production</span>
          <h3 class="mt-2 text-2xl font-semibold tracking-tight text-highlighted">{{ title }}</h3>
          <p class="mt-1.5 max-w-sm text-sm text-muted">
            {{ simpleMainImage ? '填写商品名称，选择主图效果和比例，然后点击「生成商品主图」。' : '在左侧录入商品资料、选择平台与规格，点击「批量生成」即可得到成套物料。' }}
          </p>
          <div class="mt-6 grid w-full max-w-xl grid-cols-3 gap-2 text-left">
            <div class="rounded-xl border border-default bg-default/70 p-3"><span class="text-[10px] text-dimmed">01 / BRIEF</span><p class="mt-1 text-xs text-muted">录入商品与创意要求</p></div>
            <div class="rounded-xl border border-default bg-default/70 p-3"><span class="text-[10px] text-dimmed">02 / CONTROL</span><p class="mt-1 text-xs text-muted">确认平台与输出规格</p></div>
            <div class="rounded-xl border border-default bg-default/70 p-3"><span class="text-[10px] text-dimmed">03 / DELIVER</span><p class="mt-1 text-xs text-muted">生成、选择并导出结果</p></div>
          </div>
        </div>
      </div>
    </div>

    <UModal v-model:open="imagePreviewOpen" :ui="{ content: 'sm:max-w-[min(96vw,1280px)]' }">
      <template #content>
        <section class="flex h-[min(92vh,960px)] min-h-0 flex-col overflow-hidden bg-default">
          <header class="flex shrink-0 items-center justify-between gap-4 border-b border-default px-4 py-3 sm:px-5">
            <div class="min-w-0">
              <h2 class="truncate text-sm font-semibold text-highlighted">{{ imagePreviewTitle }}</h2>
              <p class="mt-0.5 truncate text-xs text-muted">{{ imagePreviewMeta || '上下滚动查看完整图片' }}</p>
            </div>
            <UButton
              icon="i-lucide-x"
              color="neutral"
              variant="ghost"
              size="sm"
              aria-label="关闭图片详情"
              @click="imagePreviewOpen = false"
            />
          </header>
          <div class="min-h-0 flex-1 overflow-auto bg-[#101114] p-3 sm:p-5">
            <img
              v-if="imagePreviewUrl"
              :src="imagePreviewUrl"
              :alt="imagePreviewTitle"
              class="mx-auto block h-auto max-w-full rounded-lg bg-white shadow-2xl"
            />
          </div>
          <footer class="flex shrink-0 items-center justify-between gap-3 border-t border-default px-4 py-3 sm:px-5">
            <span class="hidden items-center gap-1.5 text-xs text-muted sm:inline-flex">
              <UIcon name="i-lucide-mouse" class="size-3.5" />
              长图可在上方区域上下滚动
            </span>
            <div class="ml-auto flex gap-2">
              <UButton color="neutral" variant="outline" icon="i-lucide-external-link" :href="imagePreviewUrl" target="_blank" rel="noopener noreferrer">
                打开原图
              </UButton>
              <UButton color="primary" @click="imagePreviewOpen = false">完成</UButton>
            </div>
          </footer>
        </section>
      </template>
    </UModal>
  </div>
</template>

<style scoped>
.studio-shell {
  background:
    radial-gradient(circle at 72% 8%, color-mix(in srgb, var(--ui-primary) 8%, transparent), transparent 28%),
    var(--ui-bg-muted, #f4f4f5);
}
.studio-panel {
  box-shadow: 14px 0 40px rgba(15, 23, 42, 0.035);
  z-index: 2;
}
.studio-form-scroll {
  scrollbar-color: var(--app-scrollbar-thumb) var(--app-scrollbar-track);
  scrollbar-gutter: stable;
  scrollbar-width: thin;
}
.studio-form-scroll::-webkit-scrollbar {
  width: 8px;
}
.studio-form-scroll::-webkit-scrollbar-track {
  background: var(--app-scrollbar-track);
}
.studio-form-scroll::-webkit-scrollbar-thumb {
  border: 2px solid transparent;
  border-radius: 999px;
  background: var(--app-scrollbar-thumb);
  background-clip: content-box;
}
.studio-form-scroll::-webkit-scrollbar-thumb:hover {
  background-color: var(--app-scrollbar-thumb-hover);
}
.studio-canvas {
  min-width: 0;
}
.generation-results-grid,
.generation-result-card {
  opacity: 1 !important;
  visibility: visible !important;
}
@media (prefers-reduced-motion: reduce) {
  .studio-shell * { scroll-behavior: auto !important; }
}
</style>
