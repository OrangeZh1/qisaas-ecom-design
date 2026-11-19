import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('..', import.meta.url))
const studio = readFileSync(`${root}/src/components/studio/GenerationStudio.vue`, 'utf8')
const tenantImage = readFileSync(`${root}/../tenant/ecom_design/views/generation-image/index.vue`, 'utf8')
const tenantList = readFileSync(`${root}/../server/app/tenantapi/lists/app/ecom_design/GenerationTaskLists.php`, 'utf8')
const notification = readFileSync(`${root}/../server/app/ecom_design/service/NotificationService.php`, 'utf8')

assert.match(studio, /results\.value = taskResults[\s\S]*task\.phase === 'partial_failed'/, '创作台未在判断部分终态前保留服务端结果')
assert.match(studio, /task\.phase === 'billing_manual_review'/, '创作台未识别计费人工核对终态')
assert.match(studio, /不会自动退款或重复扣费/, '创作台计费人工核对未给出资金安全说明')
assert.match(studio, /已保留 \$\{kept\}\/\$\{Math\.max\(kept, expected\)\} 张，按实际成功张数结算/, '创作台缺少逐张结算警告')
assert.match(studio, /void loadRecentWork\(\)/, '部分终态未刷新最近工作')
assert.match(studio, /await loadGenerationTask\(taskId, auth\.token\)/, '主动取消后未重新读取已保存结果')
assert.doesNotMatch(studio, /已预占套餐额度将按规则退回/, '取消任务仍固定声称预占额度全部退回')

assert.match(tenantImage, /\['partial_failed', 'partial_cancelled'\]/, '租户图片任务页未识别部分终态')
assert.match(tenantImage, /billing_manual_review/, '租户图片任务页未识别计费人工核对')
assert.match(tenantImage, /按实际成功张数结算/, '租户图片任务详情缺少部分结算摘要')
assert.match(tenantImage, /:type="isBillingManualReview \|\| isPartial \? 'warning'/, '租户图片任务详情未用警告展示部分完成或计费待核对')
assert.match(tenantImage, /v-if="safeFileUrl\(item\.file_url\)"/, '租户图片任务详情未保留结果下载入口')
assert.match(tenantList, /'phase'/, '租户图片任务列表未返回部分终态阶段')

assert.match(notification, /'partial_failed', 'partial_cancelled'/, '通知服务未识别部分终态')
assert.match(notification, /'type' => 'warning'/, '部分终态通知未使用 warning')
assert.match(notification, /按实际成功张数结算/, '部分终态通知缺少逐张结算内容')

console.log('Partial generation contracts passed: retained results, per-image settlement warnings, tenant downloads and notifications')
