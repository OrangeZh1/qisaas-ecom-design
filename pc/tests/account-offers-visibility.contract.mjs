import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const accountView = readFileSync(resolve(here, '../src/views/AccountView.vue'), 'utf8')

assert.match(
  accountView,
  /const hasAvailableOffers = computed\(\(\) => hasPackageOffers\.value \|\| hasCreditOffers\.value\)/,
  '套餐区域可见性必须同时考虑套餐和积分方案，任一有可用项时均应显示',
)
assert.match(accountView, /v-if="hasPackageOffers"[\s\S]*?>[\s\S]*?套餐[\s\S]*?<\/button>/, '套餐为空时必须隐藏套餐标签')
assert.match(accountView, /v-if="hasCreditOffers"[\s\S]*?>[\s\S]*?积分[\s\S]*?<\/button>/, '积分方案为空时必须隐藏积分标签')
assert.match(accountView, /if \(!hasPackages && hasCredits\) offerType\.value = 'credit'/, '仅有积分方案时必须自动选中积分')
assert.match(accountView, /if \(hasPackages && !hasCredits\) offerType\.value = 'package'/, '仅有套餐时必须自动选中套餐')

const usageStart = accountView.indexOf('<!-- ② 用量 -->')
const offersStart = accountView.indexOf('<!-- ③ 套餐 / 积分方案 -->')
assert.ok(usageStart >= 0 && offersStart > usageStart, '未找到资源用量或套餐方案区域')

const usageSection = accountView.slice(usageStart, offersStart)
const offersSection = accountView.slice(offersStart)

assert.doesNotMatch(
  usageSection,
  /hasAvailableOffers/,
  '没有可售方案时不得连带隐藏资源用量与当前权益',
)
assert.match(
  offersSection,
  /<section v-if="accountLoading \|\| hasAvailableOffers" class="space-y-4">/,
  '套餐方案区域应在加载时显示骨架，并在加载完成且两类方案均为空时整体隐藏',
)

const offersVisible = (packageCount, creditCount) => packageCount > 0 || creditCount > 0
const selectedOffer = (packageCount, creditCount, current = 'package') => {
  if (packageCount === 0 && creditCount > 0) return 'credit'
  if (packageCount > 0 && creditCount === 0) return 'package'
  return current
}
assert.equal(offersVisible(0, 0), false, '两类方案均为空时应隐藏整个套餐方案区域')
assert.equal(offersVisible(1, 0), true, '有套餐时应显示套餐方案区域')
assert.equal(offersVisible(0, 1), true, '有积分方案时也应显示套餐方案区域')
assert.equal(selectedOffer(0, 1), 'credit', '只有积分方案时不得落入空套餐页')
assert.equal(selectedOffer(1, 0, 'credit'), 'package', '只有套餐时不得落入空积分页')
assert.doesNotMatch(offersSection, /暂无可用\{\{/, '空类型应直接隐藏，不再显示“暂无可用”占位')

console.log('Account offer visibility contract passed: empty offer types and the empty section stay hidden')
