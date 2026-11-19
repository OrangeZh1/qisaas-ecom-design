import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'

const viteConfig = await readFile(new URL('../vite.config.ts', import.meta.url), 'utf8')

assert.match(
  viteConfig,
  /mode === 'development' && env\.VITE_ENABLE_DEVTOOLS === '1' \? \[vueDevTools\(\)\] : \[\]/,
  'Vue 调试面板必须由 VITE_ENABLE_DEVTOOLS=1 显式开启，不能拖慢默认本地预览',
)

console.log('Development runtime performance contract passed: Vue devtools is opt-in')
