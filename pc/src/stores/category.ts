import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { useStorage } from '@vueuse/core'
import { categories, categoryMap } from '@/data/categories'

/**
 * 当前创作类目：持久化到 localStorage。
 * 首页选择类目后进入「类目专属工作区」，工作台据此预选行业。
 */
export const useCategoryStore = defineStore('category', () => {
  const selected = useStorage<string>('ecom_design_category', 'general')
  const catalog = ref(categories)
  const catalogMap = computed<Record<string, (typeof categories)[number]>>(() =>
    Object.fromEntries(catalog.value.map((item) => [item.code, item])),
  )

  // 兜底：localStorage 里若残留已删除的旧 code，回退到第一个类目
  const current = computed(() => catalogMap.value[selected.value] ?? categoryMap[selected.value] ?? catalog.value[0] ?? categories[0])

  function select(code: string) {
    if (catalogMap.value[code] || categoryMap[code]) selected.value = code
  }

  function setCatalog(items: typeof categories) {
    if (items.length) catalog.value = items
  }

  return { selected, current, select, setCatalog }
})
