<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import type { HomeStat } from '@/types'
import { gsap, prefersReducedMotion, ScrollTrigger } from '@/lib/motion'

const props = withDefaults(defineProps<{ items?: HomeStat[] }>(), { items: () => [] })
const stats = computed(() => props.items.slice(0, 4))
const gridClass = computed(() => {
  if (stats.value.length === 1) return 'grid-cols-1 sm:grid-cols-1 sm:mx-auto sm:max-w-xs'
  if (stats.value.length === 2) return 'grid-cols-2 sm:grid-cols-2 sm:mx-auto sm:max-w-2xl'
  if (stats.value.length === 3) return 'grid-cols-1 sm:grid-cols-3 sm:mx-auto sm:max-w-4xl'
  return 'grid-cols-2 sm:grid-cols-4'
})
const format = (value: number) => Math.round(Number(value || 0)).toLocaleString('zh-CN')
const display = ref(stats.value.map((item) => format(item.value)))
const root = ref<HTMLElement | null>(null)
let trigger: ScrollTrigger | undefined
let visible = false
let runId = 0
let activeProxies: Array<{ value: number }> = []

function play() {
  if (!visible) return
  const current = ++runId
  activeProxies.forEach((proxy) => gsap.killTweensOf(proxy))
  activeProxies = []
  const values = stats.value
  display.value = values.map((item) => (prefersReducedMotion() ? format(item.value) : '0'))
  if (prefersReducedMotion()) return
  values.forEach((item, index) => {
    const proxy = { value: 0 }
    activeProxies.push(proxy)
    gsap.to(proxy, {
      value: Number(item.value || 0),
      duration: 0.75,
      delay: index * 0.06,
      snap: { value: 1 },
      overwrite: true,
      onUpdate: () => {
        if (current === runId) display.value[index] = format(proxy.value)
      },
    })
  })
}

watch(stats, () => play(), { deep: true })

onMounted(() => {
  const el = root.value
  if (!el) return
  const enter = () => {
    if (visible) return
    visible = true
    play()
  }
  if (el.getBoundingClientRect().top <= window.innerHeight * 0.88) enter()
  else trigger = ScrollTrigger.create({ trigger: el, start: 'top 88%', once: true, onEnter: enter })
})

onUnmounted(() => {
  runId++
  activeProxies.forEach((proxy) => gsap.killTweensOf(proxy))
  activeProxies = []
  trigger?.kill()
})
</script>

<template>
  <div ref="root" class="grid gap-y-8 sm:divide-x sm:divide-default" :class="gridClass">
    <div v-for="(item, index) in stats" :key="`${index}-${item.label}`" class="px-4 text-center">
      <p class="text-3xl font-semibold tabular-nums tracking-tight text-highlighted">
        {{ display[index] }}<span v-if="item.suffix" class="text-orange-500 dark:text-orange-400">{{ item.suffix }}</span><span v-if="item.unit" class="ml-0.5 text-base font-normal text-muted">{{ item.unit }}</span>
      </p>
      <p class="mt-1.5 text-xs tracking-[0.18em] text-dimmed">{{ item.label }}</p>
    </div>
  </div>
</template>
