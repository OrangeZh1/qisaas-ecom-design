import type { DetailSegment, SellingPoint } from '@/types'

/** 详情页默认段落预设（后台可配置） */
export const detailSegments: DetailSegment[] = [
  { code: 'hero', name: '首屏卖点', icon: 'i-lucide-star', enabled: true },
  { code: 'scene', name: '产品场景', icon: 'i-lucide-mountain', enabled: true },
  { code: 'advantage', name: '核心优势', icon: 'i-lucide-badge-check', enabled: true },
  { code: 'params', name: '参数规格', icon: 'i-lucide-list-checks', enabled: true },
  { code: 'material', name: '材质工艺', icon: 'i-lucide-layers', enabled: false },
  { code: 'size', name: '尺寸说明', icon: 'i-lucide-ruler', enabled: false },
  { code: 'sku', name: 'SKU 对比', icon: 'i-lucide-grid-2x2', enabled: true },
  { code: 'steps', name: '使用步骤', icon: 'i-lucide-footprints', enabled: false },
  { code: 'package', name: '包装清单', icon: 'i-lucide-package', enabled: false },
  { code: 'service', name: '售后保障', icon: 'i-lucide-shield-check', enabled: true },
  { code: 'related', name: '关联推荐', icon: 'i-lucide-shapes', enabled: false },
]

/** 常用卖点标签 */
export const sellingPoints: SellingPoint[] = [
  { code: 'new', label: '新品视觉', description: '营造清新前沿的新品首发感，通过留白、光影与层次突出商品首次亮相。' },
  { code: 'hot', label: '主视觉', description: '让商品成为唯一视觉核心，增强主体占比、层次与聚焦效果。' },
  { code: 'discount', label: '活动氛围', description: '通过醒目配色、动势构图与促销版式营造活动感，仅使用你提供的真实活动信息。' },
  { code: 'quality', label: '高清质感', description: '强化清晰度、材质纹理、边缘细节与商业摄影质感。' },
  { code: 'free_ship', label: '干净背景', description: '使用简洁、低干扰背景和留白突出商品；不代表包邮或物流承诺。' },
  { code: 'eco', label: '材质细节', description: '用近景和细节光影突出真实材质、纹理与表面工艺。' },
  { code: 'handmade', label: '手作工艺', description: '突出可见的工艺细节、制作痕迹与手作温度。' },
  { code: 'gift', label: '礼盒场景', description: '采用礼盒陈列、精致包装与送礼氛围，仅使用真实包装和节日信息。' },
  { code: 'warranty', label: '信息图标', description: '为你已提供的真实信息预留“图标＋短文案”版式；只规划信息层级，不虚构认证、参数或保障，也不保证 AI 文字完全准确。' },
  { code: 'trend', label: '潮流风格', description: '使用流行配色、构图与视觉元素提升时尚感，不复制受保护品牌设计。' },
]

/** 默认负面提示词预设 */
export const negativePresets: string[] = [
  '低分辨率',
  '模糊',
  '变形',
  '多余文字',
  '错误水印',
  '畸变手指',
  '杂乱背景',
]
