<script setup lang="ts">
import type { MaterialTypeCode } from '@/types'
import GenerationStudio from '@/components/studio/GenerationStudio.vue'

const codes: MaterialTypeCode[] = ['sku_image', 'size_chart', 'param_image']
</script>

<template>
  <GenerationStudio
    title="SKU 换色"
    description="一键换色、尺码图与参数图生成"
    icon="i-lucide-palette"
    kind="image"
    mode="sku"
    :material-type-codes="codes"
  />
</template>
