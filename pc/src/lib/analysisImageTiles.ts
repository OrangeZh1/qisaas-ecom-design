export const ANALYSIS_IMAGE_MAX_BYTES = 10 * 1024 * 1024
export const ANALYSIS_IMAGE_MAX_EDGE = 8192
export const ANALYSIS_IMAGE_MAX_PIXELS = 16_000_000
export const ANALYSIS_IMAGE_MAX_SOURCES = 10

// 本地原图不会直接发给服务端；这个上限只用于避免浏览器解码异常大的压缩图片。
export const ANALYSIS_SOURCE_MAX_BYTES = ANALYSIS_IMAGE_MAX_BYTES * ANALYSIS_IMAGE_MAX_SOURCES

const ACCEPTED_IMAGE_TYPES = new Set(['image/jpeg', 'image/png', 'image/webp'])
const JPEG_QUALITIES = [0.9, 0.82, 0.74, 0.66, 0.58, 0.5, 0.42, 0.34]

export interface OrderedImageTile {
  index: number
  row: number
  column: number
  x: number
  y: number
  width: number
  height: number
}

export interface PreparedAnalysisImage {
  file: File
  width: number
  height: number
  index: number
  count: number
  transformed: boolean
}

export interface EncodedImageDimensions {
  width: number
  height: number
}

export interface PrepareAnalysisImageOptions {
  /** 详情页/电商页面长图允许拆成多个有序来源。 */
  allowTiles?: boolean
  /** 其他评分协议中，每个用户选择必须始终保持为一个语义来源。 */
  preserveSingleSource?: boolean
}

export interface SafeSingleImageDimensions extends EncodedImageDimensions {
  scale: number
}

function ascii(bytes: Uint8Array, offset: number, length: number): string {
  return String.fromCharCode(...bytes.subarray(offset, offset + length))
}

function uint24le(bytes: Uint8Array, offset: number): number {
  return bytes[offset] + bytes[offset + 1] * 256 + bytes[offset + 2] * 65_536
}

function uint32le(bytes: Uint8Array, offset: number): number {
  return bytes[offset] + bytes[offset + 1] * 256 + bytes[offset + 2] * 65_536 + bytes[offset + 3] * 16_777_216
}

/** 只读取编码头，不触发位图解码，用于在分配大块图像内存前拒绝异常尺寸。 */
export function parseEncodedImageDimensions(bytes: Uint8Array): EncodedImageDimensions | null {
  if (bytes.length >= 24
    && bytes[0] === 0x89
    && ascii(bytes, 1, 3) === 'PNG'
    && ascii(bytes, 12, 4) === 'IHDR') {
    const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength)
    return { width: view.getUint32(16), height: view.getUint32(20) }
  }

  if (bytes.length >= 20 && ascii(bytes, 0, 4) === 'RIFF' && ascii(bytes, 8, 4) === 'WEBP') {
    let offset = 12
    while (offset + 8 <= bytes.length) {
      const chunk = ascii(bytes, offset, 4)
      const chunkSize = uint32le(bytes, offset + 4)
      const payload = offset + 8
      if (chunk === 'VP8X' && payload + 10 <= bytes.length) {
        return {
          width: uint24le(bytes, payload + 4) + 1,
          height: uint24le(bytes, payload + 7) + 1,
        }
      }
      if (chunk === 'VP8L' && payload + 5 <= bytes.length && bytes[payload] === 0x2f) {
        const b1 = bytes[payload + 1]
        const b2 = bytes[payload + 2]
        const b3 = bytes[payload + 3]
        const b4 = bytes[payload + 4]
        return {
          width: 1 + b1 + ((b2 & 0x3f) << 8),
          height: 1 + ((b2 & 0xc0) >> 6) + (b3 << 2) + ((b4 & 0x0f) << 10),
        }
      }
      if (chunk === 'VP8 ' && payload + 10 <= bytes.length
        && bytes[payload + 3] === 0x9d
        && bytes[payload + 4] === 0x01
        && bytes[payload + 5] === 0x2a) {
        return {
          width: (bytes[payload + 6] + bytes[payload + 7] * 256) & 0x3fff,
          height: (bytes[payload + 8] + bytes[payload + 9] * 256) & 0x3fff,
        }
      }
      const next = payload + chunkSize + (chunkSize % 2)
      if (next <= offset) break
      offset = next
    }
  }

  if (bytes.length >= 4 && bytes[0] === 0xff && bytes[1] === 0xd8) {
    const startOfFrame = new Set([0xc0, 0xc1, 0xc2, 0xc3, 0xc5, 0xc6, 0xc7, 0xc9, 0xca, 0xcb, 0xcd, 0xce, 0xcf])
    let offset = 2
    while (offset + 4 <= bytes.length) {
      while (offset < bytes.length && bytes[offset] !== 0xff) offset += 1
      while (offset < bytes.length && bytes[offset] === 0xff) offset += 1
      if (offset >= bytes.length) break
      const marker = bytes[offset]
      offset += 1
      if (marker === 0xd8 || marker === 0xd9 || marker === 0x01 || (marker >= 0xd0 && marker <= 0xd7)) continue
      if (offset + 2 > bytes.length) break
      const segmentLength = bytes[offset] * 256 + bytes[offset + 1]
      if (segmentLength < 2 || offset + segmentLength > bytes.length) break
      if (startOfFrame.has(marker) && segmentLength >= 7) {
        return {
          width: bytes[offset + 5] * 256 + bytes[offset + 6],
          height: bytes[offset + 3] * 256 + bytes[offset + 4],
        }
      }
      offset += segmentLength
    }
  }

  return null
}

async function readEncodedImageDimensions(file: File): Promise<EncodedImageDimensions> {
  const header = new Uint8Array(await file.slice(0, Math.min(file.size, 1024 * 1024)).arrayBuffer())
  const dimensions = parseEncodedImageDimensions(header)
  if (!dimensions) throw new Error('图片编码头缺少有效尺寸，请重新导出后再上传')
  return dimensions
}

function validDimension(value: number): number {
  const normalized = Math.floor(Number(value))
  if (!Number.isFinite(normalized) || normalized <= 0) throw new Error('无法读取图片尺寸，请更换图片后重试')
  return normalized
}

function tileFits(width: number, height: number): boolean {
  return width <= ANALYSIS_IMAGE_MAX_EDGE
    && height <= ANALYSIS_IMAGE_MAX_EDGE
    && width * height <= ANALYSIS_IMAGE_MAX_PIXELS
}

/** 在不裁剪、不改变宽高比的前提下，计算单个安全来源的最大输出尺寸。 */
export function planSafeSingleImageDimensions(sourceWidth: number, sourceHeight: number): SafeSingleImageDimensions {
  const width = validDimension(sourceWidth)
  const height = validDimension(sourceHeight)
  const edgeScale = Math.min(ANALYSIS_IMAGE_MAX_EDGE / width, ANALYSIS_IMAGE_MAX_EDGE / height)
  const pixelScale = Math.sqrt(ANALYSIS_IMAGE_MAX_PIXELS / (width * height))
  const scale = Math.min(1, edgeScale, pixelScale)
  let targetWidth = Math.max(1, Math.floor(width * scale))
  let targetHeight = Math.max(1, Math.floor(height * scale))

  // 浮点与整数取整后再做一次硬边界收敛。
  while (!tileFits(targetWidth, targetHeight)) {
    if (targetWidth >= targetHeight) targetWidth -= 1
    else targetHeight -= 1
  }
  return { width: targetWidth, height: targetHeight, scale }
}

/**
 * 在服务端既有的边长、像素与 10 张来源限制内，生成从上到下、同一行从左到右的切片计划。
 */
export function planOrderedImageTiles(sourceWidth: number, sourceHeight: number): OrderedImageTile[] {
  const width = validDimension(sourceWidth)
  const height = validDimension(sourceHeight)
  let grid: { rows: number; columns: number } | undefined

  for (let count = 1; count <= ANALYSIS_IMAGE_MAX_SOURCES && !grid; count += 1) {
    for (let columns = 1; columns <= count; columns += 1) {
      if (count % columns !== 0) continue
      const rows = count / columns
      const tileWidth = Math.ceil(width / columns)
      const tileHeight = Math.ceil(height / rows)
      if (tileFits(tileWidth, tileHeight)) {
        grid = { rows, columns }
        break
      }
    }
  }

  if (!grid) {
    throw new Error('图片尺寸过大，安全切片后会超过 10 张；请先压缩或分段截图后再上传')
  }

  const tiles: OrderedImageTile[] = []
  for (let row = 0; row < grid.rows; row += 1) {
    const y = Math.floor((row * height) / grid.rows)
    const bottom = Math.floor(((row + 1) * height) / grid.rows)
    for (let column = 0; column < grid.columns; column += 1) {
      const x = Math.floor((column * width) / grid.columns)
      const right = Math.floor(((column + 1) * width) / grid.columns)
      tiles.push({
        index: tiles.length,
        row,
        column,
        x,
        y,
        width: right - x,
        height: bottom - y,
      })
    }
  }
  return tiles
}

function canvasToJpeg(canvas: HTMLCanvasElement, quality: number): Promise<Blob> {
  return new Promise((resolve, reject) => {
    canvas.toBlob(
      (blob) => blob ? resolve(blob) : reject(new Error('浏览器无法生成安全 JPEG 图片')),
      'image/jpeg',
      quality,
    )
  })
}

async function encodeSafeJpeg(canvas: HTMLCanvasElement): Promise<Blob> {
  for (const quality of JPEG_QUALITIES) {
    const blob = await canvasToJpeg(canvas, quality)
    if (blob.size > 0 && blob.size <= ANALYSIS_IMAGE_MAX_BYTES) return blob
  }
  throw new Error('图片内容过于复杂，安全 JPEG 压缩后仍超过 10MB；请先压缩后再上传')
}

function tileFileName(originalName: string, index: number, count: number): string {
  const stem = originalName.replace(/\.[^.]+$/, '').trim() || 'detail-page'
  return `${stem}-part-${String(index + 1).padStart(2, '0')}-of-${String(count).padStart(2, '0')}.jpg`
}

function singleSourceFileName(originalName: string): string {
  const stem = originalName.replace(/\.[^.]+$/, '').trim() || 'analysis-source'
  return `${stem}-safe.jpg`
}

function preserveSingleSource(options: PrepareAnalysisImageOptions): boolean {
  if (options.allowTiles === true && options.preserveSingleSource === true) {
    throw new Error('图片预处理参数冲突：不能同时允许切片并强制保留单来源')
  }
  if (typeof options.preserveSingleSource === 'boolean') return options.preserveSingleSource
  if (typeof options.allowTiles === 'boolean') return !options.allowTiles
  return false
}

async function loadImage(file: File): Promise<{
  source: CanvasImageSource
  width: number
  height: number
  dispose: () => void
}> {
  if (typeof createImageBitmap === 'function') {
    const bitmap = await createImageBitmap(file)
    return {
      source: bitmap,
      width: bitmap.width,
      height: bitmap.height,
      dispose: () => bitmap.close(),
    }
  }

  const url = URL.createObjectURL(file)
  const image = new Image()
  image.decoding = 'async'
  image.src = url
  try {
    await image.decode()
  } catch {
    URL.revokeObjectURL(url)
    throw new Error('浏览器无法解码该图片，请重新导出后再上传')
  }
  return {
    source: image,
    width: image.naturalWidth,
    height: image.naturalHeight,
    dispose: () => URL.revokeObjectURL(url),
  }
}

/**
 * 所有分析素材都在浏览器内重新编码为扩展名一致的 JPEG。详情/电商页面
 * 允许按顺序安全切片，其他协议则等比缩放并始终保持一个语义来源。
 * 这样既不放宽服务端真实图片校验，也能兼容下载工具产生的错误扩展名。
 */
export async function prepareAnalysisImageSources(file: File, options: PrepareAnalysisImageOptions = {}): Promise<PreparedAnalysisImage[]> {
  if (!ACCEPTED_IMAGE_TYPES.has(file.type)) throw new Error('仅支持 JPG、PNG 或 WebP 图片')
  if (file.size <= 0) throw new Error('图片文件为空，请重新选择')
  if (file.size > ANALYSIS_SOURCE_MAX_BYTES) throw new Error('原图超过 100MB，请先压缩或分段截图后再上传')

  const encodedDimensions = await readEncodedImageDimensions(file)
  const keepSingleSource = preserveSingleSource(options)
  if (keepSingleSource) planSafeSingleImageDimensions(encodedDimensions.width, encodedDimensions.height)
  else planOrderedImageTiles(encodedDimensions.width, encodedDimensions.height)

  let decoded: Awaited<ReturnType<typeof loadImage>>
  try {
    decoded = await loadImage(file)
  } catch (error) {
    if (error instanceof Error && error.message.startsWith('浏览器无法')) throw error
    throw new Error('浏览器无法解码该图片，请重新导出后再上传')
  }

  try {
    const width = validDimension(decoded.width)
    const height = validDimension(decoded.height)
    const decodedMatchesHeader = (width === encodedDimensions.width && height === encodedDimensions.height)
      || (width === encodedDimensions.height && height === encodedDimensions.width)
    if (!decodedMatchesHeader) {
      throw new Error('图片编码尺寸与解码结果不一致，请重新导出后再上传')
    }
    const safeSingleDimensions = planSafeSingleImageDimensions(width, height)
    const tiles = keepSingleSource ? [] : planOrderedImageTiles(width, height)

    const canvas = document.createElement('canvas')
    const context = canvas.getContext('2d', { alpha: false })
    if (!context) throw new Error('浏览器无法创建图片安全处理画布，请更换浏览器后重试')

    if (keepSingleSource) {
      canvas.width = safeSingleDimensions.width
      canvas.height = safeSingleDimensions.height
      context.fillStyle = '#ffffff'
      context.fillRect(0, 0, canvas.width, canvas.height)
      context.drawImage(decoded.source, 0, 0, width, height, 0, 0, canvas.width, canvas.height)
      const blob = await encodeSafeJpeg(canvas)
      return [{
        file: new File([blob], singleSourceFileName(file.name), {
          type: 'image/jpeg',
          lastModified: file.lastModified,
        }),
        width: canvas.width,
        height: canvas.height,
        index: 0,
        count: 1,
        transformed: true,
      }]
    }

    const prepared: PreparedAnalysisImage[] = []
    for (const tile of tiles) {
      canvas.width = tile.width
      canvas.height = tile.height
      context.fillStyle = '#ffffff'
      context.fillRect(0, 0, tile.width, tile.height)
      context.drawImage(
        decoded.source,
        tile.x,
        tile.y,
        tile.width,
        tile.height,
        0,
        0,
        tile.width,
        tile.height,
      )
      const blob = await encodeSafeJpeg(canvas)
      prepared.push({
        file: new File([blob], tileFileName(file.name, tile.index, tiles.length), {
          type: 'image/jpeg',
          lastModified: file.lastModified,
        }),
        width: tile.width,
        height: tile.height,
        index: tile.index,
        count: tiles.length,
        transformed: true,
      })
    }
    return prepared
  } finally {
    decoded.dispose()
  }
}
