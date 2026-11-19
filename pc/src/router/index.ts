import { createRouter } from 'vue-router'
import { gsap, prefersReducedMotion, setPendingScrollTop } from '@/lib/motion'
import { createQueryHistory } from './queryHistory'

function runtimeRouterBase(): string {
  const tenantMatch = window.location.pathname.match(/^\/pc\/ecom_design\/([a-zA-Z0-9_]{1,32})(?:\/|$)/)
  return tenantMatch ? `/pc/ecom_design/${tenantMatch[1]}/` : import.meta.env.BASE_URL
}

const router = createRouter({
  history: createQueryHistory(runtimeRouterBase()),
  // 滚动落位由 App.vue 页面过渡接管（ScrollSmoother 下需 smoother.scrollTop()，
  // 原生 scrollBehavior 会与平滑滚动产生二次动画）。注意 scrollBehavior 回调在
  // nextTick 之后才执行，晚于页面 @enter 钩子——目标位置改在 afterEach 里记录。
  scrollBehavior: () => false,
  routes: [
    { path: '/', name: 'home', component: () => import('@/views/HomeView.vue') },
    {
      path: '/categories',
      name: 'categories',
      component: () => import('@/views/CategoriesView.vue'),
    },
    { path: '/tools', name: 'tools', component: () => import('@/views/ToolsView.vue') },
    {
      path: '/tools/background-remove',
      name: 'background-remove',
      component: () => import('@/views/BackgroundRemovalView.vue'),
    },
    {
      path: '/tools/ai-fashion',
      name: 'ai-fashion',
      component: () => import('@/views/AiFashionView.vue'),
    },
    { path: '/analysis', name: 'analysis', component: () => import('@/views/AnalysisView.vue') },
    {
      path: '/cases/:code',
      name: 'case-detail',
      component: () => import('@/views/ShowcaseDetailView.vue'),
    },
    {
      path: '/studio/image',
      name: 'studio-image',
      component: () => import('@/views/studio/ImageStudioView.vue'),
    },
    {
      path: '/studio/detail',
      name: 'studio-detail',
      component: () => import('@/views/studio/DetailStudioView.vue'),
    },
    {
      path: '/studio/sku',
      name: 'studio-sku',
      component: () => import('@/views/studio/SkuStudioView.vue'),
    },
    {
      path: '/studio/promo',
      name: 'studio-promo',
      component: () => import('@/views/studio/PromoStudioView.vue'),
    },
    {
      path: '/studio/banner',
      name: 'studio-banner',
      component: () => import('@/views/studio/BannerStudioView.vue'),
    },
    {
      path: '/studio/video',
      name: 'studio-video',
      component: () => import('@/views/studio/VideoStudioView.vue'),
    },
    {
      path: '/studio/replica',
      name: 'studio-replica',
      component: () => import('@/views/studio/ReplicaStudioView.vue'),
    },
    { path: '/works', name: 'generation-history', component: () => import('@/views/GenerationHistoryView.vue') },
    {
      path: '/works/:id(\\d+)',
      name: 'generation-detail',
      component: () => import('@/views/GenerationDetailView.vue'),
    },
    { path: '/history', redirect: '/works' },
    { path: '/history/:id(\\d+)', redirect: (to) => `/works/${String(to.params.id)}` },
    {
      path: '/account/balance',
      name: 'account-balance',
      component: () => import('@/views/AccountAssetDetailView.vue'),
      props: { assetType: 'balance' },
    },
    {
      path: '/account/credits',
      name: 'account-credits',
      component: () => import('@/views/AccountAssetDetailView.vue'),
      props: { assetType: 'credit' },
    },
    { path: '/account', name: 'account', component: () => import('@/views/AccountView.vue') },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

// 页面离场动画：放在导航守卫里顺序编排（播完淡出再放行导航），不依赖
// <Transition mode="out-in"> —— 其内部 afterLeave 状态机与 RouterView 插槽 +
// vnode 子节点组合下不可靠（实测 out-in 未生效、离开工作室后新页面永不渲染）。
// 进场仍由 App.vue 的 Transition @enter 驱动（此时旧页已卸载，直接替换挂载）。
router.beforeEach(async (to, from) => {
  if (!from.matched.length || prefersReducedMotion()) return
  // 查询参数或锚点变化会复用当前页面组件，不会触发 RouterView 的进场动画。
  // 此时若执行离场淡出，页面会永久保持透明（微信登录回调清理参数时尤为明显）。
  if (to.path === from.path) return
  const el = document.querySelector('#smooth-content main > :first-child')
  if (!el) return
  await gsap.to(el, { autoAlpha: 0, y: -10, duration: 0.22, ease: 'power2.in', overwrite: true })
})

// 后退/前进的滚动位置恢复：vue-router 在离开历史条目时把滚动位置写入
// history.state.scroll，popstate 回到该条目时可读到；前进导航为空 → 归顶。
// afterEach 同步于导航确认、先于新页面渲染与 @enter，保证「先记录、后消费」。
router.afterEach(() => {
  const scroll = router.options.history.state?.scroll as { top?: number } | null | undefined
  setPendingScrollTop(typeof scroll?.top === 'number' ? scroll.top : 0)
})

export default router
