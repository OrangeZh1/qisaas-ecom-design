<script setup lang="ts">
import type { MaterialTypeCode } from '@/types'
import GenerationStudio from '@/components/studio/GenerationStudio.vue'

const codes: MaterialTypeCode[] = ['main_image', 'long_image', 'detail_page']
</script>

<template>
  <GenerationStudio
    title="AI 竞品复刻"
    description="上传竞品图，一键复刻成你的商品套图"
    icon="i-lucide-copy"
    kind="image"
    :material-type-codes="codes"
  />
</template>
