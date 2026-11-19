export interface NavItem {
  label: string
  to: string
  icon: string
  badge?: string
}

export interface NavSection {
  label?: string
  items: NavItem[]
}

/** PC 前台主导航 */
export const navSections: NavSection[] = [
  {
    items: [
      // 图标用 heroicons：未激活线性 i-heroicons-xxx，激活填充 i-heroicons-xxx-solid
      { label: '首页', to: '/', icon: 'i-heroicons-home' },
      { label: '类目列表', to: '/categories', icon: 'i-heroicons-squares-2x2' },
      { label: 'AI 工具', to: '/tools', icon: 'i-heroicons-sparkles' },
      { label: '页面分析', to: '/analysis', icon: 'i-heroicons-chart-bar' },
      { label: '作品库', to: '/works', icon: 'i-heroicons-photo' },
    ],
  },
]
