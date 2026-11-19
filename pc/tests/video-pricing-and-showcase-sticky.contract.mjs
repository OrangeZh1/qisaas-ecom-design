import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { dirname, resolve } from 'node:path'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const studio = readFileSync(resolve(root, 'src/components/studio/GenerationStudio.vue'), 'utf8')
const detail = readFileSync(resolve(root, 'src/views/ShowcaseDetailView.vue'), 'utf8')
const service = readFileSync(resolve(root, 'src/services/ecomDesign.ts'), 'utf8')
const styles = readFileSync(resolve(root, 'src/data/styles.ts'), 'utf8')

assertIncludes(studio, 'videoCreditRules', '视频工作台未使用后台组合售价')
assertIncludes(studio, 'videoQualityItems', '视频工作台缺少清晰度选项')
assertIncludes(studio, 'videoDurationItems', '视频工作台缺少按清晰度过滤的时长选项')
assertIncludes(studio, "resolution: activeMode.value === 'video' ? videoQuality.value", '视频提交未携带后台授权清晰度')
assertIncludes(studio, "duration: activeMode.value === 'video' ? Number(videoDuration.value)", '视频提交未携带后台授权时长')
assertNotIncludes(studio, 'video_style_code', '视频工作台仍提交无后台配置来源的视频风格')
assertNotIncludes(studio, 'currentVideoStyle', '视频工作台仍从静态风格推导清晰度')
assertIncludes(service, 'video_credit_rules?', '公开场景类型缺少组合售价规则')
assertNotIncludes(service, 'video_styles', '公开配置类型仍暴露视频风格')
assertNotIncludes(styles, 'videoStyles', 'PC 仍保留静态视频风格默认数据')

assertIncludes(detail, "window.matchMedia('(min-width: 1024px)')", '案例详情没有仅在桌面启用跟随')
assertIncludes(detail, 'ScrollTrigger.create({', '案例详情未创建平滑滚动兼容的跟随逻辑')
assertIncludes(detail, 'endTrigger: grid', '案例详情跟随未在内容网格末端停止')
assertIncludes(detail, 'pinSpacing: false', '案例详情跟随会错误挤占右栏布局')
assertIncludes(detail, 'destroyAsidePin()', '案例详情卸载时未清理跟随实例')
assertNotIncludes(detail, 'lg:sticky lg:top-24', '案例详情仍依赖会被 ScrollSmoother transform 破坏的 CSS sticky')

console.log('Video pricing and showcase sticky contracts passed')

function assertIncludes(source, value, message) {
  if (!source.includes(value)) throw new Error(`${message}: ${value}`)
}

function assertNotIncludes(source, value, message) {
  if (source.includes(value)) throw new Error(`${message}: ${value}`)
}
