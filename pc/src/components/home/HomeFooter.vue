<script setup lang="ts">
import { computed } from 'vue'
import { resolveContentImage } from '@/services/ecomDesign'

/**
 * 首页专属页脚（编辑感收尾）：顶部 hairline + 品牌行 + 超大 ORANGE 水印。
 * 水印带 data-speed 轻视差（由 ScrollSmoother effects 解析，路由切换后 refreshMotion 补挂）。
 */
const year = new Date().getFullYear()
const props = defineProps<{ content?: Record<string, unknown> }>()
const footer = computed(() => props.content || {})

function materialImage(value: unknown): string {
  if (Array.isArray(value)) return resolveContentImage(String(value[0]?.url || value[0] || ''))
  if (value && typeof value === 'object') return resolveContentImage(String((value as { url?: unknown }).url || ''))
  return resolveContentImage(String(value || ''))
}

const brandLogo = computed(() => materialImage(footer.value.brand_logo))
const showWatermark = computed(() => Number(footer.value.show_watermark ?? 1) === 1 && Boolean(String(footer.value.watermark || '').trim()))
</script>

<template>
  <footer class="border-t border-default">
    <div
      class="mx-auto flex max-w-7xl flex-col gap-3 px-4 pt-10 sm:flex-row sm:items-center sm:justify-between sm:px-6"
      :class="{ 'pb-10': !showWatermark }"
    >
      <div class="flex items-center gap-3">
        <!-- 品牌方块：与侧栏品牌位同一语言（primary 底 + 反白图标） -->
        <span class="flex size-8 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-primary text-inverted">
          <img v-if="brandLogo" :src="brandLogo" :alt="String(footer.brand_title || '品牌标识')" class="size-full object-cover" />
          <UIcon v-else name="i-lucide-shapes" class="size-4" />
        </span>
        <div>
          <p class="text-sm font-semibold tracking-tight text-highlighted">
            {{ footer.brand_title || 'Orange · AI 电商设计工作台' }}
          </p>
          <p v-if="footer.description" class="text-xs text-muted">{{ footer.description }}</p>
        </div>
      </div>
      <p v-if="footer.copyright" class="text-xs tabular-nums text-dimmed">© {{ year }} {{ footer.copyright }}</p>
    </div>

    <!-- 超大水印：纯装饰，select-none + aria-hidden；负 margin 让字底被容器裁掉一线，
         data-speed=0.9 随滚动轻微滞后，收尾更有纵深 -->
    <div v-if="showWatermark" aria-hidden="true" class="pointer-events-none mt-4 select-none overflow-hidden">
      <p
        data-speed="0.9"
        class="-mb-[0.14em] whitespace-nowrap text-center text-[11vw] font-bold leading-none tracking-tight text-default/[0.04] dark:text-white/[0.04]"
      >
        {{ footer.watermark }}
      </p>
    </div>
  </footer>
</template>
