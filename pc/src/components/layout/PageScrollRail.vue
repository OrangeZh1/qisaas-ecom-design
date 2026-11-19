<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'

const route = useRoute()
const trackRef = ref<HTMLElement | null>(null)
const scrollTop = ref(0)
const viewportHeight = ref(0)
const documentHeight = ref(0)
const trackHeight = ref(0)
const dragging = ref(false)

let resizeObserver: ResizeObserver | undefined
let measureFrame: number | undefined
let settleTimer: number | undefined
let dragPointerId: number | undefined
let dragStartY = 0
let dragStartOffset = 0

const maxScroll = computed(() => Math.max(0, documentHeight.value - viewportHeight.value))
const visible = computed(() => maxScroll.value > 24 && trackHeight.value > 0)
const thumbHeight = computed(() => {
  if (!trackHeight.value || !documentHeight.value) return 64
  return Math.min(trackHeight.value, Math.max(64, Math.round(trackHeight.value * viewportHeight.value / documentHeight.value)))
})
const thumbTravel = computed(() => Math.max(0, trackHeight.value - thumbHeight.value))
const thumbOffset = computed(() => {
  if (!maxScroll.value || !thumbTravel.value) return 0
  return Math.round(Math.min(1, Math.max(0, scrollTop.value / maxScroll.value)) * thumbTravel.value)
})

function measure() {
  measureFrame = undefined
  const scrollingElement = document.scrollingElement || document.documentElement
  viewportHeight.value = window.innerHeight
  documentHeight.value = Math.max(
    scrollingElement.scrollHeight,
    document.documentElement.scrollHeight,
    document.body.scrollHeight,
  )
  scrollTop.value = Math.min(maxScroll.value, Math.max(0, window.scrollY || scrollingElement.scrollTop || 0))
  trackHeight.value = trackRef.value?.clientHeight || 0
  if (trackHeight.value > 0) document.documentElement.classList.add('page-scroll-rail-ready')
}

function requestMeasure() {
  if (measureFrame !== undefined) return
  measureFrame = window.requestAnimationFrame(measure)
}

function scrollToTop(value: number) {
  window.scrollTo({ top: Math.min(maxScroll.value, Math.max(0, value)), behavior: 'auto' })
}

function scrollFromTrackOffset(value: number) {
  if (!thumbTravel.value || !maxScroll.value) return
  const ratio = Math.min(1, Math.max(0, value / thumbTravel.value))
  scrollToTop(ratio * maxScroll.value)
}

function onTrackPointerDown(event: PointerEvent) {
  if (event.target !== event.currentTarget || !visible.value) return
  if (event.isPrimary === false) return
  if (event.pointerType === 'mouse' && event.button !== 0) return
  event.preventDefault()
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
  scrollFromTrackOffset(event.clientY - rect.top - thumbHeight.value / 2)
}

function onThumbPointerDown(event: PointerEvent) {
  if (!visible.value || event.isPrimary === false) return
  if (event.pointerType === 'mouse' && event.button !== 0) return
  event.preventDefault()
  event.stopPropagation()
  dragging.value = true
  dragPointerId = event.pointerId
  dragStartY = event.clientY
  dragStartOffset = thumbOffset.value
  ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
}

function onThumbPointerMove(event: PointerEvent) {
  if (!dragging.value || dragPointerId !== event.pointerId) return
  event.preventDefault()
  scrollFromTrackOffset(dragStartOffset + event.clientY - dragStartY)
}

function finishThumbDrag(event: PointerEvent) {
  if (dragPointerId !== event.pointerId) return
  const target = event.currentTarget as HTMLElement
  if (target.hasPointerCapture?.(event.pointerId)) target.releasePointerCapture(event.pointerId)
  dragging.value = false
  dragPointerId = undefined
}

function onKeydown(event: KeyboardEvent) {
  if (!visible.value) return
  let target: number | undefined
  if (event.key === 'ArrowDown') target = scrollTop.value + 48
  else if (event.key === 'ArrowUp') target = scrollTop.value - 48
  else if (event.key === 'PageDown') target = scrollTop.value + viewportHeight.value * .82
  else if (event.key === 'PageUp') target = scrollTop.value - viewportHeight.value * .82
  else if (event.key === 'Home') target = 0
  else if (event.key === 'End') target = maxScroll.value
  if (target === undefined) return
  event.preventDefault()
  scrollToTop(target)
}

watch(
  () => route.fullPath,
  async () => {
    await nextTick()
    requestMeasure()
  },
)

onMounted(() => {
  window.addEventListener('scroll', requestMeasure, { passive: true })
  window.addEventListener('resize', requestMeasure, { passive: true })
  if (typeof ResizeObserver !== 'undefined') {
    resizeObserver = new ResizeObserver(requestMeasure)
    resizeObserver.observe(document.documentElement)
    const content = document.getElementById('smooth-content')
    if (content) resizeObserver.observe(content)
  }
  requestMeasure()
  settleTimer = window.setTimeout(requestMeasure, 300)
})

onUnmounted(() => {
  window.removeEventListener('scroll', requestMeasure)
  window.removeEventListener('resize', requestMeasure)
  resizeObserver?.disconnect()
  if (settleTimer !== undefined) window.clearTimeout(settleTimer)
  if (measureFrame !== undefined) window.cancelAnimationFrame(measureFrame)
  dragging.value = false
  dragPointerId = undefined
  document.documentElement.classList.remove('page-scroll-rail-ready')
})
</script>

<template>
  <div
    ref="trackRef"
    role="scrollbar"
    aria-label="页面滚动位置"
    aria-controls="smooth-wrapper"
    aria-orientation="vertical"
    :aria-valuemin="0"
    :aria-valuemax="Math.round(maxScroll)"
    :aria-valuenow="Math.round(scrollTop)"
    :tabindex="visible ? 0 : -1"
    class="group fixed bottom-3 right-0 top-3 z-[45] hidden w-3 touch-none transition-opacity duration-200 focus-visible:outline-none lg:block"
    :class="visible ? 'opacity-100' : 'pointer-events-none opacity-0'"
    @pointerdown="onTrackPointerDown"
    @keydown="onKeydown"
  >
    <span aria-hidden="true" class="pointer-events-none absolute inset-y-0 left-1/2 w-1 -translate-x-1/2 rounded-full bg-slate-300/80 shadow-inner dark:bg-slate-700/75" />
    <span
      class="absolute left-1/2 w-1.5 -translate-x-1/2 rounded-full bg-slate-800 shadow-[0_2px_10px_rgba(15,23,42,.28)] transition-[background-color,box-shadow] hover:bg-orange-500 group-focus-visible:bg-orange-500 dark:bg-slate-100 dark:shadow-[0_2px_12px_rgba(0,0,0,.45)] dark:hover:bg-orange-400 dark:group-focus-visible:bg-orange-400"
      :class="dragging ? 'cursor-grabbing bg-orange-500 dark:bg-orange-400' : 'cursor-grab'"
      :style="{ height: `${thumbHeight}px`, top: `${thumbOffset}px` }"
      @pointerdown="onThumbPointerDown"
      @pointermove="onThumbPointerMove"
      @pointerup="finishThumbDrag"
      @pointercancel="finishThumbDrag"
      @lostpointercapture="finishThumbDrag"
    />
  </div>
</template>
