import { createServer } from 'node:http'

const port = Number(process.env.ANALYSIS_BROWSER_MOCK_PORT || 8000)
let pollCount = 0
let taskOutcome = 'success'
let watermarkConfig = {
  enabled: 0,
  mode: 'text',
  text_content: 'AI电商设计',
  text_opacity: 18,
  text_position: 'bottom-right',
  image_url: '',
  image_opacity: 18,
  image_position: 'bottom-left',
}

const dimensions = [
  ['information', '信息架构', 15, 18],
  ['first_screen', '首屏承接', 16, 18],
  ['evidence', '卖点与证据', 14, 18],
  ['hierarchy', '视觉层级', 13, 16],
  ['conversion', '信任与转化', 12, 15],
  ['brand', '品牌与适配', 12, 15],
]

const report = {
  total_score: 82,
  dimension_scores: dimensions.map(([code, name, score, weight]) => ({
    code,
    name,
    score,
    weight,
    judgment: `${name}已有清晰基础，仍可继续补强证据。`,
    visible_evidence: [`画面中可定位到${name}相关内容。`],
  })),
  score_meta: {
    schema_version: 2,
    trusted: true,
    status: 'trusted_weighted',
    configured_total: 100,
    calculated_total: 82,
    dimension_count: 6,
    rule_code: 'default_detail_page_score',
    rule_name: '详情页转化力评分',
    rule_resolved_at: '2026-08-04 10:00:00',
  },
  structure_summary: [
    { title: '首屏', evidence: '商品主体、标题与卖点可见。', assessment: '首屏信息层级清楚。' },
    { title: '详情模块', evidence: '参数与场景内容连续出现。', assessment: '模块顺序基本完整。' },
  ],
  optimization_advice: [
    { priority: 'P1', title: '强化核心证据', issue: '关键卖点证据仍偏概括', action: '补充可核验参数与局部细节图', evidence: '当前画面以描述性文案为主', verification: '复核参数与实物一致', requires_verification: true },
    { priority: 'P2', title: '压缩首屏信息', issue: '首屏辅助信息略多', action: '保留一个主卖点并下移次要说明', evidence: '多个文本块竞争视觉焦点', verification: '缩略图下仍能识别主卖点' },
  ],
  risk_summary: [
    { level: 'medium', issue: '部分文字在移动端可能偏小', evidence: '辅助说明字号明显小于主体标题' },
  ],
}

function sendJson(response, data) {
  response.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' })
  response.end(JSON.stringify({ code: 1, msg: 'ok', data }))
}

function taskState() {
  pollCount += 1
  if (pollCount <= 3) return { status: 'queued', phase: 'queued', progress: 0, summary: '任务已进入分析队列，等待执行器接管。' }
  if (taskOutcome === 'failed') {
    return { status: 'failed', phase: 'failed', progress: 46, summary: '供应商返回了不可恢复的分析错误。', fail_reason: '模拟分析失败：请检查素材或接口配置后重试。' }
  }
  if (pollCount <= 6) return { status: 'processing', phase: 'processing', progress: 46, summary: '正在按评分协议逐维分析可见证据。' }
  if (pollCount <= 7) return { status: 'persisting', phase: 'persisting', progress: 95, summary: '模型结果已返回，正在校验并保存报告。' }
  return { status: 'succeeded', phase: 'succeeded', progress: 100, summary: '评分报告已生成。', result: report }
}

const server = createServer((request, response) => {
  const url = new URL(request.url || '/', `http://${request.headers.host || '127.0.0.1'}`)
  if (url.pathname === '/mock-analysis-source.svg') {
    response.writeHead(200, { 'Content-Type': 'image/svg+xml', 'Access-Control-Allow-Origin': '*', 'Cache-Control': 'no-store' })
    response.end(`<svg xmlns="http://www.w3.org/2000/svg" width="900" height="1200" viewBox="0 0 900 1200"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop stop-color="#ffedd5"/><stop offset="1" stop-color="#fed7aa"/></linearGradient></defs><rect width="900" height="1200" fill="url(#g)"/><rect x="90" y="95" width="720" height="310" rx="36" fill="#fff"/><circle cx="450" cy="250" r="105" fill="#fb923c"/><rect x="135" y="470" width="630" height="44" rx="22" fill="#7c2d12" opacity=".82"/><rect x="190" y="545" width="520" height="24" rx="12" fill="#9a3412" opacity=".42"/><rect x="100" y="650" width="330" height="380" rx="30" fill="#fff"/><rect x="470" y="650" width="330" height="380" rx="30" fill="#fff"/><text x="450" y="1120" text-anchor="middle" font-family="Arial" font-size="34" fill="#7c2d12">Visual QA Source</text></svg>`)
    return
  }
  if (url.pathname === '/mock-watermark.svg') {
    response.writeHead(200, { 'Content-Type': 'image/svg+xml', 'Access-Control-Allow-Origin': '*', 'Cache-Control': 'no-store' })
    response.end('<svg xmlns="http://www.w3.org/2000/svg" width="240" height="96" viewBox="0 0 240 96"><rect width="240" height="96" rx="20" fill="#f97316"/><path d="M34 63V33h10l12 18 12-18h10v30H66V49L56 64 46 49v14z" fill="#fff"/><text x="92" y="59" font-family="Arial" font-size="28" font-weight="700" fill="#fff">ECOM</text></svg>')
    return
  }
  if (url.pathname === '/mock-watermark-config') {
    const mode = String(url.searchParams.get('mode') || 'off')
    watermarkConfig = {
      enabled: mode === 'off' ? 0 : 1,
      mode: ['text', 'image', 'both'].includes(mode) ? mode : 'text',
      text_content: String(url.searchParams.get('text') || 'QA WATERMARK'),
      text_opacity: Number(url.searchParams.get('text_opacity') || 52),
      text_position: String(url.searchParams.get('text_position') || 'top-right'),
      image_url: mode === 'broken'
        ? 'http://127.0.0.1:8000/missing-watermark.png'
        : mode === 'hang'
          ? 'http://127.0.0.1:8000/mock-watermark-hang'
          : 'http://127.0.0.1:8000/mock-watermark.svg',
      image_opacity: Number(url.searchParams.get('image_opacity') || 48),
      image_position: String(url.searchParams.get('image_position') || 'bottom-left'),
    }
    if (['broken', 'hang'].includes(mode)) watermarkConfig.mode = 'image'
    sendJson(response, watermarkConfig)
    return
  }
  if (url.pathname === '/mock-watermark-hang') {
    // Intentionally leave the response pending so browser QA can verify the
    // eight-second client timeout instead of waiting indefinitely.
    return
  }
  if (url.pathname === '/mock-task-outcome') {
    taskOutcome = url.searchParams.get('value') === 'failed' ? 'failed' : 'success'
    sendJson(response, { outcome: taskOutcome })
    return
  }
  if (url.pathname.endsWith('.auth/login')) {
    sendJson(response, { nickname: '视觉测试员', account: 'qa', mobile: '', email: 'qa@example.com', sn: 'QA001', avatar: '', token: 'visual-test-token' })
    return
  }
  if (url.pathname.endsWith('.auth/profile')) {
    sendJson(response, { nickname: '视觉测试员', account: 'qa', mobile: '', email: 'qa@example.com', sn: 'QA001', avatar: '', token: 'visual-test-token' })
    return
  }
  if (url.pathname.endsWith('.config/init')) {
    sendJson(response, {
      auth_config: { login_ways: [1], register_open: false, register_mode: 'direct', login_agreement: false, login_captcha: false },
      analysis_scenarios: [{
        code: 'detail_page', name: '详情页转化力', description: '分析详情长图的结构、证据与转化表达。',
        skill_code: 'detail_page_analyze', task_type: 'detail_page_analyze', score_rule_code: 'default_detail_page_score',
        source_types: ['image_upload', 'public_url'], source_count_min: 1, source_count_max: 10, recommended_source_count: 1,
        upload_label: '详情长图或完整截图', report_title: '详情页转化诊断', rule_name: '详情页转化力评分', rule_total_score: 100,
      }],
      score_rules: [{
        code: 'default_detail_page_score', name: '详情页转化力评分', platform_code: '', industry_code: '', total_score: 100, url_policy: '',
        dimensions: dimensions.map(([code, name, _score, weight], index) => ({ code, name, weight, criteria: `检查${name}的可见证据`, sort: 100 - index })),
      }],
      analysis_watermark: watermarkConfig,
      platforms: [], languages: [], industries: [], pc_categories: [], material_types: [], specs: [], detail_segments: [], selling_points: [], skills: [], skill_types: [], models: [], scene_assignments: [],
    })
    return
  }
  if (url.pathname.endsWith('.analysis/create')) {
    pollCount = 0
    sendJson(response, { task_id: 1500, task_no: 'EDA-VISUAL-QA', status: 'queued', phase: 'skill_resolved', message: '任务已创建，正在等待执行器。' })
    return
  }
  if (url.pathname.endsWith('.task/detail')) {
    sendJson(response, {
      id: 1500,
      task_no: 'EDA-VISUAL-QA',
      skill_code: 'detail_page_analyze',
      task_type: 'detail_page_analyze',
      source_type: 'public_url',
      score_rule_code: 'default_detail_page_score',
      can_cancel: true,
      ...taskState(),
    })
    return
  }
  if (url.pathname.endsWith('.task/lists')) {
    sendJson(response, { lists: [], count: 0, page_no: 1, page_size: 12, more: false, stats: { total: 0, succeeded: 0, processing: 0, failed: 0, cancelled: 0 } })
    return
  }
  if (url.pathname.endsWith('.notification/lists')) {
    sendJson(response, { lists: [], count: 0, unread_count: 0, more: false })
    return
  }
  if (url.pathname.startsWith('/api/')) {
    sendJson(response, {})
    return
  }
  response.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' })
  response.end('Not found')
})

server.listen(port, '127.0.0.1', () => {
  console.log(`Analysis browser mock listening on http://127.0.0.1:${port}`)
})

for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => server.close(() => process.exit(0)))
}
