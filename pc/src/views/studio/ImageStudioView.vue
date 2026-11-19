<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import type { MaterialTypeCode } from '@/types'
import GenerationStudio from '@/components/studio/GenerationStudio.vue'
import { useCategoryStore } from '@/stores/category'

const route = useRoute()
const categoryStore = useCategoryStore()
const categoryWorkspace = computed(() => route.query.workspace === 'category')
const codes = computed<MaterialTypeCode[]>(() => categoryWorkspace.value
  ? ['main_image', 'long_image', 'detail_page', 'sku_image', 'size_chart', 'param_image']
  : ['main_image', 'long_image', 'custom_material'])
const studioTitle = computed(() => categoryWorkspace.value
  ? `${categoryStore.current.name}创作台`
  : '商品主图')
const studioDescription = computed(() => categoryWorkspace.value
  ? '主图、长主图、详情与 SKU 套图，按当前类目自动匹配行业参数'
  : '填写商品信息，选择效果，一键生成')
</script>

<template>
  <GenerationStudio
    :title="studioTitle"
    :description="studioDescription"
    :icon="categoryWorkspace ? categoryStore.current.icon : 'i-lucide-images'"
    kind="image"
    :material-type-codes="codes"
    :simple-flow="!categoryWorkspace"
  />
</template>
