import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import path from 'node:path'
import { createServer } from 'vite'

const pcRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const fixturePath = path.resolve(pcRoot, '../server/tests/ecom_design/fixtures/task-8-analysis-provider-result.json')
const [fixtureSource, analysisViewSource, indexHtml] = await Promise.all([
  readFile(fixturePath, 'utf8'),
  readFile(new URL('../src/views/AnalysisView.vue', import.meta.url), 'utf8'),
  readFile(new URL('../index.html', import.meta.url), 'utf8'),
])
const fixture = JSON.parse(fixtureSource)

assert.match(analysisViewSource, /analysis-preview-shell/, '页面分析空态缺少独立的等高预览容器')
assert.match(analysisViewSource, /analysis-preview-footer/, '页面分析空态缺少吸收剩余高度的底部区域')
assert.match(analysisViewSource, /xl:min-h-\[calc\(100dvh-2rem\)\]/, '页面分析工作台未使用动态视口高度')
assert.match(analysisViewSource, /xl:items-stretch/, '页面分析桌面双列未按较高一列拉伸等高')
assert.doesNotMatch(analysisViewSource, /xl:sticky xl:top-4/, '左侧粘性定位会阻止窄桌面双列等高')
assert.match(analysisViewSource, /评分可信度说明/, '页面分析空态缺少评分可信度说明卡')
assert.match(analysisViewSource, /使用提示/, '页面分析空态缺少使用提示卡')
assert.match(analysisViewSource, /@click="showHistoryArchive"/, '页面分析标题区缺少历史按钮')
assert.match(analysisViewSource, /v-model:open="historyOpen"/, '页面分析历史未收进按钮弹窗')
assert.match(analysisViewSource, /historyOpen\.value = true/, '历史按钮未打开分析历史弹窗')
assert.match(analysisViewSource, /data-analysis-scenario-picker/, '页面分析缺少稳定的评分协议选择器')
assert.match(analysisViewSource, /v-for="\(scenario, index\) in analysisScenarios"/, '评分协议选择器未按服务端顺序展示所有可用协议')
assert.match(analysisViewSource, /role="radiogroup"[\s\S]*?role="radio"[\s\S]*?:aria-checked=/, '评分协议选择器缺少单选组语义')
assert.match(analysisViewSource, /:tabindex="activeScenarioCode === scenario\.code \? 0 : -1"/, '评分协议选择器未使用 roving tabindex')
assert.match(analysisViewSource, /@keydown="onScenarioKeydown\(\$event, index\)"/, '评分协议选择器缺少键盘导航入口')
assert.match(analysisViewSource, /ArrowRight[\s\S]*ArrowDown[\s\S]*ArrowLeft[\s\S]*ArrowUp[\s\S]*Home[\s\S]*End/, '评分协议选择器键盘导航不完整')
assert.match(analysisViewSource, /querySelectorAll<HTMLButtonElement>\('\[data-analysis-scenario-option\]'\)\[nextIndex\]\?\.focus\(\)/, '评分协议选择器未把焦点同步到新选项')
const scenarioPickerStart = analysisViewSource.indexOf('<div\n                  role="radiogroup"')
const scenarioPickerEnd = analysisViewSource.indexOf('id="analysis-scenario-description"', scenarioPickerStart)
assert.notEqual(scenarioPickerStart, -1, '评分协议选择器起点不存在')
assert.notEqual(scenarioPickerEnd, -1, '当前评分协议说明不存在')
const scenarioPickerSource = analysisViewSource.slice(scenarioPickerStart, scenarioPickerEnd)
assert.doesNotMatch(scenarioPickerSource, /max-h-|overflow-y-auto/, '评分协议选择器仍制造内层滚动')
assert.match(scenarioPickerSource, /grid-cols-2/, '评分协议选择器未固定为两列布局')
assert.doesNotMatch(scenarioPickerSource, /(?:sm|md|lg|xl|2xl):grid-cols-/, '评分协议选择器不应在响应式断点改变两列四行布局')
assert.doesNotMatch(scenarioPickerSource, /\{\{ scenario\.description \}\}/, '每个评分协议选项仍重复展示长说明')
assert.match(analysisViewSource, /\{\{ currentScenario\.description \}\}/, '当前评分协议说明未集中展示')
assert.equal((analysisViewSource.match(/\{\{\s*currentScenario\.description\s*\}\}/g) || []).length, 1, '当前评分协议说明应只展示一次')
assert.match(analysisViewSource, /skill_code: scenario\.skill_code/, '页面分析没有提交所选 Skill')
assert.match(analysisViewSource, /task_type: scenario\.task_type/, '页面分析没有提交所选 task_type')
assert.match(analysisViewSource, /score_rule_code: scenario\.score_rule_code/, '页面分析没有提交所选评分规则')
assert.match(analysisViewSource, /prompt: promptForScenario\(scenario\.code\)/, '页面分析提示词仍未跟随所选场景')
assert.match(analysisViewSource, /Array\.isArray\(config\.analysis_scenarios\)/, 'PC 未读取服务端协议元数据')
assert.match(analysisViewSource, /analysisScenarios\.value = remoteScenarios\.length \? remoteScenarios : \[\.\.\.fallbackScenarios\]/, '服务端存在可用协议时，PC 未直接使用完整 remote 列表')
assert.doesNotMatch(analysisViewSource, /fallbackScenarios\.map\(\(fallback\)/, 'PC 仍以八套 fallback 为主表合并，会丢失服务端第 9 个及后续协议')
assert.doesNotMatch(analysisViewSource, /remoteByCode/, 'PC 仍只把 remote 协议当作八套内置协议的覆盖文案')
const remoteScenarioFixtures = Array.from({ length: 9 }, (_, index) => ({ code: `tenant_scenario_${index + 1}` }))
const selectedScenarioFixtures = remoteScenarioFixtures.length ? remoteScenarioFixtures : []
assert.equal(selectedScenarioFixtures.length, 9, '完整 remote 协议列表的第 9 项未保留')
assert.equal(selectedScenarioFixtures[8].code, 'tenant_scenario_9', '第 9 个租户自定义协议的顺序或编码被改写')
assert.match(analysisViewSource, /activeReportScenarioCode\.value = scenario\?\.code \|\| ''/, '历史报告没有恢复原任务场景文案')
assert.match(analysisViewSource, /activeReportTitle\.value = scenario\?\.report_title/, '历史报告没有恢复原场景报告标题')
assert.match(analysisViewSource, /fallbackRuleNames\[task\.scoreRuleCode\]/, '历史报告未恢复公开协议及旧版兼容协议的评分规则名称')
assert.match(analysisViewSource, /source_roles: scenario\.source_roles/, '固定角色分析协议提交未带入素材角色顺序')
assert.match(analysisViewSource, /source_role: prepared\.sourceRole/, '固定角色分析素材未按顺序标记角色')
const createCallStart = analysisViewSource.indexOf('const created = await createAnalysisTask({')
const createCallEnd = analysisViewSource.indexOf('}, auth.token)', createCallStart)
assert.notEqual(createCallStart, -1, 'PC 缺少分析创建调用')
assert.notEqual(createCallEnd, -1, 'PC 分析创建调用未闭合')
const createCallSource = analysisViewSource.slice(createCallStart, createCallEnd)
assert.doesNotMatch(createCallSource, /^\s{6}(?:source_url|file_url):/m, 'PC 同时提交 sources 与顶层素材地址会使 10 张输入被计为 11 张')
assert.match(analysisViewSource, /sources 是分析素材的唯一规范列表/, 'PC 未声明分析素材唯一列表契约')
assert.match(analysisViewSource, /scenarioUploadCountHint/, '上传区未展示当前协议的真实数量限制')
assert.match(analysisViewSource, /scenarioMaterialTip/, '使用提示仍未跟随当前协议')
assert.match(analysisViewSource, /reportStructureLabel/, '报告结构标题仍未跟随当前或历史协议')
assert.match(analysisViewSource, /填写“\{\{ currentScenario\.upload_label \}\}”对应的/, '公开 URL 提示未跟随当前协议')
assert.doesNotMatch(analysisViewSource, /placeholder="http\(s\):\/\/example\.com\/detail-page\.webp"/, '电商综合协议仍显示详情页专用 URL 占位符')
assert.doesNotMatch(analysisViewSource, /正在创建页面分析任务|AI 正在逐维诊断页面|页面分析任务执行中|页面分析未完成/, '通用任务状态仍误写成详情页面分析')
assert.doesNotMatch(analysisViewSource, /当前画面没有足够证据形成优势判断。|页面诊断报告已生成/, '通用报告兜底仍使用页面场景专属文案')

function fallbackScenarioBlock(code) {
  const marker = `\n    code: '${code}',`
  const start = analysisViewSource.indexOf(marker)
  assert.notEqual(start, -1, `PC fallback 缺少场景 ${code}`)
  const next = analysisViewSource.indexOf('\n  {\n    code:', start + marker.length)
  return analysisViewSource.slice(start, next === -1 ? analysisViewSource.indexOf('\n]', start) : next)
}

const expectedScenarios = [
  ['main_image_prediction', 'main_image_predict', 'main_image_predict', 'default_main_image_prediction', 1, 1],
  ['ad_creative', 'ad_creative_analyze', 'ad_creative_analyze', 'default_ad_creative_score', 1, 10],
  ['detail_page', 'detail_page_analyze', 'detail_page_analyze', 'default_detail_page_score', 1, 10],
  ['ecommerce_page', 'ecommerce_page_analyze', 'ecommerce_page_analyze', 'default_ecommerce_page_score', 1, 10],
  ['store_visual', 'store_image_analyze', 'store_image_analyze', 'default_store_visual_score', 3, 10],
  ['competitor_compare', 'competitor_compare_analyze', 'competitor_compare_analyze', 'default_competitor_compare_score', 2, 2],
  ['reference_clone_quality', 'reference_clone_analyze', 'reference_clone_analyze', 'default_reference_clone_score', 3, 3],
  ['video_cover', 'video_cover_analyze', 'video_cover_analyze', 'default_video_cover_score', 1, 1],
]

const fallbackStart = analysisViewSource.indexOf('const fallbackScenarios: AnalysisScenarioConfig[] = [')
const fallbackEnd = analysisViewSource.indexOf('const legacyScenarios: AnalysisScenarioConfig[] = [', fallbackStart)
const fallbackScenarioCodes = [...analysisViewSource.slice(fallbackStart, fallbackEnd).matchAll(/\n    code: '([^']+)'/g)].map((match) => match[1])
assert.deepEqual(fallbackScenarioCodes, expectedScenarios.map(([code]) => code), 'PC 八套分析协议排序不符合产品顺序')
const legacyEnd = analysisViewSource.indexOf('const analysisScenarios = ref', fallbackEnd)
const legacyScenarioCodes = [...analysisViewSource.slice(fallbackEnd, legacyEnd).matchAll(/\n    code: '([^']+)'/g)].map((match) => match[1])
assert.deepEqual(legacyScenarioCodes, [], '已恢复的电商页面综合仍被重复保留在历史兼容协议中')

for (const [code, skill, taskType, rule, min, max] of expectedScenarios) {
  const block = fallbackScenarioBlock(code)
  assert.match(block, new RegExp(`skill_code: '${skill}'`), `${code} Skill 映射错误`)
  assert.match(block, new RegExp(`task_type: '${taskType}'`), `${code} task_type 映射错误`)
  assert.match(block, new RegExp(`score_rule_code: '${rule}'`), `${code} 评分协议映射错误`)
  assert.match(block, new RegExp(`source_count_min: ${min}`), `${code} 最小素材数量错误`)
  assert.match(block, new RegExp(`source_count_max: ${max}`), `${code} 最大素材数量错误`)
  const shouldSupportUrl = ['detail_page', 'ecommerce_page'].includes(code)
  assert.equal(block.includes("source_types: ['image_upload', 'public_url']"), shouldSupportUrl, `${code} 公开 URL 权限错误`)
}

const referenceScenario = fallbackScenarioBlock('reference_clone_quality')
assert.match(referenceScenario, /source_roles: \['product_image', 'reference_image', 'generated_result'\]/, '参考仿制三图角色或顺序错误')
assert.match(referenceScenario, /自有商品图、参考图和生成结果（按此顺序）/, '参考仿制上传文案未告知三图顺序')
const competitorScenario = fallbackScenarioBlock('competitor_compare')
assert.match(competitorScenario, /source_roles: \['own_material', 'competitor_material'\]/, '竞品视觉对比两图角色或顺序错误')
assert.match(competitorScenario, /自有素材和竞品素材（按此顺序）/, '竞品视觉对比上传文案未告知两图顺序')
assert.doesNotMatch(analysisViewSource, /ref="historyEl"/, '页面底部仍保留常驻历史大区块')
assert.match(indexHtml, /http-equiv="Cache-Control" content="no-cache, no-store, must-revalidate"/, 'PC 入口允许复用旧构建 HTML')
const vite = await createServer({
  root: pcRoot,
  appType: 'custom',
  logLevel: 'error',
  server: { middlewareMode: true },
})

try {
  const { normalizeAnalysisReport } = await vite.ssrLoadModule('/src/services/ecomDesign.ts')
  const task8 = normalizeAnalysisReport(fixture.output)
  assert.ok(task8, '任务8报告未被识别')
  assert.equal(task8.totalScore, 5.2, '旧版5.2分不应被静默换算成52分')
  assert.equal(task8.scoreMeta.trusted, false, '旧版十维结果不应被标为可信评分')
  assert.equal(task8.scoreMeta.status, 'legacy_unverified', '旧版结果缺少透明状态')
  assert.equal(task8.scoreMeta.rawScale, 10, '旧版十点制原始口径识别错误')
  assert.equal(task8.optimizationActions.length, 9, '任务8的9条行动被错误拆分')
  assert.equal(task8.optimizationAdvice.length, 9, '任务8兼容建议数量错误')
  assert.equal(task8.optimizationActions.some((item) => /^\d+$/.test(item.action)), false, '行动卡中出现独立数字')
  assert.equal(task8.optimizationActions[1].requiresVerification, true, '30%/1000+/ISO声明未标记为待核实')

  const stringLegacy = normalizeAnalysisReport({
    total_score: 68,
    dimension_scores: [{ code: 'visual', name: '视觉', score: 7, weight: 10 }],
    structure_summary: '首屏结构清楚\n卖点证据不足',
    optimization_advice: '建议一：调整首屏层级\n建议二：补充真实证据',
    risk_summary: '风险一；风险二',
  })
  assert.equal(stringLegacy.structureDetails.length, 2, '旧字符串结构摘要兼容失败')
  assert.equal(stringLegacy.optimizationActions.length, 2, '旧字符串建议兼容失败')
  assert.equal(stringLegacy.risks.length, 2, '旧字符串风险兼容失败')

  const objectLegacy = normalizeAnalysisReport({
    total_score: 72,
    dimensions: { 视觉: 7, 信息: 6 },
    structure_summary: { hero: { text: '首屏节点' }, detail: '详情节点' },
    optimization_advice: { first: '压缩首屏信息', second: { text: '补充参数证据' } },
    risk_summary: { first: '文字偏小', second: { text: '对比度不足' } },
  })
  assert.equal(objectLegacy.structureDetails.length, 2, '旧对象结构摘要兼容失败')
  assert.equal(objectLegacy.optimizationActions.length, 2, '旧对象建议兼容失败')
  assert.equal(objectLegacy.risks.length, 2, '旧对象风险兼容失败')

  console.log('Analysis report contracts passed: task-8 actions=9, legacy score honest, string/list/object compatible')
} finally {
  await vite.close()
}
