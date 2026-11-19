<script setup lang="ts">
import type { MaterialTypeCode } from '@/types'
import GenerationStudio from '@/components/studio/GenerationStudio.vue'

const codes: MaterialTypeCode[] = ['banner', 'campaign']
</script>

<template>
  <GenerationStudio
    title="活动 Banner"
    description="首页楼层、横幅与大促活动主视觉"
    icon="i-lucide-panel-top"
    kind="image"
    :material-type-codes="codes"
  />
</template>
