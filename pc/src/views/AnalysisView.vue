<script setup lang="ts">
import { computed, nextTick, onUnmounted, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import { useAuthStore } from '@/stores/auth'
import { useCategoryStore } from '@/stores/category'
import {
  cancelAnalysisTask,
  createAnalysisTask,
  loadAnalysisHistory,
  loadAnalysisTask,
  loadPublicContent,
  uploadAnalysisImage,
  type AnalysisHistoryStats,
  type AnalysisReport,
  type AnalysisScenarioConfig,
  type ScoreRuleConfig,
  type AnalysisTaskDetail,
} from '@/services/ecomDesign'
import { gsap, prefersReducedMotion } from '@/lib/motion'
import { exportReportImage } from '@/lib/reportImage'
import {
  DEFAULT_REPORT_WATERMARK,
  normalizeReportWatermark,
  type ReportWatermarkConfig,
} from '@/lib/reportWatermark'
import {
  ANALYSIS_SOURCE_MAX_BYTES,
  prepareAnalysisImageSources,
} from '@/lib/analysisImageTiles'

type SourceMode = 'upload' | 'url'
type HistoryFilter = 'all' | 'succeeded' | 'processing' | 'failed'
type ReportSection = 'summary' | 'evidence' | 'structure' | 'actions'
type ReportActionView = {
  priority: string
  title: string
  issue: string
  suggestion: string
  evidence: string
  verification: string
  requiresVerification: boolean
}

const ACCEPTED_IMAGE_TYPES = new Set(['image/jpeg', 'image/png', 'image/webp'])

const detailPageScoreGuide = [
  { name: '信息架构', weight: 18, desc: '首屏、卖点、场景、参数与保障是否完整' },
  { name: '首屏承接', weight: 18, desc: '是否快速说明商品、受众与核心价值' },
  { name: '卖点与证据', weight: 18, desc: '卖点是否具体，并有画面与参数支撑' },
  { name: '视觉层级', weight: 16, desc: '标题、图片、说明和留白是否有节奏' },
  { name: '信任与转化', weight: 15, desc: '保障、背书与行动引导是否降低疑虑' },
  { name: '品牌与适配', weight: 15, desc: '品牌一致性与移动端可读性是否达标' },
]
const storeVisualScoreGuide = [
  { name: '视觉一致性', weight: 20, desc: '多张图片的色彩、字体、背景与版式是否统一' },
  { name: '商品识别', weight: 18, desc: '商品主体与系列差异是否清楚、易于辨认' },
  { name: '图片质量', weight: 17, desc: '清晰度、边缘、材质、光影与细节是否可靠' },
  { name: '类目与平台适配', weight: 15, desc: '信息密度和视觉风格是否符合类目及平台习惯' },
  { name: '品牌系统', weight: 15, desc: '品牌色、字体、图标与文案调性是否稳定' },
  { name: '转化表达', weight: 15, desc: '利益点、卖点、信任信息和行动引导是否清晰' },
]
const fallbackScoreGuides: Record<string, Array<{ name: string; weight: number; desc: string }>> = {
  detail_page: detailPageScoreGuide,
  store_visual: storeVisualScoreGuide,
  ad_creative: [
    { name: '注意力获取', weight: 20, desc: '检查广告画面是否能快速建立明确焦点' },
    { name: '卖点聚焦', weight: 20, desc: '检查核心利益点是否具体、可信且易于理解' },
    { name: '版式可读性', weight: 15, desc: '检查标题、商品和行动信息的层级与留白' },
    { name: '品牌识别', weight: 15, desc: '检查品牌色、Logo 与整体视觉调性是否一致' },
    { name: '平台适配与合规', weight: 15, desc: '检查画面规格、文字与促销表达的平台适配性' },
    { name: '行动驱动', weight: 15, desc: '检查画面是否建立明确且自然的点击或购买动机' },
  ],
  competitor_compare: [
    { name: '商品识别', weight: 18, desc: '对照竞品检查自有商品主体、品类和关键特征是否更易识别' },
    { name: '视觉差异化', weight: 18, desc: '检查构图、色彩、场景与风格是否形成清晰差异' },
    { name: '卖点竞争力', weight: 18, desc: '检查自有素材的核心利益点是否更具体、可信且突出' },
    { name: '信息可读性', weight: 16, desc: '检查标题、商品与辅助信息的层级和移动端可读性' },
    { name: '信任与转化', weight: 15, desc: '检查证据、保障与行动信息是否有效降低购买疑虑' },
    { name: '平台适配', weight: 15, desc: '检查画面规格、信息密度与表达方式是否适合目标平台' },
  ],
  reference_clone_quality: [
    { name: '商品保真', weight: 22, desc: '对照自有商品图检查结构、颜色、材质与识别特征' },
    { name: '版式借鉴', weight: 18, desc: '检查生成结果对参考图构图、留白和信息层级的借鉴质量' },
    { name: '风格一致', weight: 15, desc: '检查色彩、光影、背景氛围与视觉语言是否统一' },
    { name: '内容合规', weight: 18, desc: '检查是否避免复制参考图的 Logo、水印和品牌专属资产' },
    { name: '视觉质量', weight: 15, desc: '检查清晰度、边缘、材质、透视和合成自然度' },
    { name: '商业可用性', weight: 12, desc: '检查结果是否适合目标平台、后续编辑与投放' },
  ],
  video_cover: [
    { name: '首屏吸引力', weight: 22, desc: '检查封面是否能在信息流中快速建立视觉焦点' },
    { name: '主体识别', weight: 20, desc: '检查商品或人物主体在缩略图中是否仍清晰可辨' },
    { name: '信息可读性', weight: 18, desc: '检查标题与卖点在移动端是否简洁、清晰且对比充足' },
    { name: '构图与情绪', weight: 15, desc: '检查构图、色彩、光影与视频主题情绪是否一致' },
    { name: '平台适配', weight: 15, desc: '检查安全区、画面比例和文字位置是否适合目标平台' },
    { name: '品牌一致性', weight: 10, desc: '检查品牌色、Logo 和系列封面语言是否统一' },
  ],
  main_image_prediction: [
    { name: '主体', weight: 24, desc: '检查商品主体的清晰度、占比与识别度' },
    { name: '色彩', weight: 20, desc: '检查配色、对比度与类目氛围的适配性' },
    { name: '构图', weight: 20, desc: '检查重心、留白、视觉路径和缩略图表现' },
    { name: '文字', weight: 16, desc: '检查文字信息的精简程度、层级和可读性' },
    { name: '质感', weight: 20, desc: '检查清晰度、材质、光影与商品细节质量' },
  ],
  ecommerce_page: [
    { name: '平台合规', weight: 15, desc: '检查页面内容与展示形式是否符合目标平台规范' },
    { name: '视觉质量', weight: 20, desc: '检查清晰度、层级、留白、色彩与视觉节奏' },
    { name: '卖点表达', weight: 15, desc: '检查核心卖点是否具体、可信且便于理解' },
    { name: '详情页结构', weight: 20, desc: '检查首屏、场景、参数、证据与保障模块结构' },
    { name: '转化能力', weight: 20, desc: '检查信任信息、利益点和行动引导是否完整' },
    { name: '品牌一致性', weight: 10, desc: '检查品牌色、字体、图标和文案调性是否稳定' },
  ],
}
const fallbackScenarios: AnalysisScenarioConfig[] = [
  {
    code: 'main_image_prediction',
    name: '主图预测',
    description: '预测单张商品主图的点击表现，分析主体、色彩、构图、文字与质感。',
    skill_code: 'main_image_predict',
    task_type: 'main_image_predict',
    score_rule_code: 'default_main_image_prediction',
    source_types: ['image_upload'],
    source_count_min: 1,
    source_count_max: 1,
    recommended_source_count: 1,
    upload_label: '待预测的商品主图',
    report_title: '商品主图表现预测',
  },
  {
    code: 'ad_creative',
    name: '广告创意效果',
    description: '评估广告图、推广图或 Banner 的注意力、卖点聚焦、可读性与转化驱动力。',
    skill_code: 'ad_creative_analyze',
    task_type: 'ad_creative_analyze',
    score_rule_code: 'default_ad_creative_score',
    source_types: ['image_upload'],
    source_count_min: 1,
    source_count_max: 10,
    recommended_source_count: 1,
    upload_label: '广告图、推广图或 Banner',
    report_title: '广告创意效果诊断',
  },
  {
    code: 'detail_page',
    name: '详情页转化力',
    description: '分析详情长图或完整页面截图的结构、证据与转化表达；URL 模式仅接受单个公开图片地址。',
    skill_code: 'detail_page_analyze',
    task_type: 'detail_page_analyze',
    score_rule_code: 'default_detail_page_score',
    source_types: ['image_upload', 'public_url'],
    source_count_min: 1,
    source_count_max: 10,
    recommended_source_count: 1,
    upload_label: '详情长图、完整截图或单个公开图片 URL',
    report_title: '详情页转化诊断',
  },
  {
    code: 'ecommerce_page',
    name: '电商页面综合',
    description: '综合评估电商页面截图的平台适配、视觉质量、卖点、详情结构与转化能力；URL 模式仅接受单个公开图片地址。',
    skill_code: 'ecommerce_page_analyze',
    task_type: 'ecommerce_page_analyze',
    score_rule_code: 'default_ecommerce_page_score',
    source_types: ['image_upload', 'public_url'],
    source_count_min: 1,
    source_count_max: 10,
    recommended_source_count: 1,
    upload_label: '电商页面完整截图或单个公开图片 URL',
    report_title: '电商页面综合诊断',
  },
  {
    code: 'store_visual',
    name: '店铺视觉体系',
    description: '综合检查同一店铺多张商品图、活动图与详情首屏的视觉一致性。',
    skill_code: 'store_image_analyze',
    task_type: 'store_image_analyze',
    score_rule_code: 'default_store_visual_score',
    source_types: ['image_upload'],
    source_count_min: 3,
    source_count_max: 10,
    recommended_source_count: 3,
    upload_label: '同一店铺的商品图、活动图或详情首屏',
    report_title: '店铺视觉体系诊断',
  },
  {
    code: 'competitor_compare',
    name: '竞品视觉对比',
    description: '依次对照自有素材与竞品素材，识别视觉差异、卖点竞争力、信息可读性与平台适配机会。',
    skill_code: 'competitor_compare_analyze',
    task_type: 'competitor_compare_analyze',
    score_rule_code: 'default_competitor_compare_score',
    source_types: ['image_upload'],
    source_count_min: 2,
    source_count_max: 2,
    recommended_source_count: 2,
    source_roles: ['own_material', 'competitor_material'],
    upload_label: '自有素材和竞品素材（按此顺序）',
    report_title: '竞品视觉对比诊断',
  },
  {
    code: 'reference_clone_quality',
    name: '参考仿制质量',
    description: '依次对照自有商品图、参考图与生成结果，评估商品保真、版式借鉴、风格一致与合规性。',
    skill_code: 'reference_clone_analyze',
    task_type: 'reference_clone_analyze',
    score_rule_code: 'default_reference_clone_score',
    source_types: ['image_upload'],
    source_count_min: 3,
    source_count_max: 3,
    recommended_source_count: 3,
    source_roles: ['product_image', 'reference_image', 'generated_result'],
    upload_label: '自有商品图、参考图和生成结果（按此顺序）',
    report_title: '参考仿制质量诊断',
  },
  {
    code: 'video_cover',
    name: '短视频封面',
    description: '评估短视频封面的首屏吸引力、主体识别、信息可读性、构图情绪与平台适配。',
    skill_code: 'video_cover_analyze',
    task_type: 'video_cover_analyze',
    score_rule_code: 'default_video_cover_score',
    source_types: ['image_upload'],
    source_count_min: 1,
    source_count_max: 1,
    recommended_source_count: 1,
    upload_label: '短视频封面或首帧图片',
    report_title: '短视频封面诊断',
  },
]
const legacyScenarios: AnalysisScenarioConfig[] = []
const analysisScenarios = ref<AnalysisScenarioConfig[]>([...fallbackScenarios])
const activeScenarioCode = ref('main_image_prediction')
const scoreRules = ref<ScoreRuleConfig[]>([])
const scoreGuide = ref([...(fallbackScoreGuides.main_image_prediction || detailPageScoreGuide)])
const analysisRuleCode = ref('default_main_image_prediction')
const analysisRuleName = ref('默认主图预测评分')
const analysisRuleTotal = ref(100)

const analysisStages = [
  { label: '素材就绪', description: '上传与安全校验' },
  { label: '模型诊断', description: '视觉理解与协议评分' },
  { label: '报告整理', description: '结构化评分与建议' },
]

const toast = useToast()
const auth = useAuthStore()
const categoryStore = useCategoryStore()
const sourceMode = ref<SourceMode>('upload')
const publicUrl = ref('')
const selectedFiles = ref<File[]>([])
const imagePreviewUrls = ref<string[]>([])
const fileInput = ref<HTMLInputElement | null>(null)
const dragging = ref(false)

const analyzing = ref(false)
const hasResult = ref(false)
const activeTaskId = ref(0)
const activeTaskNo = ref('')
const taskPhase = ref('idle')
const taskSummary = ref('')
const taskProgress = ref(0)
const errorMessage = ref('')
const retryRequiresConfirmation = ref(false)
const retryAcknowledged = ref(false)
const pollingInterrupted = ref(false)
const report = ref<AnalysisReport | null>(null)
const activeSourceLabel = ref('')
const activeReportTitle = ref('')
const activeReportScenarioCode = ref('')
const resultEl = ref<HTMLElement | null>(null)
const historyOpen = ref(false)
const elapsedSeconds = ref(0)
const historyTasks = ref<AnalysisTaskDetail[]>([])
const historyStats = ref<AnalysisHistoryStats>({ total: 0, succeeded: 0, processing: 0, failed: 0, cancelled: 0 })
const historyFilter = ref<HistoryFilter>('all')
const historyPage = ref(1)
const historyMore = ref(false)
const historyLoading = ref(false)
const historyError = ref('')
const openingHistoryId = ref(0)
const reportSection = ref<ReportSection>('summary')
const exportingReport = ref(false)
const analysisWatermark = ref<ReportWatermarkConfig>({ ...DEFAULT_REPORT_WATERMARK })
const showAllCompactActions = ref(false)

let resultCtx: gsap.Context | null = null
let pollTimer: number | undefined
let elapsedTimer: number | undefined
let analysisStartedAt = 0
let runSequence = 0
let pollFailures = 0
let historyRequestSequence = 0

const historyFilters: Array<{ value: HistoryFilter; label: string; count: keyof AnalysisHistoryStats }> = [
  { value: 'all', label: '全部', count: 'total' },
  { value: 'succeeded', label: '已完成', count: 'succeeded' },
  { value: 'processing', label: '进行中', count: 'processing' },
  { value: 'failed', label: '未完成', count: 'failed' },
]
const hasAvailableScenarios = computed(() => analysisScenarios.value.length > 0)
const currentScenario = computed(() => analysisScenarios.value.find((item) => item.code === activeScenarioCode.value) || analysisScenarios.value[0] || fallbackScenarios[0])
const supportsPublicUrl = computed(() => hasAvailableScenarios.value && currentScenario.value.source_types.includes('public_url'))
const supportsMultipleFiles = computed(() => hasAvailableScenarios.value && currentScenario.value.source_count_max > 1)
const usesOrderedImageTiles = computed(() => ['detail_page', 'ecommerce_page'].includes(currentScenario.value.code))
const scenarioReportTitle = computed(() => currentScenario.value.report_title || `${currentScenario.value.name}诊断`)
const reportScenario = computed(() => [...analysisScenarios.value, ...fallbackScenarios, ...legacyScenarios].find((item) => item.code === activeReportScenarioCode.value))
const reportDisplayScenario = computed(() => reportScenario.value || currentScenario.value)
const structureMetaByScenario: Record<string, { label: string; title: string }> = {
  detail_page: { label: '页面结构', title: '详情页结构识别' },
  store_visual: { label: '视觉结构', title: '跨素材视觉结构识别' },
  ad_creative: { label: '广告结构', title: '广告信息层级识别' },
  competitor_compare: { label: '对比结构', title: '自有与竞品视觉差异识别' },
  reference_clone_quality: { label: '对照结构', title: '三图对照与借鉴关系' },
  video_cover: { label: '封面结构', title: '短视频封面结构识别' },
  main_image_prediction: { label: '主图结构', title: '商品主图结构识别' },
  ecommerce_page: { label: '页面结构', title: '电商页面结构识别' },
}
const reportStructureMeta = computed(() => structureMetaByScenario[reportDisplayScenario.value.code] || structureMetaByScenario.detail_page)
const reportStructureLabel = computed(() => reportStructureMeta.value?.label || '内容结构')
const reportStructureTitle = computed(() => reportStructureMeta.value?.title || '内容结构识别')
const reportSections = computed<Array<{ value: ReportSection; label: string; icon: string }>>(() => [
  { value: 'summary', label: '诊断总览', icon: 'i-lucide-layout-dashboard' },
  { value: 'evidence', label: '维度证据', icon: 'i-lucide-list-checks' },
  { value: 'structure', label: reportStructureLabel.value, icon: 'i-lucide-panels-top-left' },
  { value: 'actions', label: '行动清单', icon: 'i-lucide-route' },
])
const scenarioInputGuidanceMap: Record<string, string> = {
  detail_page: '上传 1 至 10 张清晰的详情长图或完整截图；也可提交无需登录的公开图片 URL。',
  store_visual: '建议上传 3 至 10 张同一店铺、不同用途的商品图、活动图或详情首屏，便于比较一致性。',
  ad_creative: '上传 1 至 10 张广告图、推广图或 Banner；多图建议属于同一投放组或创意方向。',
  competitor_compare: '必须按顺序上传 2 张：1. 自有素材；2. 竞品素材。系统只比较当前画面中的可见证据。',
  reference_clone_quality: '必须按顺序上传 3 张：1. 自有商品图；2. 参考图；3. 生成结果。顺序将用于三图对照。',
  video_cover: '上传 1 张实际使用的短视频封面或首帧图片；本协议不评价动态节奏。',
  main_image_prediction: '上传 1 张待预测的商品主图，优先使用实际投放或上架规格。',
  ecommerce_page: '上传 1 至 10 张电商页面完整截图；也可提交无需登录的公开图片 URL。',
}
const scenarioInputGuidance = computed(() => scenarioInputGuidanceMap[currentScenario.value.code] || `请按“${currentScenario.value.upload_label}”准备清晰素材。`)
const scenarioUploadCountHint = computed(() => {
  const scenario = currentScenario.value
  if (scenario.source_count_min === scenario.source_count_max) {
    return scenario.source_count_min === 1
      ? '必须选择 1 张图片。'
      : `必须按顺序选择 ${scenario.source_count_min} 张图片。`
  }
  return scenario.recommended_source_count > scenario.source_count_min
    ? `建议选择 ${scenario.recommended_source_count} 至 ${scenario.source_count_max} 张图片。`
    : `可选择 ${scenario.source_count_min} 至 ${scenario.source_count_max} 张图片。`
})
const sourceRoleLabels: Record<string, string> = {
  product_image: '自有商品图',
  reference_image: '参考图',
  generated_result: '生成结果',
  own_material: '自有素材',
  competitor_material: '竞品素材',
}
const scenarioMaterialTip = computed(() => ({
  detail_page: '优先上传文字与模块清晰可见的详情长图。',
  store_visual: '优先上传同一店铺且用途不同的 3 至 10 张清晰图片。',
  ad_creative: '优先上传实际投放规格的广告图、推广图或 Banner。',
  competitor_compare: '严格按“自有素材 → 竞品素材”选择 2 张，不要混用不同商品或不同平台规格。',
  reference_clone_quality: '严格按“自有商品图 → 参考图 → 生成结果”选择 3 张。',
  video_cover: '只上传 1 张短视频封面或首帧，不代替动态视频分析。',
  main_image_prediction: '只上传 1 张待上架或投放的完整商品主图。',
  ecommerce_page: '优先上传页面模块完整、文字清晰的电商页面截图。',
} as Record<string, string>)[currentScenario.value.code] || `请上传清晰的${currentScenario.value.upload_label}。`)
const imagePreparationHint = computed(() => usesOrderedImageTiles.value
  ? '超限长图会按从上到下的顺序安全切片；每个切片仍严格遵守 10MB、8192 边长与 1600 万像素限制。'
  : '超限图片会等比缩放并安全压缩为一个 JPEG；每次选择始终对应一个语义来源。')
const oversizedSourceHint = computed(() => usesOrderedImageTiles.value
  ? '原图最大 100MB；符合大小要求的超限长图会在浏览器内按顺序安全切片。'
  : '原图最大 100MB；符合大小要求的超限图片会等比缩放并压缩为一个安全 JPEG，不会拆成多个来源。')

function scenarioSourceCountLabel(scenario: AnalysisScenarioConfig): string {
  return scenario.source_count_min === scenario.source_count_max
    ? `${scenario.source_count_min} 张`
    : `${scenario.source_count_min}–${scenario.source_count_max} 张`
}

function onScenarioKeydown(event: KeyboardEvent, currentIndex: number) {
  const scenarioCount = analysisScenarios.value.length
  if (!scenarioCount) return

  let nextIndex = currentIndex
  if (event.key === 'ArrowRight' || event.key === 'ArrowDown') nextIndex = (currentIndex + 1) % scenarioCount
  else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') nextIndex = (currentIndex - 1 + scenarioCount) % scenarioCount
  else if (event.key === 'Home') nextIndex = 0
  else if (event.key === 'End') nextIndex = scenarioCount - 1
  else return

  event.preventDefault()
  activeScenarioCode.value = analysisScenarios.value[nextIndex]?.code || activeScenarioCode.value
  void nextTick(() => {
    const picker = (event.currentTarget as HTMLElement | null)?.closest('[data-analysis-scenario-picker]')
    picker?.querySelectorAll<HTMLButtonElement>('[data-analysis-scenario-option]')[nextIndex]?.focus()
  })
}

const standaloneNumberingPattern = /^(?:第\s*)?(?:\(?\d{1,3}\)?|[一二三四五六七八九十百]+)\s*[.)、:：-]?$/
const leadingNumberingPattern = /^(?:(?:第\s*)?(?:\d{1,3}|[一二三四五六七八九十百]+)\s*[.)、:：]|\((?:\d{1,3}|[一二三四五六七八九十百]+)\))\s*/

function cleanReportItems(items: string[]): string[] {
  const seen = new Set<string>()
  return items.reduce<string[]>((result, rawItem) => {
    const rawText = String(rawItem || '').replace(/\s+/g, ' ').trim()
    if (!rawText || standaloneNumberingPattern.test(rawText)) return result

    const text = rawText.replace(leadingNumberingPattern, '').trim()
    if (!text || standaloneNumberingPattern.test(text)) return result

    const fingerprint = text.toLocaleLowerCase().replace(/[\s，。、；;:：.!！?？-]/g, '')
    if (!fingerprint || seen.has(fingerprint)) return result
    seen.add(fingerprint)
    result.push(text)
    return result
  }, [])
}

const structureItems = computed(() => cleanReportItems(report.value?.structureSummary || []))
const structureDetails = computed(() => (report.value?.structureDetails || []).filter((item) => item.title || item.evidence || item.assessment))
const scoreDimensions = computed(() =>
  (report.value?.dimensions || []).map((item) => ({
    label: item.name,
    value: Math.max(
      0,
      Math.min(100, Math.round(item.weight > 0 && item.score <= item.weight ? (item.score / item.weight) * 100 : item.score)),
    ),
    score: item.score,
    weight: item.weight,
    comment: item.comment,
    evidence: item.evidence,
    confidence: item.confidence,
  })),
)
const summaryDimensions = computed(() => scoreDimensions.value.slice(0, 6))
const hiddenSummaryDimensionCount = computed(() => Math.max(0, scoreDimensions.value.length - summaryDimensions.value.length))
const scoreMeta = computed(() => report.value?.scoreMeta)
const scoreTrusted = computed(() => Boolean(scoreMeta.value?.trusted))
const reportRuleName = computed(() => scoreMeta.value?.ruleName || analysisRuleName.value)
const configuredScoreTotal = computed(() => Math.max(1, scoreMeta.value?.configuredTotal || 100))
const overallScore = computed(() => Math.max(0, report.value?.totalScore || 0))
const overallScoreText = computed(() => {
  if (!scoreTrusted.value) return '—'
  return Number.isInteger(overallScore.value) ? String(overallScore.value) : overallScore.value.toFixed(1)
})
const overallScorePercent = computed(() => scoreTrusted.value
  ? Math.max(0, Math.min(100, Math.round((overallScore.value / configuredScoreTotal.value) * 100)))
  : 0)
const scoreScaleText = computed(() => scoreTrusted.value
  ? `/ ${configuredScoreTotal.value}`
  : '未校验')
const suggestions = computed(() => cleanReportItems(report.value?.optimizationAdvice || []))
const risks = computed(() => cleanReportItems(report.value?.riskSummary || []))
const reusePrompt = computed(() => report.value?.clonePrompt || '')
const negativePrompt = computed(() => report.value?.negativePrompt || '')
const actionItems = computed<ReportActionView[]>(() => {
  const structured = report.value?.optimizationActions || []
  if (structured.length) {
    const seen = new Set<string>()
    return structured.reduce<ReportActionView[]>((result, item, index) => {
      const suggestion = String(item.action || '').replace(/\s+/g, ' ').trim()
      if (!suggestion) return result
      const fingerprint = suggestion.toLocaleLowerCase().replace(/[\s，。、；;:：.!！?？-]/g, '')
      if (!fingerprint || seen.has(fingerprint)) return result
      seen.add(fingerprint)
      result.push({
        priority: `P${item.priority || index + 1}`,
        title: String(item.title || '').trim(),
        issue: String(item.issue || '').replace(/\s+/g, ' ').trim(),
        suggestion,
        evidence: String(item.evidence || '').replace(/\s+/g, ' ').trim(),
        verification: String(item.verification || '').replace(/\s+/g, ' ').trim(),
        requiresVerification: item.requiresVerification,
      })
      return result
    }, [])
  }
  return suggestions.value.map((suggestion, index) => ({
    priority: `P${index + 1}`,
    title: '',
    issue: '',
    suggestion,
    evidence: '',
    verification: '',
    requiresVerification: false,
  }))
})
const riskItems = computed(() => report.value?.risks?.length
  ? report.value.risks.filter((item) => item.issue || item.evidence)
  : risks.value.map((issue) => ({ level: '' as const, issue, evidence: '' })))
const strongestDimensions = computed(() => scoreTrusted.value
  ? [...scoreDimensions.value].sort((a, b) => b.value - a.value).slice(0, 2)
  : [])
const weakestDimensions = computed(() => scoreTrusted.value
  ? [...scoreDimensions.value].sort((a, b) => a.value - b.value).slice(0, 2)
  : [])
const priorityActions = computed(() => actionItems.value.slice(0, 3))
const compactActions = computed(() => showAllCompactActions.value ? actionItems.value : actionItems.value.slice(0, 4))
const confirmedHighlights = computed(() => {
  if (scoreTrusted.value) {
    return strongestDimensions.value.map((item) => ({ title: item.label, detail: item.comment || `相对得分 ${item.value}%` }))
  }
  if (structureDetails.value.length) {
    return structureDetails.value.slice(0, 2).map((item) => ({ title: item.title, detail: item.evidence || item.assessment }))
  }
  return structureItems.value.slice(0, 2).map((item) => ({ title: '可见内容', detail: item }))
})
const scoreVerdict = computed(() => {
  if (!scoreTrusted.value) {
    const status = scoreMeta.value?.status
    if (status === 'insufficient_evidence') return {
      label: '证据不足，暂不评分',
      description: scoreMeta.value?.notice || '至少一个必选维度无法从当前素材判断；请补充对应素材后重新分析。',
    }
    if (status === 'invalid_provider_schema') return {
      label: '结果结构未通过校验',
      description: scoreMeta.value?.notice || '模型结果没有完整满足评分协议；以下只保留可见证据和待核实建议。',
    }
    return {
      label: '旧版评分未校验',
      description: scoreMeta.value?.notice || '该结果未按当前评分规则由服务端重算；以下只保留可见证据和建议。',
    }
  }
  if (overallScorePercent.value >= 85) return { label: '表现稳健', description: '素材基础完整，建议围绕低分维度做小步迭代。' }
  if (overallScorePercent.value >= 70) return { label: '基础良好', description: '主要信息已建立，但关键说服链路仍有明确提升空间。' }
  if (overallScorePercent.value >= 55) return { label: '有待补强', description: '部分核心信息已可识别，建议优先补齐低分维度与可见证据。' }
  return { label: '优先重构', description: '当前素材中的信息与说服链路较弱，建议按优先级分步调整。' }
})
const scoreArcStyle = computed(() => ({ '--analysis-score': `${overallScorePercent.value * 3.6}deg` }))
const dimensionReportTitle = computed(() => scoreTrusted.value ? '规则维度评分与判断依据' : '维度证据参考（不生成分值排名）')
const canAnalyze = computed(() => hasAvailableScenarios.value && (sourceMode.value === 'upload'
  ? selectedFiles.value.length >= currentScenario.value.source_count_min && selectedFiles.value.length <= currentScenario.value.source_count_max
  : supportsPublicUrl.value && Boolean(publicImageUrl(publicUrl.value.trim()))))
const fileSizeLabel = computed(() => selectedFiles.value.length
  ? formatFileSize(selectedFiles.value.reduce((total, file) => total + file.size, 0))
  : '')
const sourceLabel = computed(() => sourceMode.value === 'upload'
  ? `上传${currentScenario.value.upload_label}`
  : '公开图片地址')
const reportSourceLabel = computed(() => activeSourceLabel.value || sourceLabel.value)
const statusTitle = computed(() => {
  if (taskPhase.value === 'uploading') return '正在安全上传分析素材'
  if (taskPhase.value === 'skill_resolved') return '评分规则与分析模型已匹配'
  if (taskPhase.value === 'creating') return '正在创建分析任务'
  if (taskPhase.value === 'queued') return '任务已进入分析队列'
  if (taskPhase.value === 'status_check') return '正在重新查询任务状态'
  if (taskPhase.value === 'submitting') return '正在发送素材并等待供应商响应'
  if (taskPhase.value === 'processing') return 'AI 正在逐维诊断素材'
  if (['persisting', 'persist_retry'].includes(taskPhase.value)) return '正在整理评分报告'
  if (taskPhase.value === 'retry_wait') return '本次请求未完成，正在等待重试'
  if (taskPhase.value === 'fallback_queued') return '正在切换备用分析能力'
  return '分析任务执行中'
})
const statusDescription = computed(() => {
  if (taskPhase.value === 'uploading') return taskSummary.value || '正在浏览器内检查图片尺寸并安全准备素材，尚未调用视觉模型。'
  if (taskPhase.value === 'creating') return '素材已经准备完成，正在校验额度与任务配置，尚未进入供应商调用。'
  if (['skill_resolved', 'queued'].includes(taskPhase.value)) return '任务已经入队，正在等待分析执行器接管。'
  if (taskPhase.value === 'status_check') return '正在继续查询原任务，不会创建新的供应商请求。'
  if (taskPhase.value === 'submitting') return '正在发送素材并等待供应商响应，目前尚未确认供应商已经接收。'
  if (taskPhase.value === 'processing') return '供应商已接收任务，正在执行视觉理解与逐维分析。'
  if (taskPhase.value === 'persisting') return '模型结果已经返回，正在校验并保存结构化评分报告。'
  if (taskPhase.value === 'persist_retry') return '模型结果已经返回，报告保存暂未完成，执行器正在重试。'
  if (taskPhase.value === 'retry_wait') return '本次请求未完成，执行器正在按既定策略等待下一次尝试。'
  if (taskPhase.value === 'fallback_queued') return '当前分析能力未完成请求，正在切换备用模型或接口。'
  return taskSummary.value || `${sourceLabel.value}已进入处理流程。`
})
const statusHelp = computed(() => {
  if (['skill_resolved', 'queued'].includes(taskPhase.value)) {
    return elapsedSeconds.value >= 180
      ? '任务仍在队列中；请勿重复提交。如长时间没有进展，请联系管理员检查分析执行器状态。'
      : '系统每 3 秒自动查询一次；排队期间无需刷新页面或重复提交。'
  }
  if (taskPhase.value === 'uploading') {
    return usesOrderedImageTiles.value
      ? '切片与上传均按页面从上到下的顺序执行，原始长图不会直接绕过服务端限制。'
      : '每张所选图片始终保持为一个语义来源；超限时仅等比缩放并安全压缩，不会拆分来源。'
  }
  return ''
})
const analysisPreviewUrl = computed(() => imagePreviewUrls.value[0]
  || (sourceMode.value === 'url' ? publicImageUrl(publicUrl.value.trim()) || '' : ''))
const hasDeterminateProgress = computed(() => taskProgress.value > 0 && taskProgress.value < 100)
const statusProgressLabel = computed(() => {
  if (hasDeterminateProgress.value) return `后端执行进度 ${taskProgress.value}%`
  if (taskPhase.value === 'queued' || taskPhase.value === 'skill_resolved') return '正在等待执行器接管'
  if (taskPhase.value === 'uploading') return '正在准备与上传素材'
  if (taskPhase.value === 'creating') return '正在校验任务与额度'
  return '当前阶段持续进行中'
})
const statusWorkItems = computed(() => {
  if (['uploading', 'creating'].includes(taskPhase.value)) {
    return [
      { label: '原图安全检查', state: taskPhase.value === 'creating' ? 'done' : 'active' },
      { label: '任务配置校验', state: taskPhase.value === 'creating' ? 'active' : 'pending' },
      { label: 'AI 视觉分析', state: 'pending' },
    ]
  }
  if (['persisting', 'persist_retry'].includes(taskPhase.value)) {
    return [
      { label: '模型分析返回', state: 'done' },
      { label: '评分协议校验', state: 'done' },
      { label: '保存结构化报告', state: 'active' },
    ]
  }
  return [
    { label: '素材与规则就绪', state: 'done' },
    { label: ['skill_resolved', 'queued'].includes(taskPhase.value) ? '执行器排队' : '逐维证据诊断', state: 'active' },
    { label: '生成行动建议', state: 'pending' },
  ]
})

function fallbackGuideForScenario(code: string) {
  return fallbackScoreGuides[code] || detailPageScoreGuide
}

const fallbackRuleNames: Record<string, string> = {
  default_detail_page_score: '详情页转化力评分',
  default_store_visual_score: '店铺视觉体系评分',
  default_ad_creative_score: '广告创意效果评分',
  default_competitor_compare_score: '竞品视觉对比评分',
  default_reference_clone_score: '参考仿制质量评分',
  default_video_cover_score: '短视频封面评分',
  default_main_image_prediction: '默认主图预测评分',
  default_ecommerce_page_score: '默认电商页面评分',
}

function promptForScenario(code: string): string {
  const prompts: Record<string, string> = {
    detail_page: '请仅输出评分协议要求的 JSON 对象。按规则逐维打分，所有结论必须引用详情页中的可见证据，不得虚构页面内容或转化数据。',
    store_visual: '请综合比较全部店铺图片，只输出评分协议要求的 JSON 对象。区分跨图片一致性问题与单图异常，所有结论必须引用可见证据。',
    ad_creative: '请综合分析全部广告素材，只输出评分协议要求的 JSON 对象。所有创意、卖点、品牌与合规判断必须引用画面可见证据。',
    competitor_compare: '请严格按顺序对照自有素材和竞品素材，只输出评分协议要求的 JSON 对象。仅比较画面可见的视觉、卖点与信息表达，不得虚构销量、点击率或市场份额。',
    reference_clone_quality: '请严格按顺序对照自有商品图、参考图和生成结果，只输出评分协议要求的 JSON 对象。区分商品保真、通用设计借鉴和受保护资产复制。',
    video_cover: '请仅依据上传的短视频封面或首帧，输出评分协议要求的 JSON 对象。不得推断画面外的动态节奏、播放量或转化数据。',
    main_image_prediction: '请仅依据单张商品主图的可见证据，输出评分协议要求的 JSON 对象。点击表现只能作为视觉预测，不得虚构实际 CTR 数据。',
    ecommerce_page: '请仅输出评分协议要求的 JSON 对象。综合检查平台适配、视觉质量、卖点、详情结构与转化能力，所有结论必须引用可见证据。',
  }
  return prompts[code] || prompts.detail_page || ''
}

function applyAnalysisRule() {
  const scenario = analysisScenarios.value.find((item) => item.code === activeScenarioCode.value) || analysisScenarios.value[0]
  if (!scenario) {
    analysisRuleCode.value = ''
    analysisRuleName.value = ''
    analysisRuleTotal.value = 0
    scoreGuide.value = []
    return
  }
  const rule = scoreRules.value.find((item) => item.code === scenario.score_rule_code)
  const dimensions = Array.isArray(rule?.dimensions) ? rule.dimensions.filter((item) => item.code && item.name && item.weight > 0) : []
  const total = dimensions.reduce((sum, item) => sum + Number(item.weight || 0), 0)
  analysisRuleCode.value = scenario.score_rule_code
  analysisRuleName.value = rule?.name || scenario.rule_name || fallbackRuleNames[scenario.score_rule_code] || scenario.name
  analysisRuleTotal.value = Number(rule?.total_score || scenario.rule_total_score || 100)
  if (!rule || !dimensions.length || total !== Number(rule.total_score || 0)) {
    scoreGuide.value = [...fallbackGuideForScenario(scenario.code)]
    return
  }
  scoreGuide.value = dimensions.map((item) => ({
    name: item.name,
    weight: Number(item.weight),
    desc: item.criteria || '按当前后台评分规则检查该维度的可见证据',
  }))
}

async function loadAnalysisConfig() {
  try {
    const config = await loadPublicContent()
    scoreRules.value = config.score_rules || []
    const remoteScenarios = Array.isArray(config.analysis_scenarios)
      ? config.analysis_scenarios.filter((item) => item.code && item.skill_code && item.task_type && item.score_rule_code && item.source_types?.length)
      : []
    // The server is the source of truth. The fallback catalog is only for an
    // unavailable/older API; mapping over it here used to discard item 9+.
    analysisScenarios.value = remoteScenarios.length ? remoteScenarios : [...fallbackScenarios]
    analysisWatermark.value = normalizeReportWatermark(config.analysis_watermark)
    if (!analysisScenarios.value.some((item) => item.code === activeScenarioCode.value)) {
      activeScenarioCode.value = analysisScenarios.value[0]?.code || ''
    }
    applyAnalysisRule()
  } catch {
    scoreRules.value = []
    analysisWatermark.value = { ...DEFAULT_REPORT_WATERMARK }
    analysisScenarios.value = [...fallbackScenarios]
    if (!analysisScenarios.value.some((item) => item.code === activeScenarioCode.value)) {
      activeScenarioCode.value = analysisScenarios.value[0]?.code || 'main_image_prediction'
    }
    applyAnalysisRule()
  }
}
const currentStageIndex = computed(() => {
  if (['uploading', 'creating'].includes(taskPhase.value)) return 0
  if (['persisting', 'persist_retry'].includes(taskPhase.value)) return 2
  return 1
})
const elapsedLabel = computed(() => {
  const minutes = Math.floor(elapsedSeconds.value / 60)
  const seconds = elapsedSeconds.value % 60
  return minutes > 0 ? `${minutes} 分 ${String(seconds).padStart(2, '0')} 秒` : `${seconds} 秒`
})

function stageState(index: number): 'done' | 'active' | 'pending' {
  if (index < currentStageIndex.value) return 'done'
  return index === currentStageIndex.value ? 'active' : 'pending'
}

function dimensionStatus(value: number): string {
  if (value >= 85) return '稳健'
  if (value >= 70) return '良好'
  if (value >= 55) return '待补强'
  return '优先优化'
}

function formatFileSize(bytes: number): string {
  if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

function publicImageUrl(value: string): string | null {
  try {
    const url = new URL(value)
    return ['http:', 'https:'].includes(url.protocol) ? url.toString() : null
  } catch {
    return null
  }
}

function openFilePicker() {
  if (!analyzing.value) fileInput.value?.click()
}

function revokePreviewUrls() {
  imagePreviewUrls.value.forEach((url) => {
    if (url.startsWith('blob:')) URL.revokeObjectURL(url)
  })
  imagePreviewUrls.value = []
}

function clearSelectedFile() {
  revokePreviewUrls()
  selectedFiles.value = []
  if (fileInput.value) fileInput.value.value = ''
}

function acceptFiles(input: File[] | undefined) {
  if (!input?.length) return
  const candidates = input
  const invalidType = candidates.some((file) => !ACCEPTED_IMAGE_TYPES.has(file.type))
  if (invalidType) {
    toast.add({ title: '仅支持 JPG、PNG 或 WebP 图片', icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  const invalidSize = candidates.some((file) => file.size <= 0 || file.size > ANALYSIS_SOURCE_MAX_BYTES)
  if (invalidSize) {
    toast.add({ title: '每张原图大小需在 100MB 以内', description: oversizedSourceHint.value, icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  if (candidates.length > currentScenario.value.source_count_max) {
    toast.add({ title: `最多选择 ${currentScenario.value.source_count_max} 张图片`, icon: 'i-lucide-circle-alert', color: 'warning' })
    return
  }
  revokePreviewUrls()
  selectedFiles.value = candidates
  imagePreviewUrls.value = candidates.map((file) => URL.createObjectURL(file))
  if (!retryRequiresConfirmation.value && !pollingInterrupted.value) errorMessage.value = ''
}

function onFileInput(event: Event) {
  acceptFiles(Array.from((event.target as HTMLInputElement).files || []))
}

function onDrop(event: DragEvent) {
  dragging.value = false
  if (!analyzing.value) acceptFiles(Array.from(event.dataTransfer?.files || []))
}

function resetRunState() {
  window.clearTimeout(pollTimer)
  stopElapsedTimer()
  resultCtx?.revert()
  resultCtx = null
  hasResult.value = false
  report.value = null
  activeSourceLabel.value = ''
  activeReportTitle.value = ''
  activeReportScenarioCode.value = ''
  activeTaskId.value = 0
  activeTaskNo.value = ''
  taskSummary.value = ''
  taskProgress.value = 0
  taskPhase.value = 'idle'
  errorMessage.value = ''
  retryRequiresConfirmation.value = false
  retryAcknowledged.value = false
  pollingInterrupted.value = false
  pollFailures = 0
}

function startElapsedTimer() {
  stopElapsedTimer()
  analysisStartedAt = Date.now()
  elapsedSeconds.value = 0
  elapsedTimer = window.setInterval(() => {
    elapsedSeconds.value = Math.max(0, Math.floor((Date.now() - analysisStartedAt) / 1000))
  }, 1000)
}

function stopElapsedTimer() {
  window.clearInterval(elapsedTimer)
  elapsedTimer = undefined
}

async function analyze() {
  if (analyzing.value) return
  if (!hasAvailableScenarios.value || !analysisScenarios.value.length) {
    toast.add({
      title: '当前租户暂无可用分析协议',
      description: '请联系管理员启用分析协议后再提交。',
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }
  if (pollingInterrupted.value && activeTaskId.value) {
    toast.add({
      title: '请先继续查询原任务',
      description: '原任务可能仍在后台执行，当前不会创建新的分析任务。',
      icon: 'i-lucide-search',
      color: 'warning',
    })
    return
  }
  if (retryRequiresConfirmation.value && !retryAcknowledged.value) {
    toast.add({
      title: '请先确认供应商结果',
      description: '结果未知时直接重提可能产生重复调用或费用，请先勾选右侧风险确认。',
      icon: 'i-lucide-triangle-alert',
      color: 'warning',
    })
    return
  }
  if (!auth.token) {
    auth.openLogin()
    toast.add({ title: '请先登录后再提交分析', icon: 'i-lucide-log-in', color: 'warning' })
    return
  }

  const scenario = currentScenario.value
  const sourceFiles = [...selectedFiles.value]
  const urlSource = publicImageUrl(publicUrl.value.trim())
  if (sourceMode.value === 'upload' && (sourceFiles.length < scenario.source_count_min || sourceFiles.length > scenario.source_count_max)) {
    const countMessage = scenario.source_count_min === scenario.source_count_max
      ? `当前协议必须上传 ${scenario.source_count_min} 张图片`
      : `当前协议需要 ${scenario.source_count_min} 至 ${scenario.source_count_max} 张图片`
    toast.add({ title: countMessage, description: scenarioInputGuidance.value, icon: 'i-lucide-image-up', color: 'warning' })
    return
  }
  if (sourceMode.value === 'url' && (!supportsPublicUrl.value || !urlSource)) {
    toast.add({
      title: '请输入公开可访问的图片地址',
      description: '暂不支持直接抓取需要登录、验证码或 Cookie 的商品页面。',
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }

  resetRunState()
  activeSourceLabel.value = sourceLabel.value
  analyzing.value = true
  taskPhase.value = sourceMode.value === 'upload' ? 'uploading' : 'creating'
  taskSummary.value = sourceMode.value === 'upload'
    ? (usesOrderedImageTiles.value
        ? '正在读取图片尺寸并检查是否需要按顺序安全切片。'
        : '正在读取图片尺寸并检查是否需要等比缩放与安全压缩。')
    : ''
  startElapsedTimer()
  const run = ++runSequence

  try {
    let sourceType: 'public_url' | 'image_upload' = 'public_url'
    let sourceUrl = urlSource || ''
    let sourceName = `${scenario.code}-reference`

    const uploadedSources: Array<{
      source_type: 'image_upload'
      source_url: string
      file_url: string
      file_name: string
      source_role?: string
    }> = []

    if (sourceMode.value === 'upload' && sourceFiles.length) {
      const preparedSources: Array<Awaited<ReturnType<typeof prepareAnalysisImageSources>>[number] & { sourceRole?: string }> = []
      for (const [sourceIndex, sourceFile] of sourceFiles.entries()) {
        const prepared = ['detail_page', 'ecommerce_page'].includes(scenario.code)
          ? await prepareAnalysisImageSources(sourceFile, { allowTiles: true })
          : await prepareAnalysisImageSources(sourceFile, { preserveSingleSource: true })
        preparedSources.push(...prepared.map((item) => ({ ...item, sourceRole: scenario.source_roles?.[sourceIndex] })))
        if (run !== runSequence) return
      }
      if (preparedSources.length > scenario.source_count_max) {
        throw new Error(`图片安全处理后共有 ${preparedSources.length} 个来源，超过当前协议最多 ${scenario.source_count_max} 个来源的限制`)
      }
      activeSourceLabel.value = usesOrderedImageTiles.value && preparedSources.length > sourceFiles.length
        ? `${sourceLabel.value}（按顺序安全切分为 ${preparedSources.length} 段）`
        : `${sourceLabel.value}（${sourceFiles.length} 个语义来源）`
      for (const [index, prepared] of preparedSources.entries()) {
        taskSummary.value = preparedSources.length > 1
          ? `正在上传第 ${index + 1} / ${preparedSources.length} 个分析来源。`
          : (prepared.transformed
              ? (usesOrderedImageTiles.value
                  ? '图片已完成安全切片或压缩，正在按顺序上传。'
                  : '图片已等比缩放并安全压缩为一个 JPEG，正在上传。')
              : '图片已通过尺寸检查，正在安全上传。')
        const uploaded = await uploadAnalysisImage(prepared.file, auth.token)
        if (run !== runSequence) return
        uploadedSources.push({
          source_type: 'image_upload',
          source_url: '',
          file_url: uploaded.storagePath,
          file_name: uploaded.fileName || prepared.file.name,
          source_role: prepared.sourceRole,
        })
      }
      const uploaded = uploadedSources[0]
      sourceType = 'image_upload'
      sourceUrl = uploaded.file_url
      sourceName = uploaded.file_name
    }

    taskPhase.value = 'creating'
    const created = await createAnalysisTask({
      skill_code: scenario.skill_code,
      task_type: scenario.task_type,
      source_type: sourceType,
      // sources 是分析素材的唯一规范列表；不要重复发送顶层兼容地址，否则
      // 10 张上传图会在服务端原始条目安全计数中变成 11 张。
      sources: sourceType === 'image_upload' ? uploadedSources : [{
          source_type: sourceType,
          source_url: sourceUrl,
          file_url: sourceUrl,
          file_name: sourceName,
        }],
      source_roles: scenario.source_roles,
      industry_code: categoryStore.current.industry || '',
      language_code: 'zh',
      score_rule_code: scenario.score_rule_code,
      prompt: promptForScenario(scenario.code),
    }, auth.token)
    if (run !== runSequence) return
    activeTaskId.value = created.task_id
    activeTaskNo.value = created.task_no
    taskPhase.value = created.phase || 'skill_resolved'
    taskProgress.value = 0
    taskSummary.value = created.message || ''
    await pollTask(run)
  } catch (error) {
    if (run !== runSequence) return
    finishWithError(error instanceof Error ? error.message : '分析任务提交失败')
  }
}

async function pollTask(run: number) {
  if (!activeTaskId.value || run !== runSequence) return
  try {
    const task = await loadAnalysisTask(activeTaskId.value, auth.token)
    if (run !== runSequence) return
    pollFailures = 0
    taskPhase.value = task.phase || task.status
    taskProgress.value = task.progress
    taskSummary.value = task.summary || taskSummary.value
    if (task.status === 'succeeded') {
      if (!task.report) {
        finishWithError('分析任务已完成，但后端没有返回可展示的评分报告')
        return
      }
      report.value = task.report
      activeReportTitle.value = scenarioReportTitle.value
      activeReportScenarioCode.value = currentScenario.value.code
      reportSection.value = 'summary'
      showAllCompactActions.value = false
      activeTaskId.value = 0
      analyzing.value = false
      hasResult.value = true
      taskPhase.value = 'succeeded'
      taskProgress.value = 100
      stopElapsedTimer()
      await nextTick()
      playResultIntro()
      void loadHistory(true)
      toast.add({ title: `${currentScenario.value.name}分析完成`, description: task.summary || '评分报告已生成', icon: 'i-lucide-circle-check', color: 'success' })
      return
    }
    if (['failed', 'cancelled'].includes(task.status)) {
      finishWithError(task.failReason || task.summary || (task.status === 'cancelled' ? '任务已取消' : '分析失败'))
      return
    }
    pollTimer = window.setTimeout(() => void pollTask(run), 3000)
  } catch {
    if (run !== runSequence) return
    pollFailures += 1
    if (pollFailures >= 4) {
      pausePolling()
      return
    }
    pollTimer = window.setTimeout(() => void pollTask(run), 5000)
  }
}

function finishWithError(message: string) {
  const friendlyMessage = friendlyAnalysisError(message)
  analyzing.value = false
  activeTaskId.value = 0
  taskPhase.value = 'failed'
  errorMessage.value = friendlyMessage
  retryRequiresConfirmation.value = submissionResultUnknown(message)
  retryAcknowledged.value = false
  pollingInterrupted.value = false
  stopElapsedTimer()
  toast.add({ title: '分析任务未完成', description: friendlyMessage, icon: 'i-lucide-circle-alert', color: 'error' })
}

function friendlyAnalysisError(message: string): string {
  const timeout = message.match(/Operation timed out after\s+(\d+)\s+milliseconds/i)
  if (timeout) {
    const seconds = Math.max(1, Math.round(Number(timeout[1]) / 1000))
    return `连接在等待 ${seconds} 秒后超时，供应商是否已经处理未知。为避免重复计费，请稍后确认后再重新提交。`
  }
  return message
}

function submissionResultUnknown(message: string): boolean {
  return /submission_unknown|结果未知|Operation timed out/i.test(message)
}

function pausePolling() {
  analyzing.value = false
  taskPhase.value = 'status_check_paused'
  pollingInterrupted.value = true
  errorMessage.value = '暂时无法取得任务状态，原任务可能仍在后台执行。请继续查询原任务，不要重新提交。'
  toast.add({
    title: '任务状态查询暂时中断',
    description: '这不代表任务失败；继续查询不会创建新的供应商请求。',
    icon: 'i-lucide-wifi-off',
    color: 'warning',
  })
}

function resumePolling() {
  if (!activeTaskId.value) return
  pollingInterrupted.value = false
  errorMessage.value = ''
  analyzing.value = true
  taskPhase.value = 'status_check'
  pollFailures = 0
  void pollTask(runSequence)
}

async function cancelAnalysis() {
  const id = activeTaskId.value
  if (!id) return
  try {
    await cancelAnalysisTask(id, auth.token)
    runSequence += 1
    window.clearTimeout(pollTimer)
    analyzing.value = false
    activeTaskId.value = 0
    taskPhase.value = 'cancelled'
    taskProgress.value = 0
    taskSummary.value = '任务已取消，预占的分析额度将按后端规则释放。'
    pollingInterrupted.value = false
    stopElapsedTimer()
    void loadHistory(true)
    toast.add({ title: '分析任务已取消', icon: 'i-lucide-circle-check', color: 'success' })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '取消分析任务失败', color: 'error' })
  }
}

function historyStatusMeta(status: string) {
  const normalized = String(status || '').toLowerCase()
  if (['succeeded', 'success', 'completed'].includes(normalized)) return { label: '已完成', tone: 'success', icon: 'i-lucide-circle-check' }
  if (normalized === 'failed') return { label: '未完成', tone: 'error', icon: 'i-lucide-circle-x' }
  if (normalized === 'cancelled') return { label: '已取消', tone: 'neutral', icon: 'i-lucide-ban' }
  return { label: '进行中', tone: 'warning', icon: 'i-lucide-loader-circle' }
}

function historySourceText(task: AnalysisTaskDetail): string {
  return task.sourceType === 'public_url' ? '公开图片 URL' : '上传图片'
}

function historyScenario(task: AnalysisTaskDetail): AnalysisScenarioConfig | undefined {
  return [...analysisScenarios.value, ...fallbackScenarios, ...legacyScenarios].find((item) => (
    item.skill_code === task.skillCode
    || item.task_type === task.taskType
    || item.score_rule_code === task.scoreRuleCode
  ))
}

function historyScenarioText(task: AnalysisTaskDetail): string {
  return historyScenario(task)?.name || task.taskType || '素材分析'
}

function historyRuleText(task: AnalysisTaskDetail): string {
  return scoreRules.value.find((item) => item.code === task.scoreRuleCode)?.name
    || historyScenario(task)?.rule_name
    || fallbackRuleNames[task.scoreRuleCode]
    || task.scoreRuleCode
    || '未记录评分规则'
}

function historyScoreText(task: AnalysisTaskDetail): string {
  if (!task.report) return '暂无报告'
  if (!task.report.scoreMeta.trusted) {
    if (task.report.scoreMeta.status === 'insufficient_evidence') return '证据不足，暂不评分'
    if (task.report.scoreMeta.status === 'invalid_provider_schema') return '结果结构未通过校验'
    return '旧版分值未校验'
  }
  const score = Number.isInteger(task.report.totalScore) ? String(task.report.totalScore) : task.report.totalScore.toFixed(1)
  return `${score} / ${task.report.scoreMeta.configuredTotal}`
}

async function saveReportImage() {
  if (!report.value || exportingReport.value) return
  exportingReport.value = true
  try {
    const exportResult = await exportReportImage({
      fileName: `${activeReportTitle.value || '分析报告'}-${activeTaskNo.value || new Date().toISOString().slice(0, 10)}`,
      title: activeReportTitle.value || scenarioReportTitle.value || '素材分析报告',
      trusted: scoreTrusted.value,
      scoreText: overallScoreText.value,
      scoreScale: scoreTrusted.value ? scoreScaleText.value : '未校验',
      verdict: scoreVerdict.value.label,
      notice: scoreVerdict.value.description,
      taskNo: activeTaskNo.value,
      source: reportSourceLabel.value,
      ruleName: reportRuleName.value,
      ruleResolvedAt: scoreMeta.value?.ruleResolvedAt || '',
      dimensions: scoreDimensions.value.map((item) => ({
        name: item.label,
        score: item.score,
        weight: item.weight,
        judgment: item.comment,
        evidence: item.evidence,
      })),
      structures: structureDetails.value.length
        ? structureDetails.value
        : structureItems.value.map((item) => ({ title: '结构概览', evidence: '', assessment: item })),
      risks: riskItems.value.map((item) => ({ issue: item.issue, evidence: item.evidence })),
      actions: actionItems.value.map((item) => ({
        priority: item.priority,
        title: item.title,
        issue: item.issue,
        action: item.suggestion,
        evidence: item.evidence,
        verification: item.verification,
        requiresVerification: item.requiresVerification,
      })),
    }, analysisWatermark.value)
    if (exportResult.skippedLayers.includes('image')) {
      toast.add({
        title: '报告图片已保存',
        description: '图片水印素材暂不可用，已安全跳过；文字水印与报告内容不受影响。',
        icon: 'i-lucide-triangle-alert',
        color: 'warning',
      })
    } else {
      const watermarkDescription = exportResult.appliedLayers.length
        ? `已应用${exportResult.appliedLayers.includes('text') ? '文字' : ''}${exportResult.appliedLayers.length === 2 ? '与' : ''}${exportResult.appliedLayers.includes('image') ? '图片' : ''}水印。`
        : '水印已关闭，报告按原样导出。'
      toast.add({ title: '报告图片已保存', description: `已导出完整维度、结构与行动清单。${watermarkDescription}`, color: 'success' })
    }
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '报告图片导出失败', color: 'error' })
  } finally {
    exportingReport.value = false
  }
}

async function loadHistory(reset = true) {
  const token = auth.token
  if (!token) {
    historyTasks.value = []
    historyStats.value = { total: 0, succeeded: 0, processing: 0, failed: 0, cancelled: 0 }
    historyMore.value = false
    historyError.value = ''
    return
  }
  if (historyLoading.value && !reset) return
  const request = ++historyRequestSequence
  const page = reset ? 1 : historyPage.value + 1
  historyLoading.value = true
  historyError.value = ''
  try {
    const result = await loadAnalysisHistory({ pageNo: page, pageSize: 9, status: historyFilter.value }, token)
    if (request !== historyRequestSequence) return
    const merged = reset ? result.tasks : [...historyTasks.value, ...result.tasks]
    historyTasks.value = Array.from(new Map(merged.map((task) => [task.id, task])).values())
    historyStats.value = result.stats
    historyPage.value = result.pageNo
    historyMore.value = result.more
  } catch (error) {
    if (request !== historyRequestSequence) return
    historyError.value = error instanceof Error ? error.message : '分析历史加载失败'
  } finally {
    if (request === historyRequestSequence) historyLoading.value = false
  }
}

async function openHistoryReport(historyTask: AnalysisTaskDetail) {
  if (analyzing.value) {
    toast.add({ title: '当前分析仍在进行', description: '请等待当前任务结束后再切换历史报告。', color: 'warning' })
    return
  }
  if (!['succeeded', 'success', 'completed'].includes(historyTask.status)) {
    toast.add({
      title: historyStatusMeta(historyTask.status).label,
      description: historyTask.failReason || historyTask.summary || '该任务尚未生成可视化报告。',
      color: historyTask.status === 'failed' ? 'error' : 'warning',
    })
    return
  }
  openingHistoryId.value = historyTask.id
  try {
    const task = await loadAnalysisTask(historyTask.id, auth.token)
    if (!task.report) throw new Error('该任务没有可展示的评分报告')
    resultCtx?.revert()
    resultCtx = null
    report.value = task.report
    const scenario = historyScenario(task)
    activeReportTitle.value = scenario?.report_title || task.report.scoreMeta.ruleName || '素材诊断报告'
    activeReportScenarioCode.value = scenario?.code || ''
    reportSection.value = 'summary'
    showAllCompactActions.value = false
    activeTaskNo.value = task.taskNo
    activeSourceLabel.value = `${historyScenarioText(task)} · ${historySourceText(task)}`
    taskSummary.value = task.summary
    errorMessage.value = ''
    hasResult.value = true
    historyOpen.value = false
    await nextTick()
    playResultIntro()
    resultEl.value?.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'start' })
  } catch (error) {
    toast.add({ title: error instanceof Error ? error.message : '历史报告加载失败', color: 'error' })
  } finally {
    openingHistoryId.value = 0
  }
}

function showHistoryArchive() {
  if (!auth.token) {
    auth.openLogin()
    return
  }
  historyOpen.value = true
  if (!historyTasks.value.length && !historyLoading.value) void loadHistory(true)
}

void loadAnalysisConfig()

watch(activeScenarioCode, () => {
  applyAnalysisRule()
  if (!supportsPublicUrl.value) sourceMode.value = 'upload'
  publicUrl.value = ''
  clearSelectedFile()
  if (!analyzing.value) resetRunState()
})

watch([() => auth.token, historyFilter], ([token]) => {
  if (!token) historyOpen.value = false
  void loadHistory(true)
}, { immediate: true })

function onEnter(event: KeyboardEvent) {
  if (!event.isComposing) void analyze()
}

function playResultIntro() {
  const root = resultEl.value
  if (!root || prefersReducedMotion()) return
  resultCtx = gsap.context(() => {
    gsap.from('[data-result-card]', {
      autoAlpha: 0,
      y: 18,
      duration: 0.6,
      stagger: 0.08,
      ease: 'power2.out',
      clearProps: 'transform',
    })
    root.querySelectorAll<HTMLElement>('[data-count]').forEach((el) => {
      const end = Number(el.dataset.count ?? '0')
      const counter = { value: 0 }
      el.textContent = '0'
      gsap.to(counter, {
        value: end,
        duration: 0.95,
        delay: 0.12,
        snap: { value: 1 },
        onUpdate: () => { el.textContent = String(counter.value) },
      })
    })
    gsap.from('[data-bar]', {
      scaleX: 0,
      transformOrigin: 'left',
      duration: 0.9,
      delay: 0.18,
      stagger: 0.06,
      clearProps: 'transform',
    })
  }, root)
}

onUnmounted(() => {
  runSequence += 1
  window.clearTimeout(pollTimer)
  stopElapsedTimer()
  resultCtx?.revert()
  revokePreviewUrls()
})
</script>

<template>
  <div class="analysis-page mx-auto max-w-[1880px] px-3 py-3 sm:px-4 sm:py-4">
    <div class="grid items-start gap-4 xl:grid-cols-[380px_minmax(0,1fr)] xl:items-stretch">
      <section v-reveal="100" class="overflow-hidden rounded-3xl bg-default shadow-sm ring-1 ring-black/5 xl:flex xl:min-h-[calc(100dvh-2rem)] xl:flex-col dark:ring-white/10">
        <div class="border-b border-default px-5 py-5 sm:px-6">
          <div class="flex flex-col gap-4">
            <div class="flex min-w-0 items-center gap-3">
              <span class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-[#171717] text-white shadow-sm">
                <UIcon name="i-lucide-scan-search" class="size-5" />
              </span>
              <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">AI MATERIAL DIAGNOSTICS</p>
                <h1 class="mt-1 text-lg font-semibold tracking-tight text-highlighted">素材分析打分</h1>
                <p class="mt-1 text-xs leading-5 text-muted">依据评分规则与画面证据生成诊断报告</p>
              </div>
              <button type="button" class="ml-auto inline-flex shrink-0 items-center gap-1.5 rounded-xl bg-muted px-2.5 py-2 text-xs font-medium text-muted transition hover:bg-elevated hover:text-highlighted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary" aria-label="查看历史报告" @click="showHistoryArchive">
                <UIcon name="i-lucide-history" class="size-3.5" />
                <span>历史</span>
                <b class="rounded-full bg-default px-1.5 py-0.5 text-[10px] tabular-nums text-highlighted">{{ historyStats.total }}</b>
              </button>
            </div>
            <template v-if="hasAvailableScenarios">
              <div>
                <div class="mb-2 flex items-center justify-between gap-3">
                  <p class="text-xs font-semibold text-muted">选择评分协议</p>
                  <span class="rounded-full bg-muted px-2 py-0.5 text-[10px] tabular-nums text-dimmed">{{ analysisScenarios.length }} 套</span>
                </div>
                <div
                  role="radiogroup"
                  aria-label="分析评分协议"
                  data-analysis-scenario-picker
                  class="grid grid-cols-2 gap-1.5 rounded-2xl bg-muted/70 p-1.5"
                >
                  <button
                    v-for="(scenario, index) in analysisScenarios"
                    :key="scenario.code"
                    type="button"
                    role="radio"
                    data-analysis-scenario-option
                    :aria-checked="activeScenarioCode === scenario.code"
                    :aria-describedby="activeScenarioCode === scenario.code ? 'analysis-scenario-description' : undefined"
                    :tabindex="activeScenarioCode === scenario.code ? 0 : -1"
                    :disabled="analyzing"
                    class="flex min-h-11 min-w-0 items-center gap-2 rounded-xl px-2.5 py-2 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                    :class="activeScenarioCode === scenario.code ? 'bg-default text-highlighted shadow-sm ring-1 ring-orange-200 dark:ring-orange-400/30' : 'text-muted hover:bg-default/70 hover:text-highlighted'"
                    @click="activeScenarioCode = scenario.code"
                    @keydown="onScenarioKeydown($event, index)"
                  >
                    <span
                      class="flex size-5 shrink-0 items-center justify-center rounded-full text-[10px] font-semibold tabular-nums"
                      :class="activeScenarioCode === scenario.code ? 'bg-orange-500 text-white' : 'bg-default text-dimmed ring-1 ring-default'"
                    >
                      <UIcon v-if="activeScenarioCode === scenario.code" name="i-lucide-check" class="size-3" />
                      <template v-else>{{ String(index + 1).padStart(2, '0') }}</template>
                    </span>
                    <b class="min-w-0 flex-1 truncate text-xs font-semibold">{{ scenario.name }}</b>
                    <span class="shrink-0 text-[10px] tabular-nums text-dimmed">{{ scenarioSourceCountLabel(scenario) }}</span>
                  </button>
                </div>
                <div class="mt-2.5 flex items-start gap-2.5 rounded-xl bg-orange-50/60 px-3 py-2.5 ring-1 ring-orange-100 dark:bg-orange-400/5 dark:ring-orange-400/10">
                  <UIcon name="i-lucide-file-check-2" class="mt-0.5 size-3.5 shrink-0 text-orange-500" />
                  <p id="analysis-scenario-description" class="text-xs leading-5 text-muted"><span class="sr-only">{{ currentScenario.name }}：</span>{{ currentScenario.description }}</p>
                </div>
              </div>
              <div v-if="supportsPublicUrl" role="tablist" aria-label="素材提交方式" class="grid grid-cols-2 rounded-xl bg-muted p-1">
                <button
                  type="button"
                  role="tab"
                  :aria-selected="sourceMode === 'upload'"
                  :disabled="analyzing"
                  class="rounded-lg px-3 py-2 text-xs font-medium transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  :class="sourceMode === 'upload' ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
                  @click="sourceMode = 'upload'"
                >
                  上传截图
                </button>
                <button
                  type="button"
                  role="tab"
                  :aria-selected="sourceMode === 'url'"
                  :disabled="analyzing"
                  class="rounded-lg px-3 py-2 text-xs font-medium transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary"
                  :class="sourceMode === 'url' ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
                  @click="sourceMode = 'url'"
                >
                  公开图片 URL
                </button>
              </div>
              <div v-else class="flex items-center gap-2 rounded-xl bg-muted px-3 py-2.5 text-xs text-muted"><UIcon name="i-lucide-images" class="size-3.5 text-orange-500" />当前协议仅支持上传图片，不接受公开 URL</div>
            </template>
            <div v-else class="rounded-2xl bg-warning/5 px-4 py-4 ring-1 ring-warning/20">
              <div class="flex items-start gap-3">
                <UIcon name="i-lucide-circle-alert" class="mt-0.5 size-4 shrink-0 text-warning" />
                <div><p class="text-xs font-semibold text-highlighted">当前租户暂无可用分析协议</p><p class="mt-1 text-[10px] leading-5 text-muted">请联系管理员启用分析协议后再使用素材分析。</p></div>
              </div>
            </div>
          </div>
        </div>

        <div v-if="hasAvailableScenarios" class="flex flex-1 flex-col gap-5 p-5 sm:p-6">
          <template v-if="sourceMode === 'upload'">
            <input ref="fileInput" type="file" accept="image/jpeg,image/png,image/webp" :multiple="supportsMultipleFiles" class="sr-only" @change="onFileInput" />
            <button
              v-if="!selectedFiles.length"
              type="button"
              class="group relative flex min-h-64 w-full flex-col items-center justify-center overflow-hidden rounded-2xl border border-dashed p-8 text-center transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 xl:min-h-[310px] xl:flex-1"
              :class="dragging ? 'border-orange-400 bg-orange-50/80 dark:bg-orange-400/10' : 'border-default bg-muted/40 hover:border-orange-300 hover:bg-orange-50/40 dark:hover:bg-orange-400/5'"
              :disabled="analyzing"
              @click="openFilePicker"
              @dragenter.prevent="dragging = true"
              @dragover.prevent="dragging = true"
              @dragleave.prevent="dragging = false"
              @drop.prevent="onDrop"
            >
              <span class="pointer-events-none absolute inset-x-10 top-0 h-px bg-gradient-to-r from-transparent via-orange-300 to-transparent opacity-0 transition group-hover:opacity-100" />
              <span class="flex size-16 items-center justify-center rounded-2xl bg-default text-orange-600 shadow-sm ring-1 ring-black/5 transition group-hover:-translate-y-1 dark:text-orange-300 dark:ring-white/10">
                <UIcon name="i-lucide-image-up" class="size-7" />
              </span>
              <span class="mt-5 text-sm font-semibold text-highlighted">拖入{{ currentScenario.upload_label }}，或点击选择图片</span>
              <span class="mt-2 max-w-md text-xs leading-6 text-muted">支持 JPG、PNG、WebP，每张原图最大 100MB。{{ scenarioUploadCountHint }} {{ imagePreparationHint }}</span>
            </button>

            <div v-else class="grid overflow-hidden rounded-2xl bg-muted/40 ring-1 ring-default sm:grid-cols-[220px_minmax(0,1fr)]">
              <div class="relative min-h-56 overflow-hidden bg-elevated">
                <img :src="imagePreviewUrls[0]" alt="待分析素材预览" class="absolute inset-0 size-full object-contain" />
                <span class="absolute left-3 top-3 rounded-full bg-black/70 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-wider text-white">{{ selectedFiles.length }} READY</span>
              </div>
              <div class="flex min-w-0 flex-col justify-between gap-5 p-5">
                <div>
                  <p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">已选择分析素材</p>
                  <p class="mt-2 truncate text-sm font-semibold text-highlighted">{{ selectedFiles.length === 1 ? selectedFiles[0]?.name : `${selectedFiles.length} 张分析素材` }}</p>
                  <p class="mt-1 text-xs text-muted">{{ fileSizeLabel }} · {{ currentScenario.name }}</p>
                  <ol v-if="selectedFiles.length > 1" class="mt-2 space-y-1 text-[10px] leading-5 text-dimmed">
                    <li v-for="(file, index) in selectedFiles" :key="`${file.name}-${file.lastModified}-${index}`" class="truncate">
                      <b v-if="currentScenario.source_roles?.[index]" class="mr-1 font-semibold text-muted">{{ index + 1 }}. {{ sourceRoleLabels[currentScenario.source_roles[index] || ''] || currentScenario.source_roles[index] }}：</b>{{ file.name }}
                    </li>
                  </ol>
                </div>
                <div class="space-y-2 text-xs text-muted">
                  <p class="flex items-center gap-2"><UIcon name="i-lucide-check" class="size-3.5 text-success" />提交后保存到当前租户存储</p>
                  <p class="flex items-center gap-2"><UIcon name="i-lucide-check" class="size-3.5 text-success" />分析报告只引用画面可见证据</p>
                </div>
                <div class="flex flex-wrap gap-2">
                  <UButton color="neutral" variant="outline" size="sm" icon="i-lucide-refresh-cw" :disabled="analyzing" @click="openFilePicker">重新选择</UButton>
                  <UButton color="neutral" variant="ghost" size="sm" icon="i-lucide-trash-2" :disabled="analyzing" @click="clearSelectedFile">全部移除</UButton>
                </div>
              </div>
            </div>
          </template>

          <template v-else>
            <div class="rounded-2xl bg-muted/40 p-5 ring-1 ring-default sm:p-6">
              <label for="analysis-link" class="text-sm font-semibold text-highlighted">公开图片地址</label>
              <p class="mt-1.5 text-xs leading-6 text-muted">填写“{{ currentScenario.upload_label }}”对应的 HTTP/HTTPS 公开图片地址，不是淘宝、京东等需要登录的商品页面地址。</p>
              <UInput
                id="analysis-link"
                v-model="publicUrl"
                size="xl"
                icon="i-lucide-link-2"
                placeholder="https://example.com/analysis-source.webp"
                class="mt-4 w-full"
                :disabled="analyzing"
                @keydown.enter="onEnter"
              />
              <div class="mt-4 flex items-start gap-2 rounded-xl bg-default px-3 py-2.5 text-xs leading-5 text-muted ring-1 ring-default">
                <UIcon name="i-lucide-info" class="mt-0.5 size-4 shrink-0 text-orange-500" />
                当前不绕过登录、验证码、Cookie 或反爬限制；这类页面请先保存为长图或截图再上传。
              </div>
            </div>
          </template>

          <div class="mt-auto flex flex-col gap-3 border-t border-default pt-5 sm:flex-row sm:items-center sm:justify-between xl:flex-col xl:items-stretch">
            <div class="flex items-center gap-2 text-xs text-muted">
              <UIcon :name="auth.token ? 'i-lucide-user-check' : 'i-lucide-lock-keyhole'" class="size-4" />
              <span>{{ auth.token ? '将使用当前账号的套餐分析额度' : '提交分析前需要登录账号' }}</span>
            </div>
            <UButton
              size="xl"
              color="primary"
              icon="i-lucide-scan-search"
              :loading="analyzing"
              :disabled="analyzing || pollingInterrupted || !canAnalyze"
              class="justify-center sm:min-w-44 xl:w-full"
              @click="analyze"
            >
              {{ hasResult ? '重新分析' : '开始分析打分' }}
            </UButton>
          </div>
        </div>
        <div v-else class="flex flex-1 flex-col items-center justify-center px-6 py-12 text-center">
          <span class="flex size-14 items-center justify-center rounded-2xl bg-muted text-dimmed"><UIcon name="i-lucide-file-warning" class="size-6" /></span>
          <h2 class="mt-4 text-sm font-semibold text-highlighted">当前租户暂无可用分析协议</h2>
          <p class="mt-2 max-w-xs text-xs leading-6 text-muted">当前不会展示本地占位入口，也不会允许提交分析任务。</p>
        </div>
      </section>

      <section v-if="!hasAvailableScenarios" v-reveal class="flex min-h-[420px] min-w-0 flex-col items-center justify-center rounded-3xl bg-default p-8 text-center shadow-sm ring-1 ring-black/5 dark:ring-white/10">
        <span class="flex size-16 items-center justify-center rounded-2xl bg-muted text-dimmed"><UIcon name="i-lucide-shield-alert" class="size-7" /></span>
        <h2 class="mt-5 text-base font-semibold text-highlighted">当前租户暂无可用分析协议</h2>
        <p class="mt-2 max-w-md text-xs leading-6 text-muted">请联系租户管理员检查协议启用状态。协议可用后，这里会展示对应的评分结构与素材要求。</p>
      </section>

      <section v-else-if="analyzing" v-reveal role="status" aria-live="polite" :aria-busy="true" class="analysis-status-card min-w-0 overflow-hidden rounded-3xl bg-default shadow-sm ring-1 ring-black/5 xl:self-start dark:ring-white/10">
        <div class="p-5 sm:p-7">
          <div class="flex flex-col gap-5 sm:flex-row sm:items-start">
            <span class="analysis-activity-mark relative flex size-14 shrink-0 items-center justify-center rounded-2xl bg-orange-50 text-orange-600 dark:bg-orange-400/10 dark:text-orange-300">
              <UIcon name="i-lucide-scan-line" class="size-6" />
              <span class="analysis-activity-dot" aria-hidden="true" />
            </span>
            <div class="min-w-0 flex-1">
              <div class="flex flex-wrap items-center gap-2">
                <span class="rounded-full bg-orange-50 px-2.5 py-1 text-[10px] font-semibold uppercase tracking-[0.14em] text-orange-700 dark:bg-orange-400/10 dark:text-orange-300">
                  阶段 {{ currentStageIndex + 1 }} / {{ analysisStages.length }}
                </span>
                <span class="inline-flex items-center gap-1.5 rounded-full bg-muted px-2.5 py-1 text-[10px] font-medium tabular-nums text-muted">
                  <UIcon name="i-lucide-clock-3" class="size-3" />
                  已等待 {{ elapsedLabel }}
                </span>
              </div>
              <h2 class="mt-3 text-base font-semibold tracking-tight text-highlighted">{{ statusTitle }}</h2>
              <p class="mt-1.5 max-w-2xl text-xs leading-6 text-muted">{{ statusDescription }}</p>
              <p v-if="statusHelp" class="mt-2 flex max-w-2xl items-start gap-1.5 text-[11px] leading-5 text-dimmed">
                <UIcon name="i-lucide-info" class="mt-0.5 size-3.5 shrink-0" />
                <span>{{ statusHelp }}</span>
              </p>
            </div>
            <UButton v-if="activeTaskId" color="neutral" variant="outline" size="sm" icon="i-lucide-x" :disabled="!activeTaskId" @click="cancelAnalysis">取消任务</UButton>
          </div>

          <div class="mt-5 flex flex-wrap items-center gap-x-5 gap-y-2 border-t border-default pt-4 text-[11px] text-dimmed">
            <span v-if="activeTaskNo" class="inline-flex items-center gap-1.5"><UIcon name="i-lucide-fingerprint" class="size-3.5" />任务 {{ activeTaskNo }}</span>
            <span class="inline-flex items-center gap-1.5"><UIcon name="i-lucide-ruler" class="size-3.5" />评分规则：{{ analysisRuleName }}</span>
            <span class="inline-flex items-center gap-1.5"><UIcon name="i-lucide-bell-ring" class="size-3.5" />完成后自动展示报告</span>
          </div>

          <div class="analysis-live-workspace mt-5 grid gap-4 rounded-2xl border border-default bg-muted/30 p-4 lg:grid-cols-[minmax(240px,.8fr)_minmax(320px,1.2fr)] sm:p-5">
            <div class="analysis-scanner relative min-h-60 overflow-hidden rounded-2xl bg-[#171717] text-white">
              <img v-if="analysisPreviewUrl" :src="analysisPreviewUrl" alt="当前分析素材预览" referrerpolicy="no-referrer" class="absolute inset-0 size-full object-cover opacity-35" />
              <span class="analysis-scanner-grid absolute inset-0" aria-hidden="true" />
              <span class="analysis-scanner-vignette absolute inset-0" aria-hidden="true" />
              <span class="analysis-scanner-line absolute inset-x-0" aria-hidden="true" />
              <div class="relative z-10 flex min-h-60 flex-col justify-between p-5">
                <div class="flex items-center justify-between gap-3">
                  <span class="inline-flex items-center gap-2 rounded-full border border-white/10 bg-black/25 px-3 py-1.5 text-[10px] font-semibold uppercase tracking-[0.14em] text-white/70 backdrop-blur">
                    <i class="analysis-live-dot size-1.5 rounded-full bg-orange-400" />
                    Live diagnostics
                  </span>
                  <span class="text-[10px] tabular-nums text-white/45">{{ elapsedLabel }}</span>
                </div>
                <div class="analysis-focus-mark mx-auto flex size-20 items-center justify-center rounded-full border border-orange-300/30 bg-orange-400/10 text-orange-200 backdrop-blur-sm">
                  <UIcon name="i-lucide-scan-search" class="size-8" />
                </div>
                <div>
                  <p class="text-[10px] font-semibold uppercase tracking-[0.14em] text-orange-300">当前诊断协议</p>
                  <p class="mt-1 text-sm font-semibold text-white/90">{{ currentScenario.name }}</p>
                  <p class="mt-1 line-clamp-2 text-[10px] leading-5 text-white/50">仅分析无水印原图中的可见证据</p>
                </div>
              </div>
            </div>

            <div class="flex min-w-0 flex-col justify-between gap-5 py-1">
              <div>
                <div class="flex items-center justify-between gap-4 text-[11px]">
                  <span class="font-semibold text-highlighted">{{ statusProgressLabel }}</span>
                  <span v-if="hasDeterminateProgress" class="font-semibold tabular-nums text-orange-600 dark:text-orange-300">{{ taskProgress }}%</span>
                  <span v-else class="text-dimmed">动态状态</span>
                </div>
                <div
                  class="analysis-progress mt-2.5 h-2 overflow-hidden rounded-full bg-muted"
                  role="progressbar"
                  aria-label="分析任务进度"
                  :aria-valuemin="hasDeterminateProgress ? 0 : undefined"
                  :aria-valuemax="hasDeterminateProgress ? 100 : undefined"
                  :aria-valuenow="hasDeterminateProgress ? taskProgress : undefined"
                  :data-indeterminate="!hasDeterminateProgress"
                >
                  <span :style="hasDeterminateProgress ? { width: `${taskProgress}%` } : undefined" />
                </div>
              </div>

              <ol class="grid gap-2" aria-label="当前执行明细">
                <li v-for="item in statusWorkItems" :key="item.label" class="analysis-work-item flex items-center gap-3 rounded-xl border border-default bg-default/75 px-3.5 py-3" :data-state="item.state">
                  <span class="analysis-work-icon flex size-7 shrink-0 items-center justify-center rounded-full">
                    <UIcon v-if="item.state === 'done'" name="i-lucide-check" class="size-3.5" />
                    <UIcon v-else-if="item.state === 'active'" name="i-lucide-loader-circle" class="size-3.5" />
                    <span v-else class="size-1.5 rounded-full bg-current" />
                  </span>
                  <span class="min-w-0 flex-1 text-xs font-medium">{{ item.label }}</span>
                  <span class="text-[10px]">{{ item.state === 'done' ? '已完成' : item.state === 'active' ? '进行中' : '待开始' }}</span>
                </li>
              </ol>

              <div>
                <p class="text-[10px] font-semibold uppercase tracking-[0.14em] text-dimmed">已锁定评分维度</p>
                <div class="mt-2 flex flex-wrap gap-1.5">
                  <span v-for="item in scoreGuide.slice(0, 6)" :key="item.name" class="rounded-full bg-orange-50 px-2.5 py-1 text-[10px] font-medium text-orange-700 ring-1 ring-orange-100 dark:bg-orange-400/10 dark:text-orange-300 dark:ring-orange-400/15">{{ item.name }}</span>
                </div>
              </div>
            </div>
          </div>
        </div>

        <ol class="analysis-stage-grid grid border-t border-default sm:grid-cols-3" aria-label="素材分析阶段">
          <li
            v-for="(stage, index) in analysisStages"
            :key="stage.label"
            class="analysis-stage-item relative flex min-w-0 items-center gap-3 border-default px-5 py-4 sm:border-r sm:last:border-r-0"
            :data-state="stageState(index)"
          >
            <span class="analysis-stage-number flex size-7 shrink-0 items-center justify-center rounded-full text-[10px] font-semibold">
              <UIcon v-if="stageState(index) === 'done'" name="i-lucide-check" class="size-3.5" />
              <span v-else>{{ index + 1 }}</span>
            </span>
            <span class="min-w-0">
              <span class="block text-xs font-semibold">{{ stage.label }}</span>
              <span class="mt-0.5 block truncate text-[10px]">{{ stage.description }}</span>
            </span>
            <span v-if="stageState(index) === 'active'" class="ml-auto shrink-0 text-[10px] font-semibold text-orange-600 dark:text-orange-300">进行中</span>
          </li>
        </ol>
      </section>

      <section v-else-if="errorMessage" v-reveal class="flex min-w-0 flex-col gap-4 rounded-3xl border border-error/20 bg-error/5 p-5 sm:p-6 xl:self-start">
        <div class="flex items-start gap-3">
          <span class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-error/10 text-error"><UIcon name="i-lucide-circle-alert" class="size-5" /></span>
          <span><span class="block text-sm font-semibold text-highlighted">本次分析未完成</span><span class="mt-1 block text-xs leading-6 text-muted">{{ errorMessage }}</span></span>
        </div>
        <div class="flex flex-col gap-3 border-t border-error/10 pt-4 sm:flex-row sm:items-center sm:justify-between">
          <label v-if="retryRequiresConfirmation" class="flex cursor-pointer items-start gap-2.5 text-xs leading-5 text-muted">
            <input v-model="retryAcknowledged" type="checkbox" class="mt-0.5 size-4 shrink-0 accent-orange-600">
            <span>我已确认供应商侧没有生成结果，并知晓重新提交可能产生一次新的调用与费用。</span>
          </label>
          <span v-else-if="pollingInterrupted" class="text-xs leading-5 text-muted">原任务编号 {{ activeTaskNo || activeTaskId }} 仍然保留；继续查询只读取状态，不会新增模型调用。</span>
          <span v-else class="text-xs text-muted">可检查图片与接口配置后重新提交。</span>
          <UButton
            v-if="pollingInterrupted"
            color="neutral"
            variant="outline"
            icon="i-lucide-search"
            class="justify-center sm:shrink-0"
            @click="resumePolling"
          >
            继续查询任务状态
          </UButton>
          <UButton
            v-else
            color="neutral"
            variant="outline"
            icon="i-lucide-refresh-cw"
            :disabled="retryRequiresConfirmation && !retryAcknowledged"
            class="justify-center sm:shrink-0"
            @click="analyze"
          >
            {{ retryRequiresConfirmation ? '确认后重新提交' : '重新提交' }}
          </UButton>
        </div>
      </section>

      <div v-else-if="hasResult" ref="resultEl" class="min-w-0 space-y-4">
      <div data-result-card class="analysis-complete-banner flex flex-col gap-3 rounded-2xl bg-default px-4 py-3.5 text-muted shadow-sm ring-1 ring-black/5 sm:flex-row sm:items-center sm:justify-between dark:ring-white/10">
        <div class="flex items-center gap-3">
          <span class="analysis-complete-mark flex size-9 shrink-0 items-center justify-center rounded-full bg-emerald-50 text-emerald-600 ring-1 ring-emerald-100 dark:bg-emerald-400/10 dark:text-emerald-300 dark:ring-emerald-400/20"><UIcon name="i-lucide-check" class="size-4" /></span>
          <span><b class="block text-xs text-highlighted">分析完成，评分报告已生成</b><small class="mt-0.5 block text-[10px] text-dimmed">任务 {{ activeTaskNo || '已完成' }} · 用时 {{ elapsedLabel }}</small></span>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-[10px]">
          <template v-for="(stage, index) in analysisStages" :key="stage.label">
            <span class="inline-flex items-center gap-1.5"><b class="rounded-full bg-[#171717] px-2 py-1 text-[9px] text-white">STEP {{ index + 1 }}</b>{{ stage.label }}</span>
            <UIcon v-if="index < analysisStages.length - 1" name="i-lucide-arrow-right" class="size-3 text-dimmed" />
          </template>
        </div>
      </div>

      <nav data-result-card class="flex gap-1 overflow-x-auto rounded-2xl bg-default p-1.5 shadow-sm ring-1 ring-black/5 dark:ring-white/10" aria-label="报告内容分区">
        <button
          v-for="item in reportSections"
          :key="item.value"
          type="button"
          class="inline-flex min-w-max flex-1 items-center justify-center gap-2 rounded-xl px-3 py-2.5 text-[11px] font-medium transition"
          :class="reportSection === item.value ? 'bg-[#171717] text-white shadow-sm' : 'text-muted hover:bg-muted hover:text-highlighted'"
          :aria-current="reportSection === item.value ? 'page' : undefined"
          @click="reportSection = item.value"
        >
          <UIcon :name="item.icon" class="size-3.5" />
          {{ item.label }}
        </button>
        <button
          type="button"
          class="inline-flex min-w-max items-center justify-center gap-2 rounded-xl border border-orange-200 bg-orange-50 px-3 py-2.5 text-[11px] font-semibold text-orange-700 transition hover:border-orange-300 hover:bg-orange-100 disabled:cursor-wait disabled:opacity-60 dark:border-orange-400/20 dark:bg-orange-400/10 dark:text-orange-300"
          :disabled="exportingReport"
          @click="saveReportImage"
        >
          <UIcon :name="exportingReport ? 'i-lucide-loader-circle' : 'i-lucide-image-down'" class="size-3.5" :class="{ 'animate-spin': exportingReport }" />
          {{ exportingReport ? '正在生成' : '保存图片' }}
        </button>
      </nav>

      <section v-show="reportSection === 'summary'" data-result-card class="space-y-4">
        <div class="grid items-start gap-3 lg:grid-cols-[minmax(0,1.55fr)_minmax(260px,.45fr)]">
          <article class="relative self-start overflow-hidden rounded-3xl bg-[#171717] p-5 text-white shadow-lg sm:p-6">
            <span class="pointer-events-none absolute -right-8 -top-16 size-52 rounded-full bg-orange-500/20 blur-3xl" />
            <div class="relative grid gap-5 sm:grid-cols-[150px_minmax(0,1fr)] sm:items-center">
              <div class="score-arc score-arc--compact" :class="{ 'score-arc--untrusted': !scoreTrusted }" :style="scoreArcStyle">
                <div class="score-arc__inner"><strong class="text-4xl tracking-[-0.06em]">{{ overallScoreText }}</strong><span class="mt-1 text-[9px] uppercase tracking-[0.14em] text-white/40">{{ scoreScaleText }}</span></div>
              </div>
              <div class="min-w-0">
                <p class="text-[9px] font-semibold uppercase tracking-[0.2em] text-orange-300">{{ activeReportTitle || reportDisplayScenario.report_title || '综合诊断' }}</p>
                <h2 class="mt-2 text-xl font-semibold tracking-tight">{{ scoreVerdict.label }}</h2>
                <p class="mt-2 text-[11px] leading-5 text-white/55">{{ scoreVerdict.description }}</p>
                <div class="mt-4 grid overflow-hidden rounded-xl border border-white/10 bg-white/5 sm:grid-cols-3 sm:divide-x sm:divide-white/10">
                  <div class="p-3"><span class="block text-[9px] text-white/35">规则</span><b class="mt-1 block truncate text-[11px] text-white/85">{{ reportRuleName }}</b></div>
                  <div class="border-t border-white/10 p-3 sm:border-t-0"><span class="block text-[9px] text-white/35">维度</span><b class="mt-1 block text-[11px] text-white/85">{{ scoreDimensions.length }} 项证据维度</b></div>
                  <div class="border-t border-white/10 p-3 sm:border-t-0"><span class="block text-[9px] text-white/35">行动</span><b class="mt-1 block text-[11px] text-white/85">{{ actionItems.length }} 项建议</b></div>
                </div>
              </div>
            </div>
            <div class="relative mt-5 grid gap-2 border-t border-white/10 pt-4 md:grid-cols-3">
              <div class="rounded-xl bg-white/5 p-3">
                <span class="block text-[9px] text-white/35">可见证据</span>
                <p class="mt-1.5 line-clamp-2 text-[10px] leading-5 text-white/70">{{ confirmedHighlights[0]?.detail || '当前素材未形成足够的可确认信息。' }}</p>
              </div>
              <div class="rounded-xl bg-white/5 p-3">
                <span class="block text-[9px] text-white/35">重点风险</span>
                <p class="mt-1.5 line-clamp-2 text-[10px] leading-5 text-white/70">{{ riskItems[0]?.issue || '当前报告未返回明确风险。' }}</p>
              </div>
              <div class="rounded-xl bg-white/5 p-3">
                <span class="block text-[9px] text-white/35">优先行动</span>
                <p class="mt-1.5 line-clamp-2 text-[10px] leading-5 text-white/70">{{ priorityActions[0]?.suggestion || '请先补充可核验素材后重新分析。' }}</p>
              </div>
            </div>
          </article>

          <article class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
            <div class="flex items-center justify-between"><div><p class="text-[9px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">{{ scoreTrusted ? 'Dimension scores' : 'Legacy dimensions' }}</p><h3 class="mt-1 text-sm font-semibold text-highlighted">{{ scoreTrusted ? `${scoreDimensions.length} 维表现` : '历史维度参考' }}</h3></div><UIcon name="i-lucide-chart-no-axes-combined" class="size-5 text-dimmed" /></div>
            <ul class="mt-4 space-y-3">
              <li v-for="item in summaryDimensions" :key="`compact-${item.label}`">
                <div class="flex items-center justify-between gap-3 text-[10px]"><span class="truncate text-muted">{{ item.label }}</span><b class="tabular-nums text-highlighted">{{ scoreTrusted ? `${item.value}%` : '未校验' }}</b></div>
                <div class="mt-1.5 h-1 overflow-hidden rounded-full bg-muted"><div class="h-full rounded-full" :class="scoreTrusted ? 'bg-orange-500' : 'bg-dimmed/40'" :style="{ width: scoreTrusted ? `${item.value}%` : '0%' }" /></div>
              </li>
            </ul>
            <button v-if="hiddenSummaryDimensionCount" type="button" class="mt-4 w-full rounded-xl bg-muted/60 px-3 py-2 text-[10px] font-medium text-muted transition hover:bg-muted hover:text-highlighted" @click="reportSection = 'evidence'">另 {{ hiddenSummaryDimensionCount }} 项在“维度证据”中查看</button>
          </article>
        </div>

        <div>
          <p class="mb-2 text-[10px] font-semibold uppercase tracking-[0.15em] text-dimmed">维度拆解</p>
          <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6">
            <article v-for="item in summaryDimensions" :key="`dimension-summary-${item.label}`" class="min-w-0 rounded-2xl bg-default p-3.5 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
              <div class="flex items-center justify-between gap-3"><h4 class="truncate text-[11px] font-semibold text-highlighted">{{ item.label }}</h4><b class="text-[10px] tabular-nums text-orange-600 dark:text-orange-300">{{ scoreTrusted ? `${item.score}/${item.weight}` : '—' }}</b></div>
              <p class="mt-2 line-clamp-2 text-[10px] leading-5 text-muted">{{ item.comment || item.evidence[0] || '当前报告未返回该维度判断。' }}</p>
            </article>
          </div>
          <button v-if="hiddenSummaryDimensionCount" type="button" class="mt-2 text-[10px] font-medium text-orange-600 hover:text-orange-700 dark:text-orange-300" @click="reportSection = 'evidence'">查看其余 {{ hiddenSummaryDimensionCount }} 个历史维度</button>
        </div>

        <div class="grid gap-3 lg:grid-cols-2">
          <article class="rounded-2xl bg-emerald-50/60 p-4 ring-1 ring-emerald-100 dark:bg-emerald-400/5 dark:ring-emerald-400/10">
            <div class="flex items-center gap-2 text-emerald-700 dark:text-emerald-300"><UIcon name="i-lucide-circle-check" class="size-4" /><h3 class="text-xs font-semibold">{{ scoreTrusted ? '核心优势' : '已确认信息' }}</h3></div>
            <ul v-if="confirmedHighlights.length" class="mt-3 grid gap-2">
              <li v-for="item in confirmedHighlights" :key="`${item.title}-${item.detail}`" class="rounded-xl bg-default/80 px-3 py-2.5"><b class="block text-[11px] text-highlighted">{{ item.title }}</b><p class="mt-1 line-clamp-2 text-[10px] leading-5 text-muted">{{ item.detail }}</p></li>
            </ul>
            <p v-else class="mt-3 text-[10px] text-muted">当前素材没有足够证据形成优势判断。</p>
          </article>
          <article class="rounded-2xl bg-orange-50/70 p-4 ring-1 ring-orange-100 dark:bg-orange-400/5 dark:ring-orange-400/10">
            <div class="flex items-center gap-2 text-orange-700 dark:text-orange-300"><UIcon name="i-lucide-triangle-alert" class="size-4" /><h3 class="text-xs font-semibold">待改进与观察边界</h3></div>
            <ul v-if="riskItems.length" class="mt-3 grid gap-2">
              <li v-for="item in riskItems.slice(0, 3)" :key="`${item.issue}-${item.evidence}`" class="grid grid-cols-[6px_minmax(0,1fr)] gap-2 rounded-xl bg-default/80 px-3 py-2.5"><i class="mt-2 size-1.5 rounded-full bg-orange-500" /><p class="text-[10px] leading-5 text-muted">{{ item.issue }}</p></li>
            </ul>
            <p v-else class="mt-3 text-[10px] text-muted">当前报告未返回明确风险。</p>
          </article>
        </div>

        <article class="rounded-2xl bg-default p-4 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
          <div class="flex flex-wrap items-center justify-between gap-3"><div class="flex items-center gap-2"><UIcon name="i-lucide-lightbulb" class="size-4 text-orange-500" /><h3 class="text-xs font-semibold text-highlighted">优化建议</h3><span class="rounded-full bg-muted px-2 py-1 text-[9px] text-dimmed">{{ actionItems.length }} 项</span></div><button v-if="actionItems.length > 4" type="button" class="text-[10px] font-medium text-orange-600 hover:text-orange-700 dark:text-orange-300" @click="showAllCompactActions = !showAllCompactActions">{{ showAllCompactActions ? '收起建议' : `查看全部 ${actionItems.length} 项` }}</button></div>
          <ol v-if="compactActions.length" class="mt-3 grid gap-2 lg:grid-cols-2">
            <li v-for="item in compactActions" :key="`compact-action-${item.priority}-${item.suggestion}`" class="grid grid-cols-[34px_minmax(0,1fr)] gap-3 rounded-xl bg-muted/40 p-3">
              <span class="flex h-7 min-w-7 items-center justify-center rounded-lg bg-orange-500 px-1.5 text-[9px] font-semibold text-white">{{ item.priority }}</span>
              <div class="min-w-0"><b class="block truncate text-[10px] text-highlighted">{{ item.title || '优化动作' }}<em v-if="item.requiresVerification" class="ml-2 not-italic text-orange-600 dark:text-orange-300">需核实</em></b><p class="mt-1 line-clamp-2 text-[10px] leading-5 text-muted">{{ item.suggestion }}</p></div>
            </li>
          </ol>
          <p v-else class="mt-3 text-[10px] text-muted">报告未返回优化建议。</p>
        </article>

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl bg-default px-4 py-3 text-[10px] text-dimmed shadow-sm ring-1 ring-black/5 dark:ring-white/10">
          <span>{{ activeTaskNo || '当前报告' }} · {{ reportSourceLabel }} · {{ reportRuleName }}</span>
          <span>完整证据与核实要求可在上方“维度证据 / {{ reportStructureLabel }} / 行动清单”中查看</span>
        </div>
      </section>

      <section v-if="false" data-result-card class="grid overflow-hidden rounded-3xl bg-[#151515] text-white shadow-xl shadow-black/10 ring-1 ring-white/10 lg:grid-cols-[280px_minmax(0,1fr)]">
        <div class="flex flex-col items-center justify-center border-b border-white/10 p-7 lg:border-b-0 lg:border-r">
          <div class="score-arc" :class="{ 'score-arc--untrusted': !scoreTrusted }" :style="scoreArcStyle">
            <div class="score-arc__inner">
              <span class="text-5xl font-semibold tracking-[-0.06em] tabular-nums" :data-count="scoreTrusted && Number.isInteger(overallScore) ? overallScore : undefined">{{ overallScoreText }}</span>
              <span class="mt-1 text-[9px] font-semibold uppercase tracking-[0.14em] text-white/40">{{ scoreScaleText }}</span>
            </div>
          </div>
          <span class="mt-5 rounded-full border border-orange-300/20 bg-orange-300/10 px-3 py-1 text-[11px] font-semibold text-orange-200">{{ scoreVerdict.label }}</span>
          <p class="mt-3 max-w-[220px] text-center text-[10px] leading-5 text-white/40">{{ scoreTrusted ? '按任务提交时锁定的评分规则，由服务端汇总维度得分' : scoreVerdict.description }}</p>
        </div>
        <div class="relative overflow-hidden p-6 sm:p-8">
          <span class="pointer-events-none absolute -right-20 -top-20 size-64 rounded-full bg-orange-500/15 blur-3xl" />
          <div class="relative flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
            <div>
              <p class="text-[10px] font-semibold uppercase tracking-[0.2em] text-orange-300">Analysis completed</p>
              <h2 class="mt-2 text-2xl font-semibold tracking-tight">{{ activeReportTitle || scenarioReportTitle || '素材诊断报告' }}已生成</h2>
              <p class="mt-2 max-w-2xl text-xs leading-6 text-white/55">{{ scoreVerdict.description }}</p>
            </div>
            <div class="shrink-0 text-left text-[11px] leading-6 text-white/45 sm:text-right">
              <p v-if="activeTaskNo">{{ activeTaskNo }}</p>
              <p>{{ reportSourceLabel }}</p>
              <p>{{ reportRuleName }}</p>
              <p v-if="scoreMeta?.ruleResolvedAt">口径锁定于 {{ scoreMeta?.ruleResolvedAt }}</p>
            </div>
          </div>
          <div class="relative mt-6 grid overflow-hidden rounded-2xl border border-white/10 bg-white/5 sm:grid-cols-3 sm:divide-x sm:divide-white/10">
            <div class="p-4">
              <p class="text-[10px] uppercase tracking-[0.14em] text-white/35">相对优势</p>
              <template v-if="strongestDimensions[0]">
                <p class="mt-2 text-sm font-semibold text-white/90">{{ strongestDimensions[0].label }}</p>
              <p class="mt-1 text-xs tabular-nums text-orange-200">相对得分 {{ strongestDimensions[0].value }}%</p>
              </template>
              <p v-else class="mt-2 text-xs text-white/45">{{ scoreTrusted ? '暂无维度数据' : '分值未校验，不生成排名' }}</p>
            </div>
            <div class="border-t border-white/10 p-4 sm:border-t-0">
              <p class="text-[10px] uppercase tracking-[0.14em] text-white/35">优先补强</p>
              <template v-if="weakestDimensions[0]">
                <p class="mt-2 text-sm font-semibold text-white/90">{{ weakestDimensions[0].label }}</p>
              <p class="mt-1 text-xs tabular-nums text-orange-200">相对得分 {{ weakestDimensions[0].value }}%</p>
              </template>
              <p v-else class="mt-2 text-xs text-white/45">{{ scoreTrusted ? '暂无维度数据' : '分值未校验，不生成排名' }}</p>
            </div>
            <div class="border-t border-white/10 p-4 sm:border-t-0">
              <p class="text-[10px] uppercase tracking-[0.14em] text-white/35">行动清单</p>
              <p class="mt-2 text-sm font-semibold text-white/90">{{ actionItems.length }} 项可执行建议</p>
              <p class="mt-1 text-[11px] text-white/45">已按优先级整理</p>
            </div>
          </div>
        </div>
      </section>

      <nav v-if="false" data-result-card class="flex gap-1 overflow-x-auto rounded-2xl bg-default p-1.5 shadow-sm ring-1 ring-black/5 dark:ring-white/10" aria-label="报告内容分区">
        <button
          v-for="item in reportSections"
          :key="item.value"
          type="button"
          class="inline-flex min-w-max flex-1 items-center justify-center gap-2 rounded-xl px-4 py-2.5 text-xs font-medium transition"
          :class="reportSection === item.value ? 'bg-[#171717] text-white shadow-sm' : 'text-muted hover:bg-muted hover:text-highlighted'"
          :aria-current="reportSection === item.value ? 'page' : undefined"
          @click="reportSection = item.value"
        >
          <UIcon :name="item.icon" class="size-4" />
          {{ item.label }}
        </button>
        <button
          type="button"
          class="inline-flex min-w-max items-center justify-center gap-2 rounded-xl border border-orange-200 bg-orange-50 px-4 py-2.5 text-xs font-semibold text-orange-700 transition hover:border-orange-300 hover:bg-orange-100 disabled:cursor-wait disabled:opacity-60 dark:border-orange-400/20 dark:bg-orange-400/10 dark:text-orange-300"
          :disabled="exportingReport"
          @click="saveReportImage"
        >
          <UIcon :name="exportingReport ? 'i-lucide-loader-circle' : 'i-lucide-image-down'" class="size-4" :class="{ 'animate-spin': exportingReport }" />
          {{ exportingReport ? '正在生成' : '保存图片' }}
        </button>
      </nav>

      <section v-if="false" data-result-card class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-black/5 sm:p-7 dark:ring-white/10">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
          <div><p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">Evidence to action</p><h3 class="mt-1 text-base font-semibold text-highlighted">先看结论，再看依据</h3></div>
          <p class="max-w-xl text-[11px] leading-5 text-dimmed">{{ scoreTrusted ? '优先处理低分维度与可见风险；未在图中出现的信息不作推断。' : '旧版分值不作为精确结论；优先核对可见证据、风险与可执行动作。' }}</p>
        </div>
        <div class="mt-6 grid gap-3 lg:grid-cols-3">
          <article class="analysis-insight-card analysis-insight-card--positive">
            <div class="flex items-center gap-2"><UIcon name="i-lucide-scan-search" class="size-4 text-emerald-600 dark:text-emerald-300" /><h4 class="text-xs font-semibold text-highlighted">相对优势</h4></div>
            <ul v-if="strongestDimensions.length" class="mt-4 space-y-4">
              <li v-for="item in strongestDimensions" :key="item.label">
                <div class="flex items-center justify-between gap-3"><span class="text-xs font-medium text-highlighted">{{ item.label }}</span><span class="text-xs font-semibold tabular-nums text-emerald-700 dark:text-emerald-300">{{ item.value }}%</span></div>
                <p v-if="item.comment" class="mt-1.5 text-[11px] leading-5 text-muted">{{ item.comment }}</p>
              </li>
            </ul>
            <p v-else class="mt-4 text-xs leading-5 text-dimmed">{{ scoreTrusted ? '报告未返回可比较的维度数据。' : '旧版分值未校验，不生成优势排名。' }}</p>
          </article>
          <article class="analysis-insight-card analysis-insight-card--warning">
            <div class="flex items-center gap-2"><UIcon name="i-lucide-triangle-alert" class="size-4 text-orange-600 dark:text-orange-300" /><h4 class="text-xs font-semibold text-highlighted">重点缺口</h4></div>
            <ul v-if="riskItems.length" class="mt-4 space-y-3">
              <li v-for="risk in riskItems.slice(0, 3)" :key="`${risk.issue}-${risk.evidence}`" class="grid grid-cols-[6px_minmax(0,1fr)] items-start gap-2.5 text-[11px] leading-5 text-muted">
                <span class="mt-2 size-1.5 shrink-0 rounded-full bg-orange-500" />
                <span><span class="block">{{ risk.issue }}</span><span v-if="risk.evidence" class="mt-1 block text-[10px] leading-5 text-dimmed">依据：{{ risk.evidence }}</span></span>
              </li>
            </ul>
            <ul v-else-if="weakestDimensions.length" class="mt-4 space-y-4">
              <li v-for="item in weakestDimensions" :key="item.label">
                <div class="flex items-center justify-between gap-3"><span class="text-xs font-medium text-highlighted">{{ item.label }}</span><span class="text-xs font-semibold tabular-nums text-orange-700 dark:text-orange-300">{{ item.value }}%</span></div>
                <p v-if="item.comment" class="mt-1.5 text-[11px] leading-5 text-muted">{{ item.comment }}</p>
              </li>
            </ul>
            <p v-else class="mt-4 text-xs leading-5 text-dimmed">报告未返回明确风险。</p>
          </article>
          <article class="analysis-insight-card analysis-insight-card--action">
            <div class="flex items-center gap-2"><UIcon name="i-lucide-route" class="size-4 text-orange-600 dark:text-orange-300" /><h4 class="text-xs font-semibold text-highlighted">本轮优先动作</h4></div>
            <ol v-if="priorityActions.length" class="mt-4 space-y-3">
              <li v-for="item in priorityActions" :key="`${item.priority}-${item.suggestion}`" class="grid grid-cols-[30px_minmax(0,1fr)] items-start gap-2.5">
                <span class="flex h-6 min-w-6 items-center justify-center rounded-lg bg-orange-500 px-1.5 text-[9px] font-semibold text-white">{{ item.priority }}</span>
                <span class="text-[11px] leading-5 text-muted">{{ item.suggestion }}</span>
              </li>
            </ol>
            <p v-else class="mt-4 text-xs leading-5 text-dimmed">报告未返回优化建议。</p>
          </article>
        </div>
      </section>

      <div v-show="reportSection === 'evidence' || reportSection === 'structure'" class="grid gap-5">
        <section v-show="reportSection === 'evidence'" data-result-card class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-black/5 sm:p-6 dark:ring-white/10">
          <div class="flex items-center justify-between gap-3">
            <div><p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">Dimension scores</p><h3 class="mt-1 text-base font-semibold text-highlighted">{{ dimensionReportTitle }}</h3></div>
            <UIcon name="i-lucide-list-checks" class="size-5 text-dimmed" />
          </div>
          <ul class="mt-6 space-y-5">
            <li v-for="item in scoreDimensions" :key="item.label">
              <div class="flex items-end justify-between gap-4">
                <span class="text-xs font-medium text-highlighted">{{ item.label }}</span>
                <span v-if="scoreTrusted" class="flex items-center gap-2"><span class="text-[10px] text-dimmed">{{ dimensionStatus(item.value) }}</span><span class="text-xs font-semibold tabular-nums text-highlighted"><span :data-count="item.value">{{ item.value }}</span>%</span></span>
                <span v-else class="text-[10px] font-medium text-dimmed">历史原始值未校准</span>
              </div>
              <div v-if="scoreTrusted" class="mt-2 h-1.5 overflow-hidden rounded-full bg-muted"><div data-bar class="h-full rounded-full bg-gradient-to-r from-orange-400 to-orange-600" :style="{ width: `${item.value}%` }" /></div>
              <p v-if="item.comment" class="mt-2 text-[11px] leading-5 text-muted">{{ item.comment }}</p>
              <p v-if="item.evidence.length" class="mt-1.5 text-[10px] leading-5 text-dimmed">可见依据：{{ item.evidence.join('；') }}</p>
            </li>
          </ul>
          <p v-if="!scoreDimensions.length" class="mt-5 text-xs text-dimmed">报告未返回维度评分。</p>
        </section>

        <section v-show="reportSection === 'structure'" data-result-card class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-black/5 sm:p-6 dark:ring-white/10">
          <div class="flex items-center justify-between gap-3">
            <div><p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">Content anatomy</p><h3 class="mt-1 text-base font-semibold text-highlighted">{{ reportStructureTitle }}</h3></div>
            <span class="rounded-full bg-muted px-2.5 py-1 text-[10px] font-semibold text-dimmed">{{ structureDetails.length || structureItems.length }} 个节点</span>
          </div>
          <ol v-if="structureDetails.length" class="mt-6 divide-y divide-default overflow-hidden rounded-2xl border border-default">
            <li v-for="(item, index) in structureDetails" :key="`${index}-${item.title}`" class="grid grid-cols-[30px_minmax(0,1fr)] items-start gap-3 px-3.5 py-3.5">
              <span class="flex size-7 items-center justify-center rounded-full bg-orange-50 text-[10px] font-semibold text-orange-700 dark:bg-orange-400/10 dark:text-orange-300">{{ String(index + 1).padStart(2, '0') }}</span>
              <span class="min-w-0 pt-0.5">
                <span class="block text-xs font-semibold leading-5 text-highlighted">{{ item.title }}</span>
                <span v-if="item.evidence" class="mt-1 block text-[10px] leading-5 text-dimmed">可见：{{ item.evidence }}</span>
                <span v-if="item.assessment && item.assessment !== item.evidence" class="mt-1 block text-[11px] leading-5 text-muted">{{ item.assessment }}</span>
              </span>
            </li>
          </ol>
          <ol v-else-if="structureItems.length" class="mt-6 divide-y divide-default overflow-hidden rounded-2xl border border-default">
            <li v-for="(item, index) in structureItems" :key="`${index}-${item}`" class="grid grid-cols-[30px_minmax(0,1fr)] items-start gap-3 px-3.5 py-3.5">
              <span class="flex size-7 items-center justify-center rounded-full bg-orange-50 text-[10px] font-semibold text-orange-700 dark:bg-orange-400/10 dark:text-orange-300">{{ String(index + 1).padStart(2, '0') }}</span>
              <span class="pt-1 text-xs leading-5 text-muted">{{ item }}</span>
            </li>
          </ol>
          <p v-else class="mt-5 text-xs text-dimmed">报告未返回有效的{{ reportStructureLabel }}摘要。</p>
        </section>
      </div>

      <section v-show="reportSection === 'actions'" data-result-card class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-black/5 sm:p-7 dark:ring-white/10">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
          <div><p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">Priority actions</p><h3 class="mt-1 text-base font-semibold text-highlighted">优化行动与可见依据</h3></div>
          <span class="w-fit rounded-full bg-muted px-3 py-1 text-[10px] font-semibold text-dimmed">{{ actionItems.length }} 项建议</span>
        </div>
        <ol v-if="actionItems.length" class="mt-6 grid gap-3 xl:grid-cols-2">
          <li v-for="(item, index) in actionItems" :key="`${item.priority}-${item.suggestion}`" class="group rounded-2xl border border-default p-4 transition hover:border-orange-300/60 hover:bg-orange-50/30 dark:hover:bg-orange-400/5">
            <div class="flex items-start gap-3">
              <span class="flex h-7 min-w-8 shrink-0 items-center justify-center rounded-lg bg-[#171717] px-2 text-[10px] font-semibold text-white">{{ item.priority || `P${index + 1}` }}</span>
              <div class="min-w-0">
                <p class="text-[10px] font-semibold uppercase tracking-[0.12em] text-orange-600 dark:text-orange-300">{{ item.title || '优化动作' }}</p>
                <div v-if="item.issue" class="mt-2">
                  <p class="text-[10px] font-semibold text-dimmed">问题</p>
                  <p class="mt-1 text-[11px] leading-5 text-muted">{{ item.issue }}</p>
                </div>
                <div class="mt-2">
                  <p class="text-[10px] font-semibold text-dimmed">行动</p>
                  <p class="mt-1 text-xs leading-6 text-highlighted">{{ item.suggestion }}</p>
                </div>
              </div>
            </div>
            <div v-if="item.evidence" class="mt-4 border-t border-default pt-3">
              <p class="flex items-center gap-1.5 text-[10px] font-semibold text-dimmed"><UIcon name="i-lucide-eye" class="size-3.5" />图中可见依据</p>
              <p class="mt-1.5 text-[11px] leading-5 text-muted">{{ item.evidence }}</p>
            </div>
            <div v-if="item.verification" class="mt-3 rounded-xl bg-muted/50 px-3 py-2.5">
              <p class="text-[10px] font-semibold text-dimmed">{{ item.requiresVerification ? '需要确认' : '完成标准' }}</p>
              <p class="mt-1 text-[10px] leading-5 text-muted">{{ item.verification }}</p>
            </div>
          </li>
        </ol>
        <p v-else class="mt-5 text-xs text-dimmed">报告未返回优化建议。</p>
      </section>

      <section v-if="reportSection === 'actions' && (reusePrompt || negativePrompt)" data-result-card class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-black/5 sm:p-7 dark:ring-white/10">
        <div class="flex items-center gap-3"><span class="flex size-10 items-center justify-center rounded-xl bg-orange-50 text-orange-600 dark:bg-orange-400/10 dark:text-orange-300"><UIcon name="i-lucide-file-pen-line" class="size-5" /></span><div><p class="text-[10px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">Reusable direction</p><h3 class="mt-1 text-base font-semibold text-highlighted">可复用创作提示</h3></div></div>
        <p v-if="reusePrompt" class="mt-5 whitespace-pre-wrap rounded-2xl bg-muted/45 p-4 text-xs leading-7 text-muted">{{ reusePrompt }}</p>
        <p v-if="negativePrompt" class="mt-3 text-[11px] leading-6 text-dimmed"><span class="font-semibold text-muted">规避：</span>{{ negativePrompt }}</p>
      </section>
      </div>

      <div v-else v-reveal="160" class="analysis-preview-shell flex min-w-0 flex-col gap-4 xl:min-h-[calc(100dvh-2rem)]">
        <div class="flex flex-wrap items-center justify-center gap-2 rounded-2xl bg-default px-4 py-3 text-xs text-muted shadow-sm ring-1 ring-black/5 dark:ring-white/10">
          <template v-for="(stage, index) in analysisStages" :key="`preview-${stage.label}`">
            <span class="inline-flex items-center gap-2"><b class="rounded-full bg-[#171717] px-2 py-1 text-[10px] text-white">STEP {{ index + 1 }}</b>{{ stage.label }}</span>
            <UIcon v-if="index < analysisStages.length - 1" name="i-lucide-arrow-right" class="size-3 text-dimmed" />
          </template>
        </div>

        <section class="grid items-stretch gap-3 lg:grid-cols-[minmax(0,1.55fr)_minmax(280px,.45fr)]">
          <article class="relative overflow-hidden rounded-3xl bg-[#171717] p-6 text-white shadow-xl shadow-black/10 ring-1 ring-white/10">
            <span class="pointer-events-none absolute -right-8 -top-16 size-56 rounded-full bg-orange-500/20 blur-3xl" />
            <div class="relative">
              <p class="text-xs font-semibold uppercase tracking-[0.2em] text-orange-300">02 · SCORE BLUEPRINT</p>
              <h2 class="mt-2 text-xl font-semibold tracking-tight">{{ analysisRuleTotal }} 分{{ scenarioReportTitle }}</h2>
              <p class="mt-2 max-w-3xl text-sm leading-6 text-white/60">读取后台“{{ analysisRuleName }}”的当前维度与权重；提交后锁定规则快照，并由服务端依据逐维证据重算总分。</p>
              <div class="mt-5 grid overflow-hidden rounded-2xl border border-white/10 bg-white/5 sm:grid-cols-3 sm:divide-x sm:divide-white/10">
                <div class="p-4"><span class="text-[11px] text-white/45">评分维度</span><b class="mt-1.5 block text-base">{{ scoreGuide.length }} 项规则维度</b></div>
                <div class="border-t border-white/10 p-4 sm:border-t-0"><span class="text-[11px] text-white/45">权重校验</span><b class="mt-1.5 block text-base tabular-nums">{{ scoreGuide.reduce((sum, item) => sum + item.weight, 0) }} / {{ analysisRuleTotal }}</b></div>
                <div class="border-t border-white/10 p-4 sm:border-t-0"><span class="text-[11px] text-white/45">总分口径</span><b class="mt-1.5 block text-base">服务端重算</b></div>
              </div>
            </div>
          </article>

          <article class="rounded-3xl bg-default p-5 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
            <span class="flex size-10 items-center justify-center rounded-xl bg-orange-50 text-orange-600 dark:bg-orange-400/10 dark:text-orange-300"><UIcon name="i-lucide-shield-check" class="size-5" /></span>
            <p class="mt-4 text-[11px] font-semibold uppercase tracking-[0.16em] text-orange-600 dark:text-orange-300">Evidence contract</p>
            <h3 class="mt-1 text-base font-semibold text-highlighted">只依据画面可见证据</h3>
            <ul class="mt-4 space-y-2.5 text-xs leading-5 text-muted">
              <li class="flex gap-2"><UIcon name="i-lucide-check" class="mt-0.5 size-3.5 shrink-0 text-emerald-500" />不可见内容不判定为缺失</li>
              <li class="flex gap-2"><UIcon name="i-lucide-check" class="mt-0.5 size-3.5 shrink-0 text-emerald-500" />量化、认证与口碑必须可核验</li>
              <li class="flex gap-2"><UIcon name="i-lucide-check" class="mt-0.5 size-3.5 shrink-0 text-emerald-500" />分值、维度与权重必须相互对账</li>
            </ul>
          </article>
        </section>

        <section>
          <div class="mb-2 flex items-end justify-between gap-4">
            <div><p class="text-[11px] font-semibold uppercase tracking-[0.16em] text-dimmed">Dimension blueprint</p><h3 class="mt-1 text-base font-semibold text-highlighted">{{ scoreGuide.length }} 维评分结构</h3></div>
            <span class="text-xs text-dimmed">权重合计 {{ analysisRuleTotal }}</span>
          </div>
          <ol class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6">
            <li v-for="(item, index) in scoreGuide" :key="`preview-dimension-${item.name}`" class="min-w-0 rounded-2xl bg-default p-3.5 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
              <div class="flex items-center justify-between gap-3"><span class="text-[10px] font-semibold text-dimmed">0{{ index + 1 }}</span><b class="text-xs tabular-nums text-orange-600 dark:text-orange-300">{{ item.weight }}</b></div>
              <h4 class="mt-2 text-sm font-semibold text-highlighted">{{ item.name }}</h4>
              <p class="mt-1.5 line-clamp-2 text-[11px] leading-5 text-muted">{{ item.desc }}</p>
            </li>
          </ol>
        </section>

        <section class="grid gap-3 lg:grid-cols-2">
          <article class="rounded-2xl bg-emerald-50/60 p-4 ring-1 ring-emerald-100 dark:bg-emerald-400/5 dark:ring-emerald-400/10">
            <div class="flex items-center gap-2 text-emerald-700 dark:text-emerald-300"><UIcon name="i-lucide-circle-check" class="size-4" /><h3 class="text-sm font-semibold">证据结论</h3></div>
            <p class="mt-3 text-xs leading-5 text-muted">报告先汇总画面中可以确认的结构、内容与相对优势，再展示每个维度的判断依据和置信度。</p>
          </article>
          <article class="rounded-2xl bg-orange-50/70 p-4 ring-1 ring-orange-100 dark:bg-orange-400/5 dark:ring-orange-400/10">
            <div class="flex items-center gap-2 text-orange-700 dark:text-orange-300"><UIcon name="i-lucide-triangle-alert" class="size-4" /><h3 class="text-sm font-semibold">风险与观察边界</h3></div>
            <p class="mt-3 text-xs leading-5 text-muted">明确区分“画面已证实的问题”和“当前素材无法判断的内容”，避免把不可见信息误写成确定缺失。</p>
          </article>
        </section>

        <article class="rounded-2xl bg-default p-4 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
          <div class="flex items-center gap-2"><UIcon name="i-lucide-route" class="size-4 text-orange-500" /><h3 class="text-sm font-semibold text-highlighted">从证据到行动</h3></div>
          <div class="mt-3 grid gap-2 sm:grid-cols-3">
            <div class="rounded-xl bg-muted/45 p-3"><b class="text-xs text-highlighted">01 · 定位问题</b><p class="mt-1 text-[11px] leading-5 text-muted">说明问题发生在哪个画面或模块。</p></div>
            <div class="rounded-xl bg-muted/45 p-3"><b class="text-xs text-highlighted">02 · 给出动作</b><p class="mt-1 text-[11px] leading-5 text-muted">按优先级整理可直接执行的修改方案。</p></div>
            <div class="rounded-xl bg-muted/45 p-3"><b class="text-xs text-highlighted">03 · 标记核验</b><p class="mt-1 text-[11px] leading-5 text-muted">对未证实指标、参数和背书明确标注。</p></div>
          </div>
          <div class="mt-4 grid gap-3 border-t border-default pt-4 lg:grid-cols-2">
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-[0.15em] text-dimmed">Report deliverables</p>
              <div class="mt-2 flex flex-wrap gap-2 text-[11px] text-muted">
                <span class="rounded-full bg-muted px-2.5 py-1">综合诊断</span><span class="rounded-full bg-muted px-2.5 py-1">维度证据</span><span class="rounded-full bg-muted px-2.5 py-1">{{ reportStructureLabel }}</span><span class="rounded-full bg-muted px-2.5 py-1">行动清单</span><span class="rounded-full bg-muted px-2.5 py-1">PNG 报告</span>
              </div>
            </div>
            <div>
              <p class="text-[11px] font-semibold uppercase tracking-[0.15em] text-dimmed">Input guidance</p>
              <p class="mt-2 text-[11px] leading-5 text-muted">{{ scenarioInputGuidance }}</p>
            </div>
          </div>
        </article>

        <section class="analysis-preview-footer grid min-h-0 flex-1 gap-3 lg:grid-cols-2">
          <article class="h-full rounded-2xl bg-default p-4 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
            <div class="flex items-center gap-2"><UIcon name="i-lucide-badge-check" class="size-4 text-orange-500" /><h3 class="text-sm font-semibold text-highlighted">评分可信度说明</h3></div>
            <ul class="mt-3 grid gap-2 text-[11px] leading-5 text-muted sm:grid-cols-3 lg:grid-cols-1 2xl:grid-cols-3">
              <li class="rounded-xl bg-muted/45 p-2.5"><b class="block text-highlighted">规则对账</b><span class="mt-1 block">维度、权重和总分一致后才展示精确分值。</span></li>
              <li class="rounded-xl bg-muted/45 p-2.5"><b class="block text-highlighted">证据充分</b><span class="mt-1 block">关键维度不可见时暂停评分，不把未知当缺失。</span></li>
              <li class="rounded-xl bg-muted/45 p-2.5"><b class="block text-highlighted">旧报告兼容</b><span class="mt-1 block">保留原始证据与建议，但不生成误导性排名。</span></li>
            </ul>
          </article>
          <article class="h-full rounded-2xl bg-default p-4 shadow-sm ring-1 ring-black/5 dark:ring-white/10">
            <div class="flex items-center gap-2"><UIcon name="i-lucide-lightbulb" class="size-4 text-orange-500" /><h3 class="text-sm font-semibold text-highlighted">使用提示</h3></div>
            <ul class="mt-3 grid gap-2 text-[11px] leading-5 text-muted sm:grid-cols-3 lg:grid-cols-1 2xl:grid-cols-3">
              <li class="rounded-xl bg-muted/45 p-2.5"><b class="block text-highlighted">完整素材</b><span class="mt-1 block">{{ scenarioMaterialTip }}</span></li>
              <li class="rounded-xl bg-muted/45 p-2.5"><b class="block text-highlighted">历史可回看</b><span class="mt-1 block">已完成报告会保存到下方历史，不重复调用模型。</span></li>
              <li class="rounded-xl bg-muted/45 p-2.5"><b class="block text-highlighted">结果可保存</b><span class="mt-1 block">生成后可导出完整 PNG 报告用于复盘与协作。</span></li>
            </ul>
          </article>
        </section>
      </div>
    </div>

    <UModal
      v-model:open="historyOpen"
      title="素材分析历史"
      description="回看当前账号提交过的分析任务与可视化报告，不会重新调用模型或产生费用。"
      :ui="{ content: 'sm:max-w-[min(94vw,1160px)]' }"
    >
      <template #body>
        <div class="flex flex-col gap-4 border-b border-default pb-4 sm:flex-row sm:items-center sm:justify-between">
          <p class="text-[10px] font-semibold uppercase tracking-[0.18em] text-orange-600 dark:text-orange-300">Report archive · {{ historyStats.total }}</p>
          <div class="flex flex-wrap gap-2" role="tablist" aria-label="分析历史状态筛选">
            <button
              v-for="item in historyFilters"
              :key="item.value"
              type="button"
              role="tab"
              :aria-selected="historyFilter === item.value"
              class="rounded-full px-3 py-2 text-[11px] font-medium transition"
              :class="historyFilter === item.value ? 'bg-[#171717] text-white' : 'bg-muted text-muted hover:text-highlighted'"
              @click="historyFilter = item.value"
            >
              {{ item.label }} · {{ historyStats[item.count] }}
            </button>
          </div>
        </div>

        <div v-if="historyError" class="mt-5 flex items-center justify-between gap-4 rounded-2xl border border-error/20 bg-error/5 px-4 py-3">
          <p class="text-xs text-error">{{ historyError }}</p>
          <UButton color="neutral" variant="outline" size="sm" icon="i-lucide-refresh-cw" @click="loadHistory(true)">重新加载</UButton>
        </div>

        <div v-else class="mt-5 max-h-[min(68dvh,720px)] overflow-y-auto pr-1">
          <div v-if="historyLoading && !historyTasks.length" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <div v-for="index in 3" :key="index" class="h-48 animate-pulse rounded-2xl bg-muted" />
          </div>
          <div v-else-if="historyTasks.length" class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            <article v-for="task in historyTasks" :key="task.id" class="history-report-card" :data-status="historyStatusMeta(task.status).tone">
              <div class="flex items-start justify-between gap-3">
                <span class="history-status" :data-tone="historyStatusMeta(task.status).tone"><UIcon :name="historyStatusMeta(task.status).icon" class="size-3.5" />{{ historyStatusMeta(task.status).label }}</span>
                <time class="text-[10px] tabular-nums text-dimmed">{{ task.createdAt || '时间未记录' }}</time>
              </div>
              <div class="mt-4 flex items-start justify-between gap-4">
                <div class="min-w-0">
                  <p class="truncate text-xs font-semibold text-highlighted">{{ task.taskNo }}</p>
                  <p class="mt-1 text-[10px] text-dimmed">{{ historySourceText(task) }} · {{ historyRuleText(task) }}</p>
                </div>
                <span class="shrink-0 text-right text-xs font-semibold tabular-nums" :class="task.report?.scoreMeta.trusted ? 'text-orange-600 dark:text-orange-300' : 'text-dimmed'">{{ historyScoreText(task) }}</span>
              </div>
              <p class="mt-4 line-clamp-2 min-h-10 text-[11px] leading-5 text-muted">{{ task.failReason || task.summary || '任务暂未返回摘要。' }}</p>
              <div class="mt-5 flex items-center justify-between border-t border-default pt-3">
                <span class="text-[10px] text-dimmed">{{ task.report?.dimensions.length || 0 }} 个报告维度</span>
                <UButton
                  size="xs"
                  color="neutral"
                  variant="outline"
                  icon="i-lucide-chart-no-axes-combined"
                  :loading="openingHistoryId === task.id"
                  :disabled="analyzing"
                  @click="openHistoryReport(task)"
                >
                  {{ task.report ? '查看报告' : '查看状态' }}
                </UButton>
              </div>
            </article>
          </div>
          <div v-else class="flex flex-col items-center py-10 text-center">
            <span class="flex size-12 items-center justify-center rounded-2xl bg-muted text-muted"><UIcon name="i-lucide-archive" class="size-5" /></span>
            <h3 class="mt-4 text-sm font-semibold text-highlighted">暂无该状态的分析记录</h3>
            <p class="mt-1.5 text-xs text-muted">完成第一次素材分析后，报告会自动进入这里。</p>
          </div>
          <div v-if="historyMore" class="mt-5 flex justify-center border-t border-default pt-5">
            <UButton color="neutral" variant="outline" icon="i-lucide-chevrons-down" :loading="historyLoading" @click="loadHistory(false)">加载更多历史</UButton>
          </div>
        </div>
      </template>
    </UModal>
  </div>
</template>

<style scoped>
.analysis-page {
  --analysis-accent: #f97316;
}

.analysis-status-card {
  isolation: isolate;
}

.analysis-live-workspace {
  background:
    radial-gradient(circle at 8% 0%, rgb(249 115 22 / 8%), transparent 34%),
    color-mix(in srgb, var(--ui-bg-muted) 34%, transparent);
}

.analysis-scanner-grid {
  opacity: 0.22;
  background-image:
    linear-gradient(rgb(255 255 255 / 12%) 1px, transparent 1px),
    linear-gradient(90deg, rgb(255 255 255 / 12%) 1px, transparent 1px);
  background-size: 28px 28px;
}

.analysis-scanner-vignette {
  background: radial-gradient(circle at center, transparent 5%, rgb(0 0 0 / 18%) 58%, rgb(0 0 0 / 68%) 100%);
}

.analysis-scanner-line {
  top: 12%;
  z-index: 1;
  height: 2px;
  background: linear-gradient(90deg, transparent, rgb(251 146 60 / 95%) 18% 82%, transparent);
  box-shadow: 0 0 20px rgb(249 115 22 / 85%), 0 10px 35px rgb(249 115 22 / 22%);
  animation: analysis-scan 2.8s cubic-bezier(.45, 0, .55, 1) infinite;
}

.analysis-live-dot { animation: analysis-breathe 1.5s ease-in-out infinite; }

.analysis-focus-mark {
  box-shadow: 0 0 0 0 rgb(249 115 22 / 24%);
  animation: analysis-focus-pulse 2.2s ease-out infinite;
}

.analysis-progress > span {
  display: block;
  height: 100%;
  border-radius: inherit;
  background: linear-gradient(90deg, #fb923c, #f97316);
  transition: width 480ms cubic-bezier(.16, 1, .3, 1);
}

.analysis-progress[data-indeterminate='true'] > span {
  width: 34%;
  animation: analysis-progress-slide 1.7s cubic-bezier(.45, 0, .55, 1) infinite;
}

.analysis-work-item {
  color: var(--ui-text-dimmed);
  transition: border-color 180ms ease, background-color 180ms ease, color 180ms ease;
}

.analysis-work-icon {
  color: var(--ui-text-dimmed);
  background: var(--ui-bg-muted);
}

.analysis-work-item[data-state='done'] { color: var(--ui-text-muted); }
.analysis-work-item[data-state='done'] .analysis-work-icon { color: white; background: #171717; }
.analysis-work-item[data-state='active'] {
  color: var(--ui-text-highlighted);
  border-color: rgb(249 115 22 / 24%);
  background: color-mix(in srgb, var(--analysis-accent) 5%, var(--ui-bg));
}
.analysis-work-item[data-state='active'] .analysis-work-icon { color: #ea580c; background: #fff7ed; }
.analysis-work-item[data-state='active'] .analysis-work-icon :deep(svg) { animation: analysis-rotate 1.2s linear infinite; }

.analysis-complete-mark { animation: analysis-complete-pop 480ms cubic-bezier(.16, 1, .3, 1) both; }

.analysis-insight-card {
  min-width: 0;
  min-height: 188px;
  padding: 18px;
  border: 1px solid var(--ui-border);
  border-radius: 18px;
  background:
    linear-gradient(145deg, color-mix(in srgb, var(--analysis-insight-tint) 7%, var(--ui-bg)) 0%, var(--ui-bg) 72%);
}

.analysis-insight-card--positive {
  --analysis-insight-tint: #10b981;
}

.analysis-insight-card--warning,
.analysis-insight-card--action {
  --analysis-insight-tint: var(--analysis-accent);
}

.history-report-card {
  position: relative;
  min-width: 0;
  overflow: hidden;
  padding: 16px;
  border: 1px solid var(--ui-border);
  border-radius: 18px;
  background: linear-gradient(155deg, color-mix(in srgb, var(--history-tone, #94a3b8) 5%, var(--ui-bg)) 0%, var(--ui-bg) 62%);
  transition: border-color 180ms ease, transform 180ms ease, box-shadow 180ms ease;
}

.history-report-card::before {
  position: absolute;
  inset: 0 0 auto;
  height: 2px;
  background: var(--history-tone, #94a3b8);
  content: '';
}

.history-report-card[data-status='success'] { --history-tone: #10b981; }
.history-report-card[data-status='warning'] { --history-tone: #f59e0b; }
.history-report-card[data-status='error'] { --history-tone: #ef4444; }

.history-report-card:hover {
  border-color: color-mix(in srgb, var(--history-tone, #94a3b8) 35%, var(--ui-border));
  box-shadow: 0 16px 36px rgb(15 23 42 / 0.07);
  transform: translateY(-2px);
}

.history-status {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 5px 8px;
  border-radius: 9999px;
  color: var(--ui-text-muted);
  background: var(--ui-bg-muted);
  font-size: 10px;
  font-weight: 600;
}

.history-status[data-tone='success'] { color: #047857; background: #ecfdf5; }
.history-status[data-tone='warning'] { color: #b45309; background: #fffbeb; }
.history-status[data-tone='error'] { color: #b91c1c; background: #fef2f2; }

.analysis-activity-dot {
  position: absolute;
  top: 8px;
  right: 8px;
  width: 7px;
  height: 7px;
  border: 2px solid var(--ui-bg);
  border-radius: 9999px;
  background: var(--analysis-accent);
  box-sizing: content-box;
  animation: analysis-breathe 1.8s ease-in-out infinite;
}

.analysis-stage-item {
  color: var(--ui-text-dimmed);
  background: color-mix(in srgb, var(--ui-bg-muted) 34%, transparent);
}

.analysis-stage-item::before {
  position: absolute;
  top: 0;
  left: 20px;
  right: 20px;
  height: 2px;
  border-radius: 9999px;
  background: transparent;
  content: '';
}

.analysis-stage-number {
  color: var(--ui-text-dimmed);
  background: var(--ui-bg-muted);
  box-shadow: inset 0 0 0 1px var(--ui-border);
}

.analysis-stage-item[data-state='done'] {
  color: var(--ui-text-muted);
}

.analysis-stage-item[data-state='done'] .analysis-stage-number {
  color: white;
  background: #171717;
  box-shadow: none;
}

.analysis-stage-item[data-state='active'] {
  color: var(--ui-text-highlighted);
  background: color-mix(in srgb, var(--analysis-accent) 6%, var(--ui-bg));
}

.analysis-stage-item[data-state='active']::before {
  background: var(--analysis-accent);
}

.analysis-stage-item[data-state='active'] .analysis-stage-number {
  color: #c2410c;
  background: #fff7ed;
  box-shadow: inset 0 0 0 1px rgb(251 146 60 / 0.3);
}

@keyframes analysis-breathe {
  0%, 100% { opacity: 0.45; transform: scale(0.8); }
  50% { opacity: 1; transform: scale(1.15); }
}

@keyframes analysis-scan {
  0% { top: 12%; opacity: 0; }
  12% { opacity: 1; }
  88% { opacity: 1; }
  100% { top: 88%; opacity: 0; }
}

@keyframes analysis-focus-pulse {
  0% { box-shadow: 0 0 0 0 rgb(249 115 22 / 26%); }
  70%, 100% { box-shadow: 0 0 0 22px rgb(249 115 22 / 0%); }
}

@keyframes analysis-progress-slide {
  0% { transform: translateX(-115%); }
  100% { transform: translateX(325%); }
}

@keyframes analysis-rotate { to { transform: rotate(360deg); } }

@keyframes analysis-complete-pop {
  0% { opacity: 0; transform: scale(.6); }
  100% { opacity: 1; transform: scale(1); }
}

@media (prefers-reduced-motion: reduce) {
  .analysis-activity-dot,
  .analysis-live-dot,
  .analysis-focus-mark,
  .analysis-scanner-line,
  .analysis-progress[data-indeterminate='true'] > span,
  .analysis-work-item[data-state='active'] .analysis-work-icon :deep(svg),
  .analysis-complete-mark { animation: none; }
  .analysis-scanner-line { top: 50%; opacity: .7; }
  .analysis-progress[data-indeterminate='true'] > span { width: 42%; transform: none; }
}

.score-arc {
  --analysis-score: 0deg;
  display: grid;
  width: 176px;
  aspect-ratio: 1;
  place-items: center;
  border-radius: 9999px;
  background: conic-gradient(var(--analysis-accent) var(--analysis-score), rgb(255 255 255 / 0.1) 0);
  box-shadow: 0 0 0 1px rgb(255 255 255 / 0.08), 0 24px 60px rgb(0 0 0 / 0.24);
}

.score-arc--untrusted {
  background:
    radial-gradient(circle at center, transparent 61%, rgb(255 255 255 / 0.08) 62% 66%, transparent 67%),
    repeating-conic-gradient(rgb(255 255 255 / 0.2) 0 7deg, transparent 7deg 13deg);
}

.score-arc--compact { width: 132px; box-shadow: 0 0 0 1px rgb(255 255 255 / 0.08), 0 16px 36px rgb(0 0 0 / 0.2); }
.score-arc--compact .score-arc__inner { width: 106px; }

.score-arc__inner {
  display: flex;
  width: 142px;
  aspect-ratio: 1;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  border-radius: 9999px;
  background: #151515;
}
</style>
