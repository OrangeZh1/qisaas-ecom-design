import { ref } from 'vue'
import { cloneDefaultPcHomeDecoration, normalizePcHomeDecoration, type PcHomeDecoration } from '@/data/homeDecoration'
import { loadPcHomeDecoration } from '@/services/ecomDesign'

const decoration = ref<PcHomeDecoration>(cloneDefaultPcHomeDecoration())
const decorationReady = ref(false)
let loadPromise: Promise<PcHomeDecoration | null> | null = null

function applyDecoration(value: unknown): boolean {
  const normalized = normalizePcHomeDecoration(value)
  if (!normalized) return false
  decoration.value = normalized
  return true
}

async function loadDecoration(force = false): Promise<PcHomeDecoration | null> {
  if (!force && loadPromise) return loadPromise
  loadPromise = loadPcHomeDecoration()
    .then((value) => {
      if (value) decoration.value = value
      return value
    })
    .catch((error) => {
      loadPromise = null
      throw error
    })
    .finally(() => {
      decorationReady.value = true
    })
  return loadPromise
}

export function usePcHomeDecoration() {
  return { decoration, decorationReady, applyDecoration, loadDecoration }
}
