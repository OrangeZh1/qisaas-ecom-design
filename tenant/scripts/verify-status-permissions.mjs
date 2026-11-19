import assert from 'node:assert/strict'
import { readdir, readFile } from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const tenantRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const viewsRoot = path.join(tenantRoot, 'ecom_design', 'views')

async function vueFiles(directory) {
  const entries = await readdir(directory, { withFileTypes: true })
  const nested = await Promise.all(entries.map((entry) => {
    const fullPath = path.join(directory, entry.name)
    if (entry.isDirectory()) return vueFiles(fullPath)
    return entry.isFile() && entry.name.endsWith('.vue') ? [fullPath] : []
  }))
  return nested.flat()
}

let guardedSwitches = 0
for (const file of await vueFiles(viewsRoot)) {
  const source = await readFile(file, 'utf8')
  for (const match of source.matchAll(/<el-switch\b[^>]*v-model="(?:row|editForm)\.status"[^>]*>/g)) {
    const switchMarkup = match[0]
    assert.match(
      switchMarkup,
      /v-perms="\['app\.ecom_design\.[a-z0-9_]+\/status'\]"/,
      `status switch missing a dedicated status permission: ${path.relative(tenantRoot, file)}`,
    )
    guardedSwitches += 1
  }
}

assert.ok(guardedSwitches >= 28, `expected at least 28 guarded status switches, found ${guardedSwitches}`)
const cardCodeSource = await readFile(path.join(viewsRoot, 'card-code', 'index.vue'), 'utf8')
assert.match(
  cardCodeSource,
  /\^\[\\t\\r\\n \]\*\[=\+\\-@\]/,
  'card-code CSV export must detect spreadsheet formula prefixes, including leading whitespace',
)
assert.match(
  cardCodeSource,
  /text = `'\$\{text\}`/,
  'card-code CSV export must force dangerous values to text',
)
console.log(`tenant security contracts passed: ${guardedSwitches} guarded switches and CSV formula neutralization`)
