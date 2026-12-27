import type {
  AccountAssetDetails,
  AccountOverview,
  DetailSegment,
  ExportCreatePayload,
  ExportCreateResult,
  ExportListResult,
  ExportRecord,
  ExportStats,
  ExportStatus,
  HomeStat,
  Industry,
  LanguageItem,
  MaterialType,
  PackageActionResult,
  PlatformSpec,
  Plan,
  PcCategoryGroup,
  RatioSpec,
  SellingPoint,
  ShowcaseCase,
  Skill,
  SkillType,
} from '@/types'
import { normalizePcHomeDecoration, type PcHomeDecoration } from '@/data/homeDecoration'
import type { AppNotification, NotificationType } from '@/data/notifications'
import { normalizeImagePreviewUrl, normalizeWebResourceUrl } from '@/lib/safeUrl'
import { resolveTenantSn, tenantStorageKey } from '@/lib/tenant'

interface RuntimeConfig {
  API_BASE_URL?: string
  TENANT_SN?: string
  APP_CODE?: string
  DEPLOY_TOKEN?: string
}

export interface PublicContentConfig {
  email_auth_enabled?: boolean
  auth_config?: {
    login_ways?: number[]
    register_open?: boolean
    register_mode?: 'direct' | 'email' | 'sms'
    login_agreement?: boolean
    wechat_auth?: boolean
    login_captcha?: boolean
    register_captcha?: boolean
    register_sms?: boolean
    email_verification?: boolean
    email_delivery_ready?: boolean
    password_recovery_enabled?: boolean
    password_recovery_email_enabled?: boolean
    password_recovery_sms_enabled?: boolean
  }
  agreements?: {
    service?: { title?: string; content?: string }
    privacy?: { title?: string; content?: string }
  }
  stats?: HomeStat[]
  platforms?: PlatformSpec[]
  languages?: LanguageItem[]
  industries?: Industry[]
  pc_categories?: PcCategoryGroup[]
  material_types?: MaterialType[]
  specs?: Array<RatioSpec & { code: string; name: string }>
  detail_segments?: DetailSegment[]
  selling_points?: SellingPoint[]
  skill_types?: SkillType[]
  skills?: Skill[]
  negative_presets?: string[]
  models?: AiModelOption[]
  scene_assignments?: AiSceneAssignment[]
  analysis_scenarios?: AnalysisScenarioConfig[]
  score_rules?: ScoreRuleConfig[]
  analysis_watermark?: {
    enabled?: boolean | number
    mode?: 'text' | 'image' | 'both'
    text_content?: string
    text_opacity?: number
    text_position?: string
    image_url?: string
    image_opacity?: number
    image_position?: string
    image_available?: boolean | number
  }
}

export interface AnalysisScenarioConfig {
  code: string
  name: string
  description: string
  skill_code: string
  task_type: string
  score_rule_code: string
  source_types: Array<'public_url' | 'image_upload'>
  source_count_min: number
  source_count_max: number
  recommended_source_count: number
  source_roles?: string[]
  upload_label: string
  report_title: string
  rule_name?: string
  rule_total_score?: number
}

export interface ScoreRuleDimensionConfig {
  code: string
  name: string
  weight: number
  criteria: string
  sort: number
}

export interface ScoreRuleConfig {
  code: string
  name: string
  platform_code: string
  industry_code: string
  total_score: number
  url_policy: string
  dimensions: ScoreRuleDimensionConfig[]
}

export interface ShowcaseListQuery {
  pageNo?: number
  pageSize?: number
  caseTypes?: string[]
  type?: string
  platformCodes?: string[]
  platform?: string
}

export interface ShowcaseListResult {
  lists: ShowcaseCase[]
  count: number
  pageNo: number
  pageSize: number
  more: boolean
  availablePlatformCodes: string[]
}

export interface AiModelOption {
  code: string
  name: string
  model_type: 'text' | 'image' | 'vision' | 'video' | 'multimodal' | string
  capabilities: string[]
  capability_profile?: {
    verified?: boolean
    source?: string
    output?: {
      business_ratios?: string[]
      provider_ratios?: string[]
      sizes?: string[]
      qualities?: string[]
      durations?: string[]
      modes?: string[]
      defaults?: Record<string, string>
    }
    inputs?: {
      reference_images?: {
        supported?: boolean
        multiple?: boolean
        max_count?: number
        max_bytes?: number
        mime_types?: string[]
        extensions?: string[]
        limit_basis?: string
      }
      reference_videos?: {
        supported?: boolean
        max_count?: number
        max_bytes?: number
        mime_types?: string[]
        extensions?: string[]
        max_duration_seconds?: number
      }
    }
  }
}

export interface AiSceneAssignment {
  code: string
  name: string
  scene_type: string
  skill_code: string
  task_type: string
  material_type: string
  platform_code: string
  spec_codes: string[]
  model_code: string
  fallback_model_code: string
  selectable_model_codes?: string[]
  model_credit_rules?: Record<
    string,
    {
      base_credits?: number
      unit?: 'task' | 'image' | 'second' | string
      video_credit_rules?: Array<{
        resolution: string
        duration: string
        credits: number
      }>
    }
  >
  max_count?: number
  max_count_by_model?: Record<string, number>
  detail_slice_ratio_by_model?: Record<string, string>
  video_credit_rules?: Array<{
    resolution: string
    duration: string
    credits: number
  }>
}

export interface GenerationCreatePayload {
  skill_code: string
  scene_code?: string
  model_code: string
  material_type: string
  platform_code: string
  industry_code: string
  language_codes: string[]
  ratio: string
  spec_code?: string
  duration?: number
  resolution?: string
  detail_segments?: string[]
  selling_points?: string[]
  sku_colors?: string[]
  product_name?: string
  product_desc?: string
  prompt?: string
  negative_prompt?: string
  source_images?: string[]
  source_videos?: string[]
  generate_count: number
  client_request_id?: string
  model_image?: string
  fashion_mode?: 'single' | 'multi'
  fashion_prompt?: string
  garments?: Array<{ category: 'top' | 'bottom' | 'dress' | 'outerwear' | 'shoes'; image: string }>
  background?: {
    mode: 'preset' | 'prompt' | 'reference'
    preset_code?: string
    prompt?: string
    reference_image?: string
  }
  pose?: { preset_codes: string[]; prompt?: string }
}

export interface BackgroundRemovalCreatePayload {
  skill_code: 'background_remove'
  task_type: 'background_remove'
  client_request_id: string
  source_image: string
  output_format: 'webp' | 'png'
  crop: 0 | 1
  border: 0 | 1 | 2
  stamp_crop: 0 | 1
  generate_count: 1
}

export interface GenerationCreateResult {
  task_id: number
  task_no: string
  status: string
  skill_code: string
  scene_code: string
  model_code: string
  estimated_credits: number
  billing_unit?: 'task' | 'image' | 'second'
  unit_credits?: number
  billing_mode: 'package' | 'credit' | 'mixed'
  idempotent_replay?: boolean
  message: string
}

export interface GenerationTaskResult {
  id: number
  result_type: 'image' | 'video' | string
  file_url: string
  thumb_url: string
  status: string
  cover_status: string
  cover_error: string
  width?: number
  height?: number
  duration?: number
  created_at?: string
  role?: 'composite' | 'segment' | string
  segment_code?: string
  segment_name?: string
  segment_index?: number
  segment_count?: number
}

export interface GenerationTaskDetail {
  id: number
  task_no: string
  status: string
  phase: string
  progress: number
  summary: string
  fail_reason: string
  estimated_credits?: number
  billing_unit?: 'task' | 'image' | 'second'
  unit_credits?: number
  billing_mode?: 'package' | 'credit' | 'mixed'
  can_cancel: boolean
  external_task_id?: string
  reference_images?: string[]
  results: GenerationTaskResult[]
}

export type GenerationHistoryStatus =
  | 'queued'
  | 'submitting'
  | 'processing'
  | 'persisting'
  | 'succeeded'
  | 'failed'
  | 'cancelled'

export type GenerationHistoryFilter = 'all' | 'succeeded' | 'processing' | 'failed' | 'cancelled'

export interface GenerationHistoryTask {
  id: number
  taskNo: string
  externalTaskId: string
  referenceImages: string[]
  skillCode: string
  sceneCode: string
  modelCode: string
  taskType: string
  materialType: string
  kind: string
  platform: string
  industry: string
  languageCodes: string[]
  ratio: string
  status: GenerationHistoryStatus
  progress: number
  phase: string
  summary: string
  failReason: string
  canCancel: boolean
  createdAt: string
  results: GenerationTaskResult[]
}

export interface GenerationHistoryStats {
  total: number
  succeeded: number
  processing: number
  failed: number
  cancelled: number
}

export interface GenerationHistoryListResult {
  tasks: GenerationHistoryTask[]
  stats: GenerationHistoryStats
  count: number
  pageNo: number
  pageSize: number
  more: boolean
}

export interface GenerationPreviewResult {
  skill_code: string
  scene_code: string
  scene_name: string
  model_code: string
  model_name: string
  interface_ready: boolean
  estimated_credits: number
  billing_unit?: 'task' | 'image' | 'second'
  unit_credits?: number
  message: string
}

export interface AnalysisCreatePayload {
  skill_code: string
  task_type: string
  source_type: 'public_url' | 'image_upload'
  source_url?: string
  file_url?: string
  file_name?: string
  sources?: Array<{
    source_type: 'public_url' | 'image_upload'
    source_url?: string
    file_url?: string
    file_name?: string
    source_role?: string
  }>
  source_roles?: string[]
  prompt?: string
  platform_code?: string
  industry_code?: string
  language_code?: string
  score_rule_code: string
}

export interface AnalysisCreateResult {
  task_id: number
  task_no: string
  status: string
  phase: string
  skill_code: string
  task_type: string
  score_rule_code: string
  scene_code: string
  model_code: string
  estimated_credits: number
  billing_mode: 'package' | 'credit'
  message: string
}

export interface AnalysisDimension {
  code: string
  name: string
  score: number
  weight: number
  comment: string
  evidence: string[]
  confidence: string
}

export interface AnalysisStructureItem {
  title: string
  evidence: string
  assessment: string
  confidence: string
}

export interface AnalysisAction {
  priority: number
  title: string
  dimensionCode: string
  issue: string
  evidence: string
  action: string
  verification: string
  requiresVerification: boolean
}

export interface AnalysisRisk {
  level: 'high' | 'medium' | 'low' | ''
  issue: string
  evidence: string
}

export interface AnalysisScoreMeta {
  schemaVersion: number
  trusted: boolean
  status: string
  source: string
  ruleCode: string
  ruleName: string
  configuredTotal: number
  calculatedTotal: number
  providerTotal: number | null
  providerTotalMatches: boolean
  notice: string
  validationErrors: string[]
  rawScale: number
  ruleSnapshotSource: string
  ruleSnapshotHash: string
  ruleResolvedAt: string
}

export interface AnalysisReport {
  totalScore: number
  scoreMeta: AnalysisScoreMeta
  dimensions: AnalysisDimension[]
  structureSummary: string[]
  structureDetails: AnalysisStructureItem[]
  optimizationAdvice: string[]
  optimizationActions: AnalysisAction[]
  clonePrompt: string
  negativePrompt: string
  riskSummary: string[]
  risks: AnalysisRisk[]
}

export interface AnalysisTaskDetail {
  id: number
  taskNo: string
  skillCode: string
  taskType: string
  sourceType: string
  platform: string
  industry: string
  scoreRuleCode: string
  status: string
  phase: string
  progress: number
  summary: string
  failReason: string
  canCancel: boolean
  createdAt: string
  report: AnalysisReport | null
}

export interface AnalysisHistoryStats {
  total: number
  succeeded: number
  processing: number
  failed: number
  cancelled: number
}

export interface AnalysisHistoryListResult {
  tasks: AnalysisTaskDetail[]
  stats: AnalysisHistoryStats
  count: number
  pageNo: number
  pageSize: number
  more: boolean
}

export interface LoginResult {
  nickname: string
  account: string
  mobile: string
  email: string
  sn: string
  avatar: string
  token: string
}

export interface AvatarUploadResult {
  storagePath: string
  previewUrl: string
}

export interface AnalysisImageUploadResult {
  storagePath: string
  previewUrl: string
  fileName: string
}

export interface SourceVideoUploadResult {
  storagePath: string
  previewUrl: string
  fileName: string
}

export interface PromptPolishPayload {
  prompt: string
  material_type?: string
  ratio?: string
}

export interface ViralClonePayload {
  images: string[]
  requirement?: string
}

export interface PromptAssistantResult {
  prompt: string
  model: string
}

export interface OnlinePackageOrder {
  orderId: number
  orderNo: string
  packageCode: string
  packageName: string
  productType: 'package' | 'credit'
  creditAmount: number
  orderAmount: number
  payStatus: number
  fulfillmentStatus: 'pending' | 'fulfilled' | 'manual_review'
  idempotent: boolean
}

export interface OnlinePayStatus {
  payStatus: number
  fulfillmentStatus: 'pending' | 'fulfilled' | 'manual_review'
  providerStatus: string
  providerState: string
}

export interface OnlinePayWay {
  id: number
  name: string
  payWay: number
  icon: string
  extra: string
  isDefault: boolean
}

export interface OnlinePrepayResult {
  payWay: number
  config: unknown
  orderId: number
  orderNo: string
  payStatus: number
  fulfillmentStatus: 'pending' | 'fulfilled' | 'manual_review'
  replacedOrderId: number
}

export interface AuthCaptcha {
  token: string
  image: string
  expiresIn: number
}

export interface CreationTool {
  label: string
  desc: string
  icon: string
  to: string
  code: string
}

export interface NotificationListResult {
  items: AppNotification[]
  count: number
  unreadCount: number
  more: boolean
}

declare global {
  interface Window {
    __APP_PC_CONFIG__?: RuntimeConfig
  }
}

let configPromise: Promise<PublicContentConfig> | undefined

function runtimeConfig(): RuntimeConfig {
  return window.__APP_PC_CONFIG__ || {}
}

function tenantSn(): string {
  return resolveTenantSn()
}

function apiUrl(path: string): URL {
  const config = runtimeConfig()
  const base = (config.API_BASE_URL || '').replace(/\/$/, '')
  const url = new URL(`${base}${path}`, window.location.origin)
  const sn = tenantSn()
  const appCode = String(config.APP_CODE || 'ecom_design').trim()
  const deploymentToken = String(config.DEPLOY_TOKEN || '').trim()
  if (sn) url.searchParams.set('tenant_sn', sn)
  if (/^[a-z0-9_]{1,50}$/.test(appCode)) url.searchParams.set('app_code', appCode)
  if (/^[a-f0-9]{64}$/.test(deploymentToken)) url.searchParams.set('deploy_token', deploymentToken)
  return url
}

function savedToken(): string {
  const key = tenantStorageKey('ecom_design_token')
  return key ? window.localStorage.getItem(key) || '' : ''
}

function requiredToken(explicitToken = ''): string {
  const token = String(explicitToken || savedToken()).trim()
  if (!token) throw new Error('请先登录后再继续')
  return token
}

async function authenticatedRequest(
  path: string,
  options: RequestInit = {},
  sessionToken = '',
  errorLabel = '请求失败',
): Promise<unknown> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl(path)
  url.searchParams.set('tenant_sn', sn)
  const token = requiredToken(sessionToken)
  const response = await fetch(url, {
    ...options,
    headers: {
      Accept: 'application/json',
      ...(options.body ? { 'Content-Type': 'application/json' } : {}),
      ...options.headers,
      token,
    },
  })
  let result: { code?: number; msg?: string; data?: unknown } = {}
  try {
    result = await response.json()
  } catch {
    if (!response.ok) throw new Error(`${errorLabel}：HTTP ${response.status}`)
    throw new Error(`${errorLabel}：接口返回格式错误`)
  }
  if (!response.ok || result?.code !== 1) {
    throw new Error(result?.msg || `${errorLabel}：HTTP ${response.status}`)
  }
  return result.data ?? {}
}

function numberValue(value: unknown, fallback = 0): number {
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : fallback
}

function notificationTime(value: unknown): { createdAt: string; relative: string } {
  const numeric = numberValue(value)
  const date =
    numeric > 0
      ? new Date(numeric > 1e12 ? numeric : numeric * 1000)
      : new Date(String(value || '').replace(' ', 'T'))
  if (Number.isNaN(date.getTime())) return { createdAt: '', relative: '' }
  const seconds = Math.max(0, Math.floor((Date.now() - date.getTime()) / 1000))
  let relative = ''
  if (seconds < 60) relative = '刚刚'
  else if (seconds < 3600) relative = `${Math.floor(seconds / 60)} 分钟前`
  else if (seconds < 86400) relative = `${Math.floor(seconds / 3600)} 小时前`
  else if (seconds < 604800) relative = `${Math.floor(seconds / 86400)} 天前`
  else
    relative = new Intl.DateTimeFormat('zh-CN', {
      month: '2-digit',
      day: '2-digit',
      hour: '2-digit',
      minute: '2-digit',
      hour12: false,
    }).format(date)
  return { createdAt: date.toISOString(), relative }
}

function normalizeNotification(value: unknown): AppNotification {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const rawType = String(row.type || 'info')
  const type: NotificationType = ['success', 'info', 'warning', 'error'].includes(rawType)
    ? (rawType as NotificationType)
    : 'info'
  const time = notificationTime(row.create_time ?? row.created_at)
  const sourceType = String(row.source_type || '')
  const sourceId = numberValue(row.source_id)
  const rawActionUrl = String(row.action_url || '')
  const actionUrl =
    sourceType === 'generation' &&
    sourceId > 0 &&
    ['/exports', '/history', '/works'].includes(rawActionUrl)
      ? `/works/${sourceId}`
      : sourceType === 'generation' && ['/exports', '/history'].includes(rawActionUrl)
        ? '/works'
        : rawActionUrl
  return {
    id: String(row.id || ''),
    title: String(row.title || ''),
    desc: String(row.content ?? row.desc ?? ''),
    time: time.relative,
    createdAt: time.createdAt,
    type,
    read: Boolean(row.read) || numberValue(row.read_time) > 0,
    actionUrl: /^(?:\/(?:works|history)(?:\/\d+)?|\/analysis|\/account)$/.test(actionUrl)
      ? actionUrl
      : '',
    sourceType,
    sourceId,
    event: String(row.event || ''),
  }
}

function displayTime(value: unknown): string {
  if (typeof value === 'number' || /^\d{10,13}$/.test(String(value || ''))) {
    const raw = numberValue(value)
    const timestamp = raw > 1e12 ? raw : raw * 1000
    if (timestamp > 0) {
      return new Intl.DateTimeFormat('zh-CN', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
      })
        .format(new Date(timestamp))
        .replaceAll('/', '-')
    }
  }
  return String(value || '')
}

function displaySize(bytes: number): string {
  if (bytes <= 0) return '—'
  const units = ['B', 'KB', 'MB', 'GB']
  const index = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1)
  const value = bytes / 1024 ** index
  return `${value >= 10 || index === 0 ? value.toFixed(0) : value.toFixed(1)} ${units[index]}`
}

function generationHistoryStatus(value: unknown): GenerationHistoryStatus {
  const status = String(value || '').toLowerCase()
  if (['success', 'succeeded', 'completed'].includes(status)) return 'succeeded'
  if (status === 'failed') return 'failed'
  if (status === 'cancelled') return 'cancelled'
  if (status === 'submitting') return 'submitting'
  if (status === 'persisting') return 'persisting'
  if (status === 'processing' || status === 'running') return 'processing'
  return 'queued'
}

function normalizeGenerationTaskResult(value: unknown): GenerationTaskResult {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  return {
    id: numberValue(row.id),
    result_type: String(row.result_type || row.type || 'image'),
    file_url: normalizeWebResourceUrl(row.file_url),
    thumb_url: normalizeWebResourceUrl(row.thumb_url),
    status: String(row.status || ''),
    cover_status: String(row.cover_status || ''),
    cover_error: String(row.cover_error || ''),
    width: numberValue(row.width),
    height: numberValue(row.height),
    duration: numberValue(row.duration),
    created_at: displayTime(row.created_at ?? row.create_time),
    role: String(row.role || ''),
    segment_code: String(row.segment_code || ''),
    segment_name: String(row.segment_name || ''),
    segment_index: numberValue(row.segment_index),
    segment_count: numberValue(row.segment_count),
  }
}

function normalizeGenerationTaskDetail(value: unknown): GenerationTaskDetail {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const detail = row as unknown as GenerationTaskDetail
  return {
    ...detail,
    id: numberValue(row.id),
    task_no: String(row.task_no || ''),
    status: String(row.status || ''),
    phase: String(row.phase || ''),
    progress: numberValue(row.progress),
    summary: String(row.summary || ''),
    fail_reason: String(row.fail_reason || ''),
    can_cancel: Boolean(row.can_cancel),
    external_task_id: String(row.external_task_id || ''),
    reference_images: (Array.isArray(row.reference_images) ? row.reference_images : [])
      .map((item) => normalizeWebResourceUrl(item))
      .filter(Boolean),
    results: (Array.isArray(row.results) ? row.results : []).map(normalizeGenerationTaskResult),
  }
}

function normalizeGenerationHistoryTask(value: unknown): GenerationHistoryTask {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const results = Array.isArray(row.results) ? row.results.map(normalizeGenerationTaskResult) : []
  const rawReferenceImages = Array.isArray(row.reference_images)
    ? row.reference_images
    : Array.isArray(row.referenceImages)
      ? row.referenceImages
      : []
  return {
    id: numberValue(row.id),
    taskNo: String(row.task_no || row.taskNo || ''),
    externalTaskId: String(row.external_task_id || row.externalTaskId || ''),
    referenceImages: rawReferenceImages
      .map((item) => normalizeWebResourceUrl(item))
      .filter(Boolean),
    skillCode: String(row.skill_code || row.skillCode || ''),
    sceneCode: String(row.scene_code || row.sceneCode || ''),
    modelCode: String(row.model_code || row.modelCode || ''),
    taskType: String(row.task_type || row.taskType || ''),
    materialType: String(row.material_type || row.materialType || ''),
    kind: String(row.kind || ''),
    platform: String(row.platform || row.platform_code || ''),
    industry: String(row.industry || row.industry_code || ''),
    languageCodes: Array.isArray(row.language_codes)
      ? row.language_codes.map((item) => String(item)).filter(Boolean)
      : [],
    ratio: String(row.ratio || ''),
    status: generationHistoryStatus(row.status),
    progress: Math.max(0, Math.min(100, numberValue(row.progress))),
    phase: String(row.phase || ''),
    summary: String(row.summary || row.result_summary || ''),
    failReason: String(row.fail_reason || row.failReason || ''),
    canCancel: Boolean(row.can_cancel ?? row.canCancel),
    createdAt: displayTime(row.created_at ?? row.createdAt ?? row.create_time),
    results,
  }
}

function normalizeGenerationHistoryStats(
  value: unknown,
  tasks: GenerationHistoryTask[],
): GenerationHistoryStats {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const fallback = tasks.reduce<GenerationHistoryStats>(
    (stats, task) => {
      stats.total += 1
      if (task.status === 'succeeded') stats.succeeded += 1
      else if (task.status === 'failed') stats.failed += 1
      else if (task.status === 'cancelled') stats.cancelled += 1
      else stats.processing += 1
      return stats
    },
    { total: 0, succeeded: 0, processing: 0, failed: 0, cancelled: 0 },
  )
  return {
    total: numberValue(row.total, fallback.total),
    succeeded: numberValue(row.succeeded ?? row.success, fallback.succeeded),
    processing: numberValue(row.processing ?? row.running, fallback.processing),
    failed: numberValue(row.failed, fallback.failed),
    cancelled: numberValue(row.cancelled, fallback.cancelled),
  }
}

function exportStatus(value: unknown): ExportStatus {
  const status = String(value || '').toLowerCase()
  if (['ready', 'success', 'succeeded', 'completed'].includes(status)) return 'ready'
  if (['packing', 'pending', 'queued', 'processing'].includes(status)) return 'packing'
  if (status === 'expired') return 'expired'
  return 'failed'
}

function normalizeExportRecord(value: unknown): ExportRecord {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const id = (row.id ?? row.export_id ?? '') as string | number
  const status = exportStatus(row.status)
  const sizeBytes = numberValue(row.size_bytes ?? row.file_size)
  return {
    id,
    exportNo: String(row.export_no ?? row.exportNo ?? ''),
    name: String(row.name ?? row.title ?? `导出记录 ${id}`),
    format: String(row.format ?? row.file_ext ?? 'zip').toLowerCase(),
    items: numberValue(row.items ?? row.item_count ?? row.file_count),
    size: String(row.size ?? row.size_text ?? row.file_size_text ?? '') || displaySize(sizeBytes),
    sizeBytes,
    status,
    progress: numberValue(row.progress, status === 'ready' ? 100 : 0),
    downloadUrl: String(row.download_url ?? row.downloadUrl ?? row.file_url ?? ''),
    expiresAt: displayTime(
      row.expires_at ?? row.expire_at ?? row.expiresAt ?? row.expireAt ?? row.expire_time,
    ),
    errorMessage: String(
      row.error_message ?? row.errorMessage ?? row.error ?? row.fail_reason ?? '',
    ),
    canDownload: Boolean(row.can_download ?? row.canDownload ?? status === 'ready'),
    canRepack: Boolean(row.can_repack ?? row.canRepack ?? ['expired', 'failed'].includes(status)),
    createdAt: displayTime(row.created_at ?? row.createdAt ?? row.create_time),
  }
}

function normalizeExportStats(
  value: unknown,
  records: ExportRecord[],
  totalFallback = 0,
): ExportStats {
  const stats = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const count = (status: ExportStatus) =>
    records.filter((record) => record.status === status).length
  return {
    total: numberValue(stats.total ?? stats.all, totalFallback || records.length),
    ready: numberValue(stats.ready ?? stats.downloadable, count('ready')),
    packing: numberValue(stats.packing ?? stats.processing, count('packing')),
    expired: numberValue(stats.expired, count('expired')),
    failed: numberValue(stats.failed, count('failed')),
  }
}

function planPeriod(billingCycle: string, price: number): string {
  if (price <= 0) return '免费'
  return (
    (
      {
        monthly: '/ 月',
        quarterly: '/ 季',
        yearly: '/ 年',
        lifetime: '/ 永久',
        trial: '/ 体验期',
        one_time: '/ 次',
      } as Record<string, string>
    )[billingCycle] || '/ 周期'
  )
}

function planQuota(billingCycle: string, quota: number): string {
  const prefix =
    (
      {
        monthly: '每月',
        quarterly: '每季',
        yearly: '每年',
        lifetime: '长期',
        trial: '体验期',
      } as Record<string, string>
    )[billingCycle] || '每周期'
  return `${prefix} ${quota.toLocaleString('zh-CN')} 张`
}

function normalizePlan(value: unknown): Plan {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const billingCycle = String(row.billing_cycle ?? row.billingCycle ?? '')
  const price = numberValue(row.price)
  const generationQuota = numberValue(row.generation_quota ?? row.generationQuota)
  const decodedFeatures = decodedValue(row.features)
  const rawFeatures = Array.isArray(decodedFeatures)
    ? decodedFeatures
    : String(decodedFeatures || '').split(/\r?\n|[；;]/)
  const features = rawFeatures.map((item) => String(item || '').trim()).filter(Boolean)
  const tag = String(row.tag || '')
  const productType =
    String(row.product_type ?? row.productType) === 'credit' ? 'credit' : 'package'
  const creditAmount = numberValue(row.credit_amount ?? row.creditAmount)
  return {
    code: String(row.code || ''),
    name: String(row.name || row.code || '未命名套餐'),
    productType,
    icon: String(row.icon || ''),
    price,
    period: planPeriod(billingCycle, price),
    quota:
      productType === 'credit'
        ? `${creditAmount.toLocaleString('zh-CN')} 积分`
        : planQuota(billingCycle, generationQuota),
    tag,
    tagColor: String(row.tag_color ?? row.tagColor ?? '#6654FF'),
    highlight: tag === '推荐' || Boolean(row.highlight),
    billingCycle,
    generationQuota,
    analysisQuota: numberValue(row.analysis_quota ?? row.analysisQuota),
    videoQuota: numberValue(row.video_quota ?? row.videoQuota),
    concurrentLimit: numberValue(row.concurrent_limit ?? row.concurrentLimit),
    durationDays: numberValue(row.duration_days ?? row.durationDays),
    creditAmount,
    available: numberValue(row.available, 1) === 1,
    canPurchase: Boolean(row.can_purchase ?? row.canPurchase),
    balanceSufficient: Boolean(row.balance_sufficient ?? row.balanceSufficient),
    purchaseText: String(row.purchase_text ?? row.purchaseText ?? ''),
    features,
  }
}

function normalizeAccountOverview(value: unknown): AccountOverview {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const usage = (row.usage && typeof row.usage === 'object' ? row.usage : {}) as Record<
    string,
    unknown
  >
  const creditAccount = (
    row.credit_account && typeof row.credit_account === 'object' ? row.credit_account : {}
  ) as Record<string, unknown>
  const rawCurrentPlan = row.current_plan ?? row.currentPlan
  const invoices = (Array.isArray(row.orders) ? row.orders : []).map((item) => {
    const order = (item && typeof item === 'object' ? item : {}) as Record<string, unknown>
    return {
      id: (order.id ?? order.order_no ?? '') as string | number,
      orderNo: String(order.order_no ?? order.orderNo ?? ''),
      date: String(order.date || ''),
      plan: String(order.package_name ?? order.plan ?? '套餐订单'),
      productType:
        String(order.product_type ?? order.productType) === 'credit'
          ? ('credit' as const)
          : ('package' as const),
      creditAmount: numberValue(order.credit_amount ?? order.creditAmount),
      amount: numberValue(order.amount),
      status: String(order.pay_status_text ?? order.status ?? '未知'),
      statusCode: numberValue(order.pay_status ?? order.statusCode, -1),
    }
  })
  return {
    plans: (Array.isArray(row.plans) ? row.plans : [])
      .map(normalizePlan)
      .filter((plan) => plan.code && plan.available),
    creditPlans: (Array.isArray(row.credit_plans) ? row.credit_plans : [])
      .map(normalizePlan)
      .filter((plan) => plan.code && plan.available),
    currentPlan:
      rawCurrentPlan && typeof rawCurrentPlan === 'object' ? normalizePlan(rawCurrentPlan) : null,
    assignmentStatus: String(row.assignment_status ?? row.assignmentStatus ?? 'none'),
    assignmentStatusText: String(
      row.assignment_status_text ?? row.assignmentStatusText ?? '尚未分配套餐',
    ),
    usage: {
      generationUsed: numberValue(usage.generation_used ?? usage.generationUsed),
      generationQuota: numberValue(usage.generation_quota ?? usage.generationQuota),
      analysisUsed: numberValue(usage.analysis_used ?? usage.analysisUsed),
      analysisQuota: numberValue(usage.analysis_quota ?? usage.analysisQuota),
      videoUsed: numberValue(usage.video_used ?? usage.videoUsed),
      videoQuota: numberValue(usage.video_quota ?? usage.videoQuota),
      concurrentLimit: numberValue(usage.concurrent_limit ?? usage.concurrentLimit),
    },
    renewAt: String(row.renew_at ?? row.renewAt ?? ''),
    invoices,
    orderCount: numberValue(row.order_count ?? row.orderCount, invoices.length),
    balance: numberValue(row.balance),
    creditAccount: {
      balance: numberValue(creditAccount.balance),
      totalGranted: numberValue(creditAccount.total_granted ?? creditAccount.totalGranted),
      totalConsumed: numberValue(creditAccount.total_consumed ?? creditAccount.totalConsumed),
    },
    enabledPayWays: (Array.isArray(row.enabled_pay_ways) ? row.enabled_pay_ways : [])
      .map((payWay) => numberValue(payWay))
      .filter((payWay) => [1, 2, 3].includes(payWay)),
    currency: String(row.currency || 'CNY'),
    purchaseEnabled: Boolean(row.purchase_enabled ?? row.purchaseEnabled),
    purchaseMethod: String(row.purchase_method ?? row.purchaseMethod ?? ''),
    purchaseNotice: String(row.purchase_notice ?? row.purchaseNotice ?? ''),
    cardRedeemEnabled: Boolean(row.card_redeem_enabled ?? row.cardRedeemEnabled),
    cardRedeemNotice: String(row.card_redeem_notice ?? row.cardRedeemNotice ?? ''),
    changeNotice: String(
      row.change_notice ?? row.changeNotice ?? '在线套餐变更暂未开放，请联系管理员。',
    ),
  }
}

function decodedValue(value: unknown): unknown {
  if (typeof value !== 'string') return value
  const text = value.trim()
  if (!text) return ''
  try {
    return JSON.parse(text)
  } catch {
    return text
  }
}

const analysisMetadataKeys = new Set([
  'priority',
  'index',
  'order',
  'sort',
  'score',
  'weight',
  'max_score',
  'total',
  'level',
  'confidence',
  'code',
  'dimension_code',
  'dimensionCode',
])

function cleanAnalysisText(value: unknown): string {
  const text = String(value ?? '')
    .replace(/^\s*(?:[-*•]|\d+[.)、])\s*/, '')
    .trim()
  return /^(?:\d+|[一二三四五六七八九十]+)[.)、]?$/.test(text) ? '' : text
}

function uniqueAnalysisTexts(items: string[]): string[] {
  return Array.from(new Set(items.map((item) => cleanAnalysisText(item)).filter(Boolean)))
}

function analysisTextItems(value: unknown): string[] {
  const decoded = decodedValue(value)
  if (Array.isArray(decoded)) {
    return uniqueAnalysisTexts(decoded.flatMap((item) => analysisTextItems(item)))
  }
  if (decoded && typeof decoded === 'object') {
    const row = decoded as Record<string, unknown>
    const preferred = row.text ?? row.content ?? row.comment ?? row.summary ?? row.description
    if (preferred !== undefined) return analysisTextItems(preferred)
    return uniqueAnalysisTexts(
      Object.entries(row)
        .filter(([key]) => !analysisMetadataKeys.has(key))
        .flatMap(([, item]) => analysisTextItems(item)),
    )
  }
  return uniqueAnalysisTexts(
    String(decoded ?? '')
      .split(/\r?\n|[；;]/)
      .map((item) => cleanAnalysisText(item)),
  )
}

function analysisText(value: unknown): string {
  return analysisTextItems(value).join('；')
}

function hasAnalysisField(row: Record<string, unknown>, keys: string[]): boolean {
  return keys.some((key) => Object.prototype.hasOwnProperty.call(row, key))
}

function normalizeAnalysisStructures(value: unknown): AnalysisStructureItem[] {
  const decoded = decodedValue(value)
  if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) {
    const row = decoded as Record<string, unknown>
    if (
      !hasAnalysisField(row, [
        'section',
        'title',
        'name',
        'label',
        'visible_evidence',
        'evidence',
        'assessment',
        'judgment',
        'summary',
        'description',
        'text',
        'content',
      ])
    ) {
      return Object.values(row).flatMap((item) => normalizeAnalysisStructures(item))
    }
  }
  const rows = Array.isArray(decoded) ? decoded : [decoded]
  return rows.flatMap((item, index) => {
    if (item && typeof item === 'object' && !Array.isArray(item)) {
      const row = item as Record<string, unknown>
      const title = cleanAnalysisText(row.section ?? row.title ?? row.name ?? row.label ?? '')
      const evidence = analysisText(row.visible_evidence ?? row.evidence ?? row.observation ?? '')
      const assessment = analysisText(
        row.assessment ??
          row.judgment ??
          row.summary ??
          row.description ??
          row.text ??
          row.content ??
          '',
      )
      if (title || evidence || assessment) {
        return [
          {
            title: title || `页面段落 ${index + 1}`,
            evidence,
            assessment: assessment || evidence,
            confidence: cleanAnalysisText(row.confidence ?? ''),
          },
        ]
      }
    }
    return analysisTextItems(item).map((text, textIndex) => ({
      title:
        rows.length > 1
          ? `页面段落 ${index + 1}`
          : textIndex > 0
            ? `结构要点 ${textIndex + 1}`
            : '结构概览',
      evidence: '',
      assessment: text,
      confidence: '',
    }))
  })
}

function suggestionTitle(value: string): { title: string; action: string } {
  const match = value.match(/^([^：:\n]{2,14})[：:]\s*(.+)$/)
  return match ? { title: match[1].trim(), action: match[2].trim() } : { title: '', action: value }
}

function containsUnverifiedClaim(value: string): boolean {
  return /\d+(?:\.\d+)?\s*%|\d+\+?\s*(?:用户|评价|销量|好评)|ISO\s*\d+|(?:成立于|专注)\s*\d+|(?:转化率|点击率|CTR|销量)\s*(?:提升|增长|降低|下降)|竞品\s*[A-Z0-9]/i.test(
    value,
  )
}

function normalizeAnalysisActions(value: unknown): AnalysisAction[] {
  const decoded = decodedValue(value)
  if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) {
    const row = decoded as Record<string, unknown>
    if (
      !hasAnalysisField(row, [
        'action',
        'suggestion',
        'advice',
        'recommendation',
        'text',
        'content',
        'issue',
        'problem',
        'judgment',
        'evidence',
        'visible_evidence',
      ])
    ) {
      return Object.values(row).flatMap((item) => normalizeAnalysisActions(item))
    }
  }
  const rows = Array.isArray(decoded) ? decoded : [decoded]
  return rows
    .flatMap((item, index) => {
      if (item && typeof item === 'object' && !Array.isArray(item)) {
        const row = item as Record<string, unknown>
        const rawAction = analysisText(
          row.action ??
            row.suggestion ??
            row.advice ??
            row.recommendation ??
            row.text ??
            row.content ??
            '',
        )
        const derived = suggestionTitle(rawAction)
        const verification = analysisText(
          row.verification ?? row.data_requirement ?? row.requires_data ?? '',
        )
        const evidence = analysisText(row.visible_evidence ?? row.evidence ?? row.observation ?? '')
        const issue = analysisText(row.issue ?? row.problem ?? row.judgment ?? '')
        if (!derived.action && !issue && !evidence) return []
        const priority = Math.max(1, numberValue(row.priority ?? row.order ?? index + 1, index + 1))
        return [
          {
            priority,
            title:
              cleanAnalysisText(row.title ?? row.dimension_name ?? derived.title ?? '') ||
              `优先动作 ${priority}`,
            dimensionCode: cleanAnalysisText(
              row.dimension_code ?? row.dimensionCode ?? row.code ?? '',
            ),
            issue,
            evidence,
            action: derived.action || issue,
            verification,
            requiresVerification:
              (verification !== '' && !/^(?:无需|不需要)/.test(verification)) ||
              containsUnverifiedClaim(`${derived.action} ${issue}`),
          },
        ]
      }
      return analysisTextItems(item).map((action, textIndex) => ({
        priority: index + textIndex + 1,
        title: `优先动作 ${index + textIndex + 1}`,
        dimensionCode: '',
        issue: '',
        evidence: '',
        action,
        verification: '',
        requiresVerification: containsUnverifiedClaim(action),
      }))
    })
    .sort((a, b) => a.priority - b.priority)
}

function normalizeRiskLevel(value: unknown): AnalysisRisk['level'] {
  const level = String(value ?? '').toLowerCase()
  if (['high', '高', '严重'].includes(level)) return 'high'
  if (['medium', '中', '一般'].includes(level)) return 'medium'
  if (['low', '低', '轻微'].includes(level)) return 'low'
  return ''
}

function normalizeAnalysisRisks(value: unknown): AnalysisRisk[] {
  const decoded = decodedValue(value)
  if (decoded && typeof decoded === 'object' && !Array.isArray(decoded)) {
    const row = decoded as Record<string, unknown>
    if (
      !hasAnalysisField(row, [
        'issue',
        'risk',
        'title',
        'summary',
        'text',
        'content',
        'level',
        'severity',
        'evidence',
        'visible_evidence',
      ])
    ) {
      return Object.values(row).flatMap((item) => normalizeAnalysisRisks(item))
    }
  }
  const rows = Array.isArray(decoded) ? decoded : [decoded]
  return rows.flatMap((item) => {
    if (item && typeof item === 'object' && !Array.isArray(item)) {
      const row = item as Record<string, unknown>
      const issue = analysisText(
        row.issue ?? row.risk ?? row.title ?? row.summary ?? row.text ?? row.content ?? '',
      )
      const evidence = analysisText(row.visible_evidence ?? row.evidence ?? row.observation ?? '')
      return issue || evidence
        ? [
            {
              level: normalizeRiskLevel(row.level ?? row.severity),
              issue: issue || evidence,
              evidence,
            },
          ]
        : []
    }
    return analysisTextItems(item).map((issue) => ({ level: '' as const, issue, evidence: '' }))
  })
}

function normalizeAnalysisDimensions(value: unknown): AnalysisDimension[] {
  const decoded = decodedValue(value)
  if (Array.isArray(decoded)) {
    return decoded.map((item, index) => {
      const row = (item && typeof item === 'object' ? item : {}) as Record<string, unknown>
      const score = numberValue(row.score ?? row.value ?? row.points)
      return {
        code: String(row.code || `dimension_${index + 1}`),
        name: String(row.name ?? row.label ?? row.code ?? `维度 ${index + 1}`),
        score: Math.max(0, score),
        weight: Math.max(0, numberValue(row.weight ?? row.max_score ?? row.total, 100)),
        comment: cleanAnalysisText(row.judgment ?? row.comment ?? row.summary ?? row.advice ?? ''),
        evidence: analysisTextItems(row.visible_evidence ?? row.evidence ?? row.observation ?? []),
        confidence: cleanAnalysisText(row.confidence ?? ''),
      }
    })
  }
  if (decoded && typeof decoded === 'object') {
    const entries = Object.entries(decoded as Record<string, unknown>)
    const numericValues = entries.map(([, item]) =>
      numberValue(
        item && typeof item === 'object' ? (item as Record<string, unknown>).score : item,
      ),
    )
    const legacyTenPointScale =
      numericValues.length > 0 && numericValues.every((score) => score >= 0 && score <= 10)
    return entries.map(([name, item], index) => {
      const row = (item && typeof item === 'object' ? item : {}) as Record<string, unknown>
      return {
        code: cleanAnalysisText(row.code ?? '') || `dimension_${index + 1}`,
        name: cleanAnalysisText(row.name ?? row.label ?? name) || name,
        score: Math.max(0, numberValue(row.score ?? row.value ?? row.points ?? item)),
        weight: Math.max(
          0,
          numberValue(row.weight ?? row.max_score ?? row.total, legacyTenPointScale ? 10 : 100),
        ),
        comment: cleanAnalysisText(row.judgment ?? row.comment ?? row.summary ?? row.advice ?? ''),
        evidence: analysisTextItems(row.visible_evidence ?? row.evidence ?? row.observation ?? []),
        confidence: cleanAnalysisText(row.confidence ?? ''),
      }
    })
  }
  return []
}

function nullableNumber(value: unknown): number | null {
  return typeof value === 'number' ||
    (typeof value === 'string' && value.trim() !== '' && Number.isFinite(Number(value)))
    ? Number(value)
    : null
}

function normalizeAnalysisScoreMeta(
  row: Record<string, unknown>,
  dimensions: AnalysisDimension[],
  rawTotal: number,
): AnalysisScoreMeta {
  const rawEnvelope = decodedValue(row.raw_result ?? row.rawResult)
  const directMeta = decodedValue(row.score_meta ?? row.scoreMeta)
  const nestedMeta =
    rawEnvelope && typeof rawEnvelope === 'object' && !Array.isArray(rawEnvelope)
      ? decodedValue((rawEnvelope as Record<string, unknown>).normalization)
      : null
  const meta = (
    directMeta && typeof directMeta === 'object' && !Array.isArray(directMeta)
      ? directMeta
      : nestedMeta && typeof nestedMeta === 'object' && !Array.isArray(nestedMeta)
        ? nestedMeta
        : {}
  ) as Record<string, unknown>
  const schemaVersion = Math.max(0, numberValue(meta.schema_version ?? meta.schemaVersion))
  const dimensionTotal = dimensions.reduce((sum, item) => sum + item.score, 0)
  const weightTotal = dimensions.reduce((sum, item) => sum + item.weight, 0)
  const configuredTotal = Math.max(
    1,
    numberValue(meta.configured_total ?? meta.configuredTotal, weightTotal || 100),
  )
  const calculatedTotal = Math.max(
    0,
    numberValue(meta.calculated_total ?? meta.calculatedTotal, rawTotal),
  )
  const expectedDimensionCount = Math.max(
    0,
    numberValue(meta.dimension_count ?? meta.dimensionCount, dimensions.length),
  )
  const dimensionsReconcile =
    dimensions.length > 0 &&
    dimensions.length === expectedDimensionCount &&
    dimensions.every((item) => item.weight > 0 && item.score >= 0 && item.score <= item.weight) &&
    Math.abs(weightTotal - configuredTotal) < 0.001 &&
    Math.abs(dimensionTotal - calculatedTotal) < 0.001 &&
    Math.abs(rawTotal - calculatedTotal) < 0.001
  const explicitlyTrusted = meta.trusted === true || meta.trusted === 1
  const trusted = schemaVersion >= 2 && explicitlyTrusted && dimensionsReconcile
  const legacyTenPointScale =
    rawTotal <= 10 &&
    dimensions.length > 0 &&
    dimensions.every((item) => item.weight > 0 && item.weight <= 10)
  const notice =
    cleanAnalysisText(meta.notice ?? '') ||
    (trusted
      ? '总分由服务端按当前评分规则重算，并与维度权重一致。'
      : '该报告未按当前规则完成服务端校验，综合分只保留原始口径；请优先查看可见证据与行动建议。')
  return {
    schemaVersion,
    trusted,
    status: trusted
      ? 'trusted_weighted'
      : cleanAnalysisText(meta.status ?? '') || 'legacy_unverified',
    source:
      cleanAnalysisText(meta.score_source ?? meta.source ?? '') ||
      (trusted ? 'server_calculated' : 'provider_legacy'),
    ruleCode: cleanAnalysisText(meta.rule_code ?? meta.ruleCode ?? ''),
    ruleName: cleanAnalysisText(meta.rule_name ?? meta.ruleName ?? ''),
    configuredTotal,
    calculatedTotal,
    providerTotal: nullableNumber(meta.provider_total ?? meta.providerTotal),
    providerTotalMatches:
      meta.provider_total_matches === true || meta.providerTotalMatches === true,
    notice,
    validationErrors: analysisTextItems(meta.validation_errors ?? meta.validationErrors ?? []),
    rawScale: trusted ? configuredTotal : legacyTenPointScale ? 10 : configuredTotal,
    ruleSnapshotSource: cleanAnalysisText(
      meta.rule_snapshot_source ?? meta.ruleSnapshotSource ?? '',
    ),
    ruleSnapshotHash: cleanAnalysisText(meta.rule_snapshot_hash ?? meta.ruleSnapshotHash ?? ''),
    ruleResolvedAt: cleanAnalysisText(meta.rule_resolved_at ?? meta.ruleResolvedAt ?? ''),
  }
}

export function normalizeAnalysisReport(value: unknown): AnalysisReport | null {
  if (!value || typeof value !== 'object') return null
  const row = value as Record<string, unknown>
  if (!Object.keys(row).length) return null
  const dimensions = normalizeAnalysisDimensions(row.dimension_scores ?? row.dimensions)
  const structures = normalizeAnalysisStructures(row.structure_summary ?? row.structureSummary)
  const actions = normalizeAnalysisActions(row.optimization_advice ?? row.optimizationAdvice)
  const risks = normalizeAnalysisRisks(row.risk_summary ?? row.riskSummary)
  const rawTotal = Math.max(0, numberValue(row.total_score ?? row.totalScore))
  const scoreMeta = normalizeAnalysisScoreMeta(row, dimensions, rawTotal)
  return {
    totalScore: rawTotal,
    scoreMeta,
    dimensions,
    structureSummary: uniqueAnalysisTexts(
      structures.map((item) => item.assessment || item.evidence),
    ),
    structureDetails: structures,
    optimizationAdvice: uniqueAnalysisTexts(actions.map((item) => item.action)),
    optimizationActions: actions,
    clonePrompt: String(row.clone_prompt ?? row.clonePrompt ?? ''),
    negativePrompt: String(row.negative_prompt ?? row.negativePrompt ?? ''),
    riskSummary: uniqueAnalysisTexts(risks.map((item) => item.issue)),
    risks,
  }
}

function normalizeAnalysisTask(value: unknown): AnalysisTaskDetail {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const status = String(row.status || '')
  return {
    id: numberValue(row.id),
    taskNo: String(row.task_no ?? row.taskNo ?? ''),
    skillCode: String(row.skill_code ?? row.skillCode ?? ''),
    taskType: String(row.task_type ?? row.taskType ?? ''),
    sourceType: String(row.source_type ?? row.sourceType ?? ''),
    platform: String(row.platform ?? row.platform_code ?? ''),
    industry: String(row.industry ?? row.industry_code ?? ''),
    scoreRuleCode: String(row.score_rule_code ?? row.scoreRuleCode ?? ''),
    status,
    phase: String(row.phase || ''),
    progress: Math.max(
      0,
      Math.min(100, numberValue(row.progress, status === 'succeeded' ? 100 : 0)),
    ),
    summary: String(row.summary ?? row.result_summary ?? ''),
    failReason: String(row.fail_reason ?? row.failReason ?? ''),
    canCancel: Boolean(
      row.can_cancel ??
      row.canCancel ??
      ['queued', 'submitting', 'processing', 'persisting'].includes(status),
    ),
    createdAt: displayTime(row.created_at ?? row.createdAt ?? row.create_time),
    report: normalizeAnalysisReport(row.result ?? row.report),
  }
}

export async function loginUser(
  identity: string,
  password: string,
  captcha?: { token: string; code: string },
): Promise<LoginResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/login')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({
      identity,
      password,
      terminal: 4,
      captcha_token: captcha?.token,
      captcha_code: captcha?.code,
    }),
  })
  if (!response.ok) throw new Error(`登录请求失败：HTTP ${response.status}`)
  const result = await response.json()
  if (result?.code !== 1) throw new Error(result?.msg || '登录失败')
  return (result.data || {}) as LoginResult
}

export async function registerUser(payload: {
  nickname: string
  account?: string
  email?: string
  mobile?: string
  password: string
  agreement_accepted: boolean
  email_code?: string
  sms_code?: string
  captcha_token?: string
  captcha_code?: string
}): Promise<LoginResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/register')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ ...payload, terminal: 4 }),
  })
  if (!response.ok) throw new Error(`注册请求失败：HTTP ${response.status}`)
  const result = await response.json()
  if (result?.code !== 1) throw new Error(result?.msg || '注册失败')
  return (result.data || {}) as LoginResult
}

export type AuthEmailScene = 'register' | 'reset_password'

export async function sendAuthEmailCode(email: string, scene: AuthEmailScene): Promise<string> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/sendEmailCode')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ email, scene }),
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '邮箱验证码发送失败')
  return String(result?.msg || '验证码已发送，请查收邮箱')
}

export async function sendAuthSmsCode(
  mobile: string,
  scene: 'register' | 'reset_password',
): Promise<string> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/sendSmsCode')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ mobile, scene }),
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '短信验证码发送失败')
  return String(result?.msg || '验证码已发送，请查收短信')
}

export async function sendPasswordRecoverySmsCode(mobile: string): Promise<string> {
  return sendAuthSmsCode(mobile, 'reset_password')
}

export type AuthPasswordResetPayload = (
  | { channel: 'email'; email: string; email_code: string }
  | { channel: 'sms'; mobile: string; sms_code: string }
) & { password: string; password_confirm: string }

export async function resetAuthPassword(payload: AuthPasswordResetPayload): Promise<void> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/resetPassword')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '密码重置失败')
}

export async function loadAuthCaptcha(scene: 'login' | 'register'): Promise<AuthCaptcha> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/captcha')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('scene', scene)
  const response = await fetch(url, { headers: { Accept: 'application/json' } })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '验证码加载失败')
  return {
    token: String(result?.data?.token || ''),
    image: String(result?.data?.image || ''),
    expiresIn: numberValue(result?.data?.expires_in),
  }
}

export async function sendLoginSms(mobile: string): Promise<void> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/sms/sendCode')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ mobile, scene: 'YZMDL' }),
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '短信验证码发送失败')
}

export async function loginUserByMobile(mobile: string, code: string): Promise<LoginResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/login/account')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ terminal: 4, scene: 2, account: mobile, code }),
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '手机号登录失败')
  return (result.data || {}) as LoginResult
}

export interface WechatScanSession {
  url: string
  provider: 'open' | 'oa'
  state: string
  redirectUrl: string
}

export interface WechatScanStatus {
  status: 'pending' | 'ready' | 'completed'
  provider: 'open' | 'oa'
  state: string
  code?: string
}

export async function loadWechatScanUrl(signal?: AbortSignal): Promise<WechatScanSession> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const redirect = new URL(window.location.pathname, window.location.origin)
  redirect.searchParams.set('tenant_sn', sn)
  redirect.searchParams.set('wechat_callback', '1')
  const url = apiUrl('/api/login/getScanCode')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('url', redirect.toString())
  const response = await fetch(url, { headers: { Accept: 'application/json' }, signal })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '微信扫码地址获取失败')
  const scanUrl = String(result?.data?.url || '').trim()
  const normalizedScanUrl = normalizeWebResourceUrl(scanUrl)
  if (!normalizedScanUrl) throw new Error('微信扫码地址无效')
  const provider = String(result?.data?.provider || '').trim()
  const state = String(result?.data?.state || '').trim()
  if ((provider !== 'open' && provider !== 'oa') || !/^[a-f0-9]{40}$/.test(state)) {
    throw new Error('微信扫码会话无效')
  }
  return {
    url: normalizedScanUrl,
    provider,
    state,
    redirectUrl: String(result?.data?.redirect_url || redirect.toString()).trim(),
  }
}

export async function loadWechatScanStatus(state: string, signal?: AbortSignal): Promise<WechatScanStatus> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  if (!/^[a-f0-9]{40}$/.test(state)) throw new Error('微信扫码会话无效')
  const url = apiUrl('/api/login/scanStatus')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('state', state)
  const response = await fetch(url, { headers: { Accept: 'application/json' }, signal })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '微信扫码状态获取失败')
  const status = String(result?.data?.status || '')
  const provider = String(result?.data?.provider || '')
  if (!['pending', 'ready', 'completed'].includes(status) || !['open', 'oa'].includes(provider)) {
    throw new Error('微信扫码状态无效')
  }
  return {
    status: status as WechatScanStatus['status'],
    provider: provider as WechatScanStatus['provider'],
    state: String(result?.data?.state || state),
    code: result?.data?.code ? String(result.data.code) : undefined,
  }
}

export async function completeWechatScan(code: string, state: string): Promise<LoginResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/login/scanLogin')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify({ code, state }),
  })
  const result = await response.json().catch(() => ({}))
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '微信扫码登录失败')
  return (result.data || {}) as LoginResult
}

export async function loadAuthProfile(sessionToken: string): Promise<LoginResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/profile')
  url.searchParams.set('tenant_sn', sn)
  const token = requiredToken(sessionToken)
  const response = await fetch(url, { headers: { Accept: 'application/json', token } })
  if (!response.ok) throw new Error(`登录状态恢复失败：HTTP ${response.status}`)
  const result = await response.json()
  if (result?.code !== 1) throw new Error(result?.msg || '登录状态已失效')
  return (result.data || {}) as LoginResult
}

export async function uploadUserAvatar(file: File, sessionToken = ''): Promise<AvatarUploadResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.auth/uploadAvatar')
  url.searchParams.set('tenant_sn', sn)
  const token = requiredToken(sessionToken)
  const form = new FormData()
  form.append('file', file)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', token },
    body: form,
  })
  let result: { code?: number; msg?: string; data?: Record<string, unknown> } = {}
  try {
    result = await response.json()
  } catch {
    throw new Error(`头像上传失败：HTTP ${response.status}`)
  }
  if (!response.ok || result.code !== 1) throw new Error(result.msg || '头像上传失败')
  const storagePath = String(result.data?.url || '').trim()
  const previewUrl = String(result.data?.uri || '').trim()
  if (!storagePath || !previewUrl) throw new Error('头像上传接口未返回文件地址')
  return { storagePath, previewUrl }
}

export async function uploadAnalysisImage(
  file: File,
  sessionToken = '',
): Promise<AnalysisImageUploadResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.source/uploadImage')
  url.searchParams.set('tenant_sn', sn)
  const token = requiredToken(sessionToken)
  const form = new FormData()
  form.append('file', file)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', token },
    body: form,
  })
  let result: { code?: number; msg?: string; data?: Record<string, unknown> } = {}
  try {
    result = await response.json()
  } catch {
    throw new Error(`分析素材上传失败：HTTP ${response.status}`)
  }
  if (!response.ok || result.code !== 1) throw new Error(result.msg || '分析素材上传失败')
  const storagePath = String(result.data?.url || '').trim()
  const previewUrl = String(result.data?.uri || '').trim()
  const fileName = String(result.data?.name || file.name).trim()
  if (!storagePath || !previewUrl) throw new Error('上传接口未返回分析素材地址')
  return { storagePath, previewUrl, fileName }
}

export async function uploadSourceVideo(
  file: File,
  sessionToken = '',
): Promise<SourceVideoUploadResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.source/uploadVideo')
  url.searchParams.set('tenant_sn', sn)
  const token = requiredToken(sessionToken)
  const form = new FormData()
  form.append('file', file)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', token },
    body: form,
  })
  let result: { code?: number; msg?: string; data?: Record<string, unknown> } = {}
  try {
    result = await response.json()
  } catch {
    throw new Error(`参考视频上传失败：HTTP ${response.status}`)
  }
  if (!response.ok || result.code !== 1) throw new Error(result.msg || '参考视频上传失败')
  const storagePath = String(result.data?.url || '').trim()
  const previewUrl = String(result.data?.uri || result.data?.url || '').trim()
  const fileName = String(result.data?.name || file.name).trim()
  if (!storagePath || !previewUrl) throw new Error('上传接口未返回参考视频地址')
  return { storagePath, previewUrl, fileName }
}

function normalizePromptAssistantResult(
  data: unknown,
  emptyMessage: string,
): PromptAssistantResult {
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  const prompt = String(row.prompt || row.content || row.result || '').trim()
  if (!prompt) throw new Error(emptyMessage)
  return {
    prompt,
    model: String(row.model || row.model_name || '').trim(),
  }
}

export async function polishPrompt(
  payload: PromptPolishPayload,
  sessionToken = '',
): Promise<PromptAssistantResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.prompt/polish',
    { method: 'POST', body: JSON.stringify(payload) },
    sessionToken,
    '提示词润色失败',
  )
  return normalizePromptAssistantResult(data, '润色接口未返回提示词')
}

export async function viralClonePrompt(
  payload: ViralClonePayload,
  sessionToken = '',
): Promise<PromptAssistantResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.prompt/viralClone',
    { method: 'POST', body: JSON.stringify(payload) },
    sessionToken,
    '爆款复刻失败',
  )
  return normalizePromptAssistantResult(data, '爆款复刻接口未返回提示词')
}

export async function updateUserProfile(
  payload: {
    nickname: string
    email: string
    avatar?: string
    current_password?: string
    email_code?: string
  },
  sessionToken = '',
): Promise<LoginResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.auth/updateProfile',
    { method: 'POST', body: JSON.stringify(payload) },
    sessionToken,
    '资料保存失败',
  )
  return data as LoginResult
}

export async function sendProfileEmailCode(email: string, sessionToken = ''): Promise<void> {
  await authenticatedRequest(
    '/api/app.ecom_design.auth/sendProfileEmailCode',
    { method: 'POST', body: JSON.stringify({ email }) },
    sessionToken,
    '更换邮箱验证码发送失败',
  )
}

export async function changeAuthPassword(
  payload: { old_password: string; password: string; password_confirm: string },
  sessionToken = '',
): Promise<LoginResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.auth/changePassword',
    { method: 'POST', body: JSON.stringify(payload) },
    sessionToken,
    '密码修改失败',
  )
  return data as LoginResult
}

export async function logoutAuthSession(sessionToken = ''): Promise<void> {
  await authenticatedRequest(
    '/api/app.ecom_design.auth/logout',
    { method: 'POST' },
    sessionToken,
    '退出登录失败',
  )
}

export async function loadAccountOverview(sessionToken = ''): Promise<AccountOverview> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.account/overview',
    {},
    sessionToken,
    '账户套餐加载失败',
  )
  return normalizeAccountOverview(data)
}

export async function loadAccountAssetDetails(
  type: 'balance' | 'credit',
  pageNo = 1,
  pageSize = 20,
  sessionToken = '',
): Promise<AccountAssetDetails> {
  const query = new URLSearchParams({
    type,
    page_no: String(Math.max(1, pageNo)),
    page_size: String(Math.max(1, Math.min(50, pageSize))),
  })
  const data = await authenticatedRequest(
    `/api/app.ecom_design.account/assetDetails?${query.toString()}`,
    {},
    sessionToken,
    type === 'credit' ? '积分明细加载失败' : '余额明细加载失败',
  )
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  const creditAccount = (
    row.credit_account && typeof row.credit_account === 'object' ? row.credit_account : {}
  ) as Record<string, unknown>
  const logs = (Array.isArray(row.lists) ? row.lists : []).map((item) => {
    const log = (item && typeof item === 'object' ? item : {}) as Record<string, unknown>
    return {
      id: numberValue(log.id),
      serialNo: String(log.serial_no ?? log.serialNo ?? ''),
      action: String(log.action) === 'inc' ? ('inc' as const) : ('dec' as const),
      changeType: String(log.change_type ?? log.changeType ?? ''),
      changeTypeText: String(log.change_type_text ?? log.changeTypeText ?? '资产变动'),
      changeAmount: numberValue(log.change_amount ?? log.changeAmount),
      afterAmount: numberValue(log.after_amount ?? log.afterAmount),
      sceneCode: String(log.scene_code ?? log.sceneCode ?? ''),
      sourceNo: String(log.source_no ?? log.sourceNo ?? ''),
      remark: String(log.remark ?? ''),
      createdAt: String(log.created_at ?? log.createdAt ?? ''),
    }
  })
  const normalizedPageNo = Math.max(1, numberValue(row.page_no ?? row.pageNo, pageNo))
  const normalizedPageSize = Math.max(1, numberValue(row.page_size ?? row.pageSize, pageSize))
  const count = Math.max(0, numberValue(row.count))
  return {
    type: String(row.type) === 'credit' ? 'credit' : 'balance',
    balance: numberValue(row.balance),
    creditAccount: {
      balance: numberValue(creditAccount.balance),
      totalGranted: numberValue(creditAccount.total_granted ?? creditAccount.totalGranted),
      totalConsumed: numberValue(creditAccount.total_consumed ?? creditAccount.totalConsumed),
    },
    logs,
    count,
    pageNo: normalizedPageNo,
    pageSize: normalizedPageSize,
    more: Boolean(row.more ?? normalizedPageNo * normalizedPageSize < count),
  }
}

export async function purchasePackageWithBalance(
  packageCode: string,
  requestKey: string,
  sessionToken = '',
): Promise<PackageActionResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.account/purchaseWithBalance',
    {
      method: 'POST',
      body: JSON.stringify({ package_code: packageCode, request_key: requestKey }),
    },
    sessionToken,
    '套餐购买失败',
  )
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return {
    orderId: numberValue(row.order_id ?? row.orderId),
    orderNo: String(row.order_no ?? row.orderNo ?? ''),
    packageCode: String(row.package_code ?? row.packageCode ?? ''),
    packageName: String(row.package_name ?? row.packageName ?? ''),
    productType: String(row.product_type ?? row.productType) === 'credit' ? 'credit' : 'package',
    creditAmount: numberValue(row.credit_amount ?? row.creditAmount),
    creditBalance: numberValue(row.credit_balance ?? row.creditBalance),
    balance: numberValue(row.balance),
    idempotent: Boolean(row.idempotent),
  }
}

export async function redeemPackageCard(
  code: string,
  sessionToken = '',
): Promise<PackageActionResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.account/redeemCard',
    { method: 'POST', body: JSON.stringify({ code }) },
    sessionToken,
    '卡密兑换失败',
  )
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return {
    orderId: numberValue(row.order_id ?? row.orderId),
    orderNo: String(row.order_no ?? row.orderNo ?? ''),
    packageCode: String(row.package_code ?? row.packageCode ?? ''),
    packageName: String(row.package_name ?? row.packageName ?? ''),
    productType: String(row.product_type ?? row.productType) === 'credit' ? 'credit' : 'package',
    creditAmount: numberValue(row.credit_amount ?? row.creditAmount),
    creditBalance: numberValue(row.credit_balance ?? row.creditBalance),
    balance: numberValue(row.balance),
    idempotent: Boolean(row.idempotent),
  }
}

export async function createOnlinePackageOrder(
  packageCode: string,
  requestKey: string,
  sessionToken = '',
): Promise<OnlinePackageOrder> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.account/createOnlineOrder',
    {
      method: 'POST',
      body: JSON.stringify({ package_code: packageCode, request_key: requestKey }),
    },
    sessionToken,
    '在线支付订单创建失败',
  )
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return {
    orderId: numberValue(row.order_id),
    orderNo: String(row.order_no || ''),
    packageCode: String(row.package_code || ''),
    packageName: String(row.package_name || ''),
    productType: String(row.product_type) === 'credit' ? 'credit' : 'package',
    creditAmount: numberValue(row.credit_amount),
    orderAmount: numberValue(row.order_amount),
    payStatus: numberValue(row.pay_status),
    fulfillmentStatus:
      String(row.fulfillment_status) === 'manual_review'
        ? 'manual_review'
        : String(row.fulfillment_status) === 'fulfilled'
          ? 'fulfilled'
          : 'pending',
    idempotent: Boolean(row.idempotent),
  }
}

export async function loadOnlinePayWays(
  orderId: number,
  sessionToken = '',
): Promise<OnlinePayWay[]> {
  const data = await authenticatedRequest(
    `/api/app.ecom_design.account/onlinePayWays?order_id=${encodeURIComponent(orderId)}`,
    {},
    sessionToken,
    '支付方式加载失败',
  )
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return (Array.isArray(row.lists) ? row.lists : []).map((item) => {
    const pay = (item && typeof item === 'object' ? item : {}) as Record<string, unknown>
    return {
      id: numberValue(pay.id),
      name: String(pay.name || ''),
      payWay: numberValue(pay.pay_way),
      icon: String(pay.icon || ''),
      extra: String(pay.extra || ''),
      isDefault: Boolean(pay.is_default),
    }
  })
}

export async function startOnlinePrepay(
  orderId: number,
  payWay: number,
  sessionToken = '',
): Promise<OnlinePrepayResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.account/onlinePrepay',
    { method: 'POST', body: JSON.stringify({ order_id: orderId, pay_way: payWay }) },
    sessionToken,
    '发起支付失败',
  )
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return {
    payWay: numberValue(row.pay_way),
    config: row.config,
    orderId: numberValue(row.order_id),
    orderNo: String(row.order_no || ''),
    payStatus: numberValue(row.pay_status),
    fulfillmentStatus:
      String(row.fulfillment_status) === 'manual_review'
        ? 'manual_review'
        : String(row.fulfillment_status) === 'fulfilled'
          ? 'fulfilled'
          : 'pending',
    replacedOrderId: numberValue(row.replaced_order_id),
  }
}

export async function loadOnlinePayStatus(
  orderId: number,
  sessionToken = '',
): Promise<OnlinePayStatus> {
  const data = await authenticatedRequest(
    `/api/app.ecom_design.account/onlinePayStatus?order_id=${encodeURIComponent(orderId)}`,
    {},
    sessionToken,
    '支付状态查询失败',
  )
  const row = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return {
    payStatus: numberValue(row.pay_status),
    fulfillmentStatus:
      String(row.fulfillment_status) === 'manual_review'
        ? 'manual_review'
        : String(row.fulfillment_status) === 'fulfilled'
          ? 'fulfilled'
          : 'pending',
    providerStatus: String(row.provider_status || ''),
    providerState: String(row.provider_state || ''),
  }
}

export function loadPublicContent(force = false): Promise<PublicContentConfig> {
  if (!force && configPromise) return configPromise
  configPromise = (async () => {
    const sn = tenantSn()
    if (!sn) throw new Error('缺少租户标识')
    const url = apiUrl('/api/app.ecom_design.config/init')
    url.searchParams.set('tenant_sn', sn)
    const response = await fetch(url, {
      cache: 'no-store',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) throw new Error(`内容接口请求失败：HTTP ${response.status}`)
    const payload = await response.json()
    if (payload?.code !== 1) throw new Error(payload?.msg || '内容接口返回失败')
    return (payload.data || {}) as PublicContentConfig
  })()
  return configPromise
}

export async function loadShowcaseCase(code: string): Promise<ShowcaseCase> {
  const sn = tenantSn()
  const normalizedCode = String(code || '').trim()
  if (!sn) throw new Error('缺少租户标识')
  if (!normalizedCode) throw new Error('缺少案例编号')
  const url = apiUrl('/api/app.ecom_design.showcase/detail')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('code', normalizedCode)
  const response = await fetch(url, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error(`案例详情请求失败：HTTP ${response.status}`)
  const payload = await response.json()
  if (payload?.code !== 1) throw new Error(payload?.msg || '案例不存在或已下架')
  return (payload.data || {}) as ShowcaseCase
}

export async function loadShowcaseCases(
  query: ShowcaseListQuery = {},
  signal?: AbortSignal,
): Promise<ShowcaseListResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.showcase/lists')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('page_no', String(Math.max(1, Number(query.pageNo || 1))))
  url.searchParams.set('page_size', String(Math.max(1, Math.min(30, Number(query.pageSize || 12)))))
  if (query.caseTypes?.length) url.searchParams.set('case_types', query.caseTypes.join(','))
  if (query.type) url.searchParams.set('type', query.type)
  if (query.platformCodes?.length)
    url.searchParams.set('platform_codes', query.platformCodes.join(','))
  if (query.platform) url.searchParams.set('platform', query.platform)
  const response = await fetch(url, { headers: { Accept: 'application/json' }, signal })
  if (!response.ok) throw new Error(`案例列表请求失败：HTTP ${response.status}`)
  const payload = await response.json()
  if (payload?.code !== 1) throw new Error(payload?.msg || '案例列表读取失败')
  const data = (payload?.data || {}) as Record<string, unknown>
  return {
    lists: Array.isArray(data.lists) ? (data.lists as ShowcaseCase[]) : [],
    count: numberValue(data.count),
    pageNo: numberValue(data.page_no, Math.max(1, Number(query.pageNo || 1))),
    pageSize: numberValue(data.page_size, Math.max(1, Number(query.pageSize || 12))),
    more: Boolean(data.more),
    availablePlatformCodes: Array.isArray(data.platform_codes)
      ? data.platform_codes.map(String).filter(Boolean)
      : [],
  }
}

export async function loadPcHomeDecoration(): Promise<PcHomeDecoration | null> {
  const sn = tenantSn()
  if (!sn) return null
  const url = apiUrl('/api/index/decorate')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('type', '20')
  const response = await fetch(url, { headers: { Accept: 'application/json' } })
  if (!response.ok) throw new Error(`PC 首页装修接口请求失败：HTTP ${response.status}`)
  const payload = await response.json()
  if (payload?.code !== 1) throw new Error(payload?.msg || 'PC 首页装修接口返回失败')
  return normalizePcHomeDecoration(payload?.data)
}

export async function createGenerationTask(
  payload: GenerationCreatePayload | BackgroundRemovalCreatePayload,
  sessionToken = '',
): Promise<GenerationCreateResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.generation/create')
  url.searchParams.set('tenant_sn', sn)
  const token = requiredToken(sessionToken)
  const response = await fetch(url, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      token,
    },
    body: JSON.stringify(payload),
  })
  if (!response.ok) throw new Error(`生成任务提交失败：HTTP ${response.status}`)
  const result = await response.json()
  if (result?.code !== 1) throw new Error(result?.msg || '生成任务提交失败')
  return (result.data || {}) as GenerationCreateResult
}

export async function previewGeneration(
  payload: GenerationCreatePayload,
): Promise<GenerationPreviewResult> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.generation/preview')
  url.searchParams.set('tenant_sn', sn)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
  if (!response.ok) throw new Error(`生成配置校验失败：HTTP ${response.status}`)
  const result = await response.json()
  if (result?.code !== 1) throw new Error(result?.msg || '生成配置校验失败')
  return (result.data || {}) as GenerationPreviewResult
}

export async function loadGenerationTask(
  id: number,
  sessionToken = '',
): Promise<GenerationTaskDetail> {
  const sn = tenantSn()
  const url = apiUrl('/api/app.ecom_design.task/detail')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('type', 'generation')
  url.searchParams.set('id', String(id))
  const token = requiredToken(sessionToken)
  const response = await fetch(url, { headers: { Accept: 'application/json', token } })
  if (!response.ok) throw new Error(`任务状态查询失败：HTTP ${response.status}`)
  const result = await response.json()
  if (result?.code !== 1) throw new Error(result?.msg || '任务状态查询失败')
  return normalizeGenerationTaskDetail(result.data)
}

export async function loadGenerationHistory(
  status: GenerationHistoryFilter = 'all',
  pageNo = 1,
  pageSize = 20,
  sessionToken = '',
  taskTypes: string[] = [],
  resultType = '',
): Promise<GenerationHistoryListResult> {
  const query = new URLSearchParams({
    type: 'generation',
    status,
    page_no: String(Math.max(1, pageNo)),
    page_size: String(Math.max(1, Math.min(100, pageSize))),
  })
  if (taskTypes.length) query.set('task_types', taskTypes.join(','))
  if (resultType) query.set('result_type', resultType)
  const data = await authenticatedRequest(
    `/api/app.ecom_design.task/lists?${query.toString()}`,
    {},
    sessionToken,
    '生成历史加载失败',
  )
  const payload = (data && typeof data === 'object' && !Array.isArray(data) ? data : {}) as Record<
    string,
    unknown
  >
  const rawTasks = Array.isArray(data) ? data : Array.isArray(payload.lists) ? payload.lists : []
  const tasks = rawTasks.map(normalizeGenerationHistoryTask)
  const count = numberValue(payload.count ?? payload.total, tasks.length)
  const normalizedPageNo = Math.max(1, numberValue(payload.page_no ?? payload.page, pageNo))
  const normalizedPageSize = Math.max(1, numberValue(payload.page_size ?? payload.limit, pageSize))
  return {
    tasks,
    stats: normalizeGenerationHistoryStats(payload.stats ?? payload.statistics, tasks),
    count,
    pageNo: normalizedPageNo,
    pageSize: normalizedPageSize,
    more: Boolean(payload.more ?? normalizedPageNo * normalizedPageSize < count),
  }
}

export async function loadGenerationHistoryTask(
  id: number,
  sessionToken = '',
): Promise<GenerationHistoryTask> {
  const query = new URLSearchParams({ type: 'generation', id: String(id) })
  const data = await authenticatedRequest(
    `/api/app.ecom_design.task/detail?${query.toString()}`,
    {},
    sessionToken,
    '作品详情加载失败',
  )
  const task = normalizeGenerationHistoryTask(data)
  if (!task.id) throw new Error('作品不存在或无权访问')
  return task
}

export async function cancelGenerationTask(id: number, sessionToken = ''): Promise<void> {
  const sn = tenantSn()
  const url = apiUrl('/api/app.ecom_design.task/cancel')
  url.searchParams.set('tenant_sn', sn)
  const token = requiredToken(sessionToken)
  const response = await fetch(url, {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', token },
    body: JSON.stringify({ type: 'generation', id }),
  })
  const result = await response.json()
  if (!response.ok || result?.code !== 1) throw new Error(result?.msg || '取消任务失败')
}

export async function deleteGenerationTask(id: number, sessionToken = ''): Promise<void> {
  await authenticatedRequest(
    '/api/app.ecom_design.task/delete',
    { method: 'POST', body: JSON.stringify({ id }) },
    sessionToken,
    '作品删除失败',
  )
}

export async function reuseGenerationResult(
  resultId: number,
  sessionToken = '',
): Promise<AnalysisImageUploadResult & { resultId: number }> {
  const data = (await authenticatedRequest(
    '/api/app.ecom_design.source/reuseResult',
    { method: 'POST', body: JSON.stringify({ result_id: resultId }) },
    sessionToken,
    '作品复用失败',
  )) as Record<string, unknown>
  const storagePath = String(data?.url || '').trim()
  const previewUrl = normalizeWebResourceUrl(data?.uri || data?.url)
  const fileName = String(data?.name || `AI作品-${resultId}`).trim()
  if (!storagePath || !previewUrl) throw new Error('作品复用接口未返回素材地址')
  return { storagePath, previewUrl, fileName, resultId }
}

export async function createAnalysisTask(
  payload: AnalysisCreatePayload,
  sessionToken = '',
): Promise<AnalysisCreateResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.analysis/create',
    { method: 'POST', body: JSON.stringify(payload) },
    sessionToken,
    '分析任务提交失败',
  )
  return data as AnalysisCreateResult
}

export async function loadAnalysisTask(id: number, sessionToken = ''): Promise<AnalysisTaskDetail> {
  const query = new URLSearchParams({ type: 'analysis', id: String(id) })
  const data = await authenticatedRequest(
    `/api/app.ecom_design.task/detail?${query.toString()}`,
    {},
    sessionToken,
    '分析任务查询失败',
  )
  const task = normalizeAnalysisTask(data)
  if (!task.id) throw new Error('分析任务不存在或无权访问')
  return task
}

export async function loadAnalysisHistory(
  params: { pageNo?: number; pageSize?: number; status?: string } = {},
  sessionToken = '',
): Promise<AnalysisHistoryListResult> {
  const query = new URLSearchParams({
    type: 'analysis',
    page_no: String(Math.max(1, params.pageNo || 1)),
    page_size: String(Math.max(1, Math.min(50, params.pageSize || 12))),
    status: params.status || 'all',
  })
  const data = (await authenticatedRequest(
    `/api/app.ecom_design.task/lists?${query.toString()}`,
    {},
    sessionToken,
    '分析历史加载失败',
  )) as Record<string, unknown>
  const tasks = Array.isArray(data.lists) ? data.lists.map(normalizeAnalysisTask) : []
  const stats = normalizeGenerationHistoryStats(data.stats, [])
  return {
    tasks,
    stats,
    count: numberValue(data.count, tasks.length),
    pageNo: numberValue(data.page_no ?? data.pageNo, params.pageNo || 1),
    pageSize: numberValue(data.page_size ?? data.pageSize, params.pageSize || 12),
    more: Boolean(data.more),
  }
}

export async function cancelAnalysisTask(id: number, sessionToken = ''): Promise<void> {
  await authenticatedRequest(
    '/api/app.ecom_design.task/cancel',
    { method: 'POST', body: JSON.stringify({ type: 'analysis', id }) },
    sessionToken,
    '取消分析任务失败',
  )
}

export async function loadNotifications(sessionToken = ''): Promise<NotificationListResult> {
  const query = new URLSearchParams({ page_no: '1', page_size: '50' })
  const data = await authenticatedRequest(
    `/api/app.ecom_design.notification/lists?${query.toString()}`,
    {},
    sessionToken,
    '通知加载失败',
  )
  const payload = (data && typeof data === 'object' && !Array.isArray(data) ? data : {}) as Record<
    string,
    unknown
  >
  const rows = Array.isArray(payload.lists) ? payload.lists : []
  const items = rows.map(normalizeNotification).filter((item) => item.id && item.title)
  return {
    items,
    count: numberValue(payload.count, items.length),
    unreadCount: numberValue(payload.unread_count, items.filter((item) => !item.read).length),
    more: Boolean(payload.more),
  }
}

export async function loadNotificationUnreadCount(sessionToken = ''): Promise<number> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.notification/unreadCount',
    {},
    sessionToken,
    '通知未读数加载失败',
  )
  const payload = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return numberValue(payload.count)
}

export async function markNotificationRead(
  id: string | number,
  sessionToken = '',
): Promise<number> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.notification/markRead',
    { method: 'POST', body: JSON.stringify({ id }) },
    sessionToken,
    '通知已读状态保存失败',
  )
  const payload = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return numberValue(payload.count)
}

export async function markAllNotificationsRead(sessionToken = ''): Promise<number> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.notification/markAllRead',
    { method: 'POST', body: JSON.stringify({}) },
    sessionToken,
    '全部已读状态保存失败',
  )
  const payload = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return numberValue(payload.unread_count)
}

export async function loadExportRecords(
  status: ExportStatus | 'all' = 'all',
  sessionToken = '',
): Promise<ExportListResult> {
  const query = new URLSearchParams({ status, page_no: '1', page_size: '100' })
  const data = await authenticatedRequest(
    `/api/app.ecom_design.export/lists?${query.toString()}`,
    {},
    sessionToken,
    '导出记录加载失败',
  )
  const payload = (data && typeof data === 'object' && !Array.isArray(data) ? data : {}) as Record<
    string,
    unknown
  >
  const rawRecords = Array.isArray(data)
    ? data
    : Array.isArray(payload.lists)
      ? payload.lists
      : Array.isArray(payload.records)
        ? payload.records
        : []
  const records = rawRecords.map(normalizeExportRecord)
  const count = numberValue(payload.count ?? payload.total, records.length)
  const stats = normalizeExportStats(payload.stats ?? payload.statistics ?? payload, records, count)
  return { records, stats, count }
}

export async function createExport(
  payload: ExportCreatePayload,
  sessionToken = '',
): Promise<ExportCreateResult> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.export/create',
    { method: 'POST', body: JSON.stringify(payload) },
    sessionToken,
    '创建导出任务失败',
  )
  const result = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return { record: normalizeExportRecord(result.record ?? result.export ?? result) }
}

export async function repackExport(id: string | number, sessionToken = ''): Promise<void> {
  await authenticatedRequest(
    '/api/app.ecom_design.export/repack',
    { method: 'POST', body: JSON.stringify({ id }) },
    sessionToken,
    '重新打包失败',
  )
}

export async function deleteExport(id: string | number, sessionToken = ''): Promise<void> {
  await authenticatedRequest(
    '/api/app.ecom_design.export/delete',
    { method: 'POST', body: JSON.stringify({ id }) },
    sessionToken,
    '删除导出记录失败',
  )
}

export async function clearExpiredExports(sessionToken = ''): Promise<number> {
  const data = await authenticatedRequest(
    '/api/app.ecom_design.export/clearExpired',
    { method: 'POST', body: JSON.stringify({}) },
    sessionToken,
    '清理过期记录失败',
  )
  const result = (data && typeof data === 'object' ? data : {}) as Record<string, unknown>
  return numberValue(result.count ?? result.cleared ?? result.deleted_count)
}

export async function loadExportDownload(
  id: string | number,
  sessionToken = '',
): Promise<{ blob: Blob; filename: string }> {
  const sn = tenantSn()
  if (!sn) throw new Error('缺少租户标识')
  const url = apiUrl('/api/app.ecom_design.export/download')
  url.searchParams.set('tenant_sn', sn)
  url.searchParams.set('id', String(id))
  const token = requiredToken(sessionToken)
  const response = await fetch(url, {
    headers: { Accept: 'application/octet-stream, application/json', token },
  })
  const contentType = response.headers.get('content-type') || ''
  if (!response.ok || contentType.includes('application/json')) {
    let message = `导出文件下载失败：HTTP ${response.status}`
    try {
      const result = await response.json()
      message = result?.msg || message
    } catch {
      // 非 JSON 错误响应保留 HTTP 状态提示
    }
    throw new Error(message)
  }
  const disposition = response.headers.get('content-disposition') || ''
  const utf8Name = disposition.match(/filename\*=UTF-8''([^;]+)/i)?.[1]
  const basicName = disposition.match(/filename="?([^";]+)"?/i)?.[1]
  let filename = ''
  try {
    filename = decodeURIComponent(utf8Name || basicName || '')
  } catch {
    filename = basicName || ''
  }
  return { blob: await response.blob(), filename }
}

export function resolveContentImage(path: string): string {
  const value = String(path || '').trim()
  if (!value) return ''
  if (/^[a-z][a-z\d+.-]*:/i.test(value) || value.startsWith('//'))
    return normalizeImagePreviewUrl(value)
  if (value.startsWith('/home/')) {
    const base = import.meta.env.BASE_URL.replace(/\/$/, '')
    return normalizeWebResourceUrl(`${base}${value}`)
  }
  return normalizeWebResourceUrl(apiUrl(value.startsWith('/') ? value : `/${value}`).toString())
}

export function buildCreationTools(config: PublicContentConfig): CreationTool[] {
  const materialTypes = config.material_types || []
  if (!materialTypes.length) return []
  const allowedRoutes = new Set([
    '/studio/image',
    '/studio/detail',
    '/studio/sku',
    '/studio/promo',
    '/studio/banner',
    '/studio/video',
    '/studio/replica',
    '/analysis',
    '/tools/background-remove',
    '/tools/ai-fashion',
  ])
  const tools = materialTypes
    .filter((item) => Boolean(item.code && allowedRoutes.has(item.route)))
    .map((item) => ({
      code: item.code,
      label: item.name,
      desc: item.desc || '进入对应工作台开始创作',
      icon: item.icon || 'i-lucide-panels-top-left',
      to:
        item.code === 'viral_video_remix'
          ? `${item.route}?material_type=viral_video_remix`
          : ['fashion_try_on', 'model_background', 'pose_variation'].includes(item.code)
            ? `${item.route}?mode=${item.code}`
            : item.route,
    }))
  return tools
}
