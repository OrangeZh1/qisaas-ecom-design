<script setup lang="ts">
import { nextTick, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import PageHeader from '@/components/ui/PageHeader.vue'
import { gsap, prefersReducedMotion, refreshMotion } from '@/lib/motion'
import { categoryGroups, categoryMap } from '@/data/categories'
import { loadPublicContent } from '@/services/ecomDesign'
import { useCategoryStore } from '@/stores/category'

const router = useRouter()
const categoryStore = useCategoryStore()
const groupsReady = ref(false)

const groups = ref(categoryGroups.map((group) => ({
  key: group.key,
  label: group.label,
  items: group.codes.map((code) => categoryMap[code]).filter(Boolean),
})))

onMounted(async () => {
  try {
    const config = await loadPublicContent()
    if (!config.pc_categories?.length) return
    groups.value = config.pc_categories.map((group) => ({
      key: group.code,
      label: group.name,
      items: group.children.map((item) => ({ code: item.code, name: item.name, desc: item.description, icon: item.icon, industry: item.industry_code || undefined })),
    }))
    categoryStore.setCatalog(groups.value.flatMap((group) => group.items))
  } catch (error) {
    console.warn('[ecom_design] PC 类目加载失败，继续使用内置类目。', error)
  } finally {
    // 首屏只挂载一次最终类目树，避免后端分组 key 替换时重置正在播放的动画。
    groupsReady.value = true
    await nextTick()
    refreshMotion()
  }
})

function choose(code: string, event: MouseEvent) {
  const go = () => {
    categoryStore.select(code)
    router.push({ path: '/studio/image', query: { workspace: 'category' } })
  }
  if (prefersReducedMotion()) {
    go()
    return
  }
  // 点击按压反馈：压下再弹回（约 180ms）后跳转，导航即离场无需 clearProps
  gsap.to(event.currentTarget as HTMLElement, {
    scale: 0.97,
    duration: 0.09,
    ease: 'power2.out',
    yoyo: true,
    repeat: 1,
    onComplete: go,
  })
}
</script>

<template>
  <div class="mx-auto max-w-7xl space-y-10 px-4 py-8 sm:space-y-12 sm:px-6 sm:py-12">
    <PageHeader
      v-reveal
      eyebrow="创作起点"
      title="类目列表"
      description="先选类目再开工，主图 / 详情 / SKU 的出图参数已按行业调好"
      icon="i-lucide-layout-grid"
    />

    <!-- 正式类目树确定后再启动原有分组与卡片错落动效，避免中途替换 DOM。 -->
    <template v-if="groupsReady">
      <section v-for="(group, i) in groups" :key="group.key" class="space-y-4">
        <!-- 组标题行：组名 + 右侧类目计数，形成编辑感的「标题-注脚」节奏 -->
        <div v-reveal="{ delay: i * 70 }" class="flex items-baseline justify-between gap-3">
          <h2 class="text-lg font-semibold tracking-tight text-highlighted">
            {{ group.label }}
          </h2>
          <span class="shrink-0 text-xs tabular-nums text-dimmed">{{ group.items.length }} 个类目</span>
        </div>
        <div
          v-reveal="{ stagger: 40, y: 12, delay: i * 70 }"
          class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4"
        >
          <button
            v-for="c in group.items"
            :key="c.code"
            type="button"
            class="group flex items-center gap-3 rounded-xl border border-default bg-default p-3 text-left shadow-sm transition-[box-shadow,transform,border-color,background-color] duration-300 hover:-translate-y-0.5 hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2"
            @click="choose(c.code, $event)"
          >
            <!-- icon 底座保留自身 transition（含 transform/color），hover 缩放与变色不受卡片过渡列表影响 -->
            <span
              class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted text-muted ring-1 ring-inset ring-default transition group-hover:scale-105 group-hover:text-primary"
            >
              <UIcon :name="c.icon" class="size-5" />
            </span>
            <span class="min-w-0">
              <span class="block truncate text-sm font-semibold text-highlighted">{{ c.name }}</span>
              <span class="block truncate text-xs text-muted">{{ c.desc }}</span>
            </span>
          </button>
        </div>
      </section>
    </template>
  </div>
</template>
