<script setup lang="ts">
import type { MaterialTypeCode } from '@/types'
import GenerationStudio from '@/components/studio/GenerationStudio.vue'

const codes: MaterialTypeCode[] = ['detail_page']
</script>

<template>
  <GenerationStudio
    title="详情页"
    description="按预设段落自动拼接详情长图"
    icon="i-lucide-scroll-text"
    kind="image"
    mode="detail"
    :material-type-codes="codes"
  />
</template>
