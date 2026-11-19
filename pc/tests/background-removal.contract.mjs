import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { aiTools, backgroundRemovalTool } from '../src/data/tools.ts'

const [serviceSource, routerSource, viewSource, routesSource] = await Promise.all([
  readFile(new URL('../src/services/ecomDesign.ts', import.meta.url), 'utf8'),
  readFile(new URL('../src/router/index.ts', import.meta.url), 'utf8'),
  readFile(new URL('../src/views/BackgroundRemovalView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../../server/app/ecom_design/routes.json', import.meta.url), 'utf8'),
])

assert.deepEqual(backgroundRemovalTool, {
  code: 'background_remove',
  label: 'AI 智能抠图',
  desc: '自动移除图片背景，输出透明 PNG 或 WebP',
  icon: 'i-lucide-scan-line',
  to: '/tools/background-remove',
})
assert.equal(aiTools.filter((tool) => tool.code === 'background_remove').length, 1, '内置工具列表必须且只能有一个抠图入口')

assert.match(routerSource, /path:\s*'\/tools\/background-remove'/, '缺少背景移除 PC 路由')
assert.doesNotMatch(routerSource, /createWebHashHistory/, '背景移除入口不得引入 Hash 路由')
const routes = JSON.parse(routesSource)
assert.ok(routes.some((route) => route.page === '/tools/background-remove'), '应用页面声明缺少背景移除工具')

assert.match(serviceSource, /interface BackgroundRemovalCreatePayload[\s\S]*?skill_code:\s*'background_remove'/)
assert.match(serviceSource, /task_type:\s*'background_remove'/)
assert.match(serviceSource, /client_request_id:\s*string/, '背景移除创建类型缺少幂等请求键')
assert.match(serviceSource, /output_format:\s*'webp'\s*\|\s*'png'/)
assert.match(serviceSource, /crop:\s*0\s*\|\s*1/)
assert.match(serviceSource, /border:\s*0\s*\|\s*1\s*\|\s*2/)
assert.match(serviceSource, /stamp_crop:\s*0\s*\|\s*1/)
assert.doesNotMatch(serviceSource.match(/interface BackgroundRemovalCreatePayload[\s\S]*?\n\}/)?.[0] || '', /\bratio\s*:/, '背景移除类型不应伪造输出比例')
assert.match(serviceSource, /generate_count:\s*1/)
assert.match(serviceSource, /GenerationCreatePayload\s*\|\s*BackgroundRemovalCreatePayload/)
assert.doesNotMatch(serviceSource, /backgroundRemovalTool/, '抠图入口不得绕过租户工具开关强制插入')
assert.match(serviceSource, /if \(!materialTypes\.length\) return \[\]/, '无租户工具配置时必须 fail-closed')
assert.match(serviceSource, /'\/tools\/background-remove'/, '租户启用抠图后必须允许生成对应入口')
assert.doesNotMatch(serviceSource, /tools\.splice\(/, '任何工具都不得绕过租户状态强制插入')

assert.match(viewSource, /new Set\(\['image\/jpeg', 'image\/png', 'image\/webp'\]\)/, '浏览器 MIME 白名单不完整')
assert.match(viewSource, /MAX_FILE_BYTES\s*=\s*10\s*\*\s*1024\s*\*\s*1024/, '上传上限必须是项目约束的 10MB')
assert.match(viewSource, /MAX_IMAGE_EDGE\s*=\s*8192/)
assert.match(viewSource, /MAX_IMAGE_PIXELS\s*=\s*16_000_000/)
assert.match(viewSource, /GIF 不支持/)
assert.doesNotMatch(viewSource, /40MB|40M\b/, '不得把供应商 40MB 上限暴露成项目上传限制')

assert.match(viewSource, /uploadAnalysisImage\(file, auth\.token\)/, '必须复用受控素材上传接口')
assert.match(viewSource, /loadGenerationTask\(taskId\.value, auth\.token\)/, '必须复用任务详情轮询')
assert.match(viewSource, /task\.results\?\.\[0\]/, '完成结果必须读取 results[0]')
assert.match(viewSource, /normalizeWebResourceUrl\(result\?\.file_url \|\| ''\)/, '结果地址必须先安全归一化')

const payload = viewSource.match(/const payload:\s*BackgroundRemovalCreatePayload\s*=\s*\{([\s\S]*?)\n\s*\}/)?.[1] || ''
assert.ok(payload, '缺少背景移除专用创建 payload')
assert.match(payload, /skill_code:\s*'background_remove'/)
assert.match(payload, /task_type:\s*'background_remove'/)
assert.match(payload, /client_request_id:\s*clientRequestId/, '创建任务未提交本次操作的幂等 UUID')
assert.match(payload, /source_image:\s*storagePath/)
assert.match(payload, /output_format:\s*outputFormat\.value/)
assert.match(payload, /crop:\s*crop\.value\s*\?\s*1\s*:\s*0/)
assert.match(payload, /border:\s*border\.value/)
assert.match(payload, /stamp_crop:\s*stampCrop\.value\s*\?\s*1\s*:\s*0/)
assert.doesNotMatch(payload, /\bratio\s*:/, '背景移除创建请求不应提交虚构的 1:1 输出比例')
assert.match(payload, /generate_count:\s*1/)

assert.match(viewSource, /workStatus === 'queued'/, '页面缺少排队状态提示')
assert.match(viewSource, /workStatus\.value === 'polling_error' && taskId\.value\) return '继续查询原任务'/, '主按钮必须继续查询原任务，避免轮询中断后重复扣费')
assert.match(viewSource, /workStatus\.value === 'polling_error' && taskId\.value\) resumePolling\(\)/, '轮询中断时主按钮不得新建计费任务')
assert.match(viewSource, /pendingClientRequestId\.value \|\| createClientRequestId\(\)/, '网络重试没有复用同一次创建请求的 UUID')
assert.match(viewSource, /if \(!isWorking\.value && taskId\.value === 0\) pendingClientRequestId\.value = ''/, '用户改参数后没有切换为新的计费操作 UUID')
assert.match(viewSource, /globalThis\.crypto[\s\S]*browserCrypto\?\.randomUUID[\s\S]*browserCrypto\?\.getRandomValues/, '幂等请求键没有兼容 HTTP 部署并使用浏览器安全随机源生成 UUID v4')
assert.match(viewSource, /if \(!selectedFile\.value\) fileInput\.value\?\.click\(\)/, '空状态主按钮必须直接唤起图片选择')
assert.match(viewSource, /if \(!auth\.isLoggedIn\) return '登录后开始抠图'/, '已选图但未登录时主操作必须明确提示登录')
assert.match(viewSource, /智能商品抠图/)
assert.match(viewSource, /紧贴主体/)
assert.match(viewSource, /服装印花/)
assert.match(viewSource, /<details data-advanced-settings/, '低频参数必须折叠到高级设置')
assert.match(viewSource, /data-background-workspace/, '上传、进度和结果必须位于统一工作区')
assert.match(viewSource, /data-workspace-comparison/, '完成后必须在同一工作区显示前后对比')
assert.match(viewSource, /处理前[\s\S]*处理后/, '结果对比必须清楚标注处理前后')
assert.match(viewSource, /downloadResult/)
assert.match(viewSource, /重新处理/)
assert.match(viewSource, /to="\/works"/, '工具页必须提供作品库总入口')
assert.match(viewSource, /:to="`\/works\/\$\{taskId\}`"/, '完成任务必须可进入作品详情')
assert.match(viewSource, /aria-live="polite"/)
assert.match(viewSource, /role="progressbar"/)
assert.match(viewSource, /md:grid-cols-2/, '结果对比需响应式双栏')

for (const secretMarker of ['X-API-Key', 'X-API-KEY', 'APIKEY', 'model_key', 'koukoutu.com']) {
  assert.ok(!viewSource.includes(secretMarker), `浏览器页面不得暴露供应商配置：${secretMarker}`)
}

console.log('Background removal contracts passed: tenant-controlled entry, query route, safe upload, exact payload, queue and result UX')
