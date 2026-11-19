import {
  activeWatermarkLayers,
  normalizeReportWatermark,
  watermarkPlacement,
  type ReportWatermarkConfig,
} from '@/lib/reportWatermark'

export interface ReportImageDimension {
  name: string
  score: number
  weight: number
  judgment: string
  evidence: string[]
}

export interface ReportImageAction {
  priority: string
  title: string
  issue: string
  action: string
  evidence: string
  verification: string
  requiresVerification: boolean
}

export interface ReportImagePayload {
  fileName: string
  title: string
  trusted: boolean
  scoreText: string
  scoreScale: string
  verdict: string
  notice: string
  taskNo: string
  source: string
  ruleName: string
  ruleResolvedAt: string
  dimensions: ReportImageDimension[]
  structures: Array<{ title: string; evidence: string; assessment: string }>
  risks: Array<{ issue: string; evidence: string }>
  actions: ReportImageAction[]
}

export interface ReportImageExportResult {
  appliedLayers: Array<'image' | 'text'>
  skippedLayers: Array<'image' | 'text'>
}

const WIDTH = 1440
const PAGE_PADDING = 72
const CONTENT_WIDTH = WIDTH - PAGE_PADDING * 2
const FONT_FAMILY = '"Microsoft YaHei", "PingFang SC", Arial, sans-serif'

function setFont(context: CanvasRenderingContext2D, size: number, weight = 400): void {
  context.font = `${weight} ${size}px ${FONT_FAMILY}`
}

function roundedRect(
  context: CanvasRenderingContext2D,
  x: number,
  y: number,
  width: number,
  height: number,
  radius: number,
  fill: string,
  stroke = '',
): void {
  context.beginPath()
  context.roundRect(x, y, width, height, radius)
  context.fillStyle = fill
  context.fill()
  if (stroke) {
    context.strokeStyle = stroke
    context.lineWidth = 1
    context.stroke()
  }
}

function wrappedLines(context: CanvasRenderingContext2D, value: string, maxWidth: number): string[] {
  const text = String(value || '').trim()
  if (!text) return []
  const lines: string[] = []
  for (const paragraph of text.split(/\r?\n/)) {
    let current = ''
    for (const char of paragraph) {
      const candidate = current + char
      if (current && context.measureText(candidate).width > maxWidth) {
        lines.push(current)
        current = char
      } else {
        current = candidate
      }
    }
    if (current) lines.push(current)
  }
  return lines
}

function textHeight(
  context: CanvasRenderingContext2D,
  value: string,
  maxWidth: number,
  size: number,
  lineHeight: number,
  weight = 400,
): number {
  setFont(context, size, weight)
  return wrappedLines(context, value, maxWidth).length * lineHeight
}

function drawText(
  context: CanvasRenderingContext2D,
  value: string,
  x: number,
  y: number,
  maxWidth: number,
  size: number,
  lineHeight: number,
  color: string,
  weight = 400,
  draw = true,
): number {
  setFont(context, size, weight)
  const lines = wrappedLines(context, value, maxWidth)
  if (draw) {
    context.fillStyle = color
    context.textBaseline = 'top'
    lines.forEach((line, index) => context.fillText(line, x, y + index * lineHeight))
  }
  return lines.length * lineHeight
}

function sectionTitle(context: CanvasRenderingContext2D, index: string, title: string, y: number, draw: boolean): number {
  if (draw) {
    setFont(context, 14, 700)
    context.fillStyle = '#c2410c'
    context.textBaseline = 'top'
    context.fillText(index, PAGE_PADDING, y)
    setFont(context, 28, 700)
    context.fillStyle = '#18201d'
    context.fillText(title, PAGE_PADDING, y + 28)
  }
  return y + 78
}

function dimensionCardHeight(context: CanvasRenderingContext2D, item: ReportImageDimension, width: number): number {
  const innerWidth = width - 40
  return 82
    + textHeight(context, item.judgment, innerWidth, 15, 25)
    + textHeight(context, item.evidence.join('；'), innerWidth, 13, 22)
    + (item.judgment ? 12 : 0)
    + (item.evidence.length ? 14 : 0)
}

function drawDimensionCard(
  context: CanvasRenderingContext2D,
  item: ReportImageDimension,
  payload: ReportImagePayload,
  x: number,
  y: number,
  width: number,
  height: number,
  draw: boolean,
): void {
  if (!draw) return
  roundedRect(context, x, y, width, height, 18, '#ffffff', '#e1e7e4')
  setFont(context, 18, 700)
  context.fillStyle = '#1d2522'
  context.textBaseline = 'top'
  context.fillText(item.name, x + 20, y + 20)
  const scoreText = payload.trusted ? `${item.score} / ${item.weight}` : '分值未校验'
  setFont(context, 14, 700)
  context.fillStyle = '#c2410c'
  context.textAlign = 'right'
  context.fillText(scoreText, x + width - 20, y + 23)
  context.textAlign = 'left'
  let cursor = y + 55
  if (payload.trusted) {
    roundedRect(context, x + 20, cursor, width - 40, 7, 4, '#edf0ee')
    const percent = item.weight > 0 ? Math.max(0, Math.min(100, item.score / item.weight * 100)) : 0
    roundedRect(context, x + 20, cursor, (width - 40) * percent / 100, 7, 4, '#ea580c')
    cursor += 20
  }
  if (item.judgment) {
    cursor += drawText(context, item.judgment, x + 20, cursor, width - 40, 15, 25, '#3f4a45', 400, true)
    cursor += 12
  }
  if (item.evidence.length) {
    setFont(context, 12, 700)
    context.fillStyle = '#8a938f'
    context.fillText('可见依据', x + 20, cursor)
    cursor += 21
    drawText(context, item.evidence.join('；'), x + 20, cursor, width - 40, 13, 22, '#6f7975', 400, true)
  }
}

function structureItemHeight(context: CanvasRenderingContext2D, item: ReportImagePayload['structures'][number], width: number): number {
  const textWidth = width - 66
  return 50
    + textHeight(context, item.title, textWidth, 16, 25, 700)
    + textHeight(context, item.evidence, textWidth, 13, 22)
    + textHeight(context, item.assessment, textWidth, 13, 22)
}

function actionCardHeight(context: CanvasRenderingContext2D, item: ReportImageAction, width: number): number {
  const innerWidth = width - 40
  const rows = [item.issue, item.action, item.evidence, item.verification].filter(Boolean)
  return 76 + rows.reduce((height, text) => height + textHeight(context, text, innerWidth, 14, 24) + 28, 0)
}

function drawHeader(context: CanvasRenderingContext2D, payload: ReportImagePayload, y: number, draw: boolean): number {
  const height = 320
  if (!draw) return y + height
  const gradient = context.createLinearGradient(PAGE_PADDING, y, PAGE_PADDING + CONTENT_WIDTH, y + height)
  gradient.addColorStop(0, '#151817')
  gradient.addColorStop(1, '#2a1b14')
  roundedRect(context, PAGE_PADDING, y, CONTENT_WIDTH, height, 28, gradient as unknown as string)
  context.save()
  context.strokeStyle = 'rgba(255,255,255,.16)'
  context.lineWidth = 2
  context.setLineDash([9, 7])
  context.beginPath()
  context.arc(PAGE_PADDING + 150, y + 160, 92, 0, Math.PI * 2)
  context.stroke()
  context.restore()
  setFont(context, 58, 700)
  context.fillStyle = '#ffffff'
  context.textAlign = 'center'
  context.textBaseline = 'middle'
  context.fillText(payload.scoreText, PAGE_PADDING + 150, y + 145)
  setFont(context, 12, 700)
  context.fillStyle = 'rgba(255,255,255,.48)'
  context.fillText(payload.scoreScale, PAGE_PADDING + 150, y + 190)
  context.textAlign = 'left'
  context.textBaseline = 'top'
  setFont(context, 13, 700)
  context.fillStyle = '#fdba74'
  context.fillText('PAGE DIAGNOSTIC REPORT', PAGE_PADDING + 295, y + 56)
  drawText(context, payload.title, PAGE_PADDING + 295, y + 87, 860, 36, 46, '#ffffff', 700, true)
  roundedRect(context, PAGE_PADDING + 295, y + 145, Math.max(150, context.measureText(payload.verdict).width + 28), 34, 17, 'rgba(249,115,22,.16)')
  setFont(context, 13, 700)
  context.fillStyle = '#fdba74'
  context.fillText(payload.verdict, PAGE_PADDING + 309, y + 154)
  drawText(context, payload.notice, PAGE_PADDING + 295, y + 198, 850, 14, 25, 'rgba(255,255,255,.62)', 400, true)
  const meta = [payload.taskNo, payload.source, payload.ruleName, payload.ruleResolvedAt ? `口径锁定于 ${payload.ruleResolvedAt}` : ''].filter(Boolean).join('  ·  ')
  drawText(context, meta, PAGE_PADDING + 295, y + 275, 900, 12, 20, 'rgba(255,255,255,.42)', 400, true)
  return y + height
}

function renderReport(context: CanvasRenderingContext2D, payload: ReportImagePayload, draw: boolean): number {
  let y = PAGE_PADDING
  y = drawHeader(context, payload, y, draw) + 42

  y = sectionTitle(context, '01 · DIMENSION EVIDENCE', '维度评分与可见依据', y, draw)
  const dimensionGap = 16
  const dimensionWidth = (CONTENT_WIDTH - dimensionGap) / 2
  for (let index = 0; index < payload.dimensions.length; index += 2) {
    const left = payload.dimensions[index]
    const right = payload.dimensions[index + 1]
    const rowHeight = Math.max(
      dimensionCardHeight(context, left, dimensionWidth),
      right ? dimensionCardHeight(context, right, dimensionWidth) : 0,
    )
    drawDimensionCard(context, left, payload, PAGE_PADDING, y, dimensionWidth, rowHeight, draw)
    if (right) drawDimensionCard(context, right, payload, PAGE_PADDING + dimensionWidth + dimensionGap, y, dimensionWidth, rowHeight, draw)
    y += rowHeight + dimensionGap
  }
  if (!payload.dimensions.length) y += 50
  y += 25

  y = sectionTitle(context, '02 · PAGE ANATOMY & RISKS', '页面结构与观察边界', y, draw)
  const splitGap = 18
  const structureWidth = (CONTENT_WIDTH - splitGap) * .62
  const riskWidth = CONTENT_WIDTH - splitGap - structureWidth
  const structureHeight = Math.max(120, payload.structures.reduce((height, item) => height + structureItemHeight(context, item, structureWidth - 40), 32))
  const riskHeights = payload.risks.map((item) => 38 + textHeight(context, item.issue, riskWidth - 40, 14, 24, 700) + textHeight(context, item.evidence, riskWidth - 40, 12, 21))
  const riskHeight = Math.max(120, riskHeights.reduce((sum, height) => sum + height + 10, 30))
  const splitHeight = Math.max(structureHeight, riskHeight)
  if (draw) {
    roundedRect(context, PAGE_PADDING, y, structureWidth, splitHeight, 18, '#ffffff', '#e1e7e4')
    roundedRect(context, PAGE_PADDING + structureWidth + splitGap, y, riskWidth, splitHeight, 18, '#fffaf5', '#f3dfce')
    let structureY = y + 24
    payload.structures.forEach((item, index) => {
      roundedRect(context, PAGE_PADDING + 20, structureY, 34, 34, 17, '#fff1e6')
      setFont(context, 11, 700)
      context.fillStyle = '#c2410c'
      context.textAlign = 'center'
      context.textBaseline = 'middle'
      context.fillText(String(index + 1).padStart(2, '0'), PAGE_PADDING + 37, structureY + 17)
      context.textAlign = 'left'
      context.textBaseline = 'top'
      let textY = structureY
      textY += drawText(context, item.title, PAGE_PADDING + 66, textY, structureWidth - 90, 16, 25, '#1f2925', 700, true) + 5
      if (item.evidence) textY += drawText(context, `可见：${item.evidence}`, PAGE_PADDING + 66, textY, structureWidth - 90, 13, 22, '#78827e', 400, true) + 4
      if (item.assessment) textY += drawText(context, item.assessment, PAGE_PADDING + 66, textY, structureWidth - 90, 13, 22, '#4d5a55', 400, true)
      structureY += Math.max(58, textY - structureY + 16)
    })
    let riskY = y + 22
    payload.risks.forEach((item) => {
      const cardHeight = 28 + textHeight(context, item.issue, riskWidth - 64, 14, 24, 700) + textHeight(context, item.evidence, riskWidth - 64, 12, 21)
      roundedRect(context, PAGE_PADDING + structureWidth + splitGap + 16, riskY, riskWidth - 32, cardHeight, 12, '#fff3e8')
      let textY = riskY + 14
      textY += drawText(context, item.issue, PAGE_PADDING + structureWidth + splitGap + 32, textY, riskWidth - 64, 14, 24, '#7c3510', 700, true) + 4
      if (item.evidence) drawText(context, `依据：${item.evidence}`, PAGE_PADDING + structureWidth + splitGap + 32, textY, riskWidth - 64, 12, 21, '#a36136', 400, true)
      riskY += cardHeight + 10
    })
  }
  y += splitHeight + 42

  y = sectionTitle(context, '03 · EVIDENCE TO ACTION', '优化行动清单', y, draw)
  const actionGap = 16
  const actionWidth = (CONTENT_WIDTH - actionGap) / 2
  for (let index = 0; index < payload.actions.length; index += 2) {
    const left = payload.actions[index]
    const right = payload.actions[index + 1]
    const rowHeight = Math.max(actionCardHeight(context, left, actionWidth), right ? actionCardHeight(context, right, actionWidth) : 0)
    ;[left, right].forEach((item, column) => {
      if (!item || !draw) return
      const x = PAGE_PADDING + column * (actionWidth + actionGap)
      roundedRect(context, x, y, actionWidth, rowHeight, 18, '#ffffff', '#e1e7e4')
      roundedRect(context, x + 20, y + 20, 42, 30, 8, '#171717')
      setFont(context, 12, 700)
      context.fillStyle = '#ffffff'
      context.textAlign = 'center'
      context.textBaseline = 'middle'
      context.fillText(item.priority, x + 41, y + 35)
      context.textAlign = 'left'
      context.textBaseline = 'top'
      drawText(context, item.title || '优化动作', x + 74, y + 24, actionWidth - 110, 16, 24, '#1e2723', 700, true)
      let cursor = y + 68
      const fields = [
        ['问题', item.issue, '#4f5a56'],
        ['行动', item.action, '#9a3412'],
        ['可见依据', item.evidence, '#6f7975'],
        [item.requiresVerification ? '核实要求' : '完成标准', item.verification, item.requiresVerification ? '#b45309' : '#6f7975'],
      ] as const
      fields.forEach(([label, value, color]) => {
        if (!value) return
        setFont(context, 11, 700)
        context.fillStyle = '#929a96'
        context.fillText(label, x + 20, cursor)
        cursor += 20
        cursor += drawText(context, value, x + 20, cursor, actionWidth - 40, 14, 24, color, 400, true) + 12
      })
    })
    y += rowHeight + actionGap
  }
  if (!payload.actions.length) y += 50
  y += 20
  if (draw) {
    context.strokeStyle = '#dde3e0'
    context.beginPath()
    context.moveTo(PAGE_PADDING, y)
    context.lineTo(PAGE_PADDING + CONTENT_WIDTH, y)
    context.stroke()
    drawText(context, `本报告仅基于当前提供画面中的可见证据生成；未知内容不作为确定事实。导出时间：${new Date().toLocaleString('zh-CN', { hour12: false })}`, PAGE_PADDING, y + 18, CONTENT_WIDTH, 12, 21, '#87908c', 400, true)
  }
  return y + 72
}

function loadWatermarkImage(url: string): Promise<HTMLImageElement> {
  return new Promise((resolve, reject) => {
    const image = new Image()
    let settled = false
    const finish = (callback: () => void) => {
      if (settled) return
      settled = true
      window.clearTimeout(timeoutId)
      image.onload = null
      image.onerror = null
      callback()
    }
    const timeoutId = window.setTimeout(() => {
      finish(() => {
        image.removeAttribute('src')
        reject(new Error('水印图片加载超时'))
      })
    }, 8000)
    image.crossOrigin = 'anonymous'
    image.decoding = 'async'
    image.onload = () => {
      try {
        // 先在一次性画布中验证跨域可读性，失败时绝不污染最终报告画布。
        const probe = document.createElement('canvas')
        probe.width = 1
        probe.height = 1
        const probeContext = probe.getContext('2d')
        if (!probeContext) throw new Error('当前浏览器不支持图片水印')
        probeContext.drawImage(image, 0, 0, 1, 1)
        probeContext.getImageData(0, 0, 1, 1)
        finish(() => resolve(image))
      } catch {
        finish(() => reject(new Error('水印图片不允许跨域绘制')))
      }
    }
    image.onerror = () => finish(() => reject(new Error('水印图片加载失败')))
    image.src = url
  })
}

function drawReportWatermark(
  context: CanvasRenderingContext2D,
  config: ReportWatermarkConfig,
  image: HTMLImageElement | null,
): ReportImageExportResult {
  const requestedImage = config.enabled && ['image', 'both'].includes(config.mode) && config.imageOpacity > 0
  const requestedText = config.enabled && ['text', 'both'].includes(config.mode) && config.textOpacity > 0
  const appliedLayers: Array<'image' | 'text'> = []
  const skippedLayers: Array<'image' | 'text'> = []

  if (requestedImage) {
    if (!image || !image.naturalWidth || !image.naturalHeight) {
      skippedLayers.push('image')
    } else {
      const maxWidth = Math.min(250, context.canvas.width * .18)
      const maxHeight = Math.min(180, context.canvas.height * .12)
      const scale = Math.min(maxWidth / image.naturalWidth, maxHeight / image.naturalHeight, 1)
      const width = Math.max(1, image.naturalWidth * scale)
      const height = Math.max(1, image.naturalHeight * scale)
      const point = watermarkPlacement(context.canvas.width, context.canvas.height, width, height, config.imagePosition)
      context.save()
      context.globalAlpha = config.imageOpacity / 100
      context.drawImage(image, point.x, point.y, width, height)
      context.restore()
      appliedLayers.push('image')
    }
  }

  if (requestedText) {
    if (!config.textContent) {
      skippedLayers.push('text')
    } else {
      let fontSize = 30
      context.save()
      setFont(context, fontSize, 700)
      const maxWidth = context.canvas.width * .42
      while (fontSize > 16 && context.measureText(config.textContent).width > maxWidth) {
        fontSize -= 1
        setFont(context, fontSize, 700)
      }
      const metrics = context.measureText(config.textContent)
      const width = Math.min(maxWidth, Math.max(1, metrics.width))
      const height = Math.max(fontSize * 1.2, 1)
      const point = watermarkPlacement(context.canvas.width, context.canvas.height, width, height, config.textPosition)
      context.globalAlpha = config.textOpacity / 100
      context.fillStyle = '#c2410c'
      context.shadowColor = 'rgba(255,255,255,.72)'
      context.shadowBlur = 3
      context.textAlign = 'left'
      context.textBaseline = 'top'
      context.fillText(config.textContent, point.x, point.y, maxWidth)
      context.restore()
      appliedLayers.push('text')
    }
  }

  return { appliedLayers, skippedLayers }
}

export async function exportReportImage(
  payload: ReportImagePayload,
  watermark?: Partial<ReportWatermarkConfig> | Record<string, unknown>,
): Promise<ReportImageExportResult> {
  await document.fonts?.ready
  const watermarkConfig = normalizeReportWatermark(watermark)
  const requestedLayers = activeWatermarkLayers(watermarkConfig)
  let watermarkImage: HTMLImageElement | null = null
  if (requestedLayers.includes('image')) {
    try {
      watermarkImage = await loadWatermarkImage(watermarkConfig.imageUrl)
    } catch {
      watermarkImage = null
    }
  }
  const measurementCanvas = document.createElement('canvas')
  measurementCanvas.width = WIDTH
  measurementCanvas.height = 100
  const measurementContext = measurementCanvas.getContext('2d')
  if (!measurementContext) throw new Error('当前浏览器不支持报告图片导出')
  const height = Math.max(900, Math.ceil(renderReport(measurementContext, payload, false)))

  const canvas = document.createElement('canvas')
  canvas.width = WIDTH
  canvas.height = height
  const context = canvas.getContext('2d')
  if (!context) throw new Error('当前浏览器不支持报告图片导出')
  context.fillStyle = '#f4f5f4'
  context.fillRect(0, 0, WIDTH, height)
  renderReport(context, payload, true)
  const watermarkResult = drawReportWatermark(context, watermarkConfig, watermarkImage)

  const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/png', .96))
  if (!blob) throw new Error('报告图片生成失败')
  const url = URL.createObjectURL(blob)
  try {
    const link = document.createElement('a')
    link.href = url
    link.download = `${payload.fileName || '页面分析报告'}.png`
    link.click()
  } finally {
    URL.revokeObjectURL(url)
  }
  return watermarkResult
}
