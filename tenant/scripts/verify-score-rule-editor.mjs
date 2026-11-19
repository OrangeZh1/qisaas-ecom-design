import assert from 'node:assert/strict'
import { existsSync, readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const scriptDir = path.dirname(fileURLToPath(import.meta.url))
const projectRoot = path.resolve(scriptDir, '..', '..')
const componentFile = path.join(projectRoot, 'tenant', 'ecom_design', 'views', 'score-rule', 'index.vue')
const dependencyRoots = [
    process.env.QISAAS_TENANT_NODE_MODULES,
    path.join(projectRoot, 'pc', 'node_modules'),
    path.resolve(projectRoot, '..', 'QiSaas', 'tenant', 'node_modules'),
].filter(Boolean)
const dependencyRoot = dependencyRoots.find((root) => existsSync(path.join(root, '@vue', 'compiler-sfc', 'package.json')))

assert.ok(dependencyRoot, 'Cannot locate @vue/compiler-sfc for the score-rule editor contract test')

const requireFromDependencies = createRequire(path.join(dependencyRoot, 'package.json'))
const { compileTemplate, parse } = requireFromDependencies('@vue/compiler-sfc')
const source = readFileSync(componentFile, 'utf8')
const { descriptor } = parse(source, { filename: componentFile })

assert.ok(descriptor.template, 'score-rule editor must keep a Vue template')

const compiled = compileTemplate({
    source: descriptor.template.content,
    filename: componentFile,
    id: 'score-rule-editor-contract',
})

assert.deepEqual(compiled.errors, [], `score-rule editor template failed to compile: ${compiled.errors.join(', ')}`)
assert.match(compiled.code, /key:\s*item\.editorKey/, 'dimension rows must render with the stable local editor key')
assert.doesNotMatch(source, /v-for="\(item, index\) in dimensions"[^>]*:key="[^"]*(?:item\.code|item\.name)/, 'editable dimension fields must never participate in the dimension-row VNode key')

const normalizeRowsContract = source.match(/const normalizeRows[^\n]+/)?.[0] || ''
const serializeRowsContract = source.match(/const serializeRows[^\n]+/)?.[0] || ''
const addDimensionContract = source.match(/const addDimension[^\n]+/)?.[0] || ''

assert.match(normalizeRowsContract, /editorKey:\s*createDimensionEditorKey\(\)/, 'loaded and preset dimensions must receive stable local keys')
assert.match(addDimensionContract, /editorKey:\s*createDimensionEditorKey\(\)/, 'new dimensions must receive stable local keys')
assert.doesNotMatch(serializeRowsContract, /editorKey/, 'local editor keys must not leak into the API payload')
assert.match(source, /dimensions:\s*serializeRows\(dimensions\.value\)/, 'saving must serialize dimensions without UI-only keys')

for (const field of ['name', 'code', 'weight', 'criteria']) {
    assert.match(source, new RegExp(`v-model="item\\.${field}"`), `${field} must remain directly editable on the stable row object`)
}

assert.match(source, /custom-class="score-rule-editor-dialog"/, 'the editor dialog must expose its scoped responsive hook')
assert.match(source, /\.score-rule-editor-dialog \.el-dialog__body \{[^}]*display:\s*flex;[^}]*flex:\s*0 1 auto;[^}]*min-height:\s*0;[^}]*overflow:\s*hidden;/s, 'the dialog body must not own the scrollbar or let it overlap the fixed footer')
assert.match(source, /\.dimension-scroll-region \{[^}]*min-height:\s*0;[^}]*overflow-y:\s*auto;[^}]*scrollbar-gutter:\s*stable;/s, 'only the dimension list region may scroll and it must reserve a stable scrollbar gutter')
assert.match(source, /\.editor-step-panel \{[^}]*min-height:\s*0;/s, 'each wizard step must shrink to its actual content instead of reserving blank height')
assert.match(source, /\.dimension-list \{[^}]*grid-template-columns:\s*minmax\(0, 1fr\);/s, 'dimension cards must use the full editor track for both one and many rows')
assert.match(source, /\.add-dimension \{[^}]*width:\s*100%;[^}]*flex:\s*0 0 auto;/s, 'the fixed add button must align to the same content width as the scrolling dimension list')
assert.ok(source.indexOf('<div class="dimension-editor-head">') < source.indexOf('<div class="dimension-scroll-region">'), 'the fixed dimension heading must stay outside and above the scrolling list')
assert.ok(source.indexOf('<button type="button" class="add-dimension"') > source.indexOf('<div class="dimension-scroll-region">'), 'the add button must remain outside and below the scrolling dimension list')
assert.match(source, /\.dimension-editor-head \{[^}]*grid-template-columns:\s*minmax\(0, 1fr\) auto;[^}]*align-items:\s*start;/s, 'the heading and compact weight summary must form a stable left-right header')
assert.match(source, /\.weight-gauge \{[^}]*display:\s*inline-flex;[^}]*min-width:\s*0;[^}]*justify-self:\s*end;[^}]*border-radius:\s*999px;[^}]*padding:\s*5px 9px;/s, 'the weight summary must stay badge-sized and align to the heading edge')
assert.match(source, /const weightState[\s\S]*?'is-over'[\s\S]*?'is-under'/, 'the weight summary must distinguish over-target and under-target states')
assert.match(source, /const weightStatusText[\s\S]*?`超出 \$\{difference\}`[\s\S]*?`还差 \$\{difference\}`/, 'the compact badge must explain the exact overage or remaining weight')
assert.match(source, /\.dimension-fields \{[^}]*grid-template-columns:\s*minmax\(0, 1fr\) minmax\(0, 1fr\) 132px;/s, 'name and code must flex while weight keeps a usable fixed column')
assert.match(source, /\.dimension-weight \.el-input-number, \.dimension-weight \.el-input \{[^}]*width:\s*100%;[^}]*min-width:\s*0;/s, 'the weight control must fit its grid track without clipping against the card edge')
assert.doesNotMatch(source, /class="editor-step-actions"/, 'wizard navigation must not render a second action bar inside the scrolling content')
assert.ok(source.includes('to=".score-rule-editor-dialog .el-dialog__footer .dialog-footer"'), 'wizard footer content must target the fixed dialog footer')
assert.match(source, /class="editor-footer-back"/, 'back navigation must join cancel and next in the fixed dialog footer')
assert.match(source, /class="editor-footer-note"/, 'secondary step guidance must live in the fixed footer without crowding the buttons')
assert.match(source, /\.score-rule-editor-dialog \.dialog-footer \{[^}]*display:\s*flex;[^}]*justify-content:\s*flex-end;/s, 'the unified footer must keep all actions on one aligned row')
assert.equal((source.match(/>上一步</g) || []).length, 1, 'the wizard must render exactly one back action')
assert.match(source, /\.rule-editor \{[^}]*width:\s*100%;[^}]*min-width:\s*0;[^}]*overflow:\s*hidden;/s, 'the editor root must be allowed to shrink inside the dialog body')
assert.match(source, /\.dimension-fields \{[^}]*width:\s*100%;[^}]*max-width:\s*100%;[^}]*min-width:\s*0;[^}]*box-sizing:\s*border-box;/s, 'the three-column field grid must stay inside the dimension card')
assert.match(source, /\.dimension-fields \.el-input, \.dimension-fields \.el-textarea, \.dimension-fields \.el-input-number \{[^}]*max-width:\s*100%;[^}]*min-width:\s*0;/s, 'all Element Plus fields must shrink with their grid track')

console.log('score-rule editor contract passed')
