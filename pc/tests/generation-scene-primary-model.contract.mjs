import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const studio = readFileSync(resolve(root, 'src/components/studio/GenerationStudio.vue'), 'utf8')
const service = readFileSync(resolve(root, 'src/services/ecomDesign.ts'), 'utf8')

const modelCatalog = sourceBetween('const scenePrimaryModelCode', 'const skuPalette')
assert.match(modelCatalog, /selectable_model_codes/, '模型目录没有读取场景客户可选模型白名单')
assert.match(modelCatalog, /modelSource\.value\s*\.filter\(/, 'PC 没有从可用模型目录构造客户候选')
assert.match(modelCatalog, /item\.model_type === props\.kind/, '客户模型候选没有按图片/视频类型收敛')
assert.match(modelCatalog, /· 默认/, '场景主模型没有作为客户下拉的默认提示')
assert.match(modelCatalog, /const currentModel = computed/, '模型能力没有跟随客户当前选择')

const modelAlignment = sourceBetween('function alignModelSelection()', 'function sourceImageMatchesCapability')
assert.match(modelAlignment, /if \(codes\.includes\(model\.value\)\) return/, '仍会覆盖客户已选择的可用模型')
assert.match(modelAlignment, /codes\.includes\(defaultCode\) \? defaultCode : codes\[0\]/, '默认模型不可用时没有自动选择首个可用模型')

const generation = sourceBetween('async function generate()', 'async function cancelActiveTask()')
assert.match(generation, /modelItems\.value\.some\(\(item\) => item\.value === model\.value\)/, '提交前没有再次验证客户所选模型')
assert.match(generation, /model_code: model\.value/, '生成请求没有提交客户当前选择的模型')
assert.doesNotMatch(generation, /model_code: scenePrimaryModelCode\.value/, '生成请求仍被强制改回场景主模型')

const videoOptions = sourceBetween('const currentModelCreditRule', 'const maxCount')
assert.match(videoOptions, /model_credit_rules\?\.\[model\.value\]/, '视频没有读取当前模型的独立积分规则')
assert.match(videoOptions, /capability_profile\?\.output\?\.qualities/, '视频清晰度没有读取当前模型公开能力')
assert.match(videoOptions, /capability_profile\?\.output\?\.durations/, '视频时长没有读取当前模型公开能力')
assert.match(videoOptions, /effectiveVideoCreditRules = computed/, '视频售价没有和当前模型能力求交集')
assert.doesNotMatch(videoOptions, /\[['"](?:720p|1080p|4k)['"]/, 'PC 不应硬编码或臆造视频模型能力')

assert.match(service, /selectable_model_codes\?: string\[\]/, '公开场景类型缺少客户可选模型')
assert.match(service, /model_credit_rules\?: Record<\s*string/, '公开场景类型缺少逐模型积分规则')
assert.match(service, /max_count_by_model\?: Record<string, number>/, '公开场景类型缺少逐模型生成数量上限')
assert.match(service, /detail_slice_ratio_by_model\?: Record<string, string>/, '缺少逐模型详情切片能力')
assert.match(modelCatalog, /currentScene\.value\?\.detail_slice_ratio_by_model/, '详情页没有使用当前场景的切片映射')
assert.match(modelCatalog, /item\.ratio === 'slice'[\s\S]*?sliceRatios\[selectedModel\.code\]/, '切换模型后未复核切片能力')
assert.doesNotMatch(studio, /<USelect[\s\S]{0,180}v-model="model"[\s\S]{0,180}\bdisabled\b/, '客户模型下拉仍被禁用')

console.log('Generation selectable image/video model contracts passed')

function sourceBetween(startMarker, endMarker) {
  const start = studio.indexOf(startMarker)
  const end = studio.indexOf(endMarker, start)
  assert.notEqual(start, -1, `缺少源码标记：${startMarker}`)
  assert.notEqual(end, -1, `缺少源码标记：${endMarker}`)
  return studio.slice(start, end)
}
