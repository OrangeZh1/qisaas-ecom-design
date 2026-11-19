// ── 领域类型契约（AI电商设计系统 · PC 前台） ────────────────────────────────

export type PlatformRegion = 'domestic' | 'overseas'

export interface PlatformSpec {
  code: string
  name: string
  region: PlatformRegion
  /** 品牌主色，仅用于头像/标识装饰 */
  color: string
  imageRatios: string[]
  videoRatios: string[]
  note?: string
}

export interface LanguageItem {
  code: string
  /** 本地文字名称 */
  native: string
  /** 中文名称 */
  zh: string
  /** 英文名称 */
  en: string
  flag: string
  rtl?: boolean
  default?: boolean
}

export interface Industry {
  code: string
  name: string
  icon: string
  parent_id?: number
  /** 该行业进入详情工作台时默认勾选的画面模块编码 */
  detail_modules?: string[]
}

export interface Category {
  code: string
  name: string
  /** 子类目提示，例如「手机 / 电脑 / 耳机」 */
  desc: string
  icon: string
  /** 进入工作台时预选的行业（无对应行业时留空，回退默认行业） */
  industry?: string
}

export interface CategoryGroup {
  key: string
  label: string
  icon: string
  image: string
  codes: string[]
}

export interface PcCategoryNode {
  code: string
  name: string
  description: string
  icon: string
  cover: string
  industry_code: string
}

export interface PcCategoryGroup extends PcCategoryNode {
  children: PcCategoryNode[]
}

export interface ShowcaseCase {
  code: string
  title: string
  type: 'main' | 'detail' | 'poster' | 'banner' | 'social' | 'video_cover'
  image: string
  platform: string
  platformName?: string
  category?: string
  categoryName?: string
  industry?: string
  industryName?: string
  target: string
  prompt?: string
}

export type MaterialKind = 'image' | 'video'

export type MaterialTypeCode = string

export interface MaterialType {
  code: MaterialTypeCode
  name: string
  desc: string
  icon: string
  kind: MaterialKind
  /** 所属工作台路由 */
  route: string
  defaultRatio: string
}

export interface RatioSpec {
  ratio: string
  scene: string
  sizes: string[]
  kind: MaterialKind
  /** 当前租户自行创建或覆盖的规格 */
  is_custom?: boolean
}

export interface SkillType {
  code: string
  name: string
  icon: string
}

export interface Skill {
  code: string
  name: string
  desc: string
  type: string
  taskType: MaterialTypeCode
  icon: string
  default_platform?: string
  default_language?: string
  default_ratio?: string
  default_size?: string
  generate_count?: number
  context_menu?: string[]
}

export interface DetailSegment {
  code: string
  name: string
  icon: string
  /** 默认是否选中进入详情页拼接 */
  enabled?: boolean
}

// ── Mock 业务实体 ──────────────────────────────────────────────────────────

export type TaskStatus = 'queued' | 'processing' | 'success' | 'failed'

export interface GenerationTask {
  id: string
  title: string
  materialType: MaterialTypeCode
  platform: string
  language: string
  ratio: string
  status: TaskStatus
  progress: number
  gradient: string
  icon: string
  count: number
  createdAt: string
}

export interface Project {
  id: string
  name: string
  industry: string
  gradient: string
  icon: string
  platforms: string[]
  taskCount: number
  materialCount: number
  updatedAt: string
}

export interface MaterialItem {
  id: string
  name: string
  kind: MaterialKind
  materialType: MaterialTypeCode
  ratio: string
  platform: string
  gradient: string
  icon: string
  favorite: boolean
  createdAt: string
}

export type ExportFormat = 'zip' | 'png' | 'jpg' | 'jpeg' | 'webp' | 'mp4' | 'mov' | 'psd'
export type ExportStatus = 'ready' | 'packing' | 'expired' | 'failed'

export interface ExportRecord {
  id: string | number
  exportNo?: string
  name: string
  format: ExportFormat | string
  items: number
  size: string
  sizeBytes?: number
  status: ExportStatus
  progress?: number
  downloadUrl?: string
  expiresAt?: string
  errorMessage?: string
  canDownload?: boolean
  canRepack?: boolean
  createdAt: string
}

export interface ExportStats {
  total: number
  ready: number
  packing: number
  expired: number
  failed: number
}

export interface ExportListResult {
  records: ExportRecord[]
  stats: ExportStats
  count: number
}

export interface ExportCreatePayload {
  result_ids: Array<string | number>
  name?: string
}

export interface ExportCreateResult {
  record: ExportRecord
}

export interface Plan {
  code: string
  name: string
  productType: 'package' | 'credit'
  icon: string
  price: number
  period: string
  quota: string
  tag?: string
  tagColor?: string
  highlight?: boolean
  billingCycle?: string
  generationQuota?: number
  analysisQuota?: number
  videoQuota?: number
  concurrentLimit?: number
  durationDays?: number
  creditAmount?: number
  available?: boolean
  canPurchase?: boolean
  balanceSufficient?: boolean
  purchaseText?: string
  features: string[]
}

export interface AccountUsage {
  generationUsed: number
  generationQuota: number
  analysisUsed: number
  analysisQuota: number
  videoUsed: number
  videoQuota: number
  concurrentLimit: number
}

export interface AccountInvoice {
  id: string | number
  orderNo: string
  date: string
  plan: string
  productType: 'package' | 'credit'
  creditAmount: number
  amount: number
  status: string
  statusCode: number
}

export interface AccountAssetLog {
  id: number
  serialNo: string
  action: 'inc' | 'dec'
  changeType: string
  changeTypeText: string
  changeAmount: number
  afterAmount: number
  sceneCode: string
  sourceNo: string
  remark: string
  createdAt: string
}

export interface AccountAssetDetails {
  type: 'balance' | 'credit'
  balance: number
  creditAccount: {
    balance: number
    totalGranted: number
    totalConsumed: number
  }
  logs: AccountAssetLog[]
  count: number
  pageNo: number
  pageSize: number
  more: boolean
}

export interface AccountOverview {
  plans: Plan[]
  creditPlans: Plan[]
  currentPlan: Plan | null
  assignmentStatus: 'none' | 'disabled' | 'scheduled' | 'expired' | 'active' | string
  assignmentStatusText: string
  usage: AccountUsage
  renewAt: string
  invoices: AccountInvoice[]
  orderCount: number
  balance: number
  creditAccount: {
    balance: number
    totalGranted: number
    totalConsumed: number
  }
  enabledPayWays: number[]
  currency: string
  purchaseEnabled: boolean
  purchaseMethod: string
  purchaseNotice: string
  cardRedeemEnabled: boolean
  cardRedeemNotice: string
  changeNotice: string
}

export interface PackageActionResult {
  orderId: number
  orderNo: string
  packageCode: string
  packageName: string
  productType: 'package' | 'credit'
  creditAmount: number
  creditBalance: number
  balance: number
  idempotent: boolean
}

export interface SellingPoint {
  code: string
  name?: string
  label: string
  description?: string
}

export interface HomeStat {
  label: string
  value: number
  suffix: string
  unit: string
}
