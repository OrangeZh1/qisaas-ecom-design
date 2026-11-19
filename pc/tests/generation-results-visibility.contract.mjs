import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { dirname, resolve } from 'node:path'

const here = dirname(fileURLToPath(import.meta.url))
const studio = readFileSync(resolve(here, '../src/components/studio/GenerationStudio.vue'), 'utf8')
const animationStart = studio.indexOf('function ensureResultVisibility()')
const animationEnd = studio.indexOf('// 比例切换', animationStart)

assert.ok(animationStart >= 0 && animationEnd > animationStart, '未找到作品结果可见性保障代码')

const resultAnimation = studio.slice(animationStart, animationEnd)
assert.match(
  resultAnimation,
  /results\.value\.map\(\(item\) => `\$\{item\.id\}:\$\{item\.file_url\}`\)\.join\('\|'\)/,
  '结果可见性仍只监听数量，无法覆盖相同数量的任务切换',
)
assert.match(
  resultAnimation,
  /gsap\.killTweensOf\(targets\)/,
  '结果渲染后未终止可能残留在画布或卡片上的补间',
)
assert.match(
  resultAnimation,
  /target\.style\.removeProperty\('opacity'\)[\s\S]*target\.style\.removeProperty\('visibility'\)[\s\S]*target\.style\.removeProperty\('transform'\)/,
  '结果渲染后未同步清除画布与卡片残留的隐藏样式',
)
assert.doesNotMatch(resultAnimation, /gsap\.from\(cards/, '异步结果节点仍依赖可能被浏览器暂停的入场补间')
assert.match(studio, /\.generation-results-grid,[\s\S]*\.generation-result-card\s*\{[\s\S]*opacity:\s*1\s*!important;[\s\S]*visibility:\s*visible\s*!important;/, '结果网格缺少最终可见性兜底')
assert.doesNotMatch(studio, /\{ y: 16, autoAlpha: 0, duration: 0\.5, immediateRender: true, clearProps: 'transform' \}/, '结果画布本身仍可能因入场透明度补间中断而隐藏')

console.log('Generation result visibility contract passed: completed works stay immediately visible')
