import { cp, mkdir, readFile, readdir, stat, writeFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const scriptDir = path.dirname(fileURLToPath(import.meta.url))
const pcRoot = path.resolve(scriptDir, '..')
const distRoot = path.join(pcRoot, 'dist')
const args = process.argv.slice(2)

function option(name) {
  const index = args.indexOf(name)
  return index >= 0 ? String(args[index + 1] || '').trim() : ''
}

const providedTarget = option('--target') || process.env.ECOM_DESIGN_LOCAL_PC_ROOT
if (!providedTarget) throw new Error('Pass --target or set ECOM_DESIGN_LOCAL_PC_ROOT')
const targetRoot = path.resolve(providedTarget)
const dryRun = args.includes('--dry-run')
const backupRoot = path.resolve(
  option('--backup-root')
    || path.join(path.resolve(targetRoot, '..', '..', '..', '..', '..'), 'local-dev-backups'),
)

async function exists(file) {
  try {
    await stat(file)
    return true
  } catch {
    return false
  }
}

function timestamp() {
  const date = new Date()
  const two = (value) => String(value).padStart(2, '0')
  return `${date.getFullYear()}${two(date.getMonth() + 1)}${two(date.getDate())}-${two(date.getHours())}${two(date.getMinutes())}${two(date.getSeconds())}`
}

function matchingTags(html, pattern) {
  return Array.from(html.matchAll(pattern), (match) => match[0].trim())
}

function buildTenantIndex(baseIndex, previousIndex) {
  const title = previousIndex.match(/<title>(.*?)<\/title>/is)?.[1]?.trim() || ''
  const preservedTags = [
    ...matchingTags(previousIndex, /<meta\b[^>]*\bname=(["'])(?:description|keywords)\1[^>]*>/gi),
    ...matchingTags(previousIndex, /<meta\b[^>]*\bproperty=(["'])og:(?:title|description|image|type)\1[^>]*>/gi),
    ...matchingTags(previousIndex, /<link\b[^>]*\brel=(["'])(?:icon|shortcut icon)\1[^>]*>/gi),
  ]

  let html = baseIndex
    .replace(/\s*<meta\b[^>]*\bname=(["'])(?:description|keywords)\1[^>]*>\s*/gi, '\n')
    .replace(/\s*<meta\b[^>]*\bproperty=(["'])og:(?:title|description|image|type)\1[^>]*>\s*/gi, '\n')
    .replace(/\s*<link\b[^>]*\brel=(["'])(?:icon|shortcut icon)\1[^>]*>\s*/gi, '\n')

  if (title) html = html.replace(/<title>.*?<\/title>/is, `<title>${title}</title>`)
  if (preservedTags.length) {
    html = html.replace(/<\/head>/i, `    ${preservedTags.join('\n    ')}\n</head>`)
  }
  return html
}

function assetReferences(indexHtml) {
  return Array.from(
    new Set(Array.from(indexHtml.matchAll(/\/pc\/ecom_design\/assets\/([^"']+)/g), (match) => match[1])),
  )
}

async function validateReferences(indexHtml, root, label) {
  const missing = []
  for (const relative of assetReferences(indexHtml)) {
    if (!await exists(path.join(root, 'assets', relative))) missing.push(relative)
  }
  if (missing.length) throw new Error(`${label} 引用了不存在的构建资源：${missing.join(', ')}`)
}

if (!await exists(path.join(distRoot, 'index.html'))) throw new Error('请先执行 npm run build-only 生成 pc/dist')
if (!await exists(targetRoot)) throw new Error(`本地运行目录不存在：${targetRoot}`)

const baseIndex = await readFile(path.join(distRoot, 'index.html'), 'utf8')
await validateReferences(baseIndex, distRoot, 'pc/dist/index.html')

const tenantEntries = []
for (const entry of await readdir(targetRoot, { withFileTypes: true })) {
  if (!entry.isDirectory() || !/^[A-Za-z0-9_]{1,32}$/.test(entry.name)) continue
  const tenantDir = path.join(targetRoot, entry.name)
  const tenantIndex = path.join(tenantDir, 'index.html')
  const runtimeConfig = path.join(tenantDir, 'runtime-config.js')
  if (!await exists(tenantIndex) || !await exists(runtimeConfig)) continue
  const previousIndex = await readFile(tenantIndex, 'utf8')
  tenantEntries.push({ name: entry.name, tenantIndex, previousIndex, nextIndex: buildTenantIndex(baseIndex, previousIndex) })
}

if (dryRun) {
  console.log(`DRY_RUN target=${targetRoot} tenants=${tenantEntries.map((item) => item.name).join(',') || 'none'}`)
  process.exit(0)
}

const backupDir = path.join(backupRoot, `pc-ecom-design-runtime-before-${timestamp()}`)
await mkdir(backupDir, { recursive: true })
await cp(path.join(targetRoot, 'index.html'), path.join(backupDir, 'index.html'), { force: true })
for (const tenant of tenantEntries) {
  const tenantBackup = path.join(backupDir, tenant.name)
  await mkdir(tenantBackup, { recursive: true })
  await cp(tenant.tenantIndex, path.join(tenantBackup, 'index.html'), { force: true })
}

for (const entry of await readdir(distRoot, { withFileTypes: true })) {
  if (entry.name === 'index.html' || entry.name === 'runtime-config.js') continue
  await cp(path.join(distRoot, entry.name), path.join(targetRoot, entry.name), { recursive: entry.isDirectory(), force: true })
}

for (const tenant of tenantEntries) await writeFile(tenant.tenantIndex, tenant.nextIndex, 'utf8')
await writeFile(path.join(targetRoot, 'index.html'), baseIndex, 'utf8')

await validateReferences(baseIndex, targetRoot, '本地通用入口')
for (const tenant of tenantEntries) await validateReferences(tenant.nextIndex, targetRoot, `租户入口 ${tenant.name}`)

console.log(`SYNC_OK target=${targetRoot}`)
console.log(`BACKUP=${backupDir}`)
console.log(`TENANTS=${tenantEntries.map((item) => item.name).join(',') || 'none'}`)
console.log(`ASSETS=${assetReferences(baseIndex).join(',')}`)
