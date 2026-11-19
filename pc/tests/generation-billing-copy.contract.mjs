import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('..', import.meta.url))
const studio = readFileSync(`${root}/src/components/studio/GenerationStudio.vue`, 'utf8')
const service = readFileSync(`${root}/src/services/ecomDesign.ts`, 'utf8')

assert.match(studio, /billingMode\.value === 'package'\) return '套餐额度结算'/, '套餐任务文案不准确')
assert.match(studio, /billingMode\.value === 'credit'\) return `积分结算 · \$\{creditQuoteText\.value\}`/, '积分任务未展示积分结算总价')
assert.match(studio, /套餐额度 \+ 积分结算/, 'mixed 任务未展示套餐与积分混合结算')
assert.match(studio, /\$\{unitCredits\.value\} 积分\/张 · 最多 \$\{estimatedCredits\.value\} 积分/, '逐张报价未同时展示整数单价和总价')
assert.match(studio, /preview\.billing_unit/, '预检响应的计费单位未进入 PC 报价')
assert.match(studio, /created\.unit_credits/, '创建响应的单张价格未进入 PC 报价')
assert.match(service, /billing_mode: 'package' \| 'credit' \| 'mixed'/, 'PC 类型未识别 mixed 计费模式')

console.log('Generation billing copy contracts passed: package, credit, mixed and integer per-image quotes')
