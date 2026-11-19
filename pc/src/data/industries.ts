import type { Industry, PcCategoryGroup } from '@/types'

/** 行业库 */
export const industries: Industry[] = [
  { code: 'apparel', name: '服饰鞋包', icon: 'i-lucide-shirt' },
  { code: 'beauty', name: '美妆个护', icon: 'i-lucide-spray-can' },
  { code: 'digital', name: '3C 数码', icon: 'i-lucide-smartphone' },
  { code: 'home', name: '家居家纺', icon: 'i-lucide-sofa' },
  { code: 'food', name: '食品生鲜', icon: 'i-lucide-utensils' },
  { code: 'mombaby', name: '母婴玩具', icon: 'i-lucide-baby' },
  { code: 'sports', name: '运动户外', icon: 'i-lucide-dumbbell' },
  { code: 'jewelry', name: '珠宝配饰', icon: 'i-lucide-gem' },
  { code: 'bags', name: '箱包皮具', icon: 'i-lucide-briefcase' },
  { code: 'pet', name: '宠物用品', icon: 'i-lucide-paw-print' },
  { code: 'auto', name: '汽车用品', icon: 'i-lucide-car' },
  { code: 'tools', name: '工具五金', icon: 'i-lucide-wrench' },
]

/**
 * public config 接口不可用时仍需展示的 PC 叶子类目。
 * inheritCode 只用于继承宽泛行业的详情段落配置，提交任务时仍使用叶子类目 code。
 */
const fallbackCategoryLeaves: Array<Industry & { inheritCode?: string }> = [
  { code: 'apparel', name: '服饰鞋包', icon: 'i-lucide-shirt', inheritCode: 'apparel' },
  { code: 'watch_jewelry', name: '手表饰品', icon: 'i-lucide-watch', inheritCode: 'jewelry' },
  { code: 'kids', name: '童装童鞋', icon: 'i-lucide-footprints', inheritCode: 'apparel' },
  { code: 'bags', name: '箱包配饰', icon: 'i-lucide-briefcase', inheritCode: 'bags' },
  { code: 'home_living', name: '家居家装', icon: 'i-lucide-sofa', inheritCode: 'home' },
  { code: 'daily', name: '日用百货', icon: 'i-lucide-shopping-basket', inheritCode: 'home' },
  { code: 'home_textile', name: '家纺布艺', icon: 'i-lucide-bed-double', inheritCode: 'home' },
  { code: 'pet', name: '宠物用品', icon: 'i-lucide-cat', inheritCode: 'pet' },
  { code: 'digital', name: '数码电器', icon: 'i-lucide-monitor-smartphone', inheritCode: 'digital' },
  { code: 'office', name: '办公用品', icon: 'i-lucide-file-text', inheritCode: 'digital' },
  { code: 'hardware', name: '五金产品', icon: 'i-lucide-wrench', inheritCode: 'tools' },
  { code: 'auto', name: '汽车用品', icon: 'i-lucide-car', inheritCode: 'auto' },
  { code: 'food_drink', name: '食品饮料', icon: 'i-lucide-cup-soda', inheritCode: 'food' },
  { code: 'fresh', name: '水果生鲜', icon: 'i-lucide-apple', inheritCode: 'food' },
  { code: 'health', name: '医疗健康', icon: 'i-lucide-stethoscope', inheritCode: 'food' },
  { code: 'mombaby', name: '母婴玩具', icon: 'i-lucide-baby', inheritCode: 'mombaby' },
  { code: 'general', name: '通用类目', icon: 'i-lucide-sparkles' },
  { code: 'beauty', name: '美妆个护', icon: 'i-lucide-spray-can', inheritCode: 'beauty' },
  { code: 'sports', name: '运动户外', icon: 'i-lucide-bike', inheritCode: 'sports' },
  { code: 'other', name: '其他类目', icon: 'i-lucide-layout-grid' },
]

/** 合并后台叶子类目与原行业，叶子优先展示，原行业保留为兼容兜底。 */
export function mergeIndustryOptions(remoteIndustries: Industry[] = [], pcCategories: PcCategoryGroup[] = []): Industry[] {
  const broadByCode = new Map<string, Industry>()
  for (const item of industries) broadByCode.set(item.code, item)
  for (const item of remoteIndustries) broadByCode.set(item.code, { ...broadByCode.get(item.code), ...item })

  const remoteLeaves = pcCategories.flatMap((group) => group.children || [])
  const leaves = remoteLeaves.length
    ? remoteLeaves.map((item) => ({
        code: item.code,
        name: item.name,
        icon: item.icon || 'i-lucide-layout-grid',
        inheritCode: item.industry_code || fallbackCategoryLeaves.find((fallback) => fallback.code === item.code)?.inheritCode,
      }))
    : fallbackCategoryLeaves

  const merged: Industry[] = leaves.map(({ inheritCode, ...item }) => ({
    ...item,
    detail_modules: inheritCode ? broadByCode.get(inheritCode)?.detail_modules : undefined,
  }))
  const leafCodes = new Set(merged.map((item) => item.code))
  for (const item of broadByCode.values()) {
    if (!leafCodes.has(item.code)) merged.push(item)
  }
  return merged
}

export const industryOptions: Industry[] = mergeIndustryOptions()

export const industryMap: Record<string, Industry> = Object.fromEntries(
  industries.map((i) => [i.code, i]),
)
