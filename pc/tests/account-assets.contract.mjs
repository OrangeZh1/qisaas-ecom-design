import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const account = await readFile(new URL('../src/views/AccountView.vue', import.meta.url), 'utf8')
const details = await readFile(new URL('../src/views/AccountAssetDetailView.vue', import.meta.url), 'utf8')
const router = await readFile(new URL('../src/router/index.ts', import.meta.url), 'utf8')
const service = await readFile(new URL('../src/services/ecomDesign.ts', import.meta.url), 'utf8')

assert.match(account, /<UBadge v-if="currentPlan"/, '无有效套餐时必须隐藏昵称旁套餐状态')
assert.match(account, /<span v-if="currentPlan" class="inline-flex items-center gap-1\.5">/, '无有效套餐时必须隐藏重复的套餐日期状态')
assert.doesNotMatch(account, /currentPlan\?\.name \|\| accountOverview\?\.assignmentStatusText/, '昵称旁不得回退展示重复的无套餐状态')
assert.match(account, /profile\.account = user\.account \|\| ''/, '账户页没有从真实登录资料同步注册账号')
assert.match(account, /aria-label="当前登录账号"[\s\S]*?登录账号[\s\S]*?profile\.account \|\| '暂未生成'/, '账户资料卡没有展示注册登录账号')
assert.match(account, /<UFormField label="登录账号"[\s\S]*?<UInput :model-value="profile\.account \|\| '暂未生成'"[\s\S]*?readonly/, '编辑资料弹窗没有提供只读登录账号')
assert.match(account, /:to="\{ name: 'account-balance' \}"[\s\S]*?查看账户余额明细/, '账户余额卡片必须可进入明细页')
assert.match(account, /:to="\{ name: 'account-credits' \}"[\s\S]*?查看积分余额明细/, '积分余额卡片必须可进入明细页')

assert.match(router, /path: '\/account\/balance'[\s\S]*?props: \{ assetType: 'balance' \}/, '缺少余额明细路由')
assert.match(router, /path: '\/account\/credits'[\s\S]*?props: \{ assetType: 'credit' \}/, '缺少积分明细路由')
assert.match(details, /loadAccountAssetDetails\(props\.assetType, targetPage, pageSize, auth\.token\)/, '资产明细页必须读取登录用户真实流水')
assert.match(details, /资产流水仅对当前账户本人可见/, '未登录时必须保护资产流水')
assert.match(service, /app\.ecom_design\.account\/assetDetails/, 'PC 服务缺少资产明细接口')

console.log('Account asset details contract passed: empty package state, clickable cards, routes and authenticated logs')
