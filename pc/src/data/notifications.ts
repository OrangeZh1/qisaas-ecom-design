export type NotificationType = 'success' | 'info' | 'warning' | 'error'

export interface AppNotification {
  id: string
  title: string
  desc: string
  time: string
  createdAt: string
  type: NotificationType
  read: boolean
  actionUrl: string
  sourceType: string
  sourceId: number
  event: string
}
