<script setup lang="ts">
/**
 * 区块标题（全站统一的编辑级排版语言）：
 * eyebrow 小标眉（橙色方点 + 11px 大写 tracking-[0.18em]）→ 大标题 → 右侧紧随描述。
 * 首页三大区块（选择类目 / AI 核心能力 / 精选案例）共用，保证节奏一致。
 */
defineProps<{
  /** 小标眉文案（可混排中英文，如「开工 · PICK A CATEGORY」） */
  eyebrow: string
  /** 区块大标题 */
  title: string
  /** 标题右侧的简短描述（可选，窄屏自动换行到标题下方） */
  desc?: string
}>()
</script>

<template>
  <div class="flex flex-wrap items-end justify-between gap-x-6 gap-y-2">
    <div>
      <p
        class="flex items-center gap-2 text-[11px] font-medium uppercase tracking-[0.18em] text-dimmed"
      >
        <span aria-hidden="true" class="inline-block size-1.5 bg-orange-500 dark:bg-orange-400" />
        {{ eyebrow }}
      </p>
      <h2 class="mt-2.5 text-2xl font-semibold tracking-tight text-highlighted sm:text-3xl">
        {{ title }}
      </h2>
    </div>
    <p v-if="desc" class="text-sm text-muted">{{ desc }}</p>
  </div>
</template>
