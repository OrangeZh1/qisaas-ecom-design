/**
 * 搴旂敤鍓嶇鏋勫缓鑴氭湰 v3
 * 缂栬瘧 Vue SFC 涓虹嫭绔?IIFE JS chunk锛岄€氳繃 window.__FRAMEWORK__ 鑾峰彇杩愯鏃朵緷璧? *
 * 鐢ㄦ硶: node build-app.mjs
 * 杈撳嚭: dist-app/{appCode}/{viewPath}.js
 */
import { existsSync, promises as fs, readFileSync } from 'fs'
import path from 'path'
import { fileURLToPath } from 'url'
import { createRequire } from 'module'
import { Script } from 'node:vm'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
const dependencyRoots = [
    process.env.QISAAS_TENANT_NODE_MODULES,
    path.resolve(__dirname, 'node_modules'),
    path.resolve(__dirname, '..', 'pc', 'node_modules'),
    path.resolve(__dirname, '..', '..', 'QiSaas', 'tenant', 'node_modules'),
].filter(Boolean)
const dependencyRoot = dependencyRoots.find((root) => {
    if (!existsSync(path.join(root, '@vue/compiler-sfc/package.json'))) return false
    try {
        createRequire(path.join(root, 'package.json'))('@vue/compiler-sfc')
        return true
    } catch {
        return false
    }
})
if (!dependencyRoot) {
    throw new Error('Cannot locate @vue/compiler-sfc; set QISAAS_TENANT_NODE_MODULES to the QiSaaS tenant node_modules directory')
}
const _require = createRequire(path.join(dependencyRoot, 'package.json'))
const { parse: parseSfc, compileTemplate } = _require('@vue/compiler-sfc')

const APP_CODE = 'ecom_design'
const VIEWS_DIR = path.resolve(__dirname, 'ecom_design/views')
const API_FILE = path.resolve(__dirname, 'ecom_design/api/ecom_design.ts')
const COMPONENTS_FILE = path.resolve(__dirname, 'ecom_design/views/decoration/components.ts')
const OUTPUT_DIR = path.resolve(__dirname, `dist-app/${APP_CODE}`)

const COMMON_APP_STYLE = `
.image2-plain-number {
    width: 150px;
    max-width: 100%;
}

.image2-plain-number .el-input__wrapper {
    box-shadow: 0 0 0 1px #dde3ee inset;
}

.image2-plain-number .el-input__inner {
    text-align: center;
}

.image2-plain-number input::-webkit-outer-spin-button,
.image2-plain-number input::-webkit-inner-spin-button {
    margin: 0;
    appearance: none;
    -webkit-appearance: none;
}

.ecom-config-page {
    --ecom-config-ink: var(--el-text-color-primary, #13233f);
    --ecom-config-muted: var(--el-text-color-secondary, #6b778c);
    --ecom-config-line: var(--el-border-color-lighter, #e6ebf3);
    display: grid;
    gap: 16px;
}

.ecom-config-page > .mt-4 {
    margin-top: 0 !important;
}

.ecom-config-hero {
    position: relative;
    display: flex;
    min-height: 112px;
    overflow: hidden;
    align-items: center;
    justify-content: space-between;
    gap: 28px;
    border: 1px solid var(--ecom-config-line);
    border-radius: 14px;
    padding: 22px 26px 22px 30px;
    background: linear-gradient(110deg, var(--el-bg-color) 0%, var(--el-fill-color-light) 100%);
}

.ecom-config-hero::before {
    position: absolute;
    top: 20px;
    bottom: 20px;
    left: 0;
    width: 4px;
    border-radius: 0 4px 4px 0;
    background: linear-gradient(180deg, var(--el-color-primary), #16a18d);
    content: '';
}

.ecom-config-hero__copy {
    min-width: 0;
}

.ecom-config-hero__eyebrow {
    display: block;
    margin-bottom: 5px;
    color: var(--el-color-primary);
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .12em;
}

.ecom-config-hero h1 {
    margin: 0;
    color: var(--ecom-config-ink);
    font-size: 22px;
    line-height: 1.35;
}

.ecom-config-hero p {
    max-width: 760px;
    margin: 7px 0 0;
    color: var(--ecom-config-muted);
    font-size: 13px;
    line-height: 1.65;
}

.ecom-config-hero__impact {
    display: grid;
    flex-shrink: 0;
    gap: 5px;
    border: 1px solid var(--el-border-color-light);
    border-radius: 10px;
    padding: 12px 16px;
    background: color-mix(in srgb, var(--el-bg-color) 88%, transparent);
}

.ecom-config-hero__impact span {
    color: var(--ecom-config-muted);
    font-size: 11px;
}

.ecom-config-hero__impact strong {
    color: var(--ecom-config-ink);
    font-size: 13px;
    white-space: nowrap;
}

.ecom-config-page > .el-card {
    border: 1px solid var(--ecom-config-line) !important;
    border-radius: 12px;
}

.ecom-config-page .el-table__empty-text {
    color: var(--ecom-config-muted);
}

.ecom-config-page .preset-btn,
.ecom-config-page .preset-card,
.ecom-config-page .dimension-preset {
    transition: border-color .2s ease, box-shadow .2s ease, background .2s ease;
}

.ecom-config-page .preset-btn:focus-visible,
.ecom-config-page .preset-card:focus-visible,
.ecom-config-page .dimension-preset:focus-visible {
    outline: 2px solid color-mix(in srgb, var(--el-color-primary) 40%, transparent);
    outline-offset: 2px;
}

@media (prefers-reduced-motion: reduce) {
    .ecom-config-page .preset-btn,
    .ecom-config-page .preset-card,
    .ecom-config-page .dimension-preset {
        transition: none;
    }
}

@media (max-width: 760px) {
    .ecom-config-hero {
        align-items: flex-start;
        flex-direction: column;
        gap: 14px;
        padding: 20px 18px 20px 22px;
    }

    .ecom-config-hero__impact {
        width: 100%;
        box-sizing: border-box;
    }

    .ecom-config-hero__impact strong {
        white-space: normal;
    }
}
`

const INLINE_SUBCOMPONENTS = {
    'style-category/index.vue': 'style-category/edit.vue',
    'style/index.vue': 'style/edit.vue',
    'prompt/index.vue': 'prompt/edit.vue',
    'inspiration-category/index.vue': 'inspiration-category/edit.vue',
    'inspiration/index.vue': 'inspiration/edit.vue',
    'package/index.vue': 'package/edit.vue',
    'task/index.vue': 'task/edit.vue',
}

// 框架自定义组件名（非 Element Plus），从 __FRAMEWORK__.components 获取。
const FRAMEWORK_COMPONENTS = new Set(['icon', 'material-picker', 'link-picker', 'pagination', 'popup'])

async function buildComponentsChunk() {
    try {
        await fs.access(COMPONENTS_FILE)
    } catch {
        return
    }
    const source = await fs.readFile(COMPONENTS_FILE, 'utf-8')
    // Extract the array from: export const image2Widgets: WidgetDef[] = [...]
    const arrayMatch = source.match(/export\s+const\s+\w+\s*(?::\s*[^=]+?)?\s*=\s*(\[[\s\S]*\])/)
    if (!arrayMatch) throw new Error('Cannot find widget array in components.ts')

    const outputDir = path.join(OUTPUT_DIR, 'decoration')
    await fs.mkdir(outputDir, { recursive: true })
    const js = `// app/${APP_CODE}/decoration/components
(function() {
    window.__APP_WIDGETS__ = window.__APP_WIDGETS__ || {};
    window.__APP_WIDGETS__['${APP_CODE}'] = ${arrayMatch[1]};
})();`
    await fs.writeFile(path.join(outputDir, 'components.js'), js, 'utf-8')
    console.log('  -> decoration/components.js')
}

async function buildAttrEditorChunk(apiSource) {
    const editorFile = path.join(VIEWS_DIR, 'decoration/attr-setting.vue')
    try {
        await fs.access(editorFile)
    } catch {
        return
    }
    const editor = parseVue(editorFile)
    const js = assembleEditor(editor, apiSource)
    const outputDir = path.join(OUTPUT_DIR, 'decoration')
    await fs.mkdir(outputDir, { recursive: true })
    await fs.writeFile(path.join(outputDir, 'attr-setting.js'), js, 'utf-8')
    console.log('  -> decoration/attr-setting.js')
}

async function buildDecorationApiChunk(apiSource) {
    const apiFunctions = extractApiFunctions(apiSource, ['getPcDecorateDetail', 'editPcDecoratePage'])
    if (!apiFunctions.includes('function getPcDecorateDetail') || !apiFunctions.includes('function editPcDecoratePage')) {
        throw new Error('Cannot find decoration API functions')
    }
    const outputDir = path.join(OUTPUT_DIR, 'decoration')
    await fs.mkdir(outputDir, { recursive: true })
    const js = `// app/${APP_CODE}/decoration/api
(function() {
    var FW = window.__FRAMEWORK__;
    if (!FW || !FW.request) throw new Error('Framework request runtime is unavailable');
    var request = FW.request;
${apiFunctions}
    window.__APP_DECORATION_API__ = window.__APP_DECORATION_API__ || {};
    window.__APP_DECORATION_API__['${APP_CODE}'] = {
        detail: getPcDecorateDetail,
        edit: editPcDecoratePage
    };
})();`
    new Script(js, { filename: `app/${APP_CODE}/decoration/api.js` })
    await fs.writeFile(path.join(outputDir, 'api.js'), js, 'utf-8')
    console.log('  -> decoration/api.js')
}

async function buildAll() {
    await fs.rm(OUTPUT_DIR, { recursive: true, force: true })
    await fs.mkdir(OUTPUT_DIR, { recursive: true })

    const apiSource = await fs.readFile(API_FILE, 'utf-8')
    const viewFiles = await scanViews(VIEWS_DIR)
    console.log(`Found ${viewFiles.length} view files`)

    const mainViews = viewFiles.filter(f => !isEditComponent(f) && !isDecorationFile(f))

    // Build decoration components.ts as data chunk (do this first)
    try {
        await buildComponentsChunk()
        await buildAttrEditorChunk(apiSource)
        await buildDecorationApiChunk(apiSource)
    } catch (err) {
        console.error('Failed to build components chunk:', err.message || err)
        process.exit(1)
    }

    let failed = 0
    for (const viewFile of mainViews) {
        const relPath = path.relative(VIEWS_DIR, viewFile).replace(/\\/g, '/')
        const componentPath = relPath.replace(/\.vue$/, '')
        console.log(`Building: ${componentPath}`)
        try {
            await buildView(viewFile, componentPath, apiSource)
        } catch (err) {
            console.error(`Failed to build ${componentPath}:`, err.message || err)
            failed++
        }
    }
    console.log(`\nDone! Output: ${OUTPUT_DIR}${failed ? ` (${failed} views skipped)` : ''}`)
}

async function scanViews(dir) {
    const results = []
    const entries = await fs.readdir(dir, { withFileTypes: true })
    for (const entry of entries) {
        const fullPath = path.join(dir, entry.name)
        if (entry.isDirectory()) results.push(...await scanViews(fullPath))
        else if (entry.name.endsWith('.vue')) results.push(fullPath)
    }
    return results
}

function isEditComponent(filePath) {
    const relPath = path.relative(VIEWS_DIR, filePath).replace(/\\/g, '/')
    for (const [, child] of Object.entries(INLINE_SUBCOMPONENTS)) {
        if (relPath === child) return true
    }
    return false
}

function isDecorationFile(filePath) {
    const relPath = path.relative(VIEWS_DIR, filePath).replace(/\\/g, '/')
    return relPath.startsWith('decoration/')
}

function parseVue(filePath) {
    const source = readFileSync(filePath, 'utf-8')
    const id = path.relative(VIEWS_DIR, filePath).replace(/[/\\]/g, '_')
    const { descriptor } = parseSfc(source, { filename: filePath, id })

    const template = descriptor.template ? descriptor.template.content : ''
    const scriptSetup = descriptor.scriptSetup ? descriptor.scriptSetup.content : ''
    const script = descriptor.script ? descriptor.script.content : ''
    const styleCode = descriptor.styles && descriptor.styles.length
        ? descriptor.styles.map(style => style.content).join('\n')
        : ''

    let renderCode = ''
    let renderVueApis = []

    if (template) {
        const result = compileTemplate({
            source: template,
            filename: filePath,
            id,
            isProd: true,
            compilerOptions: { mode: 'function' },
        })
        if (result.errors.length) throw new Error(`Template: ${result.errors.join(', ')}`)

        const renderImportMatch = result.code.match(/const\s*\{([^}]+)\}\s*=\s*Vue/)
        if (renderImportMatch) {
            renderVueApis = renderImportMatch[1].split(',').map(s => s.trim()).filter(Boolean)
        }

        // 澶勭悊 render code
        renderCode = result.code
            .replace(/^import\s+.*$/gm, '')
            .replace(/const\s*\{[^}]+\}\s*=\s*Vue\s*\n?/g, '')
            .replace(/^return\s+function\s+render/m, 'function _render')
            .replace(/^export\s+function\s+render/m, 'function _render')
            .replace(/\bconst\b/g, 'var')
            .replace(/\blet\b/g, 'var')

        // 鏇挎崲 _resolveComponent 鈫?浠庡叏灞€鏄犲皠鑾峰彇
        renderCode = renderCode.replace(
            /var\s+(\w+)\s*=\s*_resolveComponent\("([^"]+)"\)/g,
            (match, varName, compName) => {
                if (compName.startsWith('el-')) {
                    return `var ${varName} = resolveAppComponent("${compName}")`
                }
                if (FRAMEWORK_COMPONENTS.has(compName)) {
                    return `var ${varName} = resolveAppComponent("${compName}")`
                }
                if (compName === 'edit-popup') {
                    return `var ${varName} = SubComponent`
                }
                if (compName === 'CommonAttrEditor' || compName === 'common-attr-editor') {
                    return `var ${varName} = CommonAttrEditor`
                }
                return match
            }
        )

        renderCode = renderCode.trim()
    }

    return { template, scriptSetup, script, styleCode, renderCode, renderVueApis }
}

async function buildView(viewFile, componentPath, apiSource) {
    const outputDir = path.join(OUTPUT_DIR, path.dirname(componentPath))
    await fs.mkdir(outputDir, { recursive: true })
    const outputFile = path.join(OUTPUT_DIR, `${componentPath}.js`)

    const main = parseVue(viewFile)

    const relPath = path.relative(VIEWS_DIR, viewFile).replace(/\\/g, '/')
    let subCode = ''
    const subRelPath = INLINE_SUBCOMPONENTS[relPath]
    if (subRelPath) {
        const subFile = path.join(VIEWS_DIR, subRelPath)
        const sub = parseVue(subFile)
        subCode = buildSubCode(sub, apiSource)
    }

    const js = assemble(main, apiSource, componentPath, subCode)
    await fs.writeFile(outputFile, js, 'utf-8')
    console.log(`  -> ${outputFile} (${(js.length / 1024).toFixed(1)}KB)`)
}

function buildSubCode(sub, apiSource) {
    const setupBody = processSetupBody(sub.scriptSetup || sub.script)
    const apiNames = extractApiNames(sub.scriptSetup || sub.script)
    const apiFns = extractApiFunctions(apiSource, apiNames)
    const vueApis = [...new Set([...extractVueApis(sub.scriptSetup || sub.script), ...sub.renderVueApis])]

    return `
    var { ${vueApis.join(', ')} } = Vue;
    ${apiFns}
    ${sub.renderCode ? `\n    // sub render\n    ${sub.renderCode.replace(/function _render/g, 'function _subRender').replace(/_hoisted_/g, '_subHoisted_')}` : ''}
    var SubComponent = {
        ${sub.renderCode ? 'render: _subRender,' : ''}
        setup(__props, __ctx) {
            var emit = __ctx.emit;
            ${setupBody}
        }
    };`
}

function assemble(main, apiSource, componentPath, subCode) {
    const setupBody = processSetupBody(main.scriptSetup || main.script)
    const apiNames = extractApiNames(main.scriptSetup || main.script)
    const apiFns = extractApiFunctions(apiSource, apiNames)
    const vueApis = [...new Set([...extractVueApis(main.scriptSetup || main.script), ...main.renderVueApis])]

    return `// app/${APP_CODE}/${componentPath}
(function() {
    var FW = window.__FRAMEWORK__;
    var request = FW.request;
    var base = '/app.ecom_design';
    var feedback = FW.feedback;
    var usePaging = FW.usePaging;
    var Popup = FW.Popup;
    var { ${vueApis.join(', ')} } = Vue;
    var _epMap__ = {};
    var _ep = FW.ElementPlus;
    if (_ep) {
        for (var k in _ep) {
            if (k.startsWith('El')) {
                var kebab = 'el-' + k.slice(2).replace(/([A-Z])/g, '-$1').toLowerCase().slice(1);
                _epMap__[kebab] = _ep[k];
            }
        }
    }
    var _fwComps__ = FW.components || {};
    function resolveAppComponent(name) {
        return _fwComps__[name] || _epMap__[name] || (typeof _resolveComponent === 'function' ? _resolveComponent(name) : name);
    }
    function injectStyle(css) {
        if (!css || typeof document === 'undefined') return;
        var id = 'app-style-${APP_CODE}-${componentPath.replace(/[^a-zA-Z0-9_-]/g, '-')}';
        if (document.getElementById(id)) return;
        var el = document.createElement('style');
        el.id = id;
        el.textContent = css;
        document.head.appendChild(el);
    }
    injectStyle(${JSON.stringify(COMMON_APP_STYLE)} + '\\n' + ${JSON.stringify(main.styleCode || '')});
${apiFns}
${subCode}
${main.renderCode ? `\n    // render\n    ${main.renderCode}` : ''}
    var component = {
        ${main.renderCode ? 'render: _render,' : ''}
        setup(__props, __ctx) {
            var emit = __ctx.emit;
            ${setupBody}
        }
    };

    window.__APP_COMPONENTS__ = window.__APP_COMPONENTS__ || {};
    window.__APP_COMPONENTS__['app/${APP_CODE}/${componentPath}'] = component;
})();
`
}

function assembleEditor(main, apiSource) {
    const setupBody = processSetupBody(main.scriptSetup || main.script)
    const apiNames = extractApiNames(main.scriptSetup || main.script)
    const apiFns = extractApiFunctions(apiSource, apiNames)
    const vueApis = [...new Set([...extractVueApis(main.scriptSetup || main.script), ...main.renderVueApis])]

    return `// app/${APP_CODE}/decoration/attr-setting
(function() {
    var FW = window.__FRAMEWORK__;
    var request = FW.request;
    var base = '/app.ecom_design';
    var feedback = FW.feedback;
    var usePaging = FW.usePaging;
    var Popup = FW.Popup;
    var LinkTypeEnum = FW.LinkTypeEnum || { CUSTOM_LINK: 'custom', MINI_PROGRAM: 'mini_program', SHOP_PAGES: 'shop' };
    var CommonAttrEditor = (FW.components && (FW.components['common-attr-editor'] || FW.components.CommonAttrEditor)) || {
        props: ['widget'],
        template: '<div class="attr-hint">该组件使用通用属性配置</div>'
    };
    var { ${vueApis.join(', ')} } = Vue;
    var _epMap__ = {};
    var _ep = FW.ElementPlus;
    if (_ep) {
        for (var k in _ep) {
            if (k.startsWith('El')) {
                var kebab = 'el-' + k.slice(2).replace(/([A-Z])/g, '-$1').toLowerCase().slice(1);
                _epMap__[kebab] = _ep[k];
            }
        }
    }
    var _fwComps__ = FW.components || {};
    function resolveAppComponent(name) {
        return _fwComps__[name] || _epMap__[name] || (typeof _resolveComponent === 'function' ? _resolveComponent(name) : name);
    }
    function injectStyle(css) {
        if (!css || typeof document === 'undefined') return;
        var id = 'app-style-${APP_CODE}-decoration-attr-setting';
        if (document.getElementById(id)) return;
        var el = document.createElement('style');
        el.id = id;
        el.textContent = css;
        document.head.appendChild(el);
    }
    injectStyle(${JSON.stringify(COMMON_APP_STYLE)} + '\\n' + ${JSON.stringify(main.styleCode || '')});
${apiFns}
${main.renderCode ? `\n    // render\n    ${main.renderCode}` : ''}
    var component = {
        props: ['widget'],
        ${main.renderCode ? 'render: _render,' : ''}
        setup(__props, __ctx) {
            var emit = __ctx.emit;
            ${setupBody}
        }
    };

    window.__APP_EDITORS__ = window.__APP_EDITORS__ || {};
    window.__APP_EDITORS__['${APP_CODE}'] = component;
})();
`
}

// === 澶勭悊 script setup body ===

function processSetupBody(scriptContent) {
    if (!scriptContent) return ''
    let body = scriptContent

    // 绉婚櫎鎵€鏈?import 璇彞
    body = body.replace(/^import\s+.*$/gm, '')

    // 瀛愮粍浠跺紩鐢? import EditPopup from './edit.vue'
    body = body.replace(/import\s+(\w+)\s+from\s*['"]\.\/edit\.vue['"]\s*;?/g, 'var $1 = SubComponent;')

    body = replaceDefineProps(body)

    // defineEmits -> remove. setup gets emit from __ctx.emit.
    body = body.replace(/\b(?:const|let|var)\s+emits?\s*=\s*defineEmits(?:<[\s\S]*?>)?\s*\([\s\S]*?\)\s*;?/g, '')
    // defineExpose 鈫?绉婚櫎
    body = body.replace(/defineExpose\([^)]*\)\s*;?/g, '')

    // TS 绫诲瀷娉ㄨВ绉婚櫎
    body = removeTsTypes(body)

    // const/let 鈫?var
    body = body.replace(/\bconst\b/g, 'var')
    body = body.replace(/\blet\b/g, 'var')

    body = body.trim()

    // 鏀堕泦鎵€鏈夐《灞傚０鏄庣殑鍙橀噺鍚嶏紝鐢熸垚 return 璇彞
    const varNames = []
    const varRegex = /^var\s+(.+?)\s*=/gm
    let m
    while ((m = varRegex.exec(body)) !== null) {
        let decl = m[1].trim()
        if (decl.startsWith('{')) {
            const inner = decl.replace(/^\{/, '').replace(/\}$/, '')
            inner.split(',').map(s => {
                const parts = s.trim().split(/\s*:\s*/)
                varNames.push(parts.length > 1 ? parts[1].trim() : parts[0].trim())
            })
        } else {
            const lineStart = body.lastIndexOf('\n', m.index) + 1
            const lineEnd = body.indexOf('\n', m.index)
            const fullLine = body.substring(lineStart, lineEnd === -1 ? body.length : lineEnd)
            const commaVars = fullLine.match(/\bvar\s+(\w+)/)
            if (commaVars) varNames.push(commaVars[1])
            const commaPattern = /,\s*(\w+)\s*=/g
            let cm
            while ((cm = commaPattern.exec(fullLine)) !== null) {
                // Default arrow/function parameters can look like ", name =" on
                // the same line as a variable declaration. They are not setup
                // bindings and returning them breaks the generated component.
                const beforeComma = fullLine.slice(0, cm.index)
                const arrowIndex = fullLine.indexOf('=>')
                const parenIndex = fullLine.indexOf('(')
                const isDefaultParam = parenIndex !== -1 && (arrowIndex === -1 || cm.index < arrowIndex) && beforeComma.lastIndexOf('(') > beforeComma.lastIndexOf(')')
                if (!isDefaultParam) {
                    varNames.push(cm[1])
                }
            }
        }
    }
    const functionRegex = /^(?:async\s+)?function\s+(\w+)\s*\(/gm
    while ((m = functionRegex.exec(body)) !== null) {
        varNames.push(m[1])
    }

    if (varNames.length) {
        body += '\nreturn { ' + [...new Set(varNames)].join(', ') + ' }'
    }

    return body
}

function replaceDefineProps(code) {
    let result = ''
    let cursor = 0
    const regex = /\b(?:const|let|var)\s+(\w+)\s*=\s*defineProps\s*\(/g
    let match
    while ((match = regex.exec(code)) !== null) {
        const start = match.index
        let i = regex.lastIndex
        let depth = 1
        while (i < code.length && depth > 0) {
            const char = code[i]
            if (char === '(') depth++
            else if (char === ')') depth--
            i++
        }
        if (depth !== 0) break
        while (i < code.length && /[\s;]/.test(code[i])) i++
        const propVar = match[1]
        let replacement = `var ${propVar} = __props\n`
        result += code.slice(cursor, start) + replacement
        cursor = i
        regex.lastIndex = i
    }
    return result + code.slice(cursor)
}

function removeTsTypes(code) {
    code = code.replace(/\b(const|let|var)\s+([A-Za-z_$][\w$]*)\s*:\s*[^=\n]+=/g, '$1 $2 =')
    code = code.replace(/(\w+)\??:\s*(?:any|string|number|boolean|void|never|Record[^,)>]*|FormInstance|AxiosRequestConfig[^,)>]*|ElMessageBoxOptions|Partial[^,)>]*|InstanceType[^,)>]*)(\s*[,\)])/g, '$1$2')
    code = code.replace(/(\w+)\??:\s*(?:any|string|number|boolean|void|never)(\[\])?(\s*[,\)])/g, '$1$3')
    code = code.replace(/(\))\s*:\s*(?:any|string|number|boolean|void|never|Record[^={>]*|FormInstance|AxiosRequestConfig[^={>]*|ElMessageBoxOptions|Partial[^={>]*|InstanceType[^={>]*)(\s*(?:=>|\{))/g, '$1$2')
    code = code.replace(/<(?:[^<>]|<[^<>]*>)*>\s*(?=\()/g, '')
    code = code.replace(/\[\]\s+as\s+[\w$.]+(?:\[\])?/g, '[]')
    code = code.replace(/\((\w+)\s+as\s+[^)]+\)/g, '($1)')
    code = code.replace(/\b(\w+)\s+as\s+keyof\s+typeof\s+\w+/g, '$1')
    code = code.replace(/('(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*"|`(?:[^`\\]|\\.)*`)\s+as\s+[\w$.]+/g, '$1')
    return code
}
// === 提取信息 ===

function extractApiNames(scriptContent) {
    if (!scriptContent) return []
    const match = scriptContent.match(/import\s*\{([^}]*)\}\s*from\s*['"][^'"]*ecom_design['"]/)
    if (!match) return []
    return match[1].split(',').map(s => s.trim()).filter(Boolean)
}

function extractVueApis(scriptContent) {
    if (!scriptContent) return []
    const match = scriptContent.match(/import\s*\{([^}]*)\}\s*from\s*['"]vue['"]/)
    if (!match) return []
    return [...new Set(match[1].split(',').map(s => s.trim()).filter(Boolean))]
}

function extractApiFunctions(apiSource, importNames) {
    if (!importNames || !importNames.length) return ''
    const lines = apiSource.split('\n')
    const result = []
    for (const name of importNames) {
        const funcRegex = new RegExp(`export\\s+function\\s+${name}\\s*\\(`)
        let inFunction = false, braceCount = 0, funcBody = []
        for (const line of lines) {
            if (!inFunction && funcRegex.test(line)) {
                inFunction = true
                let cleaned = line.replace('export ', '')
                cleaned = removeTsTypes(cleaned)
                funcBody.push(cleaned)
                braceCount += (line.match(/\{/g) || []).length
                braceCount -= (line.match(/\}/g) || []).length
                if (braceCount <= 0) break
                continue
            }
            if (inFunction) {
                let cleaned = removeTsTypes(line)
                funcBody.push(cleaned)
                braceCount += (line.match(/\{/g) || []).length
                braceCount -= (line.match(/\}/g) || []).length
                if (braceCount <= 0) break
            }
        }
        if (funcBody.length) result.push('    ' + funcBody.join('\n    '))
    }
    return result.join('\n')
}

buildAll().catch(err => {
    console.error('Build failed:', err)
    process.exit(1)
})




