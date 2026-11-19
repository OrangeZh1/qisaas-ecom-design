export const ecom_designWidgets = [
  {
    name: 'pc-sidebar', title: '侧边栏', group: 'PC 全局区域', icon: 'Menu', uses: 1,
    defaultContent: {
      enabled: 1, brand_logo: '', browser_icon: '', brand_link: '/',
      nav_items: [
        { label: '首页', link: '/', icon: 'i-heroicons-home', badge_color: '#ef4444', enabled: 1 },
        { label: '类目列表', link: '/categories', icon: 'i-heroicons-squares-2x2', badge_color: '#ef4444', enabled: 1 },
        { label: 'AI 工具', link: '/tools', icon: 'i-heroicons-sparkles', badge_color: '#ef4444', enabled: 1 },
        { label: '页面分析', link: '/analysis', icon: 'i-heroicons-chart-bar', badge_color: '#ef4444', enabled: 1 },
        { label: '生成历史', link: '/history', icon: 'i-heroicons-clock', badge_color: '#ef4444', enabled: 1 }
      ],
      show_theme: 1
    }
  },
  {
    name: 'pc-hero', title: '首屏创作引导', group: 'PC 业务组件', icon: 'MagicStick', uses: 1,
    defaultContent: {
      enabled: 1, badge_prefix: 'NEW', badge: '图转视频已上新', lead: '从灵感到爆款', title_prefix: 'AI 一键生成',
      words: ['爆款主图', '详情长图', 'SKU 套图', '活动 Banner', '商品短视频'],
      description: '选一个商品类目，AI 帮你完成从主图、详情页到营销素材的整套电商视觉。',
      primary_text: '选类目开工', primary_link: '#pick-category',
      secondary_text: '先看看案例', secondary_link: '#case-wall'
    }
  },
  {
    name: 'pc-stats', title: '实时数据', group: 'PC 业务组件', icon: 'DataAnalysis', uses: 1,
    defaultContent: {
      enabled: 1,
      metric_keys: ['today_tasks', 'creator_users', 'platforms', 'skills'],
      metric_settings: {
        today_tasks: { mode: 'auto', label: '今日创作', value: 0, unit: '项' },
        creator_users: { mode: 'auto', label: '创作用户', value: 0, unit: '人' },
        platforms: { mode: 'auto', label: '启用平台', value: 0, unit: '个' },
        skills: { mode: 'auto', label: '可用 Skill', value: 0, unit: '个' }
      }
    }
  },
  {
    name: 'pc-category-nav', title: '类目导航', group: 'PC 业务组件', icon: 'Menu', uses: 1,
    defaultContent: {
      enabled: 1, eyebrow: 'START WITH CATEGORY', title: '选择类目，开始创作',
      description: '从商品类目出发，自动匹配平台规格和视觉策略', category_codes: [], columns: 5
    }
  },
  {
    name: 'pc-capability-grid', title: '核心能力', group: 'PC 业务组件', icon: 'Grid', uses: 1,
    defaultContent: {
      enabled: 1, eyebrow: 'CORE CAPABILITIES', title: '一站式电商视觉工作流',
      description: '覆盖主图、详情、分析和参考复刻',
      entry_keys: ['main', 'detail', 'analysis', 'replica'],
      entry_settings: {
        main: { image: '/pc/ecom_design/home/entries/main.png', category_code: '' },
        detail: { image: '/pc/ecom_design/home/entries/detail.png', category_code: '' },
        analysis: { image: '/pc/ecom_design/home/entries/analysis.png', category_code: '' },
        replica: { image: '/pc/ecom_design/home/entries/replica.png', category_code: '' }
      },
      columns: 4
    }
  },
  {
    name: 'pc-creation-tools', title: '电商创作工具', group: 'PC 业务组件', icon: 'Tools', uses: 1,
    defaultContent: { enabled: 1, tool_codes: [], limit: 8, columns: 8, show_title: 0 }
  },
  {
    name: 'pc-showcase', title: '精选案例', group: 'PC 业务组件', icon: 'PictureRounded', uses: 1,
    defaultContent: {
      enabled: 1, eyebrow: 'CREATIVE SHOWCASE', title: '精选案例', description: '看看同行的爆款物料怎么做',
      case_types: [], platform_codes: [], display_mode: 'normal', limit: 20, columns: 5
    }
  },
  {
    name: 'pc-image-banner', title: '图片横幅', group: 'PC 通用组件', icon: 'Picture',
    defaultContent: { enabled: 1, image: '', title: '品牌活动标题', subtitle: '填写活动说明', link: '', height: 320, overlay: 35 }
  },
  {
    name: 'pc-image-text', title: '图文内容', group: 'PC 通用组件', icon: 'Postcard',
    defaultContent: {
      enabled: 1, image: '', eyebrow: 'BRAND STORY', title: '图文内容标题', description: '填写图文内容说明。',
      button_text: '了解更多', link: '', image_position: 'left'
    }
  },
  {
    name: 'pc-announcement', title: '公告栏', group: 'PC 通用组件', icon: 'Bell', uses: 1,
    defaultContent: {
      enabled: 1, badge: '平台公告', title: '重要功能与服务动态',
      description: '在这里填写需要向用户说明的活动、维护或功能更新。',
      action_text: '查看详情', link: '', autoplay: 1, interval: 5,
      items: [{
        badge: '平台公告', title: '重要功能与服务动态',
        description: '在这里填写需要向用户说明的活动、维护或功能更新。',
        action_text: '查看详情', link: ''
      }]
    }
  },
  {
    name: 'pc-section-title', title: '区块标题', group: 'PC 通用组件', icon: 'Tickets',
    defaultContent: { enabled: 1, eyebrow: 'FEATURED', title: '区块标题', description: '填写区块说明', align: 'left' }
  },
  {
    name: 'pc-spacer', title: '留白', group: 'PC 通用组件', icon: 'DCaret',
    defaultContent: { enabled: 1, height: 48 }
  },
  {
    name: 'pc-footer', title: '底部品牌区', group: 'PC 全局区域', icon: 'Postcard', uses: 1,
    defaultContent: {
      enabled: 1, brand_logo: '', brand_title: 'Orange · AI 电商设计工作台',
      description: '选好类目一键开工，让每个商品都有爆款的门面。',
      copyright: 'Orange Studio', watermark: 'ORANGE', show_watermark: 1
    }
  }
]

export default ecom_designWidgets
