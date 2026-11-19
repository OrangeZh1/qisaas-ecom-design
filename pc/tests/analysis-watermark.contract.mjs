import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'
import { createServer } from 'vite'

const pcRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const [analysisViewSource, reportImageSource, appLogicSource] = await Promise.all([
  readFile(new URL('../src/views/AnalysisView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../src/lib/reportImage.ts', import.meta.url), 'utf8'),
  readFile(new URL('../../server/app/api/logic/app/ecom_design/AppDataLogic.php', import.meta.url), 'utf8'),
])

const vite = await createServer({
  root: pcRoot,
  appType: 'custom',
  logLevel: 'error',
  server: { middlewareMode: true },
})

try {
  const {
    DEFAULT_REPORT_WATERMARK,
    activeWatermarkLayers,
    normalizeReportWatermark,
    watermarkPlacement,
  } = await vite.ssrLoadModule('/src/lib/reportWatermark.ts')

  assert.equal(DEFAULT_REPORT_WATERMARK.enabled, false, '报告水印默认没有关闭')
  assert.deepEqual(activeWatermarkLayers(DEFAULT_REPORT_WATERMARK), [], '默认关闭时仍绘制水印层')

  const base = {
    enabled: 1,
    text_content: '租户水印',
    text_opacity: 35,
    text_position: 'top-left',
    image_url: 'https://assets.example.com/watermark.png',
    image_opacity: 65,
    image_position: 'bottom-right',
  }
  assert.deepEqual(activeWatermarkLayers(normalizeReportWatermark({ ...base, mode: 'text' }, 'https://shop.example.com')), ['text'], '仅文字模式层级错误')
  assert.deepEqual(activeWatermarkLayers(normalizeReportWatermark({ ...base, mode: 'image' }, 'https://shop.example.com')), ['image'], '仅图片模式层级错误')
  assert.deepEqual(activeWatermarkLayers(normalizeReportWatermark({ ...base, mode: 'both' }, 'https://shop.example.com')), ['image', 'text'], '组合模式没有同时叠加两层')

  const boundaries = normalizeReportWatermark({ ...base, mode: 'both', text_opacity: -10, image_opacity: 180 }, 'https://shop.example.com')
  assert.equal(boundaries.textOpacity, 0, '文字透明度下边界没有收敛')
  assert.equal(boundaries.imageOpacity, 100, '图片透明度上边界没有收敛')
  assert.deepEqual(activeWatermarkLayers(boundaries), ['image'], '完全透明的文字层仍被绘制')
  assert.equal(normalizeReportWatermark({ ...base, mode: 'image', image_url: 'javascript:alert(1)' }, 'https://shop.example.com').imageUrl, '', '非法图片 URL 没有失败关闭')

  const positions = [
    'top-left', 'top-center', 'top-right',
    'middle-left', 'middle-center', 'middle-right',
    'bottom-left', 'bottom-center', 'bottom-right',
  ]
  for (const position of positions) {
    const point = watermarkPlacement(1440, 1800, 240, 120, position, 56)
    assert.ok(point.x >= 0 && point.x <= 1200, `${position} 横向位置越界`)
    assert.ok(point.y >= 0 && point.y <= 1680, `${position} 纵向位置越界`)
  }

  assert.match(analysisViewSource, /role="status" aria-live="polite" :aria-busy="true"/, '执行态缺少可访问的实时状态语义')
  assert.match(analysisViewSource, /v-else-if="analyzing"[^>]*xl:self-start/, '执行态卡片仍会被左栏高度拉伸并产生大块空白')
  assert.match(analysisViewSource, /v-else-if="errorMessage"[^>]*xl:self-start/, '失败态卡片仍会被左栏高度拉伸并产生大块空白')
  assert.match(analysisViewSource, /analysis-scanner-line/, '执行态缺少明确的扫描动效')
  assert.match(analysisViewSource, /alt="当前分析素材预览" referrerpolicy="no-referrer"/, '公开图片预览会向第三方泄露当前页面来源')
  assert.match(analysisViewSource, /analysis-progress[\s\S]*data-indeterminate/, '执行态缺少真实进度与不确定进度反馈')
  assert.match(analysisViewSource, /taskProgress\.value = task\.progress/, '页面没有使用后端真实任务进度')
  assert.match(analysisViewSource, /@media \(prefers-reduced-motion: reduce\)/, '分析动效没有兼容 reduced-motion')
  assert.match(analysisViewSource, /分析完成，评分报告已生成/, '完成态缺少明确反馈')
  assert.match(analysisViewSource, /if \(analyzing\.value\) return/, '重复提交没有同步保护')
  assert.match(analysisViewSource, /exportReportImage\([\s\S]*analysisWatermark\.value\)/, '保存报告图片没有传入后台水印配置')

  const renderIndex = reportImageSource.indexOf('renderReport(context, payload, true)')
  const watermarkIndex = reportImageSource.indexOf('drawReportWatermark(context, watermarkConfig, watermarkImage)', renderIndex)
  assert.ok(renderIndex >= 0 && watermarkIndex > renderIndex, '水印没有只落在报告派生图绘制之后')
  assert.match(reportImageSource, /const canvas = document\.createElement\('canvas'\)/, '每次保存没有从全新画布生成，可能重复叠加')
  assert.match(reportImageSource, /probeContext\.getImageData/, '跨域或非法水印素材没有在污染最终画布前校验')
  assert.match(reportImageSource, /window\.setTimeout\([\s\S]*水印图片加载超时[\s\S]*8000/, '水印图片请求缺少超时降级，可能让导出永久卡住')
  assert.match(reportImageSource, /skippedLayers\.push\('image'\)/, '失效图片素材没有安全降级路径')

  const createStart = appLogicSource.indexOf('public static function createAnalysis')
  const createEnd = appLogicSource.indexOf('public static function taskLists', createStart)
  const createSource = appLogicSource.slice(createStart, createEnd)
  assert.doesNotMatch(createSource, /watermark/i, 'AI 分析原图链路被水印逻辑污染')

  console.log('Analysis watermark UI contracts passed: honest progress, motion fallback, 3 modes, 9 positions, idempotent derived export')
} finally {
  await vite.close()
}
