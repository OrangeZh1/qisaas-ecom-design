<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { gsap } from '@/lib/motion'

// 首页 hero 背景：顶部橙色光晕（几团模糊橙/琥珀光斑），缓慢漂移 + 轻微缩放呼吸。
// 纯装饰，pointer-events-none，置于内容之下；尊重「减少动态效果」偏好。
const root = ref<HTMLElement | null>(null)
let ctx: gsap.Context | undefined

onMounted(() => {
  if (!root.value) return
  ctx = gsap.context(() => {
    const mm = gsap.matchMedia()
    // reduced-motion 下不启动动画，光斑保持静态
    mm.add('(prefers-reduced-motion: no-preference)', () => {
      gsap.utils.toArray<HTMLElement>('.hero-blob').forEach((el, i) => {
        // 只做上下呼吸 + 轻微缩放，不左右漂移：保持光晕始终左右对称、分布均匀
        gsap.to(el, {
          yPercent: gsap.utils.random(-6, 6),
          scale: gsap.utils.random(0.96, 1.06),
          duration: gsap.utils.random(11, 16),
          ease: 'sine.inOut',
          repeat: -1,
          yoyo: true,
          delay: i * 0.8,
        })
      })
    })
  }, root.value)
})

onUnmounted(() => {
  ctx?.revert()
})
</script>

<template>
  <!-- 背景层必须紧贴首屏顶部；不再给容器添加 ScrollSmoother data-speed，
       否则会在 scrollTop=0 时也产生向下位移，露出一条页面底色。
       呼吸动效仍由 .hero-blob 子元素独立承载。 -->
  <div
    ref="root"
    aria-hidden="true"
    class="pointer-events-none absolute inset-x-0 top-0 -z-10 h-[48rem] overflow-hidden [mask-image:linear-gradient(to_bottom,black_55%,transparent)]"
  >
    <!-- 顶部橙色光晕：左右对称、很浅很柔（中心与两侧同色，两侧等量；仅上下呼吸，不左右漂移）
         大改版：高度/尺寸/浓度整体增强一档，撑起加大后的 hero 垂直节奏 -->
    <div
      class="hero-blob absolute left-1/2 -top-44 size-[48rem] -translate-x-1/2 rounded-full bg-orange-200/15 blur-3xl will-change-transform dark:bg-orange-300/15"
    />
    <div
      class="hero-blob absolute left-1/4 -top-28 size-[32rem] -translate-x-1/2 rounded-full bg-orange-200/12 blur-3xl will-change-transform dark:bg-orange-300/12"
    />
    <div
      class="hero-blob absolute right-1/4 -top-28 size-[32rem] translate-x-1/2 rounded-full bg-orange-200/12 blur-3xl will-change-transform dark:bg-orange-300/12"
    />
  </div>
</template>
