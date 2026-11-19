import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const source = await readFile(new URL('../src/views/AccountView.vue', import.meta.url), 'utf8')

assert.match(
  source,
  /const hasActivePlan = computed\(\(\) => accountOverview\.value\?\.assignmentStatus === 'active' && Boolean\(currentPlan\.value\)\)/,
  '资源用量必须同时依据 assignmentStatus=active 与 currentPlan 判断有效套餐',
)
assert.match(
  source,
  /const showUsageSection = computed\(\(\) => accountLoading\.value \|\| hasActivePlan\.value\)/,
  '资源用量只允许在加载中或有效套餐状态显示',
)

const usageStart = source.indexOf('<!-- ② 用量 -->')
const offersStart = source.indexOf('<!-- ③ 套餐 / 积分方案 -->')
assert.ok(usageStart >= 0 && offersStart > usageStart, '未找到资源用量区域')
const usageSection = source.slice(usageStart, offersStart)
assert.match(usageSection, /<UCard v-if="showUsageSection"/, '必须在 UCard 本身隐藏资源用量，不能只清空内部文字')
assert.doesNotMatch(usageSection, /v-else-if="!currentPlan"/, '无套餐时不得保留资源用量空白占位')
assert.doesNotMatch(usageSection, /assignmentStatusText/, '非 active 套餐状态不得在资源用量卡内渲染占位')

const usageVisible = ({ loading = false, status = 'none', currentPlan = null } = {}) => (
  loading || (status === 'active' && Boolean(currentPlan))
)

assert.equal(usageVisible({ status: 'none', currentPlan: null }), false, '无套餐时应隐藏整个资源用量 section')
assert.equal(usageVisible({ status: 'disabled', currentPlan: null }), false, '套餐已停用时应隐藏整个资源用量 section')
assert.equal(usageVisible({ status: 'expired', currentPlan: null }), false, '套餐已到期时应隐藏整个资源用量 section')
assert.equal(usageVisible({ status: 'scheduled', currentPlan: null }), false, '套餐未生效时应隐藏整个资源用量 section')
assert.equal(usageVisible({ status: 'active', currentPlan: { code: 'pro' } }), true, '有效套餐应正常显示资源用量')
assert.equal(usageVisible({ loading: true, status: 'none' }), true, '首次加载时应保留资源用量骨架，避免布局突变')
assert.equal(usageVisible({ status: 'active', currentPlan: null }), false, 'active 但套餐详情缺失时不得显示空容器')

console.log('Account usage visibility contract passed: none, disabled, expired, scheduled, active and loading states')
