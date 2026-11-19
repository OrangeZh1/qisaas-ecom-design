import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { AppNotification } from '@/data/notifications'
import {
  loadNotifications,
  loadNotificationUnreadCount,
  markAllNotificationsRead,
  markNotificationRead,
} from '@/services/ecomDesign'

export const useNotificationsStore = defineStore('notifications', () => {
  const items = ref<AppNotification[]>([])
  const panelOpen = ref(false)
  const unreadCount = ref(0)
  const loading = ref(false)
  const mutating = ref(false)
  const markingId = ref('')
  const error = ref('')
  let requestVersion = 0

  function openPanel() {
    panelOpen.value = true
  }
  function closePanel() {
    panelOpen.value = false
  }

  function reset() {
    requestVersion += 1
    items.value = []
    unreadCount.value = 0
    loading.value = false
    mutating.value = false
    markingId.value = ''
    error.value = ''
  }

  async function refresh(sessionToken = '', silent = false): Promise<boolean> {
    const token = String(sessionToken || '').trim()
    if (!token) {
      reset()
      return false
    }
    const version = ++requestVersion
    if (!silent) loading.value = true
    try {
      const [list, serverUnread] = await Promise.all([
        loadNotifications(token),
        loadNotificationUnreadCount(token),
      ])
      if (version !== requestVersion) return false
      items.value = list.items
      unreadCount.value = serverUnread
      error.value = ''
      return true
    } catch (reason) {
      if (version !== requestVersion) return false
      error.value = reason instanceof Error ? reason.message : '通知加载失败，请稍后重试'
      return false
    } finally {
      if (version === requestVersion) loading.value = false
    }
  }

  async function markRead(id: string, sessionToken = ''): Promise<boolean> {
    const item = items.value.find((entry) => entry.id === id)
    if (!item || item.read) return true
    if (markingId.value) return false
    markingId.value = id
    try {
      const serverUnread = await markNotificationRead(id, sessionToken)
      item.read = true
      unreadCount.value = serverUnread
      error.value = ''
      return true
    } catch (reason) {
      error.value = reason instanceof Error ? reason.message : '通知已读状态保存失败'
      return false
    } finally {
      markingId.value = ''
    }
  }

  async function markAllRead(sessionToken = ''): Promise<boolean> {
    if (mutating.value || unreadCount.value <= 0) return unreadCount.value <= 0
    mutating.value = true
    try {
      const serverUnread = await markAllNotificationsRead(sessionToken)
      items.value.forEach((item) => { item.read = true })
      unreadCount.value = serverUnread
      error.value = ''
      return true
    } catch (reason) {
      error.value = reason instanceof Error ? reason.message : '全部已读状态保存失败'
      return false
    } finally {
      mutating.value = false
    }
  }

  return {
    items,
    panelOpen,
    unreadCount,
    loading,
    mutating,
    markingId,
    error,
    openPanel,
    closePanel,
    reset,
    refresh,
    markRead,
    markAllRead,
  }
})
