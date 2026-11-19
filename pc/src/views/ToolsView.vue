<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import { refreshMotion } from '@/lib/motion'
import { buildCreationTools, loadPublicContent, type CreationTool } from '@/services/ecomDesign'

const tools = ref<CreationTool[]>([])
const toolsReady = ref(false)
const toolsLoadFailed = ref(false)

onMounted(async () => {
  try {
    tools.value = buildCreationTools(await loadPublicContent(true))
  } catch (error) {
    tools.value = []
    toolsLoadFailed.value = true
    console.warn('[ecom_design] AI 工具配置加载失败，为避免显示客户已关闭的功能，本次不展示工具入口。', error)
  } finally {
    // 只在最终数据确定后挂载列表，避免接口替换正处于 stagger 中的卡片 DOM。
    toolsReady.value = true
    await nextTick()
    refreshMotion()
  }
})
</script>

<template>
  <div class="mx-auto max-w-7xl space-y-8 px-4 py-8 sm:space-y-10 sm:px-6 sm:py-12">
    <PageHeader
      v-reveal
      eyebrow="工具箱"
      title="AI 工具"
      description="主图、详情、SKU、推广、短视频——选一件工具直接进工作台开工"
      icon="i-lucide-wrench"
    />

    <div
      v-if="toolsReady && tools.length"
      v-reveal="{ stagger: 50, y: 14 }"
      class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3"
    >
      <RouterLink
        v-for="t in tools"
        :key="t.code"
        :to="t.to"
        class="group flex items-start gap-3 rounded-2xl bg-default p-4 shadow-sm ring-1 ring-black/5 transition-[box-shadow,transform] duration-300 hover:-translate-y-0.5 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 dark:ring-white/10"
      >
        <!-- icon 底座：hover 时转入微暖琥珀底，呼应品牌点缀色（暗色用低透明度橙避免刺眼） -->
        <span
          class="flex size-11 shrink-0 items-center justify-center rounded-xl bg-muted text-muted ring-1 ring-inset ring-default transition group-hover:bg-orange-50 group-hover:text-orange-600 group-hover:ring-orange-300/40 dark:group-hover:bg-orange-400/10 dark:group-hover:text-orange-300"
        >
          <UIcon :name="t.icon" class="size-5" />
        </span>
        <span class="min-w-0">
          <span class="block text-sm font-medium text-highlighted">{{ t.label }}</span>
          <span class="mt-0.5 block text-xs text-muted">{{ t.desc }}</span>
        </span>
      </RouterLink>
    </div>
    <div v-else-if="toolsReady" class="rounded-2xl border border-dashed border-default px-6 py-12 text-center">
      <UIcon name="i-lucide-package-open" class="mx-auto mb-3 size-8 text-dimmed" />
      <p class="font-medium text-highlighted">{{ toolsLoadFailed ? '工具配置暂时无法加载' : '当前客户暂未启用 AI 工具' }}</p>
      <p class="mt-1 text-sm text-muted">{{ toolsLoadFailed ? '请稍后刷新页面重试。' : '管理员可在后台“内容运营 → 工具开关”中启用需要的功能。' }}</p>
    </div>
  </div>
</template>
