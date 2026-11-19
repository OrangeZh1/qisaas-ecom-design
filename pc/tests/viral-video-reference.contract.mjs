import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('..', import.meta.url))
const tools = readFileSync(`${root}/src/data/tools.ts`, 'utf8')
const skills = readFileSync(`${root}/src/data/skills.ts`, 'utf8')
const materialTypes = readFileSync(`${root}/src/data/materialTypes.ts`, 'utf8')
const service = readFileSync(`${root}/src/services/ecomDesign.ts`, 'utf8')
const videoView = readFileSync(`${root}/src/views/studio/VideoStudioView.vue`, 'utf8')
const studio = readFileSync(`${root}/src/components/studio/GenerationStudio.vue`, 'utf8')

assert.match(
  tools,
  /code:\s*'viral_video_remix'[\s\S]*?to:\s*'\/studio\/video\?material_type=viral_video_remix'/,
  '内置爆款视频卡片未携带物料类型',
)
assert.match(
  service,
  /item\.code === 'viral_video_remix'[\s\S]*?\?material_type=viral_video_remix/,
  '后台配置生成的爆款视频卡片未携带物料类型',
)
assert.match(videoView, /route\.query\.material_type/, '视频工作台未读取 material_type')
assert.match(videoView, /codes\.includes\(requested\) \? requested : undefined/, '视频工作台未白名单过滤 material_type')
assert.match(videoView, /:initial-material-type="initialMaterialType"/, '路由物料类型未交给生成工作台')
assert.match(studio, /props\.materialTypeCodes\.includes\(props\.initialMaterialType\)/, '生成工作台未二次白名单校验初始物料')
assert.match(studio, /applyRequestedInitialMaterialType\(\)/, '加载租户配置后未重新应用合法路由物料')

for (const field of ['supported', 'max_count', 'max_bytes', 'mime_types', 'extensions', 'max_duration_seconds']) {
  assert.match(service, new RegExp(`${field}\\?:`), `PC 模型类型缺少参考视频能力字段 ${field}`)
}
assert.match(studio, /capability_profile\?\.inputs\?\.reference_videos/, '爆款参考视频未读取当前模型能力')
assert.match(studio, /maxSourceVideos = computed/, '参考视频数量未动态计算')
assert.match(studio, /maxSourceVideoBytes = computed/, '参考视频大小未动态计算')
assert.match(studio, /maxSourceVideoDuration = computed/, '参考视频时长未动态计算')
assert.match(studio, /acceptedSourceVideoTypes = computed/, '参考视频 MIME 未读取模型能力')
assert.match(studio, /acceptedSourceVideoExtensions = computed/, '参考视频扩展名未读取模型能力')
assert.match(studio, /readSourceVideoDuration\(file\)/, '上传前未读取真实视频时长')
assert.match(studio, /uploadSourceVideo\(file, auth\.token\)/, '参考视频未调用独立受控上传服务')
assert.match(service, /source\/uploadVideo/, '参考视频服务未连接上传端点')
assert.match(studio, /sourceVideoCapabilityKey/, '切换模型或模式时未监听参考视频能力')
assert.match(studio, /sourceVideoCapabilityKey = computed\(\(\) => JSON\.stringify\(\{\s*mode: materialType\.value,/, '切回普通商品视频时未触发参考视频清理')
assert.match(studio, /当前模式或模型不再支持已选视频/, '切换模型或模式时未清理不兼容视频')
assert.match(studio, /source_videos:\s*supportsSourceVideos\.value\s*\?\s*sourceVideos\.value\.map/, '生成任务未提交 source_videos')
assert.match(service, /source_videos\?:\s*string\[\]/, '生成请求类型缺少 source_videos')
assert.match(studio, /label="爆款参考视频"/, '爆款视频模式缺少参考视频入口')
assert.match(studio, /请先上传爆款参考视频/, '爆款视频复刻未在提交前要求参考视频')
assert.doesNotMatch(studio, /爆款参考视频（可选）/, '爆款视频复刻仍把参考视频错误标为可选')
assert.match(studio, /supportsSourceImages = computed\([\s\S]{0,180}!isViralVideoMode\.value/, '爆款视频模式仍可能同时提交参考图')
assert.match(studio, /supportsSourceVideos = computed\(\(\) => isViralVideoMode\.value/, '普通商品视频模式仍可能同时提交参考视频')
assert.doesNotMatch(`${tools}\n${skills}\n${materialTypes}`, /套用爆款脚本/, '爆款视频复刻仍错误描述为只套用脚本')

assert.doesNotMatch(studio, /Seedance|Veo|Grok|HappyHorse/i, '参考视频前台不得硬编码模型名')
assert.doesNotMatch(studio, /MAX_(?:SOURCE_)?VIDEO_(?:COUNT|BYTES|DURATION)/, '参考视频不得使用前台固定上限')
assert.doesNotMatch(studio, /参考视频[^\n]{0,48}最多\s*(?:1|3|9)\s*(?:个|条)/, '参考视频文案不得写死特定数量')
assert.match(studio, /:aria-checked="materialType === mt\.code \? 'true' : 'false'"/, '物料单选卡未输出明确 aria-checked 状态')
assert.match(studio, /:aria-checked="ratio === item\.value \? 'true' : 'false'"/, '比例单选卡未输出明确 aria-checked 状态')

console.log('Viral video reference contracts passed: routed mode, model capabilities, upload payload and radio state')
