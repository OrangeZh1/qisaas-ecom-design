import type { ExportStatus, TaskStatus } from '@/types'

export type UiColor = 'primary' | 'secondary' | 'success' | 'info' | 'warning' | 'error' | 'neutral'

export interface StatusMeta {
  label: string
  color: UiColor
  icon: string
}

export const taskStatusMeta: Record<TaskStatus, StatusMeta> = {
  success: { label: '已完成', color: 'success', icon: 'i-lucide-circle-check' },
  processing: { label: '生成中', color: 'info', icon: 'i-lucide-loader-circle' },
  queued: { label: '排队中', color: 'neutral', icon: 'i-lucide-clock' },
  failed: { label: '失败', color: 'error', icon: 'i-lucide-circle-x' },
}

export const exportStatusMeta: Record<ExportStatus, StatusMeta> = {
  ready: { label: '可下载', color: 'success', icon: 'i-lucide-circle-check' },
  packing: { label: '打包中', color: 'info', icon: 'i-lucide-loader-circle' },
  expired: { label: '已过期', color: 'neutral', icon: 'i-lucide-clock-alert' },
  failed: { label: '打包失败', color: 'error', icon: 'i-lucide-circle-x' },
}

export const exportFormatIcon: Record<string, string> = {
  zip: 'i-lucide-folder-archive',
  png: 'i-lucide-image',
  jpg: 'i-lucide-image',
  jpeg: 'i-lucide-image',
  webp: 'i-lucide-image',
  mp4: 'i-lucide-clapperboard',
  mov: 'i-lucide-clapperboard',
  psd: 'i-lucide-layers',
}

/** 将 ratio 映射为 Tailwind aspect 类（占位封面用） */
export function aspectClass(ratio: string): string {
  return (
    {
      '1:1': 'aspect-square',
      '16:9': 'aspect-video',
      '9:16': 'aspect-[9/16]',
      '3:4': 'aspect-[3/4]',
      '2:3': 'aspect-[2/3]',
      '4:3': 'aspect-[4/3]',
      '4:5': 'aspect-[4/5]',
      '3:1': 'aspect-[3/1]',
      slice: 'aspect-[3/5]',
    }[ratio] ?? 'aspect-square'
  )
}
