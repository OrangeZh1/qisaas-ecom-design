import type { Directive, DirectiveBinding } from 'vue'
import { gsap, prefersReducedMotion } from '@/lib/motion'

/** 真实可滚动量：body 高度由 ScrollSmoother 在 refresh 时才写入，挂载窗口期是过期值 */
function realMaxScroll(): number {
  const content = document.getElementById('smooth-content') ?? document.documentElement
  return Math.max(0, content.scrollHeight - window.innerHeight)
}

interface RevealOptions {
  /** 延迟（ms），用于错落 stagger */
  delay?: number
  /** 起始位移 Y（px），默认 16 */
  y?: number
  /** 起始位移 X（px），默认 0 */
  x?: number
  /** 起始缩放，默认 1（不缩放） */
  scale?: number
  /** 时长（ms），默认 700 */
  duration?: number
  /** ScrollTrigger start，默认 'top bottom-=40'（与旧 IO rootMargin -40px 语义一致） */
  start?: string
  /** 子元素错落间隔（ms）：设置后动画目标变为子元素而非容器本身 */
  stagger?: number
  /** 与 stagger 配合的子元素选择器，默认直接子元素 */
  children?: string
}

type RevealValue = RevealOptions | number | undefined

const contexts = new WeakMap<HTMLElement, gsap.Context>()

/**
 * v-reveal —— 元素进入视口时淡入 + 位移缓动（GSAP ScrollTrigger 驱动）。
 * 用法：v-reveal / v-reveal="120" / v-reveal="{ delay: 120, y: 16, x: 0, scale: 1 }"
 * 网格错落：v-reveal="{ stagger: 60 }"（对直接子元素逐个揭示，触发点仍是容器）。
 * 仅用于主文档流（#smooth-content）内的元素；内部 overflow 滚动区勿用（scroller 是窗口）。
 * 与 ScrollSmoother 协同：路由切换后由 refreshMotion() 统一校准触发位置。
 */
export const vReveal: Directive<HTMLElement, RevealValue> = {
  mounted(el, binding: DirectiveBinding<RevealValue>) {
    const opts: RevealOptions =
      typeof binding.value === 'number' ? { delay: binding.value } : (binding.value ?? {})

    // 减少动态效果：保持原样直接可见
    if (prefersReducedMotion()) return

    // stagger 模式：目标换成子元素；子元素为空时退回容器本身
    let targets: HTMLElement | Element[] = el
    if (opts.stagger != null) {
      const children = opts.children
        ? Array.from(el.querySelectorAll(opts.children))
        : Array.from(el.children)
      if (children.length) targets = children
    }

    // 创建时确定性判断，不依赖 ScrollTrigger 对「start 恰好 = 当前滚动位」的边界语义：
    // - 元素已在触发线（视口底 -40px，与旧 IO rootMargin 一致）内 → 立即播放
    // - 触发线不可达（短页不可滚动 / 元素贴近页底）→ 立即播放，否则永久隐藏
    const line = window.innerHeight - 40
    const rect = el.getBoundingClientRect()
    const immediate = rect.top <= line || rect.top + window.scrollY - line > realMaxScroll()

    const ctx = gsap.context(() => {
      // 用 opacity 而非 autoAlpha：待揭示元素保持在 Tab 焦点序列与无障碍树中，
      // 键盘聚焦引发的滚动会自然触发 ScrollTrigger 揭示（visibility:hidden 会把
      // 折叠线以下的交互元素整体移出焦点链，纯键盘用户永远够不到）
      gsap.fromTo(
        targets,
        {
          opacity: 0,
          y: opts.y ?? 16,
          x: opts.x ?? 0,
          scale: opts.scale ?? 1,
        },
        {
          opacity: 1,
          y: 0,
          x: 0,
          scale: 1,
          duration: (opts.duration ?? 700) / 1000,
          delay: (opts.delay ?? 0) / 1000,
          stagger: (opts.stagger ?? 0) / 1000,
          ease: 'brand',
          clearProps: 'transform',
          ...(immediate
            ? {}
            : {
                scrollTrigger: {
                  trigger: el,
                  start: opts.start ?? 'top bottom-=40',
                  once: true,
                  // 挂载后布局变化（字体换入/图片加载/内容增减）可能把触发点
                  // 挤出可滚动范围（页底边缘差几像素永远滚不到）：refresh 时兜底直接播放
                  onRefresh(self) {
                    if (self.start > realMaxScroll()) {
                      self.animation?.play()
                      self.kill()
                    }
                  },
                },
              }),
        },
      )
    })
    contexts.set(el, ctx)
  },
  unmounted(el) {
    contexts.get(el)?.revert()
    contexts.delete(el)
  },
}
