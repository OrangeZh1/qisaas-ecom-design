import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const source = await readFile(new URL('../ecom_design/views/dashboard/index.vue', import.meta.url), 'utf8')
const commandHead = source.match(/<div class="ecom-dashboard__command-head">([\s\S]*?)<\/div>/)?.[0] || ''

assert.ok(commandHead, '工作台实时状态标题不存在')
assert.match(commandHead, /<span>实时状态<\/span>/, '必须保留实时状态标题')
assert.doesNotMatch(commandHead, /已更新/, '实时状态卡不得继续显示“已更新”标签')
assert.doesNotMatch(commandHead, /el-switch|el-button|el-tooltip|command-tools|command-refresh/, '实时状态标题右侧控件整组必须移除')
assert.doesNotMatch(source, /ecom-dashboard__command-tools|ecom-dashboard__command-refresh/, '移除控件后不得遗留无效样式')

console.log('Ecom tenant dashboard command header contract passed: trailing status controls removed')
