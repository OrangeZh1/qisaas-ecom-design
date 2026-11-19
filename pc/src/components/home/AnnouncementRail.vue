<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'

interface AnnouncementEntry {
  badge: string
  title: string
  description: string
  action_text: string
  link: string
}

const props = defineProps<{
  content: Record<string, unknown>
}>()

const emit = defineEmits<{
  navigate: [link: string]
}>()

const activeIndex = ref(0)
const reducedMotion = ref(false)
const dragging = ref(false)
const focused = ref(false)
const dragOffset = ref(0)
const timerCycle = ref(0)
const paused = computed(() => dragging.value || focused.value)
let timer: number | undefined
let pointerId: number | undefined
let dragStartX = 0
let suppressClick = false

const announcements = computed<AnnouncementEntry[]>(() => {
  const source = Array.isArray(props.content?.items) && props.content.items.length
    ? props.content.items
    : [{
        badge: props.content?.badge,
        title: props.content?.title,
        description: props.content?.description,
        action_text: props.content?.action_text,
        link: props.content?.link,
      }]

  return source.slice(0, 8).map((entry: unknown) => {
    const item = entry && typeof entry === 'object' && !Array.isArray(entry) ? entry as Record<string, unknown> : {}
    return {
      badge: String(item.badge || '平台公告'),
      title: String(item.title || '重要功能与服务动态'),
      description: String(item.description || ''),
      action_text: String(item.action_text || ''),
      link: String(item.link || ''),
    }
  })
})

const current = computed(() => announcements.value[activeIndex.value] || announcements.value[0])
const duration = computed(() => Math.max(3, Math.min(15, Number(props.content?.interval || 5))) * 1000)
const autoplay = computed(() => (
  Number(props.content?.autoplay ?? 1) === 1
  && announcements.value.length > 1
  && !reducedMotion.value
))

function stopTimer() {
  if (timer !== undefined) window.clearInterval(timer)
  timer = undefined
}

function startTimer() {
  stopTimer()
  if (!autoplay.value || paused.value) return
  timerCycle.value += 1
  timer = window.setInterval(() => {
    activeIndex.value = (activeIndex.value + 1) % announcements.value.length
  }, duration.value)
}

function move(step: number) {
  if (announcements.value.length < 2) return
  activeIndex.value = (activeIndex.value + step + announcements.value.length) % announcements.value.length
  startTimer()
}

function openCurrent() {
  if (suppressClick) return
  if (current.value?.link) emit('navigate', current.value.link)
}

const currentItemStyle = computed(() => {
  if (!dragging.value || !dragOffset.value) return undefined
  const distance = Math.min(120, Math.abs(dragOffset.value))
  return {
    opacity: String(Math.max(.72, 1 - distance / 420)),
    transform: `translate3d(${dragOffset.value}px, 0, 0)`,
  }
})

function onPointerDown(event: PointerEvent) {
  if (announcements.value.length < 2 || event.isPrimary === false) return
  if (event.pointerType === 'mouse' && event.button !== 0) return
  pointerId = event.pointerId
  dragStartX = event.clientX
  dragOffset.value = 0
  dragging.value = true
  stopTimer()
  ;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
}

function onPointerMove(event: PointerEvent) {
  if (!dragging.value || pointerId !== event.pointerId) return
  const distance = event.clientX - dragStartX
  if (Math.abs(distance) > 6) {
    event.preventDefault()
    suppressClick = true
  }
  dragOffset.value = Math.max(-120, Math.min(120, distance))
}

function finishPointer(event: PointerEvent, cancelled = false) {
  if (!dragging.value || pointerId !== event.pointerId) return
  const distance = dragOffset.value
  const target = event.currentTarget as HTMLElement
  if (target.hasPointerCapture?.(event.pointerId)) target.releasePointerCapture(event.pointerId)
  dragging.value = false
  dragOffset.value = 0
  pointerId = undefined
  if (!cancelled && Math.abs(distance) >= 40) move(distance < 0 ? 1 : -1)
  startTimer()
  if (suppressClick) window.setTimeout(() => { suppressClick = false }, 0)
}

function onFocus(value: boolean) {
  focused.value = value
  if (value) stopTimer()
  else startTimer()
}

defineExpose({ move })

watch(
  [() => announcements.value.length, duration, autoplay],
  () => {
    if (activeIndex.value >= announcements.value.length) activeIndex.value = 0
    startTimer()
  },
)

onMounted(() => {
  reducedMotion.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  startTimer()
})

onUnmounted(stopTimer)
</script>

<template>
  <aside
    class="announcement-rail"
    :class="{ 'is-dragging': dragging, 'is-swipeable': announcements.length > 1 }"
    :aria-label="announcements.length > 1 ? '平台公告，可左右滑动切换' : '平台公告'"
    :tabindex="announcements.length > 1 ? 0 : undefined"
    @focusin="onFocus(true)"
    @focusout="onFocus(false)"
    @keydown.left.prevent="move(-1)"
    @keydown.right.prevent="move(1)"
    @pointerdown="onPointerDown"
    @pointermove="onPointerMove"
    @pointerup="finishPointer"
    @pointercancel="finishPointer($event, true)"
  >
    <div class="announcement-rail__mark" aria-hidden="true">
      <span class="announcement-rail__signal"><span /></span>
      <UIcon name="i-lucide-radio" class="size-4" />
      <span class="announcement-rail__mark-label">NOTICE</span>
    </div>

    <div class="announcement-rail__viewport">
      <Transition name="announcement-slide" mode="out-in">
        <div
          :key="`${activeIndex}-${current?.title}`"
          class="announcement-rail__item"
          :style="currentItemStyle"
        >
          <span v-if="current?.badge" class="announcement-rail__badge">{{ current.badge }}</span>
          <strong class="announcement-rail__title">{{ current?.title }}</strong>
          <span v-if="current?.description" class="announcement-rail__description">{{ current.description }}</span>
          <button
            v-if="current?.action_text && current.link"
            type="button"
            class="announcement-rail__action"
            @click="openCurrent"
          >
            {{ current.action_text }}
            <UIcon name="i-lucide-arrow-up-right" class="size-3.5" />
          </button>
        </div>
      </Transition>
    </div>

    <div v-if="announcements.length > 1" class="announcement-rail__pagination">
      <span class="announcement-rail__counter">
        {{ String(activeIndex + 1).padStart(2, '0') }}
        <span>/</span>
        {{ String(announcements.length).padStart(2, '0') }}
      </span>
    </div>

    <span v-if="autoplay" class="announcement-rail__progress" aria-hidden="true">
      <span
        :key="`${activeIndex}-${duration}-${timerCycle}`"
        :class="{ 'is-paused': paused }"
        :style="{ animationDuration: `${duration}ms` }"
      />
    </span>
  </aside>
</template>

<style scoped>
.announcement-rail {
  --announcement-accent: #f97316;
  position: relative;
  display: grid;
  min-height: 74px;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 18px;
  overflow: hidden;
  padding: 13px 14px 13px 16px;
  border: 1px solid color-mix(in srgb, var(--announcement-accent) 18%, var(--ui-border));
  border-radius: 18px;
  color: var(--ui-text-highlighted);
  background: color-mix(in srgb, var(--ui-bg) 96%, var(--announcement-accent) 4%);
  box-shadow: 0 12px 34px -28px color-mix(in srgb, var(--announcement-accent) 65%, transparent);
  touch-action: pan-y;
}

.announcement-rail.is-swipeable { cursor: grab; }
.announcement-rail.is-dragging { cursor: grabbing; }
.announcement-rail.is-dragging .announcement-rail__item { transition: none; }

.announcement-rail::before {
  position: absolute;
  inset-block: 13px;
  left: 0;
  width: 3px;
  border-radius: 0 999px 999px 0;
  background: var(--announcement-accent);
  content: '';
}

.announcement-rail__mark {
  display: flex;
  align-items: center;
  gap: 7px;
  min-height: 42px;
  padding: 0 12px;
  border-right: 1px solid color-mix(in srgb, var(--announcement-accent) 16%, var(--ui-border));
  color: var(--announcement-accent);
}

.announcement-rail__signal {
  position: relative;
  display: grid;
  width: 8px;
  height: 8px;
  place-items: center;
}

.announcement-rail__signal::before,
.announcement-rail__signal span {
  position: absolute;
  border-radius: 999px;
  background: currentColor;
  content: '';
}

.announcement-rail__signal::before {
  width: 6px;
  height: 6px;
}

.announcement-rail__signal span {
  width: 8px;
  height: 8px;
  opacity: .2;
  animation: announcement-pulse 2s ease-out infinite;
}

.announcement-rail__mark-label {
  font-size: 10px;
  font-weight: 800;
  letter-spacing: .14em;
}

.announcement-rail__viewport {
  min-width: 0;
  overflow: hidden;
}

.announcement-rail__item {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 10px;
  white-space: nowrap;
  transition: opacity .16s ease, transform .16s ease;
  user-select: none;
}

.announcement-rail__badge {
  flex: none;
  padding: 4px 8px;
  border-radius: 999px;
  color: var(--announcement-accent);
  background: color-mix(in srgb, var(--announcement-accent) 10%, var(--ui-bg));
  font-size: 10px;
  font-weight: 700;
  letter-spacing: .08em;
}

.announcement-rail__title {
  overflow: hidden;
  flex: none;
  max-width: 36%;
  font-size: 14px;
  letter-spacing: -.01em;
  text-overflow: ellipsis;
}

.announcement-rail__description {
  overflow: hidden;
  min-width: 0;
  color: var(--ui-text-muted);
  font-size: 13px;
  text-overflow: ellipsis;
}

.announcement-rail__description::before {
  margin-right: 10px;
  color: color-mix(in srgb, var(--announcement-accent) 48%, var(--ui-border));
  content: '•';
}

.announcement-rail__action {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: 4px;
  margin-left: auto;
  color: var(--announcement-accent);
  font-size: 12px;
  font-weight: 700;
  transition: gap .2s ease, opacity .2s ease;
}

.announcement-rail__action:hover { gap: 7px; }

.announcement-rail__pagination {
  display: flex;
  align-items: center;
}

.announcement-rail__counter {
  margin-right: 5px;
  color: var(--ui-text-muted);
  font-size: 10px;
  font-variant-numeric: tabular-nums;
  letter-spacing: .05em;
}

.announcement-rail__counter span { opacity: .45; }

.announcement-rail__progress {
  position: absolute;
  right: 0;
  bottom: 0;
  left: 0;
  height: 2px;
  overflow: hidden;
  background: color-mix(in srgb, var(--announcement-accent) 9%, transparent);
}

.announcement-rail__progress span {
  display: block;
  width: 100%;
  height: 100%;
  background: var(--announcement-accent);
  transform-origin: left;
  animation: announcement-progress linear forwards;
}

.announcement-rail__progress span.is-paused { animation-play-state: paused; }

.announcement-slide-enter-active,
.announcement-slide-leave-active { transition: opacity .24s ease, transform .24s ease; }
.announcement-slide-enter-from { opacity: 0; transform: translateY(12px); }
.announcement-slide-leave-to { opacity: 0; transform: translateY(-12px); }

@keyframes announcement-progress {
  from { transform: scaleX(0); }
  to { transform: scaleX(1); }
}

@keyframes announcement-pulse {
  0% { opacity: .32; transform: scale(1); }
  70%, 100% { opacity: 0; transform: scale(2.2); }
}

@media (max-width: 820px) {
  .announcement-rail {
    grid-template-columns: auto minmax(0, 1fr);
    gap: 12px;
  }

  .announcement-rail__mark { padding-inline: 6px 12px; }
  .announcement-rail__mark-label { display: none; }
  .announcement-rail__item { flex-wrap: wrap; gap: 5px 8px; white-space: normal; }
  .announcement-rail__title { max-width: calc(100% - 80px); }
  .announcement-rail__description { width: 100%; white-space: nowrap; }
  .announcement-rail__action { margin-left: 0; }
  .announcement-rail__pagination { display: none; }
}

@media (prefers-reduced-motion: reduce) {
  .announcement-rail__signal span,
  .announcement-rail__progress span { animation: none; }
  .announcement-slide-enter-active,
  .announcement-slide-leave-active { transition: none; }
}
</style>
