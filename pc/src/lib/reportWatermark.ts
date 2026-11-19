import { normalizeImagePreviewUrl } from '@/lib/safeUrl'

export type ReportWatermarkMode = 'text' | 'image' | 'both'
export type ReportWatermarkPosition =
  | 'top-left' | 'top-center' | 'top-right'
  | 'middle-left' | 'middle-center' | 'middle-right'
  | 'bottom-left' | 'bottom-center' | 'bottom-right'

export interface ReportWatermarkConfig {
  enabled: boolean
  mode: ReportWatermarkMode
  textContent: string
  textOpacity: number
  textPosition: ReportWatermarkPosition
  imageUrl: string
  imageOpacity: number
  imagePosition: ReportWatermarkPosition
}

export const DEFAULT_REPORT_WATERMARK: ReportWatermarkConfig = {
  enabled: false,
  mode: 'text',
  textContent: 'AI电商设计',
  textOpacity: 18,
  textPosition: 'bottom-right',
  imageUrl: '',
  imageOpacity: 18,
  imagePosition: 'bottom-left',
}

const MODES = new Set<ReportWatermarkMode>(['text', 'image', 'both'])
const POSITIONS = new Set<ReportWatermarkPosition>([
  'top-left', 'top-center', 'top-right',
  'middle-left', 'middle-center', 'middle-right',
  'bottom-left', 'bottom-center', 'bottom-right',
])

function opacity(value: unknown, fallback: number): number {
  const number = Number(value)
  return Number.isFinite(number) ? Math.max(0, Math.min(100, Math.round(number))) : fallback
}

function position(value: unknown, fallback: ReportWatermarkPosition): ReportWatermarkPosition {
  const candidate = String(value || '') as ReportWatermarkPosition
  return POSITIONS.has(candidate) ? candidate : fallback
}

export function normalizeReportWatermark(value: unknown, explicitOrigin = ''): ReportWatermarkConfig {
  const row = (value && typeof value === 'object' ? value : {}) as Record<string, unknown>
  const mode = String(row.mode || '') as ReportWatermarkMode
  return {
    enabled: row.enabled === true || Number(row.enabled) === 1,
    mode: MODES.has(mode) ? mode : DEFAULT_REPORT_WATERMARK.mode,
    textContent: String(row.text_content ?? row.textContent ?? DEFAULT_REPORT_WATERMARK.textContent).trim().slice(0, 64),
    textOpacity: opacity(row.text_opacity ?? row.textOpacity, DEFAULT_REPORT_WATERMARK.textOpacity),
    textPosition: position(row.text_position ?? row.textPosition, DEFAULT_REPORT_WATERMARK.textPosition),
    imageUrl: normalizeImagePreviewUrl(row.image_url ?? row.imageUrl, explicitOrigin),
    imageOpacity: opacity(row.image_opacity ?? row.imageOpacity, DEFAULT_REPORT_WATERMARK.imageOpacity),
    imagePosition: position(row.image_position ?? row.imagePosition, DEFAULT_REPORT_WATERMARK.imagePosition),
  }
}

export function activeWatermarkLayers(config: ReportWatermarkConfig): Array<'image' | 'text'> {
  if (!config.enabled) return []
  const layers: Array<'image' | 'text'> = []
  if (['image', 'both'].includes(config.mode) && config.imageUrl && config.imageOpacity > 0) layers.push('image')
  if (['text', 'both'].includes(config.mode) && config.textContent && config.textOpacity > 0) layers.push('text')
  return layers
}

export function watermarkPlacement(
  canvasWidth: number,
  canvasHeight: number,
  layerWidth: number,
  layerHeight: number,
  target: ReportWatermarkPosition,
  padding = 56,
): { x: number; y: number } {
  const safeWidth = Math.max(0, Math.min(layerWidth, canvasWidth))
  const safeHeight = Math.max(0, Math.min(layerHeight, canvasHeight))
  const maxX = Math.max(0, canvasWidth - safeWidth)
  const maxY = Math.max(0, canvasHeight - safeHeight)
  const left = Math.min(padding, maxX)
  const centerX = maxX / 2
  const right = Math.max(0, maxX - padding)
  const top = Math.min(padding, maxY)
  const centerY = maxY / 2
  const bottom = Math.max(0, maxY - padding)
  const [vertical, horizontal] = target.split('-') as [string, string]
  return {
    x: horizontal === 'left' ? left : horizontal === 'right' ? right : centerX,
    y: vertical === 'top' ? top : vertical === 'bottom' ? bottom : centerY,
  }
}
