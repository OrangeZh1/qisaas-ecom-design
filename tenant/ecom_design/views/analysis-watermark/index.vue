<template>
    <div class="ecom-config-page analysis-watermark-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy">
                <span class="ecom-config-hero__eyebrow">ANALYSIS REPORT WATERMARK</span>
                <h1>分析报告水印</h1>
                <p>只在用户保存分析报告图片时叠加水印；上传原图与 AI 分析输入始终保持无水印。</p>
            </div>
            <div class="ecom-config-hero__impact">
                <span>当前状态</span>
                <strong>{{ form.enabled ? modeLabel(form.mode) : '默认关闭' }}</strong>
            </div>
        </section>

        <el-card shadow="never" class="!border-none" v-loading="loading">
            <div class="watermark-switch-row">
                <div>
                    <strong>保存报告图片时添加水印</strong>
                    <p>关闭时仍保留下方配置；再次开启即可继续使用。</p>
                </div>
                <el-switch v-model="form.enabled" :active-value="1" :inactive-value="0" />
            </div>

            <el-alert
                class="watermark-boundary-alert"
                type="success"
                :closable="false"
                show-icon
                title="AI 分析只读取无水印原图；水印不会写回素材库，也不会重复叠加。"
            />

            <el-divider />

            <div class="watermark-section-title">
                <div><strong>水印模式</strong><span>文字与图片配置相互独立，组合模式会同时绘制两层。</span></div>
                <el-radio-group v-model="form.mode">
                    <el-radio-button label="text">仅文字</el-radio-button>
                    <el-radio-button label="image">仅图片</el-radio-button>
                    <el-radio-button label="both">文字 + 图片</el-radio-button>
                </el-radio-group>
            </div>

            <div class="watermark-config-grid">
                <section class="watermark-config-card" :data-active="usesText">
                    <div class="watermark-card-heading">
                        <div><span>TEXT WATERMARK</span><strong>文字水印</strong></div>
                        <el-tag :type="usesText ? 'success' : 'info'" effect="light">{{ usesText ? '本模式生效' : '当前不生效' }}</el-tag>
                    </div>
                    <el-form label-position="top">
                        <el-form-item label="文字内容">
                            <el-input v-model="form.text_content" maxlength="64" show-word-limit placeholder="例如 AI电商设计" />
                        </el-form-item>
                        <el-form-item label="透明度">
                            <div class="opacity-control">
                                <el-slider v-model="form.text_opacity" :min="0" :max="100" />
                                <el-input-number v-model="form.text_opacity" :min="0" :max="100" controls-position="right" />
                                <span>%</span>
                            </div>
                        </el-form-item>
                        <el-form-item label="位置">
                            <el-select v-model="form.text_position" class="w-full">
                                <el-option v-for="item in positionOptions" :key="item.value" :label="item.label" :value="item.value" />
                            </el-select>
                        </el-form-item>
                    </el-form>
                </section>

                <section class="watermark-config-card" :data-active="usesImage">
                    <div class="watermark-card-heading">
                        <div><span>IMAGE WATERMARK</span><strong>图片水印</strong></div>
                        <el-tag :type="usesImage ? 'success' : 'info'" effect="light">{{ usesImage ? '本模式生效' : '当前不生效' }}</el-tag>
                    </div>
                    <el-form label-position="top">
                        <el-form-item label="图片素材">
                            <div class="w-full">
                                <material-picker v-model="form.image_url" :limit="1" type="image" />
                                <div class="form-tips">仅允许选择当前租户素材库图片；推荐透明背景 PNG，导出时自动等比缩放。</div>
                            </div>
                        </el-form-item>
                        <el-form-item label="透明度">
                            <div class="opacity-control">
                                <el-slider v-model="form.image_opacity" :min="0" :max="100" />
                                <el-input-number v-model="form.image_opacity" :min="0" :max="100" controls-position="right" />
                                <span>%</span>
                            </div>
                        </el-form-item>
                        <el-form-item label="位置">
                            <el-select v-model="form.image_position" class="w-full">
                                <el-option v-for="item in positionOptions" :key="item.value" :label="item.label" :value="item.value" />
                            </el-select>
                        </el-form-item>
                    </el-form>
                </section>
            </div>

            <div class="watermark-preview-section">
                <div class="watermark-section-title">
                    <div><strong>导出预览</strong><span>预览用于确认层级、位置与透明度，最终报告会按完整画布尺寸绘制。</span></div>
                </div>
                <div class="report-preview" :data-disabled="!form.enabled">
                    <div class="report-preview__header">
                        <span>ANALYSIS REPORT</span><strong>商品素材诊断报告</strong><small>结构化评分 · 可见证据 · 行动建议</small>
                    </div>
                    <div class="report-preview__body">
                        <i v-for="index in 6" :key="index" :style="{ width: `${46 + (index % 3) * 18}%` }" />
                    </div>
                    <span
                        v-if="form.enabled && usesText && form.text_content"
                        class="preview-text-watermark"
                        :style="{ ...positionStyle(form.text_position), opacity: Number(form.text_opacity) / 100 }"
                    >{{ form.text_content }}</span>
                    <img
                        v-if="form.enabled && usesImage && form.image_url"
                        class="preview-image-watermark"
                        :src="form.image_url"
                        alt="图片水印预览"
                        :style="{ ...positionStyle(form.image_position), opacity: Number(form.image_opacity) / 100 }"
                    >
                    <div v-if="!form.enabled" class="report-preview__disabled">水印已关闭，保存图片保持原样</div>
                </div>
            </div>

            <div class="watermark-actions">
                <el-button @click="loadConfig">恢复已保存配置</el-button>
                <el-button type="primary" :loading="saving" v-perms="['app.ecom_design.analysis_watermark/save']" @click="handleSave">保存配置</el-button>
            </div>
        </el-card>
    </div>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import feedback from '@/utils/feedback'
import { analysisWatermarkDetail, analysisWatermarkSave } from '../../api/ecom_design'

const defaults = {
    enabled: 0,
    mode: 'text',
    text_content: 'AI电商设计',
    text_opacity: 18,
    text_position: 'bottom-right',
    image_url: '',
    image_opacity: 18,
    image_position: 'bottom-left',
    image_available: 0
}
const positionOptions = [
    { label: '左上', value: 'top-left' },
    { label: '上中', value: 'top-center' },
    { label: '右上', value: 'top-right' },
    { label: '左中', value: 'middle-left' },
    { label: '正中', value: 'middle-center' },
    { label: '右中', value: 'middle-right' },
    { label: '左下', value: 'bottom-left' },
    { label: '下中', value: 'bottom-center' },
    { label: '右下', value: 'bottom-right' }
]
const form = reactive<any>({ ...defaults })
const loading = ref(false)
const saving = ref(false)
const usesText = computed(() => ['text', 'both'].includes(form.mode))
const usesImage = computed(() => ['image', 'both'].includes(form.mode))
const modeLabel = (mode: string) => ({ text: '仅文字', image: '仅图片', both: '文字 + 图片' }[mode] || '已开启')

const positionStyle = (position: string) => {
    const map: Record<string, Record<string, string>> = {
        'top-left': { top: '18px', left: '20px' },
        'top-center': { top: '18px', left: '50%', transform: 'translateX(-50%)' },
        'top-right': { top: '18px', right: '20px' },
        'middle-left': { top: '50%', left: '20px', transform: 'translateY(-50%)' },
        'middle-center': { top: '50%', left: '50%', transform: 'translate(-50%, -50%)' },
        'middle-right': { top: '50%', right: '20px', transform: 'translateY(-50%)' },
        'bottom-left': { bottom: '18px', left: '20px' },
        'bottom-center': { bottom: '18px', left: '50%', transform: 'translateX(-50%)' },
        'bottom-right': { right: '20px', bottom: '18px' }
    }
    return map[position] || map['bottom-right']
}

const loadConfig = async () => {
    loading.value = true
    try {
        const response: any = await analysisWatermarkDetail()
        const data = response?.data && typeof response.data === 'object' ? response.data : response
        Object.assign(form, defaults, data || {})
        form.enabled = Number(form.enabled || 0)
        form.text_opacity = Number(form.text_opacity ?? defaults.text_opacity)
        form.image_opacity = Number(form.image_opacity ?? defaults.image_opacity)
        if (form.image_url && !form.image_available) form.image_url = ''
    } finally {
        loading.value = false
    }
}

const handleSave = async () => {
    if (form.enabled && usesText.value && !String(form.text_content || '').trim()) {
        return feedback.msgError('启用文字水印时必须填写水印文字')
    }
    if (form.enabled && usesImage.value && !String(form.image_url || '').trim()) {
        return feedback.msgError('启用图片水印时必须选择水印素材')
    }
    saving.value = true
    try {
        const payload = {
            enabled: Number(form.enabled || 0),
            mode: form.mode,
            text_content: String(form.text_content || '').trim(),
            text_opacity: Math.round(Number(form.text_opacity || 0)),
            text_position: form.text_position,
            image_url: String(form.image_url || '').trim(),
            image_opacity: Math.round(Number(form.image_opacity || 0)),
            image_position: form.image_position
        }
        await analysisWatermarkSave(payload)
        feedback.msgSuccess('分析报告水印配置已保存')
        await loadConfig()
    } finally {
        saving.value = false
    }
}

onMounted(loadConfig)
</script>

<style scoped>
.watermark-switch-row,
.watermark-section-title,
.watermark-card-heading,
.watermark-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
}

.watermark-switch-row strong,
.watermark-section-title strong,
.watermark-card-heading strong {
    color: var(--el-text-color-primary);
    font-size: 15px;
}

.watermark-switch-row p,
.watermark-section-title span {
    margin: 6px 0 0;
    color: var(--el-text-color-secondary);
    font-size: 13px;
}

.watermark-boundary-alert { margin-top: 18px; }
.watermark-section-title { margin-bottom: 18px; }

.watermark-config-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px;
}

.watermark-config-card {
    padding: 20px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 14px;
    background: var(--el-fill-color-lighter);
    transition: border-color 180ms ease, box-shadow 180ms ease;
}

.watermark-config-card[data-active='true'] {
    border-color: color-mix(in srgb, var(--el-color-primary) 36%, var(--el-border-color-lighter));
    box-shadow: 0 12px 30px rgb(15 23 42 / 5%);
}

.watermark-card-heading { margin-bottom: 18px; }
.watermark-card-heading > div { display: grid; gap: 4px; }
.watermark-card-heading span { color: var(--el-color-primary); font-size: 10px; font-weight: 700; letter-spacing: .12em; }

.opacity-control {
    display: grid;
    grid-template-columns: minmax(120px, 1fr) 118px 16px;
    align-items: center;
    gap: 12px;
    width: 100%;
}

.opacity-control > span { color: var(--el-text-color-secondary); font-size: 12px; }
.watermark-preview-section { margin-top: 24px; }

.report-preview {
    position: relative;
    min-height: 330px;
    overflow: hidden;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 16px;
    background: #f4f5f4;
}

.report-preview__header {
    display: flex;
    min-height: 112px;
    flex-direction: column;
    justify-content: center;
    padding: 24px 34px;
    color: white;
    background: linear-gradient(135deg, #171717, #422719);
}

.report-preview__header span { color: #fdba74; font-size: 10px; font-weight: 700; letter-spacing: .14em; }
.report-preview__header strong { margin-top: 8px; font-size: 20px; }
.report-preview__header small { margin-top: 6px; color: rgb(255 255 255 / 52%); }

.report-preview__body {
    display: grid;
    gap: 14px;
    padding: 28px 34px;
}

.report-preview__body i { display: block; height: 12px; border-radius: 999px; background: #dde2df; }
.preview-text-watermark,
.preview-image-watermark { position: absolute; z-index: 2; pointer-events: none; }
.preview-text-watermark { color: #c2410c; font-size: 20px; font-weight: 700; white-space: nowrap; }
.preview-image-watermark { width: auto; max-width: 19%; height: auto; max-height: 24%; object-fit: contain; }

.report-preview__disabled {
    position: absolute;
    inset: 0;
    display: grid;
    place-items: center;
    color: var(--el-text-color-secondary);
    background: rgb(244 245 244 / 62%);
    font-size: 13px;
    font-weight: 600;
    backdrop-filter: blur(1px);
}

.watermark-actions {
    justify-content: flex-end;
    margin-top: 24px;
    padding-top: 20px;
    border-top: 1px solid var(--el-border-color-lighter);
}

@media (max-width: 900px) {
    .watermark-config-grid { grid-template-columns: 1fr; }
}

@media (max-width: 640px) {
    .watermark-switch-row,
    .watermark-section-title { align-items: flex-start; flex-direction: column; }
    .watermark-section-title :deep(.el-radio-group) { display: grid; width: 100%; grid-template-columns: repeat(3, 1fr); }
    .watermark-section-title :deep(.el-radio-button__inner) { width: 100%; padding-inline: 8px; }
    .opacity-control { grid-template-columns: 1fr 105px 16px; }
}
</style>
