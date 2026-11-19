export interface PcHomeWidget {
  name: string
  title: string
  content: Record<string, unknown>
  styles: Record<string, unknown>
}

export interface PcHomeDecoration {
  data: PcHomeWidget[]
  meta: Array<{ name: string; title?: string; content: Record<string, unknown> }>
}

export const PC_HOME_WIDGET_NAMES = new Set([
  'pc-sidebar', 'pc-footer',
  'pc-hero', 'pc-stats', 'pc-category-nav', 'pc-capability-grid', 'pc-creation-tools', 'pc-skill-tools', 'pc-showcase',
  'pc-image-banner', 'pc-image-text', 'pc-announcement', 'pc-section-title', 'pc-spacer',
])

export const PC_HOME_STAT_DEFINITIONS = [
  { key: 'today_tasks', label: '今日创作', unit: '项' },
  { key: 'creator_users', label: '创作用户', unit: '人' },
  { key: 'platforms', label: '启用平台', unit: '个' },
  { key: 'skills', label: '可用 Skill', unit: '个' },
] as const

const defaultPcHomeStatSettings = () => Object.fromEntries(
  PC_HOME_STAT_DEFINITIONS.map((item) => [item.key, { mode: 'auto', label: item.label, value: 0, unit: item.unit }]),
)

export const DEFAULT_PC_HOME_DECORATION: PcHomeDecoration = {
  data: [
    { name: 'pc-sidebar', title: '侧边栏', content: { enabled: 1, brand_logo: '', browser_icon: '', brand_link: '/', nav_items: [
      { label: '首页', link: '/', icon: 'i-heroicons-home', badge_color: '#ef4444', enabled: 1 },
      { label: '类目列表', link: '/categories', icon: 'i-heroicons-squares-2x2', badge_color: '#ef4444', enabled: 1 },
      { label: 'AI 工具', link: '/tools', icon: 'i-heroicons-sparkles', badge_color: '#ef4444', enabled: 1 },
      { label: '页面分析', link: '/analysis', icon: 'i-heroicons-chart-bar', badge_color: '#ef4444', enabled: 1 },
      { label: '作品库', link: '/works', icon: 'i-heroicons-photo', badge_color: '#ef4444', enabled: 1 },
    ], show_theme: 1 }, styles: {} },
    { name: 'pc-hero', title: '首屏创作引导', content: { enabled: 1, badge_prefix: 'NEW', badge: '图转视频已上新', lead: '从灵感到爆款', title_prefix: 'AI 一键生成', words: ['爆款主图', '详情长图', 'SKU 套图', '活动 Banner', '商品短视频'], description: '主图 · 详情页 · SKU · 推广图 · 短视频，选好类目一键开工，最快 8 秒出第一张图。', primary_text: '选类目开工', primary_link: '#pick-category', secondary_text: '先看看案例', secondary_link: '#case-wall' }, styles: {} },
    { name: 'pc-stats', title: '实时数据', content: { enabled: 1, metric_keys: PC_HOME_STAT_DEFINITIONS.map((item) => item.key), metric_settings: defaultPcHomeStatSettings() }, styles: {} },
    { name: 'pc-category-nav', title: '类目导航', content: { enabled: 1, eyebrow: '开工 · PICK A CATEGORY', title: '选择类目开始创作', description: '悬停查看子类目，点击进入专属工作区', category_codes: [], columns: 5 }, styles: {} },
    { name: 'pc-capability-grid', title: '核心能力', content: { enabled: 1, eyebrow: '生产线 · AI STUDIO', title: 'AI 核心能力', description: '主图、详情、分析、复刻，上架物料一次备齐', entry_keys: ['main', 'detail', 'analysis', 'replica'], entry_settings: { main: { image: '/pc/ecom_design/home/entries/main.png', category_code: '' }, detail: { image: '/pc/ecom_design/home/entries/detail.png', category_code: '' }, analysis: { image: '/pc/ecom_design/home/entries/analysis.png', category_code: '' }, replica: { image: '/pc/ecom_design/home/entries/replica.png', category_code: '' } }, columns: 4 }, styles: {} },
    { name: 'pc-creation-tools', title: '电商创作工具', content: { enabled: 1, tool_codes: [], limit: 8, columns: 8, show_title: 0 }, styles: {} },
    { name: 'pc-showcase', title: '精选案例', content: { enabled: 1, eyebrow: '灵感墙 · SHOWCASE', title: '精选案例', description: '看看同行的爆款物料怎么做', case_types: [], platform_codes: [], display_mode: 'normal', limit: 20, columns: 5 }, styles: {} },
    { name: 'pc-footer', title: '底部品牌区', content: { enabled: 1, brand_logo: '', brand_title: 'Orange · AI 电商设计工作台', description: '选好类目一键开工，让每个商品都有爆款的门面。', copyright: 'Orange Studio', watermark: 'ORANGE', show_watermark: 1 }, styles: {} },
  ],
  meta: [{ name: 'page-meta', title: '页面设置', content: { background: 'default', content_width: 1280, section_gap: 'normal' } }],
}

export function cloneDefaultPcHomeDecoration(): PcHomeDecoration {
  return JSON.parse(JSON.stringify(DEFAULT_PC_HOME_DECORATION))
}

export function normalizePcHomeDecoration(input: unknown): PcHomeDecoration | null {
  if (!input || typeof input !== 'object') return null
  const raw = input as Record<string, unknown>
  const parse = (value: unknown): unknown => {
    if (typeof value !== 'string') return value
    try { return JSON.parse(value) } catch { return null }
  }
  const data = parse(raw.data)
  const meta = parse(raw.meta)
  if (!Array.isArray(data) || !Array.isArray(meta) || data.length > 50) return null
  const widgets = data
    .filter((item): item is Record<string, unknown> => Boolean(item && typeof item === 'object' && PC_HOME_WIDGET_NAMES.has(String((item as Record<string, unknown>).name))))
    .map((item) => {
      const legacyTools = String(item.name) === 'pc-skill-tools'
      const content: Record<string, unknown> = item.content && typeof item.content === 'object' && !Array.isArray(item.content)
        ? { ...item.content as Record<string, unknown> }
        : {}
      if (legacyTools) {
        content.tool_codes = Array.isArray(content.tool_codes) ? content.tool_codes : []
        delete content.skill_codes
      }
      if (String(item.name) === 'pc-sidebar' && Array.isArray(content.nav_items)) {
        delete content.show_login
        content.nav_items = content.nav_items
          .map((navItem: unknown) => {
            if (!navItem || typeof navItem !== 'object' || Array.isArray(navItem)) return navItem
            const entry = navItem as Record<string, unknown>
            const legacyWorksEntry = (String(entry.label) === '生成历史' && ['/exports', '/history'].includes(String(entry.link)))
              || String(entry.link) === '/exports'
            if (!legacyWorksEntry) return entry
            const linkMeta = entry.link_meta && typeof entry.link_meta === 'object' && !Array.isArray(entry.link_meta)
              ? { ...entry.link_meta as Record<string, unknown>, path: '/works', url: '/works' }
              : entry.link_meta
            return { ...entry, label: '作品库', link: '/works', icon: String(entry.icon || 'i-heroicons-photo'), ...(linkMeta ? { link_meta: linkMeta } : {}) }
          })
          .filter((navItem: unknown) => {
            if (!navItem || typeof navItem !== 'object' || Array.isArray(navItem)) return true
            return String((navItem as Record<string, unknown>).link) !== '/exports'
          })
          .map((navItem: unknown) => {
            if (!navItem || typeof navItem !== 'object') return navItem
            const entry = navItem as Record<string, unknown>
            return { ...entry, badge_color: String(entry.badge_color || '#ef4444') }
          })
      }
      if (String(item.name) === 'pc-hero' && content.badge_prefix === undefined) content.badge_prefix = 'NEW'
      if (String(item.name) === 'pc-stats') {
        const allowedKeys = new Set(PC_HOME_STAT_DEFINITIONS.map((entry) => entry.key))
        content.metric_keys = Array.isArray(content.metric_keys)
          ? [...new Set(content.metric_keys.map(String).filter((key) => allowedKeys.has(key as typeof PC_HOME_STAT_DEFINITIONS[number]['key'])))].slice(0, 4)
          : PC_HOME_STAT_DEFINITIONS.map((entry) => entry.key)
        const rawSettings = content.metric_settings && typeof content.metric_settings === 'object' && !Array.isArray(content.metric_settings)
          ? content.metric_settings as Record<string, unknown>
          : {}
        content.metric_settings = Object.fromEntries(PC_HOME_STAT_DEFINITIONS.map((definition) => {
          const raw = rawSettings[definition.key]
          const setting = raw && typeof raw === 'object' && !Array.isArray(raw) ? raw as Record<string, unknown> : {}
          const customValue = Number(setting.value)
          return [definition.key, {
            mode: setting.mode === 'custom' ? 'custom' : 'auto',
            label: String(setting.label || definition.label).trim().slice(0, 24) || definition.label,
            value: Number.isFinite(customValue) ? Math.max(0, Math.min(999999999, Math.round(customValue))) : 0,
            unit: typeof setting.unit === 'string' ? setting.unit.trim().slice(0, 8) : definition.unit,
          }]
        }))
      }
      if (String(item.name) === 'pc-showcase') {
        content.display_mode = content.display_mode === 'waterfall' ? 'waterfall' : 'normal'
      }
      if (String(item.name) === 'pc-announcement') {
        const announcementItems = Array.isArray(content.items) && content.items.length
          ? content.items
          : [{
              badge: content.badge,
              title: content.title,
              description: content.description,
              action_text: content.action_text,
              link: content.link,
              link_meta: content.link_meta,
            }]
        const normalizedItems = announcementItems.slice(0, 8).map((entry: unknown) => {
          const item = entry && typeof entry === 'object' && !Array.isArray(entry) ? entry as Record<string, unknown> : {}
          return {
            badge: String(item.badge || '平台公告'),
            title: String(item.title || '重要功能与服务动态'),
            description: String(item.description || ''),
            action_text: String(item.action_text || ''),
            link: String(item.link || ''),
            ...(item.link_meta && typeof item.link_meta === 'object' && !Array.isArray(item.link_meta)
              ? { link_meta: { ...item.link_meta as Record<string, unknown> } }
              : {}),
          }
        })
        content.items = normalizedItems
        content.autoplay = Number(content.autoplay ?? 1) === 0 ? 0 : 1
        content.interval = Math.max(3, Math.min(15, Number(content.interval || 5)))
        Object.assign(content, normalizedItems[0])
        delete content.tone
      }
      const normalizedName = legacyTools ? 'pc-creation-tools' : String(item.name)
      return {
        name: normalizedName,
        title: legacyTools ? '电商创作工具' : (normalizedName === 'pc-announcement' ? '公告栏' : String(item.title || '')),
        content,
        styles: item.styles && typeof item.styles === 'object' && !Array.isArray(item.styles)
          ? item.styles as Record<string, unknown>
          : {},
      }
    })
  const normalizedMeta = meta
    .filter((item): item is Record<string, unknown> => Boolean(item && typeof item === 'object' && !Array.isArray(item)))
    .map((item) => ({
      name: String(item.name || ''),
      ...(item.title ? { title: String(item.title) } : {}),
      content: item.content && typeof item.content === 'object' && !Array.isArray(item.content)
        ? item.content as Record<string, unknown>
        : {},
    }))
    .filter((item) => Boolean(item.name))
  return { data: widgets, meta: normalizedMeta }
}
