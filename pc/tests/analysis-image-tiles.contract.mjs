import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import {
  ANALYSIS_IMAGE_MAX_EDGE,
  ANALYSIS_IMAGE_MAX_PIXELS,
  ANALYSIS_IMAGE_MAX_SOURCES,
  parseEncodedImageDimensions,
  planOrderedImageTiles,
  planSafeSingleImageDimensions,
} from '../src/lib/analysisImageTiles.ts'

function assertSafeOrderedPlan(width, height) {
  const tiles = planOrderedImageTiles(width, height)
  assert.ok(tiles.length >= 1 && tiles.length <= ANALYSIS_IMAGE_MAX_SOURCES)
  assert.deepEqual(tiles.map((tile) => tile.index), tiles.map((_, index) => index))

  let previous = null
  for (const tile of tiles) {
    assert.ok(tile.width <= ANALYSIS_IMAGE_MAX_EDGE)
    assert.ok(tile.height <= ANALYSIS_IMAGE_MAX_EDGE)
    assert.ok(tile.width * tile.height <= ANALYSIS_IMAGE_MAX_PIXELS)
    if (previous) {
      assert.ok(tile.row > previous.row || (tile.row === previous.row && tile.column > previous.column))
    }
    previous = tile
  }

  const area = tiles.reduce((sum, tile) => sum + tile.width * tile.height, 0)
  assert.equal(area, width * height, '切片必须无重叠、无缺口覆盖整张原图')
  return tiles
}

assert.equal(assertSafeOrderedPlan(1200, 6000).length, 1, '合规长图不应被多余切片')
assert.equal(assertSafeOrderedPlan(1000, 50_000).length, 7, '超长详情图应按最少安全段数纵向切分')
assert.equal(assertSafeOrderedPlan(4000, 30_000).length, 8, '切片计划必须同时遵守 1600 万像素限制')

const grid = assertSafeOrderedPlan(16_000, 10_000)
assert.equal(grid.length, 10)
assert.equal(new Set(grid.map((tile) => tile.column)).size, 2)
assert.equal(new Set(grid.map((tile) => tile.row)).size, 5)
assert.throws(() => planOrderedImageTiles(16_000, 10_001), /超过 10 张/)

const safeSingle = planSafeSingleImageDimensions(16_000, 10_001)
assert.ok(safeSingle.width <= ANALYSIS_IMAGE_MAX_EDGE, '单来源安全缩放不得超过最大宽度')
assert.ok(safeSingle.height <= ANALYSIS_IMAGE_MAX_EDGE, '单来源安全缩放不得超过最大高度')
assert.ok(safeSingle.width * safeSingle.height <= ANALYSIS_IMAGE_MAX_PIXELS, '单来源安全缩放不得超过最大像素数')
assert.ok(safeSingle.scale > 0 && safeSingle.scale < 1, '超大图片必须按同一缩放比例收敛')
assert.ok(
  Math.abs((safeSingle.width / safeSingle.height) - (16_000 / 10_001)) < 0.001,
  '单来源安全缩放必须基本保持原始宽高比',
)
assert.deepEqual(
  planSafeSingleImageDimensions(1200, 6000),
  { width: 1200, height: 6000, scale: 1 },
  '合规图片必须保持单个原始语义来源，不应被无谓缩放',
)

const webpHeader = new Uint8Array(30)
webpHeader.set([...'RIFF'].map((char) => char.charCodeAt(0)), 0)
webpHeader.set([...'WEBP'].map((char) => char.charCodeAt(0)), 8)
webpHeader.set([...'VP8X'].map((char) => char.charCodeAt(0)), 12)
webpHeader[16] = 10
const webpWidth = 1000 - 1
const webpHeight = 50_000 - 1
webpHeader.set([webpWidth & 0xff, (webpWidth >> 8) & 0xff, (webpWidth >> 16) & 0xff], 24)
webpHeader.set([webpHeight & 0xff, (webpHeight >> 8) & 0xff, (webpHeight >> 16) & 0xff], 27)
assert.deepEqual(parseEncodedImageDimensions(webpHeader), { width: 1000, height: 50_000 })

const vp8Header = new Uint8Array(30)
vp8Header.set([...'RIFF'].map((char) => char.charCodeAt(0)), 0)
vp8Header.set([...'WEBP'].map((char) => char.charCodeAt(0)), 8)
vp8Header.set([...'VP8 '].map((char) => char.charCodeAt(0)), 12)
vp8Header[16] = 10
vp8Header.set([0x9d, 0x01, 0x2a], 23)
vp8Header.set([0xe8, 0x03, 0x70, 0x17], 26)
assert.deepEqual(parseEncodedImageDimensions(vp8Header), { width: 1000, height: 6000 })

const vp8lHeader = new Uint8Array(25)
vp8lHeader.set([...'RIFF'].map((char) => char.charCodeAt(0)), 0)
vp8lHeader.set([...'WEBP'].map((char) => char.charCodeAt(0)), 8)
vp8lHeader.set([...'VP8L'].map((char) => char.charCodeAt(0)), 12)
vp8lHeader[16] = 5
vp8lHeader[20] = 0x2f
const vp8lWidth = 1000 - 1
const vp8lHeight = 5000 - 1
vp8lHeader[21] = vp8lWidth & 0xff
vp8lHeader[22] = ((vp8lWidth >> 8) & 0x3f) | ((vp8lHeight & 0x03) << 6)
vp8lHeader[23] = (vp8lHeight >> 2) & 0xff
vp8lHeader[24] = (vp8lHeight >> 10) & 0x0f
assert.deepEqual(parseEncodedImageDimensions(vp8lHeader), { width: 1000, height: 5000 })

const pngHeader = new Uint8Array(24)
pngHeader.set([0x89, 0x50, 0x4e, 0x47], 0)
pngHeader.set([...'IHDR'].map((char) => char.charCodeAt(0)), 12)
new DataView(pngHeader.buffer).setUint32(16, 1200)
new DataView(pngHeader.buffer).setUint32(20, 6000)
assert.deepEqual(parseEncodedImageDimensions(pngHeader), { width: 1200, height: 6000 })

const jpegHeader = Uint8Array.from([
  0xff, 0xd8,
  0xff, 0xc0, 0x00, 0x07, 0x08,
  0x17, 0x70,
  0x03, 0xe8,
])
assert.deepEqual(parseEncodedImageDimensions(jpegHeader), { width: 1000, height: 6000 })

const oversizedWebp = webpHeader.slice()
const oversizedWidth = 16_000 - 1
const oversizedHeight = 10_001 - 1
oversizedWebp.set([oversizedWidth & 0xff, (oversizedWidth >> 8) & 0xff, (oversizedWidth >> 16) & 0xff], 24)
oversizedWebp.set([oversizedHeight & 0xff, (oversizedHeight >> 8) & 0xff, (oversizedHeight >> 16) & 0xff], 27)
const { prepareAnalysisImageSources } = await import('../src/lib/analysisImageTiles.ts')
await assert.rejects(
  prepareAnalysisImageSources(new File([oversizedWebp], 'oversized.webp', { type: 'image/webp' })),
  /超过 10 张/,
  '超容量 WebP 必须在 Node 无解码器/DOM 环境中仅凭编码头提前拒绝',
)
await assert.rejects(
  prepareAnalysisImageSources(
    new File([oversizedWebp], 'oversized.webp', { type: 'image/webp' }),
    { allowTiles: true, preserveSingleSource: true },
  ),
  /参数冲突/,
  '同一素材不能同时声明允许切片和强制保持单来源',
)

const originalCreateImageBitmap = globalThis.createImageBitmap
const originalDocument = globalThis.document
globalThis.createImageBitmap = async () => ({
  width: 16_000,
  height: 10_001,
  close() {},
})
globalThis.document = {
  createElement() {
    return {
      width: 0,
      height: 0,
      getContext() {
        return {
          fillStyle: '',
          fillRect() {},
          drawImage() {},
        }
      },
      toBlob(callback) {
        callback(new Blob(['safe-jpeg'], { type: 'image/jpeg' }))
      },
    }
  },
}
try {
  const preservedSources = await prepareAnalysisImageSources(
    new File([oversizedWebp], 'oversized.webp', { type: 'image/webp' }),
    { preserveSingleSource: true },
  )
  assert.equal(preservedSources.length, 1, '非页面分析协议的一张用户素材必须始终对应一个语义来源')
  assert.equal(preservedSources[0].width, safeSingle.width)
  assert.equal(preservedSources[0].height, safeSingle.height)
  assert.equal(preservedSources[0].transformed, true)
  assert.equal(preservedSources[0].file.type, 'image/jpeg')

  globalThis.createImageBitmap = async () => ({
    width: 1000,
    height: 6000,
    close() {},
  })
  const normalizedMislabeledSource = await prepareAnalysisImageSources(
    // 浏览器 MIME 与扩展名都可能来自文件名；真实编码头仍是 JPEG。
    new File([jpegHeader], 'downloaded-as-png.png', { type: 'image/png' }),
    { preserveSingleSource: true },
  )
  assert.equal(normalizedMislabeledSource.length, 1)
  assert.equal(normalizedMislabeledSource[0].transformed, true, '合规尺寸素材也必须规范化编码')
  assert.equal(normalizedMislabeledSource[0].file.type, 'image/jpeg')
  assert.match(normalizedMislabeledSource[0].file.name, /-safe\.jpg$/)
} finally {
  globalThis.createImageBitmap = originalCreateImageBitmap
  globalThis.document = originalDocument
}

const [analysisSource, studioSource, authSource, accountSource, serviceSource] = await Promise.all([
  readFile(new URL('../src/views/AnalysisView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/components/studio/GenerationStudio.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/components/auth/AuthModal.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/views/AccountView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/services/ecomDesign.ts', import.meta.url), 'utf8'),
])

assert.match(
  analysisSource,
  /prepareAnalysisImageSources\(sourceFile,\s*\{\s*allowTiles:\s*true\s*\}\)/,
  '详情页与电商页面必须显式启用有序切片',
)
assert.match(
  analysisSource,
  /prepareAnalysisImageSources\(sourceFile,\s*\{\s*preserveSingleSource:\s*true\s*\}\)/,
  '其他分析协议必须显式保持每张用户素材为一个语义来源',
)
assert.match(analysisSource, /\['detail_page', 'ecommerce_page'\]\.includes\(scenario\.code\)/)
assert.match(analysisSource, /等比缩放并安全压缩为一个 JPEG/)
assert.match(analysisSource, /for \(const \[index, prepared\] of preparedSources\.entries\(\)\)/)
assert.match(analysisSource, /sources:\s*sourceType === 'image_upload' \? uploadedSources/)
assert.match(analysisSource, /系统每 3 秒自动查询一次/)
assert.doesNotMatch(studioSource, /item\.model_name/)
assert.doesNotMatch(studioSource, /preview\.model_name/)
assert.doesNotMatch(serviceSource, /model_service_name/)
assert.match(authSource, /:dismissible="false"/)
assert.match(accountSource, /class="w-full justify-center shadow-sm sm:w-auto"/)

console.log('Analysis image tile contracts passed: ordered <=10 JPEG sources, provider labels hidden, modal/card UX guarded')
