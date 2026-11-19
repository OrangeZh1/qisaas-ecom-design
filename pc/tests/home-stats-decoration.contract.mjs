import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'

const pcRoot = path.resolve(import.meta.dirname, '..')
const projectRoot = path.resolve(pcRoot, '..')
const read = (relative) => fs.readFileSync(path.join(projectRoot, relative), 'utf8')

const template = JSON.parse(read('app/ecom_design/config/pc-home-template.json'))
const statsWidget = template.data.find((item) => item.name === 'pc-stats')
assert.ok(statsWidget, 'default PC decoration must include pc-stats')
assert.deepEqual(statsWidget.content.metric_keys, ['today_tasks', 'creator_users', 'platforms', 'skills'])
for (const key of statsWidget.content.metric_keys) {
  const setting = statsWidget.content.metric_settings?.[key]
  assert.equal(setting?.mode, 'auto', `${key} must default to automatic statistics`)
  assert.equal(typeof setting?.label, 'string', `${key} must expose an editable label`)
  assert.equal(typeof setting?.value, 'number', `${key} must expose a custom numeric value`)
  assert.equal(typeof setting?.unit, 'string', `${key} must expose an editable unit`)
}

const tenantComponents = read('tenant/ecom_design/views/decoration/components.ts')
const tenantSettings = read('tenant/ecom_design/views/decoration/attr-setting.vue')
const tenantComponentsBundle = read('tenant/dist-app/ecom_design/decoration/components.js')
const tenantSettingsBundle = read('tenant/dist-app/ecom_design/decoration/attr-setting.js')
const installSql = read('app/ecom_design/database/install.sql')
const updateSql = read('app/ecom_design/database/update.sql')
assert.match(tenantComponents, /metric_settings:/, 'tenant widget defaults must preserve metric settings')
assert.match(tenantSettings, /自定义数量/, 'tenant decoration editor must offer custom number mode')
assert.match(tenantSettings, /v-model="metricSettings\[item\.value\]\.value"/, 'tenant editor must bind each metric value independently')
assert.match(tenantSettings, /:max="999999999"/, 'tenant editor must bound custom quantities')
assert.match(tenantSettings, /取消勾选即不在首页显示/, 'tenant editor must explain per-item visibility')
assert.match(tenantComponentsBundle, /metric_settings:/, 'built tenant widget registry must include metric settings')
assert.match(tenantSettingsBundle, /自定义数量/, 'built tenant editor must include custom number controls')
assert.match(installSql, /metric_settings/, 'fresh-install PC decoration seed must include metric settings')
assert.match(updateSql, /metric_settings/, 'upgrade PC decoration seed must include metric settings')

const decoration = read('pc/src/data/homeDecoration.ts')
const homeView = read('pc/src/views/HomeView.vue')
const statsStrip = read('pc/src/components/home/StatsStrip.vue')
assert.match(decoration, /setting\.mode === 'custom' \? 'custom' : 'auto'/, 'public decoration normalization must fail closed to auto mode')
assert.match(decoration, /Math\.max\(0, Math\.min\(999999999, Math\.round\(customValue\)\)\)/, 'saved custom values must be clamped')
assert.match(homeView, /setting\.mode === 'custom'/, 'home page must switch between automatic and custom values')
assert.match(homeView, /Array\.isArray\(rawKeys\)/, 'an explicit empty metric selection must remain empty')
assert.match(homeView, /isDecorateMode \|\| visibleStats\.length > 0/, 'the public home page must not keep an empty stats shell')
assert.doesNotMatch(statsStrip, /emptyStats/, 'an empty selection must not render fake zero metrics')
assert.match(statsStrip, /stats\.value\.length === 1/, 'one selected metric must use an adaptive centered layout')
assert.match(statsStrip, /stats\.value\.length === 2/, 'two selected metrics must use an adaptive centered layout')
assert.match(statsStrip, /stats\.value\.length === 3/, 'three selected metrics must use an adaptive centered layout')
assert.match(statsStrip, /:class="gridClass"/, 'the stats strip must apply its adaptive column layout')

console.log('Home stats decoration contracts passed: visibility, label, auto/custom value and unit')
