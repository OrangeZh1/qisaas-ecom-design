import type { Category, CategoryGroup } from '@/types'

/**
 * 首页「选择类目开启创作」类目库。
 * 点击类目即进入对应的类目专属工作区（预选关联行业）。
 */
export const categories: Category[] = [
  { code: 'general', name: '通用类目', desc: '支持所有全品类商品', icon: 'i-lucide-sparkles' },
  {
    code: 'home_living',
    name: '家居家装',
    desc: '灯饰 / 建材 / 家具',
    icon: 'i-lucide-sofa',
    industry: 'home',
  },
  { code: 'daily', name: '日用百货', desc: '餐厨 / 收纳 / 清洁', icon: 'i-lucide-shopping-basket' },
  {
    code: 'apparel',
    name: '服饰鞋包',
    desc: '男装 / 女装 / 内衣',
    icon: 'i-lucide-shirt',
    industry: 'apparel',
  },
  {
    code: 'watch_jewelry',
    name: '手表饰品',
    desc: '腕表 / 首饰 / 珠宝',
    icon: 'i-lucide-watch',
    industry: 'jewelry',
  },
  {
    code: 'mombaby',
    name: '母婴玩具',
    desc: '奶粉 / 辅食 / 玩具',
    icon: 'i-lucide-baby',
    industry: 'mombaby',
  },
  {
    code: 'pet',
    name: '宠物用品',
    desc: '猫粮 / 狗粮 / 宠医',
    icon: 'i-lucide-cat',
    industry: 'pet',
  },
  {
    code: 'digital',
    name: '数码电器',
    desc: '手机 / 电脑 / 耳机',
    icon: 'i-lucide-monitor-smartphone',
    industry: 'digital',
  },
  {
    code: 'sports',
    name: '运动户外',
    desc: '户外 / 健身 / 骑行',
    icon: 'i-lucide-bike',
    industry: 'sports',
  },
  {
    code: 'food_drink',
    name: '食品饮料',
    desc: '零食 / 咖啡 / 酒类',
    icon: 'i-lucide-cup-soda',
    industry: 'food',
  },
  { code: 'health', name: '医疗健康', desc: '药品 / 滋补 / 器械', icon: 'i-lucide-stethoscope' },
  {
    code: 'auto',
    name: '汽车用品',
    desc: '汽配 / 美容 / 改装',
    icon: 'i-lucide-car',
    industry: 'auto',
  },
  {
    code: 'beauty',
    name: '美妆个护',
    desc: '护肤 / 彩妆 / 香水',
    icon: 'i-lucide-spray-can',
    industry: 'beauty',
  },
  {
    code: 'kids',
    name: '童装童鞋',
    desc: '童装 / 童鞋 / 亲子',
    icon: 'i-lucide-footprints',
    industry: 'apparel',
  },
  {
    code: 'home_textile',
    name: '家纺布艺',
    desc: '床品 / 窗帘 / 地毯',
    icon: 'i-lucide-bed-double',
    industry: 'home',
  },
  { code: 'office', name: '办公用品', desc: '耗材 / 纸张 / 桌椅', icon: 'i-lucide-file-text' },
  {
    code: 'hardware',
    name: '五金产品',
    desc: '工具 / 紧固 / 仪器',
    icon: 'i-lucide-wrench',
    industry: 'tools',
  },
  {
    code: 'fresh',
    name: '水果生鲜',
    desc: '鲜果 / 蔬菜 / 熟食',
    icon: 'i-lucide-apple',
    industry: 'food',
  },
  {
    code: 'bags',
    name: '箱包配饰',
    desc: '女包 / 男包 / 钱包',
    icon: 'i-lucide-briefcase',
    industry: 'bags',
  },
  { code: 'other', name: '其他类目', desc: '其他类目商品', icon: 'i-lucide-layout-grid' },
]

export const categoryMap: Record<string, Category> = Object.fromEntries(
  categories.map((c) => [c.code, c]),
)

/**
 * 首页类目分组：把 20 个类目按主题归到 5 个大分类。
 * 首页只展示这 5 个大分类，hover 弹出组内子类目。
 */
export const categoryGroups: CategoryGroup[] = [
  {
    key: 'fashion',
    label: '时尚穿搭',
    icon: 'i-lucide-shirt',
    image: '/resource/image/ecom_design/home/categories/fashion.png',
    codes: ['apparel', 'watch_jewelry', 'kids', 'bags'],
  },
  {
    key: 'living',
    label: '居家生活',
    icon: 'i-lucide-house',
    image: '/resource/image/ecom_design/home/categories/living.png',
    codes: ['home_living', 'daily', 'home_textile', 'pet'],
  },
  {
    key: 'digital',
    label: '数码家电',
    icon: 'i-lucide-cpu',
    image: '/resource/image/ecom_design/home/categories/digital.png',
    codes: ['digital', 'office', 'hardware', 'auto'],
  },
  {
    key: 'food',
    label: '食品健康',
    icon: 'i-lucide-utensils',
    image: '/resource/image/ecom_design/home/categories/food.png',
    codes: ['food_drink', 'fresh', 'health', 'mombaby'],
  },
  {
    key: 'general',
    label: '综合个护',
    icon: 'i-lucide-sparkles',
    image: '/resource/image/ecom_design/home/categories/general.png',
    codes: ['general', 'beauty', 'sports', 'other'],
  },
]
