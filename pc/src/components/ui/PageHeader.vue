<script setup lang="ts">
defineProps<{
  /** 标题上方的小标眉词（如「资产管理」）：橙方块 + 宽字距小字，统一全站编辑排版语言 */
  eyebrow?: string
  title: string
  description?: string
  icon?: string
}>()
</script>

<template>
  <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
    <div class="flex min-w-0 items-start gap-4">
      <!-- 图标底座：与全站卡片 icon 语言一致（muted 底 + 内嵌细 ring） -->
      <span
        v-if="icon"
        class="mt-1 flex size-11 shrink-0 items-center justify-center rounded-xl bg-muted text-muted ring-1 ring-inset ring-default"
      >
        <UIcon :name="icon" class="size-5" />
      </span>
      <div class="min-w-0">
        <p
          v-if="eyebrow"
          class="mb-2 flex items-center gap-2 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
        >
          <span class="inline-block size-1.5 bg-orange-500 dark:bg-orange-400" aria-hidden="true" />
          {{ eyebrow }}
        </p>
        <h1 class="text-2xl font-bold tracking-tight text-highlighted sm:text-3xl">
          {{ title }}
        </h1>
        <p v-if="description" class="mt-2 text-sm text-muted sm:text-base">{{ description }}</p>
      </div>
    </div>
    <div class="flex flex-wrap items-center gap-2 max-sm:w-full sm:shrink-0">
      <slot name="actions" />
    </div>
  </div>
</template>
