export interface AiTool {
  code: string
  label: string
  desc: string
  icon: string
  /** 点击进入的工作台路由 */
  to: string
}

export const backgroundRemovalTool: AiTool = {
  code: 'background_remove',
  label: 'AI 智能抠图',
  desc: '自动移除图片背景，输出透明 PNG 或 WebP',
  icon: 'i-lucide-scan-line',
  to: '/tools/background-remove',
}

/** AI 工具列表（/tools 页面 + 首页快捷区共用） */
export const aiTools: AiTool[] = [
  {
    code: 'main_image',
    label: '商品主图生成',
    desc: '标准主图与多角度商品套图',
    icon: 'i-lucide-image',
    to: '/studio/image',
  },
  {
    code: 'long_image',
    label: '3:4 长主图生成',
    desc: '移动端长主图与卖点强化',
    icon: 'i-lucide-rectangle-vertical',
    to: '/studio/image',
  },
  {
    code: 'detail_page',
    label: '详情页分段生成',
    desc: '分段生成并拼接详情长图',
    icon: 'i-lucide-scroll-text',
    to: '/studio/detail',
  },
  {
    code: 'sku_image',
    label: 'SKU 换色',
    desc: '一键换色并批量生成 SKU 图',
    icon: 'i-lucide-palette',
    to: '/studio/sku',
  },
  {
    code: 'size_chart',
    label: '尺码图生成',
    desc: '生成尺码表与版型说明图',
    icon: 'i-lucide-ruler',
    to: '/studio/sku',
  },
  {
    code: 'param_image',
    label: '参数图生成',
    desc: '生成规格参数与细节标注图',
    icon: 'i-lucide-list-checks',
    to: '/studio/sku',
  },
  backgroundRemovalTool,
  {
    code: 'custom_material',
    label: '背景替换',
    desc: '抠图换背景与通用商品修图',
    icon: 'i-lucide-wand-sparkles',
    to: '/studio/image',
  },
  {
    code: 'ad_image',
    label: '推广图生成',
    desc: '点击率导向的电商广告创意图',
    icon: 'i-lucide-megaphone',
    to: '/studio/promo',
  },
  {
    code: 'banner',
    label: '活动 Banner',
    desc: '活动与大促横幅主视觉',
    icon: 'i-lucide-panel-top',
    to: '/studio/banner',
  },
  {
    code: 'product_video',
    label: '商品视频',
    desc: '商品展示与卖点短视频',
    icon: 'i-lucide-video',
    to: '/studio/video',
  },
  {
    code: 'viral_video_remix',
    label: '爆款视频复刻',
    desc: '上传参考视频，复刻镜头结构与节奏',
    icon: 'i-lucide-flame',
    to: '/studio/video?material_type=viral_video_remix',
  },
]
