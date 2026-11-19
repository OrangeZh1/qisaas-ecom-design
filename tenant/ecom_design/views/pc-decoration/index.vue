<template>
    <div class="pc-decoration-page" v-loading="loading">
        <el-card shadow="never" class="overview-card !border-none">
            <div class="overview-head">
                <div>
                    <div class="eyebrow">AI 电商设计 · PC 端</div>
                    <h2>首页装修</h2>
                    <p>装修范围包含首页内容区、侧边栏和底部品牌区，顶部栏继续保持统一。</p>
                </div>
                <div class="actions">
                    <el-button :disabled="!page?.preview_url" @click="openFrontend">打开前台</el-button>
                    <el-button
                        v-perms="['decorate.pc/edit']"
                        type="primary"
                        :disabled="!page?.id"
                        @click="openEditor"
                    >
                        立即装修
                    </el-button>
                </div>
            </div>

            <div class="overview-body">
                <div class="browser-preview">
                    <div class="browser-bar">
                        <span /><span /><span />
                        <div class="address">{{ page?.preview_url || '正在加载 PC 首页…' }}</div>
                    </div>
                    <div class="preview-stage">
                        <iframe v-if="page?.preview_url" :src="page.preview_url" title="PC 首页预览" />
                        <el-empty v-else description="暂无可预览的 PC 首页" />
                    </div>
                </div>

                <aside class="page-summary">
                    <div class="summary-title">当前页面</div>
                    <div class="summary-row"><span>页面名称</span><strong>{{ page?.page_title || 'PC首页' }}</strong></div>
                    <div class="summary-row"><span>页面类型</span><strong>PC 首页</strong></div>
                    <div class="summary-row"><span>生效方式</span><el-tag type="success" size="small">保存即生效</el-tag></div>
                    <div class="summary-row"><span>最近更新</span><strong>{{ page?.update_time || '—' }}</strong></div>
                    <el-alert
                        class="scope-tip"
                        type="info"
                        :closable="false"
                        title="只管理一个首页，不提供新增、复制、删除或设默认页。"
                    />
                </aside>
            </div>
        </el-card>
    </div>
</template>

<script lang="ts" setup>
import { onMounted, ref } from 'vue'
import feedback from '@/utils/feedback'
import { getPcDecorateDetail } from '../../api/ecom_design'

const loading = ref(false)
const page = ref<any>(null)

const loadPage = async () => {
    loading.value = true
    try {
        page.value = await getPcDecorateDetail()
    } catch (error: any) {
        feedback.msgError(error?.message || 'PC 首页装修加载失败')
    } finally {
        loading.value = false
    }
}

const openEditor = () => {
    if (!page.value?.id) return
    const query = new URLSearchParams({
        id: String(page.value.id),
        terminal: 'pc',
        app_code: 'ecom_design'
    })
    window.open(`/tenant/decoration/pages/edit?${query.toString()}`, '_blank', 'noopener')
}

const openFrontend = () => {
    if (!page.value?.preview_url) return
    window.open(String(page.value.preview_url).replace(/([?&])mode=decorate(&|$)/, '$1').replace(/[?&]$/, ''), '_blank', 'noopener')
}

onMounted(loadPage)
</script>

<style lang="scss" scoped>
.pc-decoration-page {
    min-width: 1080px;
    height: 100%;
}

.overview-card,
.overview-card :deep(.el-card__body) {
    height: 100%;
    box-sizing: border-box;
}

.overview-card :deep(.el-card__body) {
    display: flex;
    flex-direction: column;
    padding: 28px;
}

.overview-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 32px;
    margin-bottom: 24px;

    .eyebrow {
        margin-bottom: 8px;
        color: var(--el-color-primary);
        font-size: 12px;
        font-weight: 700;
        letter-spacing: .08em;
        text-transform: uppercase;
    }

    h2 {
        margin: 0 0 8px;
        color: var(--el-text-color-primary);
        font-size: 24px;
    }

    p {
        margin: 0;
        color: var(--el-text-color-secondary);
    }
}

.actions {
    display: flex;
    gap: 10px;
}

.overview-body {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 300px;
    gap: 24px;
    min-height: 0;
    flex: 1;
}

.browser-preview {
    min-height: 560px;
    overflow: hidden;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 18px;
    background: var(--el-bg-color-page);
    box-shadow: 0 16px 42px rgba(29, 42, 72, .08);
}

.browser-bar {
    display: flex;
    align-items: center;
    gap: 7px;
    height: 46px;
    padding: 0 16px;
    border-bottom: 1px solid var(--el-border-color-lighter);
    background: var(--el-bg-color);

    > span {
        width: 9px;
        height: 9px;
        border-radius: 50%;
        background: var(--el-border-color);
    }

    .address {
        min-width: 0;
        flex: 1;
        margin-left: 10px;
        padding: 6px 12px;
        overflow: hidden;
        border-radius: 8px;
        background: var(--el-fill-color-light);
        color: var(--el-text-color-secondary);
        font-size: 12px;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
}

.preview-stage {
    position: relative;
    height: calc(100% - 46px);
    min-height: 514px;

    iframe {
        display: block;
        width: 100%;
        height: 100%;
        border: 0;
        background: #fff;
    }
}

.page-summary {
    padding: 20px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 16px;
    background: var(--el-fill-color-extra-light);
}

.summary-title {
    margin-bottom: 12px;
    font-size: 16px;
    font-weight: 700;
}

.summary-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 14px 0;
    border-bottom: 1px solid var(--el-border-color-extra-light);
    color: var(--el-text-color-secondary);
    font-size: 13px;

    strong {
        color: var(--el-text-color-primary);
        font-weight: 500;
        text-align: right;
    }
}

.scope-tip {
    margin-top: 20px;
}
</style>
