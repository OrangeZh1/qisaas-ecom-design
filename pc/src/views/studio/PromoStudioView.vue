<script setup lang="ts">
import type { MaterialTypeCode } from '@/types'
import GenerationStudio from '@/components/studio/GenerationStudio.vue'

const codes: MaterialTypeCode[] = ['ad_image']
</script>

<template>
  <GenerationStudio
    title="推广图"
    description="直通车 / 信息流等高点击率广告图"
    icon="i-lucide-megaphone"
    kind="image"
    :material-type-codes="codes"
  />
</template>
