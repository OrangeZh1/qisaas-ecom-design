import { gsap } from 'gsap'
import { ScrollTrigger } from 'gsap/ScrollTrigger'
import { ScrollSmoother } from 'gsap/ScrollSmoother'
import { ScrollToPlugin } from 'gsap/ScrollToPlugin'
import { Flip } from 'gsap/Flip'
import { SplitText } from 'gsap/SplitText'
import { CustomEase } from 'gsap/CustomEase'

// 全局注册一次（本模块是唯一入口，组件一律从这里 import gsap）
gsap.registerPlugin(ScrollTrigger, ScrollSmoother, ScrollToPlugin, Flip, SplitText, CustomEase)

// 品牌缓动：与全站 CSS 过渡同一条曲线 cubic-bezier(0.16,1,0.3,1)，动效语言统一
CustomEase.create('brand', '0.16,1,0.3,1')
gsap.defaults({ ease: 'brand', duration: 0.6 })

/** 是否偏好减少动态效果（每次调用即时读取，响应系统切换） */
export function prefersReducedMotion(): boolean {
  return window.matchMedia('(prefers-reduced-motion: reduce)').matches
}

// —— ScrollSmoother 单例 ——
// 仅在窗口滚动布局（App.vue 的 #smooth-wrapper/#smooth-content）就绪后创建。
let smoother: ScrollSmoother | null = null

export function createSmoother(): ScrollSmoother | null {
  if (smoother || prefersReducedMotion()) return smoother
  smoother = ScrollSmoother.create({
    wrapper: '#smooth-wrapper',
    content: '#smooth-content',
    smooth: 1,
    // 触屏保持原生手感，不做惯性接管
    smoothTouch: false,
    // 解析 data-speed / data-lag 视差属性
    effects: true,
  })
  return smoother
}

export function getSmoother(): ScrollSmoother | null {
  return smoother
}

export function killSmoother() {
  smoother?.kill()
  smoother = null
}

/** 立即滚动到指定位置（无平滑），用于路由切换归顶/恢复历史位置 */
export function scrollTopImmediate(top = 0) {
  if (smoother) smoother.scrollTop(top)
  else window.scrollTo(0, top)
}

/** 平滑滚动到目标（元素/选择器/像素值）；reduced-motion 下瞬时定位 */
export function scrollTo(target: string | number | Element, offsetY = 0) {
  if (smoother) {
    smoother.scrollTo(target, true, `top ${offsetY}px`)
  } else if (prefersReducedMotion()) {
    if (typeof target === 'number') window.scrollTo(0, target)
    else {
      const el = typeof target === 'string' ? document.querySelector(target) : target
      el?.scrollIntoView({ block: 'start' })
    }
  } else {
    gsap.to(window, { scrollTo: { y: target, offsetY }, duration: 0.8 })
  }
}

// —— 路由历史滚动位置（后退/前进恢复，前进导航归顶） ——
// router.scrollBehavior 把 savedPosition 存进来并返回 false（不做原生滚动），
// App.vue 的页面进场钩子在正确时机用 scrollTopImmediate 落位。
let pendingScrollTop = 0

export function setPendingScrollTop(top: number) {
  pendingScrollTop = top
}

export function consumePendingScrollTop(): number {
  const top = pendingScrollTop
  pendingScrollTop = 0
  return top
}

/** SplitText 等依赖字体度量的动效须在字体就绪后创建（Inter 走 Google Fonts swap） */
export function fontsReady(): Promise<unknown> {
  return document.fonts?.ready ?? Promise.resolve()
}

/**
 * 路由切换后调用：重新解析新页面里的 data-speed/data-lag，并刷新所有 ScrollTrigger。
 * ScrollSmoother 的 effects 只在创建时解析一次，动态挂载的节点需要手动补解析；
 * 上一页已卸载节点上的 effect 不归任何组件清理，先杀掉防止跨路由往返累积。
 */
export function refreshMotion() {
  if (smoother) {
    for (const t of smoother.effects()) {
      const el = t.trigger as Element | null
      if (el && !el.isConnected) t.kill()
    }
    smoother.effects('[data-speed], [data-lag]')
  }
  ScrollTrigger.refresh()
}

// 开发环境暴露到 window，便于在浏览器控制台/自动化脚本里诊断 trigger 状态
if (import.meta.env.DEV) {
  ;(window as unknown as Record<string, unknown>).__ST__ = ScrollTrigger
}

export { gsap, ScrollTrigger, ScrollSmoother, Flip, SplitText }
