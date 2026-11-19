import type { RatioSpec } from '@/types'

/** 通用图片比例规格库 */
export const imageRatios: RatioSpec[] = [
  {
    ratio: '1:1',
    scene: '通用商品主图',
    kind: 'image',
    sizes: ['800×800', '1000×1000', '1600×1600', '2000×2000', '2048×2048'],
  },
  {
    ratio: '3:4',
    scene: '长主图 / 移动端主图',
    kind: 'image',
    sizes: ['750×1000', '900×1200', '1080×1440'],
  },
  { ratio: '2:3', scene: '商品长图 / 独立站', kind: 'image', sizes: ['800×1200', '1700×2550'] },
  { ratio: '4:3', scene: '横版商品展示', kind: 'image', sizes: ['1200×900', '3000×2250'] },
  { ratio: '4:5', scene: '社媒竖图', kind: 'image', sizes: ['1080×1350'] },
  { ratio: '16:9', scene: 'Banner / 首页活动图', kind: 'image', sizes: ['1920×1080', '1920×650'] },
  { ratio: '3:1', scene: '宽幅 Banner', kind: 'image', sizes: ['1920×640', '1920×420'] },
  {
    ratio: 'slice',
    scene: '详情页切片（固定宽，高可变）',
    kind: 'image',
    sizes: ['750 宽', '790 宽'],
  },
]

/** 通用视频比例规格库 */
export const videoRatios: RatioSpec[] = [
  { ratio: '9:16', scene: '短视频 / 直播电商', kind: 'video', sizes: ['1080×1920'] },
  { ratio: '16:9', scene: '商品视频 / 横版视频', kind: 'video', sizes: ['1280×720', '1920×1080'] },
  { ratio: '1:1', scene: '方形视频', kind: 'video', sizes: ['800×800', '1080×1080'] },
  { ratio: '3:4', scene: '商品展示竖版', kind: 'video', sizes: ['900×1200', '1080×1440'] },
]

export const ratioMap: Record<string, RatioSpec> = Object.fromEntries(
  [...imageRatios, ...videoRatios].map((r) => [`${r.kind}:${r.ratio}`, r]),
)

export function ratiosFor(kind: 'image' | 'video'): RatioSpec[] {
  return kind === 'video' ? videoRatios : imageRatios
}
