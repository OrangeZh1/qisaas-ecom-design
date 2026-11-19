import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const [view, history, detail, router, service, nav, routesText, promptAssistant] =
  await Promise.all([
    readFile(new URL('../src/views/AiFashionView.vue', import.meta.url), 'utf8'),
    readFile(new URL('../src/views/GenerationHistoryView.vue', import.meta.url), 'utf8'),
    readFile(new URL('../src/views/GenerationDetailView.vue', import.meta.url), 'utf8'),
    readFile(new URL('../src/router/index.ts', import.meta.url), 'utf8'),
    readFile(new URL('../src/services/ecomDesign.ts', import.meta.url), 'utf8'),
    readFile(new URL('../src/data/nav.ts', import.meta.url), 'utf8'),
    readFile(new URL('../../server/app/ecom_design/routes.json', import.meta.url), 'utf8'),
    readFile(new URL('../src/components/studio/PromptAssistant.vue', import.meta.url), 'utf8'),
  ])

for (const code of ['fashion_try_on', 'model_background', 'pose_variation']) {
  assert.match(view, new RegExp(code), `工作台缺少模式 ${code}`)
  assert.match(service, new RegExp(code), `工具入口未映射模式 ${code}`)
}
for (const ratio of ['1:1', '3:4', '4:3', '9:16'])
  assert.ok(view.includes(`'${ratio}'`), `工作台缺少比例 ${ratio}`)
for (const category of ['top', 'bottom', 'dress', 'outerwear', 'shoes'])
  assert.ok(view.includes(`'${category}'`), `工作台缺少服装分类 ${category}`)

assert.match(
  view,
  /fashionMode\.value === 'single'[\s\S]*selectedGarments\.value\.length === 1/,
  '单件上身没有限制一件服装',
)
assert.match(
  view,
  /selectedGarments\.value\.length >= 2 && selectedGarments\.value\.length <= 4/,
  '多件穿搭没有限制 2–4 件',
)
assert.match(
  view,
  /categories\.includes\('dress'\)[\s\S]*categories\.includes\('top'\)[\s\S]*categories\.includes\('bottom'\)/,
  '前端没有提示连衣裙冲突',
)
assert.match(
  view,
  /\[\s*'preset',\s*'prompt',\s*'reference'\s*\]/,
  '换背景没有提供预设、文字、参考图三种来源',
)
assert.match(
  view,
  /<USlider[\s\S]*?v-model="generateCount"[\s\S]*?:min="1"[\s\S]*?:max="10"[\s\S]*?:step="1"/,
  '生成数量没有复用 PC 工作台的 1–10 滑杆',
)
assert.match(
  view,
  /generateCount\.value = mode === 'pose_variation' \? 4 : 1/,
  '三个模式默认生成数量不符合产品约定',
)
assert.match(
  view,
  /scene\?\.model_credit_rules\?\.builtin_image\?\.base_credits/,
  '预计积分没有跟随后台场景价格',
)
assert.match(
  view,
  /function createClientRequestId[\s\S]*globalThis\.crypto[\s\S]*browserCrypto\?\.randomUUID[\s\S]*browserCrypto\?\.getRandomValues/,
  '生成任务幂等键没有兼容 HTTP 部署的安全 UUID v4 fallback',
)
assert.match(view, /pendingClientRequestId[\s\S]*pendingClientRequestSignature/, '生成任务缺少同载荷失败重试的幂等键缓存')
assert.match(view, /clientRequestIdFor\(payload\)[\s\S]*payload\.client_request_id = clientRequestId/, '创建请求没有复用载荷指纹对应的幂等键')
assert.match(view, /pendingClientRequestId === clientRequestId[\s\S]*pendingClientRequestId = ''/, '服务端明确受理后没有释放本次幂等键')
assert.doesNotMatch(view, /client_request_id:\s*crypto\.randomUUID\(\)/, 'HTTP 不兼容的裸 randomUUID 调用仍在创建载荷中')
assert.match(view, /uploadAnalysisImage\(file, token\)/, '上传槽没有复用受控素材上传接口')
assert.match(view, /openWorks\(`garment:\$\{item\.code\}`\)/, '服装上传槽不能从作品库选择')
assert.match(view, /openWorks\('background'\)/, '背景参考图上传槽不能从作品库选择')
assert.match(
  view,
  /reuseGenerationResult\(work\.id, token\)/,
  '作品选择没有转为服务端受控素材',
)
assert.match(
  view,
  /enabledModes\.value = modes[\s\S]*available\.has\(code\)/,
  '直接访问工作台没有按工具开关 fail-closed',
)
assert.match(
  view,
  /fashion-studio-shell[\s\S]*fashion-panel[\s\S]*fashion-canvas/,
  'AI 换装没有复用统一工作台骨架',
)
assert.match(
  view,
  /visibleGarmentOptions[\s\S]*singleGarmentCategory/,
  '单件上身仍可能铺开全部服装槽',
)
assert.doesNotMatch(view, /bg-\[#11120f\]/, 'AI 换装仍在使用割裂的黑色空画布')
assert.doesNotMatch(view, /#eaffad|#d8ff78|#c6ea5d/i, 'AI 换装仍在使用独立的荧光绿色系')
assert.match(
  view,
  /点击上传模特图片[\s\S]*uploadAsset\('model', \$event\)/,
  '模特图片占位区不能直接点击上传',
)
assert.match(
  view,
  /点击上传\s*\{\{\s*item\.label\s*\}\}[\s\S]*uploadAsset\(`garment:\$\{item\.code\}`/,
  '服装卡片不能直接点击上传',
)
assert.match(
  view,
  /guardUploadClick[\s\S]*auth\.openLogin\(\)/,
  '未登录点击上传区没有明确打开登录窗口',
)
assert.match(
  view,
  /<UFormField[\s\S]*?label="穿搭方式"[\s\S]*?<USelect[\s\S]*?v-model="singleGarmentCategory"/,
  '选择服装没有复用 PC 表单组件',
)
assert.match(
  view,
  /<UFormField[\s\S]*?label="图片比例"[\s\S]*?ratioPreviewStyle/,
  '输出设置没有复用 PC 工作台比例控件',
)
assert.match(
  view,
  /grid-cols-2[\s\S]*sm:grid-cols-4[\s\S]*本次额度[\s\S]*积分预估/,
  '生成摘要没有复用 PC 工作台四格横排结构',
)
assert.match(
  view,
  /sessionTasks[\s\S]*scheduleTaskPoll\(createdTaskId, 300\)/,
  'AI 换装没有独立追踪多个后台任务',
)
assert.match(
  view,
  /canSubmit[\s\S]*submitting\.value[\s\S]*activeTasks\.length[\s\S]*?`继续生成/,
  '后台任务运行时表单仍可能被整页锁定',
)
assert.match(
  view,
  /focusedTaskIdByMode[\s\S]*focusTrackedTask[\s\S]*@click="focusTrackedTask\(task\.id\)"/,
  '进行中任务标签不能切换当前画布任务',
)
assert.match(view, /currentModeTasks[\s\S]*task\.mode === activeMode\.value/, '画布任务没有按换装、背景和动作模式隔离')
assert.match(view, /sessionTasks\.value = sessionTasks\.value\.map[\s\S]*results: task\.results \|\| \[\]/, '任务完成结果没有按 task.id 回写并保留')
assert.doesNotMatch(view, /const results = ref<GenerationTaskResult\[\]>/, '三个模式仍共用单一结果数组')
assert.match(
  view,
  /generation-focus-card[\s\S]*Live generation[\s\S]*focusedTask\.taskNo[\s\S]*focusedTask\.ratio/,
  '生成中状态没有统一为居中的任务大卡片',
)
assert.doesNotMatch(view, /v-if="taskStatus"/, '画布顶部仍保留重复的单任务进度区')
assert.doesNotMatch(
  view,
  /task\.progress|\{\{\s*task\.progress\s*\}\}/,
  '生成任务仍展示无必要的进度数字',
)
assert.doesNotMatch(
  view,
  /cancelGenerationTask|cancelTask\(task\.id\)|取消任务/,
  'AI 时尚仍提供会误导用户费用预期的取消任务入口',
)
assert.match(view, /v-if="focusedTask && isWorkingTask\(focusedTask\)"[\s\S]*<USkeleton/, '生成中占位没有沿用工作台骨架设计')
assert.match(
  view,
  /v-model="fashionPrompt"[\s\S]*<PromptAssistant[\s\S]*?v-model="fashionPrompt"[\s\S]*?:show-clone="false"/,
  'AI 换装没有接入统一提示词润色组件',
)
assert.match(
  view,
  /v-model="backgroundPrompt"[\s\S]*<PromptAssistant[\s\S]*?v-model="backgroundPrompt"[\s\S]*?:show-clone="false"/,
  '模特换背景没有接入统一提示词润色组件',
)
assert.match(
  view,
  /v-model="posePrompt"[\s\S]*<PromptAssistant[\s\S]*?v-model="posePrompt"[\s\S]*?:show-clone="false"/,
  '动作裂变没有接入统一提示词润色组件',
)
assert.match(
  view,
  /payload\.fashion_prompt = fashionPrompt\.value\.trim\(\)/,
  '换装补充要求没有进入受控生成载荷',
)
assert.match(
  promptAssistant,
  /icon="i-lucide-wand-sparkles"[\s\S]{0,240}@click="handlePolish"/,
  '统一提示词助手没有始终保留润色入口',
)
assert.match(
  promptAssistant,
  /v-if="props\.showClone"[\s\S]{0,240}@click="openClone"/,
  '爆款复刻没有按场景开关隔离',
)
assert.match(
  view,
  /storagePath: asset\.storagePath[\s\S]*previewUrl: asset\.previewUrl \|\| asset\.storagePath/,
  '作品复用结果没有区分受控存储路径与预览 URL',
)
assert.match(
  view,
  /worksOpen\.value = true[\s\S]*worksLoading\.value = true/,
  '作品库弹窗仍在进入加载态前打开，会闪现空状态',
)
assert.match(
  view,
  /v-if="worksLoading"/,
  '作品库首次请求完成前没有稳定显示骨架屏',
)
assert.match(view, /worksError[\s\S]*重新加载/, '作品库加载失败后没有可见重试入口')
assert.match(view, /const slot = targetSlot\.value[\s\S]*assignAsset\(slot,/, '作品复用没有固定请求开始时的目标槽')
assert.match(view, /activeUploads\.size > 0/, '素材替换上传期间仍允许提交旧素材')
assert.match(view, /watch\([\s\S]*\(\) => auth\.token[\s\S]*resetAuthenticatedState\(\)/, '账号切换没有清理素材、任务与作品缓存')
assert.match(view, /onUnmounted\([\s\S]*authSessionVersion \+= 1[\s\S]*clearTaskTimers\(\)/, '页面卸载没有使在途轮询失效')
assert.match(view, /\(\) => route\.query\.result_id[\s\S]*reuseRouteResult\(\)/, '登录后或同页复用深链不能继续处理')
assert.match(service, /function normalizeGenerationTaskDetail[\s\S]*\.map\(normalizeGenerationTaskResult\)/, '任务详情结果没有执行安全 URL 归一化')

assert.match(service, /garments\?:\s*Array<\{ category:/, '生成载荷缺少结构化 garments')
assert.match(
  service,
  /background\?:\s*\{[\s\S]*reference_image\?: string/,
  '生成载荷缺少结构化 background',
)
assert.match(service, /pose\?:\s*\{ preset_codes: string\[\]/, '生成载荷缺少结构化 pose')
assert.match(service, /task_types/, '作品列表接口缺少任务类型筛选')
assert.match(service, /result_type/, '作品列表接口缺少结果类型筛选')
assert.match(service, /source\/reuseResult/, 'PC 服务缺少作品转受控素材接口')
assert.match(service, /task\/delete/, 'PC 服务缺少作品删除接口')

assert.match(router, /path:\s*'\/tools\/ai-fashion'/, '缺少统一 AI 换装工作台路由')
assert.match(router, /path:\s*'\/works'/, '缺少作品库路由')
assert.match(router, /path:\s*'\/works\/:id\(\\\\d\+\)'/, '缺少作品详情路由')
assert.match(router, /path:\s*'\/history'[\s\S]*redirect:\s*'\/works'/, '旧历史地址没有兼容跳转')
assert.match(nav, /label:\s*'作品库',[\s\S]*to:\s*'\/works'/, '主导航没有切换到作品库')
assert.match(detail, /router\.push\('\/works'\)/, '作品详情返回路径仍指向旧历史页')

for (const label of ['任务状态', '作品媒介'])
  assert.ok(history.includes(label), `作品库缺少筛选：${label}`)
assert.doesNotMatch(history, /创作类型/, '作品库仍展示不完整的创作类型筛选')
assert.match(history, /works-filter-toolbar/, '作品库筛选没有收拢为统一工具栏')
assert.match(history, /resetFilters/, '作品库筛选缺少一键重置')
assert.match(
  history,
  /openImagePreview\(task, result\)[\s\S]*v-model:open="imagePreviewOpen"/,
  '作品图片点击后没有打开站内大图预览',
)
for (const action of ['预览作品', '下载', '复用', '删除'])
  assert.ok(history.includes(action), `作品库缺少操作：${action}`)
assert.match(history, /deleteGenerationTask\(task\.id, auth\.token\)/, '删除没有调用本人任务接口')
assert.match(history, /tasks\.value = tasks\.value\.filter\(\(item\) => item\.id !== task\.id\)/, '删除成功后没有立即移除本地任务')
assert.match(history, /path:\s*'\/tools\/ai-fashion'[\s\S]*result_id/, '复用没有进入统一工作台')
assert.match(history, /isTerminal\(task\)/, '进行中任务仍可能显示删除入口')

const routes = JSON.parse(routesText)
assert.ok(
  routes.some((item) => item.page === '/tools/ai-fashion'),
  '应用页面清单缺少 AI 换装工作台',
)
assert.ok(
  routes.some((item) => item.page === '/works'),
  '应用页面清单缺少作品库',
)

console.log(
  'AI fashion and works contracts passed: modes, counts, switches, structured payload and owned reuse',
)
