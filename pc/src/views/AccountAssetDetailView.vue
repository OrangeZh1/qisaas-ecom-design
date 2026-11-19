<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useToast } from '@nuxt/ui/composables'
import PageHeader from '@/components/ui/PageHeader.vue'
import { loadAccountAssetDetails } from '@/services/ecomDesign'
import { useAuthStore } from '@/stores/auth'
import type { AccountAssetDetails, AccountAssetLog } from '@/types'

const props = defineProps<{ assetType: 'balance' | 'credit' }>()
const toast = useToast()
const auth = useAuthStore()

const details = ref<AccountAssetDetails | null>(null)
const loading = ref(false)
const loadError = ref('')
const pageNo = ref(1)
const pageSize = 20
let loadSequence = 0

const isCredit = computed(() => props.assetType === 'credit')
const title = computed(() => isCredit.value ? '积分明细' : '余额明细')
const description = computed(() => isCredit.value
  ? '查看积分的获取、消耗、退回与调整记录'
  : '查看账户余额的每一笔收入、支出与变动后余额')
const pageCount = computed(() => Math.max(1, Math.ceil((details.value?.count || 0) / pageSize)))

async function loadDetails(targetPage = 1) {
  if (!auth.token) {
    details.value = null
    loadError.value = ''
    loading.value = false
    return
  }
  const sequence = ++loadSequence
  loading.value = true
  loadError.value = ''
  try {
    const result = await loadAccountAssetDetails(props.assetType, targetPage, pageSize, auth.token)
    if (sequence !== loadSequence) return
    details.value = result
    pageNo.value = result.pageNo
  } catch (error) {
    if (sequence !== loadSequence) return
    loadError.value = error instanceof Error ? error.message : `${title.value}加载失败`
    toast.add({ title: loadError.value, icon: 'i-lucide-circle-alert', color: 'error' })
  } finally {
    if (sequence === loadSequence) loading.value = false
  }
}

function changePage(targetPage: number) {
  if (loading.value || targetPage < 1 || targetPage > pageCount.value || targetPage === pageNo.value) return
  void loadDetails(targetPage)
}

function logTitle(log: AccountAssetLog): string {
  return log.remark || log.changeTypeText
}

function formattedChange(log: AccountAssetLog): string {
  const prefix = log.action === 'inc' ? '+' : '-'
  if (isCredit.value) return `${prefix}${Math.round(log.changeAmount).toLocaleString('zh-CN')}`
  return `${prefix}¥${log.changeAmount.toFixed(2)}`
}

function formattedAfter(log: AccountAssetLog): string {
  return isCredit.value
    ? `${Math.round(log.afterAmount).toLocaleString('zh-CN')} 积分`
    : `¥${log.afterAmount.toFixed(2)}`
}

watch(
  [() => auth.token, () => props.assetType],
  () => {
    ++loadSequence
    details.value = null
    pageNo.value = 1
    void loadDetails(1)
  },
  { immediate: true },
)
</script>

<template>
  <div class="mx-auto max-w-5xl space-y-8 px-4 py-8 sm:px-6 sm:py-12">
    <PageHeader
      v-reveal
      eyebrow="账户资产"
      :title="title"
      :description="description"
      :icon="isCredit ? 'i-lucide-coins' : 'i-lucide-wallet-cards'"
    >
      <template #actions>
        <UButton :to="{ name: 'account' }" color="neutral" variant="outline" icon="i-lucide-arrow-left">
          返回账户
        </UButton>
      </template>
    </PageHeader>

    <nav class="inline-flex rounded-xl border border-default bg-muted/35 p-1" aria-label="资产明细类型">
      <RouterLink
        :to="{ name: 'account-balance' }"
        class="flex min-w-28 items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-medium transition-all"
        :class="!isCredit ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
      >
        <UIcon name="i-lucide-wallet-cards" class="size-4" />
        余额明细
      </RouterLink>
      <RouterLink
        :to="{ name: 'account-credits' }"
        class="flex min-w-28 items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-medium transition-all"
        :class="isCredit ? 'bg-default text-highlighted shadow-sm' : 'text-muted hover:text-default'"
      >
        <UIcon name="i-lucide-coins" class="size-4" />
        积分明细
      </RouterLink>
    </nav>

    <div v-if="!auth.isLoggedIn" class="rounded-2xl border border-default bg-default p-8 text-center shadow-sm">
      <UIcon name="i-lucide-lock-keyhole" class="mx-auto size-8 text-dimmed" />
      <h2 class="mt-3 font-semibold text-highlighted">登录后查看真实资产明细</h2>
      <p class="mt-2 text-sm text-muted">资产流水仅对当前账户本人可见。</p>
      <UButton class="mt-5" icon="i-lucide-log-in" @click="auth.openLogin">登录账户</UButton>
    </div>

    <template v-else>
      <div v-if="loading && !details" class="grid gap-4 sm:grid-cols-3" aria-label="正在加载资产概览">
        <USkeleton v-for="item in (isCredit ? 3 : 1)" :key="item" class="h-28 w-full rounded-2xl" />
      </div>

      <div v-else-if="details" :class="isCredit ? 'grid gap-4 sm:grid-cols-3' : 'grid gap-4'">
        <UCard class="rounded-2xl shadow-sm">
          <p class="text-sm text-muted">{{ isCredit ? '当前积分' : '当前余额' }}</p>
          <strong class="mt-2 block text-3xl font-semibold tracking-tight tabular-nums text-highlighted">
            {{ isCredit ? details.creditAccount.balance.toLocaleString('zh-CN') : `¥${details.balance.toFixed(2)}` }}
          </strong>
          <p class="mt-2 text-xs text-dimmed">共 {{ details.count }} 笔变动记录</p>
        </UCard>
        <template v-if="isCredit">
          <UCard class="rounded-2xl shadow-sm">
            <p class="text-sm text-muted">累计获得</p>
            <strong class="mt-2 block text-3xl font-semibold tracking-tight tabular-nums text-success">
              {{ details.creditAccount.totalGranted.toLocaleString('zh-CN') }}
            </strong>
            <p class="mt-2 text-xs text-dimmed">购买、发放与退回累计</p>
          </UCard>
          <UCard class="rounded-2xl shadow-sm">
            <p class="text-sm text-muted">累计消耗</p>
            <strong class="mt-2 block text-3xl font-semibold tracking-tight tabular-nums text-warning">
              {{ details.creditAccount.totalConsumed.toLocaleString('zh-CN') }}
            </strong>
            <p class="mt-2 text-xs text-dimmed">创作任务实际结算累计</p>
          </UCard>
        </template>
      </div>

      <UCard class="rounded-2xl shadow-sm">
        <template #header>
          <div class="flex items-center justify-between gap-3">
            <h2 class="font-semibold tracking-tight text-highlighted">变动记录</h2>
            <span v-if="details" class="text-xs text-muted">第 {{ pageNo }} / {{ pageCount }} 页</span>
          </div>
        </template>

        <div v-if="loading" class="space-y-3" aria-label="正在加载变动记录">
          <USkeleton v-for="item in 5" :key="item" class="h-16 w-full rounded-xl" />
        </div>
        <div v-else-if="loadError" class="py-10 text-center">
          <UIcon name="i-lucide-circle-alert" class="mx-auto size-7 text-error" />
          <p class="mt-3 text-sm text-muted">{{ loadError }}</p>
          <UButton class="mt-4" color="neutral" variant="outline" icon="i-lucide-refresh-cw" @click="loadDetails(pageNo)">
            重新加载
          </UButton>
        </div>
        <div v-else-if="!details || details.logs.length === 0" class="py-10 text-center">
          <UIcon :name="isCredit ? 'i-lucide-coins' : 'i-lucide-receipt-text'" class="mx-auto size-7 text-dimmed" />
          <p class="mt-3 font-medium text-highlighted">暂无{{ isCredit ? '积分' : '余额' }}变动</p>
          <p class="mt-1 text-sm text-muted">发生获取、消费或后台调整后，记录会显示在这里。</p>
        </div>
        <ul v-else class="divide-y divide-default">
          <li v-for="log in details.logs" :key="log.id" class="flex items-start gap-3 py-4 sm:gap-4">
            <span
              class="mt-0.5 grid size-9 shrink-0 place-items-center rounded-full"
              :class="log.action === 'inc' ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning'"
            >
              <UIcon :name="log.action === 'inc' ? 'i-lucide-arrow-down-left' : 'i-lucide-arrow-up-right'" class="size-4" />
            </span>
            <div class="min-w-0 flex-1">
              <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                <p class="font-medium text-highlighted">{{ logTitle(log) }}</p>
                <UBadge color="neutral" variant="subtle" size="sm">{{ log.changeTypeText }}</UBadge>
              </div>
              <p class="mt-1 text-xs text-muted">{{ log.createdAt || '时间未记录' }}</p>
              <p v-if="log.sourceNo || log.serialNo" class="mt-1 truncate text-xs text-dimmed">
                {{ log.sourceNo ? `来源 ${log.sourceNo}` : `流水 ${log.serialNo}` }}
              </p>
            </div>
            <div class="shrink-0 text-right">
              <strong class="font-semibold tabular-nums" :class="log.action === 'inc' ? 'text-success' : 'text-highlighted'">
                {{ formattedChange(log) }}
              </strong>
              <p class="mt-1 text-xs tabular-nums text-dimmed">结余 {{ formattedAfter(log) }}</p>
            </div>
          </li>
        </ul>

        <template v-if="details && details.count > pageSize" #footer>
          <div class="flex items-center justify-between gap-3">
            <span class="text-xs text-muted">共 {{ details.count }} 笔</span>
            <div class="flex gap-2">
              <UButton color="neutral" variant="outline" size="sm" icon="i-lucide-chevron-left" :disabled="pageNo <= 1 || loading" @click="changePage(pageNo - 1)">
                上一页
              </UButton>
              <UButton color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-chevron-right" :disabled="pageNo >= pageCount || loading" @click="changePage(pageNo + 1)">
                下一页
              </UButton>
            </div>
          </div>
        </template>
      </UCard>
    </template>
  </div>
</template>
