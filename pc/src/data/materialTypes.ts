import type { MaterialType, MaterialTypeCode } from '@/types'

/** 物料 / 任务类型（固定枚举，对应后端 task_type） */
export const materialTypes: MaterialType[] = [
  {
    code: 'main_image',
    name: '商品主图',
    desc: '1:1 标准主图，多角度成套生成',
    icon: 'i-lucide-image',
    kind: 'image',
    route: '/studio/image',
    defaultRatio: '1:1',
  },
  {
    code: 'long_image',
    name: '3:4 长主图',
    desc: '移动端长主图，强化卖点表达',
    icon: 'i-lucide-rectangle-vertical',
    kind: 'image',
    route: '/studio/image',
    defaultRatio: '3:4',
  },
  {
    code: 'detail_page',
    name: '商品详情页',
    desc: '分段拼接的详情长图',
    icon: 'i-lucide-scroll-text',
    kind: 'image',
    route: '/studio/detail',
    defaultRatio: 'slice',
  },
  {
    code: 'sku_image',
    name: 'SKU / 颜色图',
    desc: '一键换色、批量出 SKU 图',
    icon: 'i-lucide-palette',
    kind: 'image',
    route: '/studio/sku',
    defaultRatio: '1:1',
  },
  {
    code: 'size_chart',
    name: '尺码图',
    desc: '尺码表与版型说明图',
    icon: 'i-lucide-ruler',
    kind: 'image',
    route: '/studio/sku',
    defaultRatio: '3:4',
  },
  {
    code: 'param_image',
    name: '参数图',
    desc: '规格参数与细节标注图',
    icon: 'i-lucide-list-checks',
    kind: 'image',
    route: '/studio/sku',
    defaultRatio: '1:1',
  },
  {
    code: 'ad_image',
    name: '直通车 / 推广图',
    desc: '点击率导向的广告创意图',
    icon: 'i-lucide-megaphone',
    kind: 'image',
    route: '/studio/promo',
    defaultRatio: '1:1',
  },
  {
    code: 'banner',
    name: 'Banner',
    desc: '首页楼层 / 横幅广告位',
    icon: 'i-lucide-panel-top',
    kind: 'image',
    route: '/studio/banner',
    defaultRatio: '16:9',
  },
  {
    code: 'campaign',
    name: '活动图',
    desc: '大促 / 节日活动主视觉',
    icon: 'i-lucide-party-popper',
    kind: 'image',
    route: '/studio/banner',
    defaultRatio: '16:9',
  },
  {
    code: 'product_video',
    name: '产品短视频',
    desc: '商品展示与卖点短视频',
    icon: 'i-lucide-video',
    kind: 'video',
    route: '/studio/video',
    defaultRatio: '9:16',
  },
  {
    code: 'viral_video_remix',
    name: '爆款视频复刻',
    desc: '上传参考视频，复刻镜头结构与节奏',
    icon: 'i-lucide-flame',
    kind: 'video',
    route: '/studio/video',
    defaultRatio: '9:16',
  },
  {
    code: 'custom_material',
    name: '自定义物料',
    desc: '自由发挥的通用生成',
    icon: 'i-lucide-wand',
    kind: 'image',
    route: '/studio/image',
    defaultRatio: '1:1',
  },
]

export const materialTypeMap: Record<MaterialTypeCode, MaterialType> = Object.fromEntries(
  materialTypes.map((m) => [m.code, m]),
) as Record<MaterialTypeCode, MaterialType>

export function materialTypesByCodes(codes: MaterialTypeCode[]): MaterialType[] {
  return codes.map((c) => materialTypeMap[c]).filter(Boolean)
}
