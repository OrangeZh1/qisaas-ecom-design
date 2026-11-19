<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import type { MaterialTypeCode } from '@/types'
import GenerationStudio from '@/components/studio/GenerationStudio.vue'

const codes: MaterialTypeCode[] = ['product_video', 'viral_video_remix']
const route = useRoute()
const initialMaterialType = computed<MaterialTypeCode | undefined>(() => {
  const raw = Array.isArray(route.query.material_type) ? route.query.material_type[0] : route.query.material_type
  const requested = String(raw || '').trim() as MaterialTypeCode
  return codes.includes(requested) ? requested : undefined
})
</script>

<template>
  <GenerationStudio
    title="商品视频"
    description="产品短视频与爆款视频复刻"
    icon="i-lucide-video"
    kind="video"
    mode="video"
    :material-type-codes="codes"
    :initial-material-type="initialMaterialType"
  />
</template>
