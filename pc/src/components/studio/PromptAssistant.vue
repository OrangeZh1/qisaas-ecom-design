<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import { useAuthStore } from '@/stores/auth'
import { polishPrompt, uploadAnalysisImage, viralClonePrompt } from '@/services/ecomDesign'

const prompt = defineModel<string>({ default: '' })
const props = withDefaults(
  defineProps<{
    showClone?: boolean
    maxLength?: number
    materialType?: string
    ratio?: string
  }>(),
  {
    showClone: true,
    maxLength: 0,
    materialType: '',
    ratio: '',
  },
)

const auth = useAuthStore()
const toast = useToast()
const fileInput = ref<HTMLInputElement | null>(null)
const cloneOpen = ref(false)
const polishing = ref(false)
const uploading = ref(false)
const cloning = ref(false)
const requirement = ref('')
const draftImages = ref<Array<{ storagePath: string; previewUrl: string }>>([])

const maxImages = 3
const maxFileSize = 10 * 1024 * 1024
const acceptedTypes = new Set(['image/jpeg', 'image/png', 'image/webp'])
const availableSlots = computed(() => Math.max(0, maxImages - draftImages.value.length))

watch(cloneOpen, (open) => {
  if (!open) return
  draftImages.value = []
  requirement.value = ''
})

function ensureLoggedIn() {
  if (auth.token) return true
  auth.openLogin()
  toast.add({
    title: '登录后即可使用提示词助手',
    description: props.showClone ? '登录成功后可继续润色或爆款复刻。' : '登录成功后可继续润色。',
    icon: 'i-lucide-log-in',
    color: 'warning',
  })
  return false
}

async function handlePolish() {
  if (!ensureLoggedIn()) return
  const currentPrompt = prompt.value.trim()
  if (!currentPrompt) {
    toast.add({
      title: '请先输入需要润色的提示词',
      icon: 'i-lucide-circle-alert',
      color: 'warning',
    })
    return
  }

  polishing.value = true
  try {
    const result = await polishPrompt(
      {
        prompt: currentPrompt,
        material_type: props.materialType || undefined,
        ratio: props.ratio || undefined,
      },
      auth.token,
    )
    const polishedPrompt =
      props.maxLength > 0 ? result.prompt.slice(0, props.maxLength) : result.prompt
    prompt.value = polishedPrompt
    toast.add({
      title: '提示词已润色',
      description:
        props.maxLength > 0 && result.prompt.length > props.maxLength
          ? `已回填并按 ${props.maxLength} 字上限截取，可继续调整。`
          : '已回填到当前创作台，可继续调整。',
      icon: 'i-lucide-wand-sparkles',
      color: 'success',
    })
  } catch (error) {
    toast.add({
      title: error instanceof Error ? error.message : '提示词润色失败',
      icon: 'i-lucide-circle-alert',
      color: 'error',
    })
  } finally {
    polishing.value = false
  }
}

function openClone() {
  if (!ensureLoggedIn()) return
  cloneOpen.value = true
}

function chooseFiles() {
  if (!ensureLoggedIn() || !availableSlots.value) return
  fileInput.value?.click()
}

function removeDraftImage(index: number) {
  draftImages.value = draftImages.value.filter((_, imageIndex) => imageIndex !== index)
}

async function uploadFiles(files: File[]) {
  if (!ensureLoggedIn() || uploading.value || !files.length) return

  const room = availableSlots.value
  if (!room) {
    toast.add({ title: '最多可使用 3 张参考图', icon: 'i-lucide-images', color: 'warning' })
    return
  }

  const valid = files.filter((file) => {
    const accepted =
      acceptedTypes.has(file.type.toLowerCase()) || /\.(?:jpe?g|png|webp)$/i.test(file.name)
    if (!accepted) {
      toast.add({
        title: `${file.name} 格式不支持`,
        description: '仅支持 JPG、PNG、WebP。',
        color: 'warning',
      })
      return false
    }
    if (file.size > maxFileSize) {
      toast.add({
        title: `${file.name} 超过 10MB`,
        description: '请压缩后重新上传。',
        color: 'warning',
      })
      return false
    }
    return true
  })
  const selected = valid.slice(0, room)

  if (valid.length > room) {
    toast.add({
      title: `本次仅上传前 ${room} 张`,
      description: '爆款复刻最多支持 3 张参考图。',
      color: 'warning',
    })
  }
  if (!selected.length) return

  uploading.value = true
  try {
    const images: Array<{ storagePath: string; previewUrl: string }> = []
    let failed = 0
    let firstUploadError = ''
    // 后端按用户串行持有上传锁；逐张上传可同时保证预算原子性和多选体验。
    for (const file of selected) {
      try {
        const uploaded = await uploadAnalysisImage(file, auth.token)
        images.push({
          storagePath: uploaded.storagePath,
          previewUrl: uploaded.previewUrl || uploaded.storagePath,
        })
      } catch (error) {
        failed += 1
        if (!firstUploadError)
          firstUploadError = error instanceof Error ? error.message : '请稍后重试。'
      }
    }
    if (images.length) {
      draftImages.value = [...draftImages.value, ...images].slice(0, maxImages)
      toast.add({
        title: `已上传 ${images.length} 张参考图`,
        icon: 'i-lucide-image-check',
        color: 'success',
      })
    }
    if (failed) {
      toast.add({
        title: `${failed} 张图片上传失败`,
        description: firstUploadError || '请稍后重试。',
        icon: 'i-lucide-circle-alert',
        color: 'error',
      })
    }
  } finally {
    uploading.value = false
  }
}

async function onFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  await uploadFiles(Array.from(input.files || []))
  input.value = ''
}

async function onDrop(event: DragEvent) {
  event.preventDefault()
  await uploadFiles(Array.from(event.dataTransfer?.files || []))
}

async function handleViralClone() {
  if (!ensureLoggedIn()) return
  if (!draftImages.value.length) {
    toast.add({ title: '请先上传至少 1 张参考图', icon: 'i-lucide-image-up', color: 'warning' })
    return
  }

  cloning.value = true
  try {
    const result = await viralClonePrompt(
      {
        images: draftImages.value.map((image) => image.storagePath),
        requirement: requirement.value.trim() || undefined,
      },
      auth.token,
    )
    prompt.value = result.prompt
    cloneOpen.value = false
    toast.add({
      title: '爆款提示词已生成并应用',
      description: '参考图仅用于多模态分析，已将反推结果回填到提示词。',
      icon: 'i-lucide-scan-eye',
      color: 'success',
    })
  } catch (error) {
    toast.add({
      title: error instanceof Error ? error.message : '爆款复刻失败',
      icon: 'i-lucide-circle-alert',
      color: 'error',
    })
  } finally {
    cloning.value = false
  }
}
</script>

<template>
  <section
    class="mt-2.5 flex items-center justify-between gap-2 rounded-xl border border-orange-200/70 bg-orange-50/45 px-3 py-2.5 dark:border-orange-400/15 dark:bg-orange-400/[0.035]"
  >
    <div class="flex min-w-0 shrink items-center gap-2">
      <span aria-hidden="true" class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400" />
      <span class="whitespace-nowrap text-xs font-medium text-muted">提示词助手</span>
    </div>
    <div class="flex shrink-0 items-center gap-1.5">
      <UButton
        size="xs"
        color="primary"
        variant="soft"
        icon="i-lucide-wand-sparkles"
        :loading="polishing"
        :disabled="polishing || cloning"
        @click="handlePolish"
      >
        润色
      </UButton>
      <UButton
        v-if="props.showClone"
        size="xs"
        color="neutral"
        variant="outline"
        icon="i-lucide-scan-eye"
        :disabled="polishing || cloning"
        @click="openClone"
      >
        爆款复刻
      </UButton>
    </div>
  </section>

  <UModal
    v-if="props.showClone"
    v-model:open="cloneOpen"
    title="爆款复刻"
    description="上传参考图，让多模态模型生成可直接用于创作的提示词"
    :dismissible="!uploading && !cloning"
    :ui="{ content: 'sm:max-w-[680px] !rounded-3xl overflow-hidden' }"
  >
    <template #content>
      <section class="flex max-h-[min(88vh,760px)] flex-col overflow-hidden bg-default">
        <header
          class="flex shrink-0 items-center justify-between gap-4 border-b border-default px-5 py-4"
        >
          <div class="min-w-0">
            <div class="flex items-center gap-2">
              <span aria-hidden="true" class="size-1 shrink-0 bg-orange-500 dark:bg-orange-400" />
              <span class="text-[10px] font-semibold uppercase tracking-[0.2em] text-dimmed"
                >Viral clone</span
              >
            </div>
            <h2 class="mt-1.5 text-lg font-semibold tracking-tight text-highlighted">爆款复刻</h2>
            <p class="mt-0.5 text-xs leading-relaxed text-muted">
              分析参考图的视觉结构，生成可继续编辑的复刻提示词。
            </p>
          </div>
          <UButton
            icon="i-lucide-x"
            color="neutral"
            variant="ghost"
            size="sm"
            aria-label="关闭爆款复刻"
            :disabled="uploading || cloning"
            @click="cloneOpen = false"
          />
        </header>

        <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-5">
          <UFormField label="参考图" help="支持 JPG、PNG、WebP，最多 3 张，单张不超过 10MB。">
            <div class="space-y-3">
              <div v-if="draftImages.length" class="grid grid-cols-3 gap-2.5">
                <figure
                  v-for="(image, index) in draftImages"
                  :key="`${image.storagePath}-${index}`"
                  class="group relative aspect-square overflow-hidden rounded-xl border border-default bg-elevated"
                >
                  <img
                    :src="image.previewUrl"
                    :alt="`待分析参考图 ${index + 1}`"
                    class="size-full object-cover"
                  />
                  <span
                    class="absolute bottom-1.5 left-1.5 rounded-md bg-black/60 px-1.5 py-0.5 text-[10px] font-medium text-white"
                    >0{{ index + 1 }}</span
                  >
                  <UButton
                    class="absolute right-1.5 top-1.5"
                    icon="i-lucide-trash-2"
                    color="neutral"
                    variant="solid"
                    size="xs"
                    :aria-label="`删除待分析参考图 ${index + 1}`"
                    :disabled="uploading || cloning"
                    @click="removeDraftImage(index)"
                  />
                </figure>
              </div>

              <button
                v-if="availableSlots"
                type="button"
                class="flex min-h-28 w-full flex-col items-center justify-center gap-2 rounded-2xl border border-dashed border-orange-300/80 bg-orange-50/40 px-4 py-5 text-center transition hover:border-orange-500 hover:bg-orange-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-orange-500 dark:border-orange-400/25 dark:bg-orange-400/[0.025]"
                :disabled="uploading || cloning"
                @click="chooseFiles"
                @drop="onDrop"
                @dragover.prevent
              >
                <span
                  class="flex size-9 items-center justify-center rounded-xl bg-orange-500/10 text-orange-600 dark:text-orange-300"
                >
                  <UIcon
                    :name="uploading ? 'i-lucide-loader-circle' : 'i-lucide-images'"
                    class="size-5"
                    :class="uploading ? 'animate-spin' : ''"
                  />
                </span>
                <span class="text-xs font-medium text-highlighted">{{
                  uploading ? '正在上传参考图…' : '点击或拖入参考图'
                }}</span>
                <span class="text-[11px] text-dimmed">还可添加 {{ availableSlots }} 张</span>
              </button>

              <input
                ref="fileInput"
                type="file"
                class="hidden"
                accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                multiple
                @change="onFileChange"
              />
            </div>
          </UFormField>

          <UFormField label="补充要求（选填）" help="例如保留构图，但换成户外自然光与春季配色。">
            <UTextarea
              v-model="requirement"
              :rows="3"
              class="w-full"
              placeholder="描述希望保留、替换或强化的视觉元素…"
              :disabled="cloning"
            />
          </UFormField>
        </div>

        <footer
          class="flex shrink-0 items-center justify-between gap-3 border-t border-default px-5 py-4"
        >
          <span class="hidden text-[11px] text-dimmed sm:block"
            >模型配置异常会由接口返回明确提示</span
          >
          <div class="ml-auto flex items-center gap-2">
            <UButton
              color="neutral"
              variant="ghost"
              :disabled="uploading || cloning"
              @click="cloneOpen = false"
              >取消</UButton
            >
            <UButton
              color="primary"
              icon="i-lucide-sparkles"
              :loading="cloning"
              :disabled="uploading || !draftImages.length"
              @click="handleViralClone"
            >
              生成并应用提示词
            </UButton>
          </div>
        </footer>
      </section>
    </template>
  </UModal>
</template>
