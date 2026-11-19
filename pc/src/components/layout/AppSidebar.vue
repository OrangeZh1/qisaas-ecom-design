<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import SidebarContent from './SidebarContent.vue'
import { usePcHomeDecoration } from '@/composables/usePcHomeDecoration'

const route = useRoute()
const { decoration } = usePcHomeDecoration()
const sidebarIndex = computed(() => decoration.value.data.findIndex((item) => item.name === 'pc-sidebar'))
const sidebarWidget = computed(() => decoration.value.data[sidebarIndex.value])
const sidebarEnabled = computed(() => Number(sidebarWidget.value?.content?.enabled ?? 1) === 1)
const isDecorateMode = computed(() => route.query.mode === 'decorate')
</script>

<template>
  <!-- 桌面端（lg+）固定图标栏；沉浸式：与页面同底色、无边线（body 背景透出）。
       固定定位置于 #smooth-wrapper 之外，不受 ScrollSmoother 内容位移影响。 -->
  <aside
    v-if="sidebarEnabled"
    class="fixed inset-y-0 left-0 z-20 hidden w-20 flex-col lg:flex"
    :class="isDecorateMode ? 'diy-component-item' : ''"
    :data-index="isDecorateMode ? sidebarIndex : undefined"
  >
    <SidebarContent />
  </aside>
</template>
