import { defineStore } from 'pinia'
import { ref } from 'vue'

/** 全局 UI 状态：移动端抽屉侧栏 + 全局搜索面板 */
export const useUiStore = defineStore('ui', () => {
  /** 移动端（<lg）：抽屉式侧栏开关 */
  const mobileNavOpen = ref(false)
  /** 全局搜索 / 命令面板开关 */
  const searchOpen = ref(false)

  function openMobileNav() {
    mobileNavOpen.value = true
  }
  function closeMobileNav() {
    mobileNavOpen.value = false
  }
  function openSearch() {
    searchOpen.value = true
  }

  return {
    mobileNavOpen,
    searchOpen,
    openMobileNav,
    closeMobileNav,
    openSearch,
  }
})
