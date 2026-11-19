<template>
    <div class="scene-assignment-page">
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.name" placeholder="场景名称" clearable /></el-form-item>
                <el-form-item label="业务场景">
                    <el-select v-model="formData.task_type" clearable placeholder="请选择业务场景" class="w-[170px]" style="width: 180px">
                        <el-option v-for="item in taskSceneOptions" :key="item.value" :label="item.label" :value="item.value" />
                    </el-select>
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="请选择状态" class="w-[110px]" style="width: 132px">
                        <el-option label="启用" :value="1" />
                        <el-option label="禁用" :value="0" />
                    </el-select>
                </el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <el-alert
                class="model-reuse-guide"
                type="info"
                :closable="false"
                show-icon
                title="场景只选择模型，不再重复配置接口"
                description="图片、视频、文本和分析场景都复用模型能力库中的模型；API Key 与 Base URL 统一在“AI 接口”维护一次。"
            />
            <div class="toolbar-row">
                <div>
                    <div class="toolbar-title">场景与模型分配</div>
                    <div class="toolbar-sub">每个业务场景配置默认、兜底和客户可选模型；图片、视频参数与积分按模型独立保存。</div>
                </div>
                <el-button type="primary" v-perms="['app.ecom_design.ai_scene_assignment/add']" @click="openEdit()">新增场景</el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="场景" min-width="190">
                    <template #default="{ row }">
                        <div class="scene-cell">
                            <strong>{{ row.name }}</strong>
                            <span>{{ taskSceneLabel(row.task_type) }}</span>
                            <span v-if="row.model_code" class="scene-model-mobile">模型：{{ optionName(modelOptions, row.model_code) }}</span>
                            <span v-else class="scene-model-mobile scene-model-mobile--warning">未分配 / 需配置</span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="模型" min-width="230" show-overflow-tooltip>
                    <template #default="{ row }">
                        <div class="model-binding-cell">
                            <div v-if="row.model_code" class="model-binding-primary">{{ optionName(modelOptions, row.model_code) }}</div>
                            <el-tag v-else type="warning" effect="plain">未分配 / 需配置</el-tag>
                            <span class="muted">{{ singleModelScene(row.scene_type, row.task_type) ? '固定单模型' : `兜底：${optionName(modelOptions, row.fallback_model_code, '未配置')}` }}</span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="积分价格" min-width="220" show-overflow-tooltip>
                    <template #default="{ row }">{{ creditSummary(row.extra_config, row.task_type, row.scene_type) }}</template>
                </el-table-column>
                <el-table-column label="状态" width="100">
                    <template #default="{ row }">
                        <el-switch v-model="row.status" v-perms="['app.ecom_design.ai_scene_assignment/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.ai_scene_assignment/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.ai_scene_assignment/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showEdit" title="场景与模型" width="860px" class="scene-dialog">
            <el-form label-width="120px">
                <div class="form-grid">
                    <el-form-item label="业务场景">
                        <el-select v-model="editForm.task_type" filterable class="w-full" @change="handleTaskTypeChange">
                            <el-option v-for="item in taskSceneOptions" :key="item.value" :label="item.label" :value="item.value" />
                        </el-select>
                    </el-form-item>
                    <el-form-item label="场景名称"><el-input v-model="editForm.name" placeholder="例如 主图生成场景" /></el-form-item>
                    <el-form-item label="主模型">
                        <el-select v-model="editForm.model_code" :disabled="isFashionFixedScene" filterable class="w-full" placeholder="选择主模型" @change="handleModelChange">
                            <el-option v-for="item in filteredModelOptions" :key="item.code" :label="modelOptionLabel(item)" :value="item.code" :disabled="item.available === false" />
                        </el-select>
                        <div v-if="!availableModelOptions.length" class="field-tip field-tip--warning">暂无符合当前场景能力且可执行的模型，请先完成“AI 接口”和“模型能力”配置。</div>
                        <div v-else-if="selectedModel?.scene_compatible === false" class="field-tip field-tip--warning">历史绑定模型不具备当前场景要求的“{{ selectedModel.scene_requirement || '执行' }}”能力，请重新选择。</div>
                        <div v-else-if="selectedModel?.available === false" class="field-tip field-tip--warning">当前绑定模型尚未连接服务商；已有 720p 等能力和售价会保留显示，连接完成前不能保存为可执行场景。</div>
                    </el-form-item>
                    <el-form-item v-if="!isSingleModelScene" label="兜底模型">
                        <el-select v-model="editForm.fallback_model_code" filterable clearable class="w-full" @change="handleFallbackModelChange">
                            <el-option v-for="item in selectableModelOptions" :key="item.code" :label="modelOptionLabel(item)" :value="item.code" />
                        </el-select>
                    </el-form-item>
                    <el-form-item v-if="!isSingleModelScene" label="客户可选模型" class="form-grid-wide">
                        <el-select v-model="selectableModelCodes" multiple filterable collapse-tags collapse-tags-tooltip class="w-full" placeholder="选择客户可主动切换的模型" @change="handleSelectableModelsChange">
                            <el-option v-for="item in selectableModelOptions" :key="item.code" :label="modelOptionLabel(item)" :value="item.code" />
                        </el-select>
                        <div class="field-tip">候选模型已按当前业务场景的真实能力过滤；主模型是默认值，客户只能切换这里明确授权的模型。</div>
                    </el-form-item>
                    <el-form-item v-else label="模型策略" class="form-grid-wide">
                        <div class="fixed-model-policy">{{ isFashionFixedScene ? '当前时尚工具固定使用内置多米 Image2（gpt-image-2），不支持自定义接口、兜底模型或客户切换模型。' : '当前场景固定使用一个主模型，不设置兜底，也不允许客户切换模型。' }}</div>
                    </el-form-item>
                </div>

                <div class="billing-card">
                    <div class="billing-copy">
                        <strong>允许规格与模型参数</strong>
                        <span>比例和尺寸来自“图片/视频规格”库；客户自建规格需在这里分配给业务场景，PC 才会展示。</span>
                    </div>
                    <el-form-item v-if="requiresSpecs" label="允许规格" class="billing-field">
                        <el-select v-model="editForm.spec_codes" multiple filterable collapse-tags collapse-tags-tooltip class="w-full" placeholder="选择该场景允许的规格">
                            <el-option v-for="item in filteredSpecOptions" :key="item.code" :label="specOptionLabel(item)" :value="item.code" />
                        </el-select>
                    </el-form-item>
                    <el-form-item v-if="!isSingleModelScene && selectableModelCodes.length > 1" label="计价模型" class="billing-field">
                        <el-select v-model="pricingModelCode" filterable class="w-full" placeholder="选择要设置积分的模型">
                            <el-option v-for="item in pricingModelOptions" :key="item.code" :label="`${modelOptionLabel(item)}${item.code === editForm.fallback_model_code ? ' · 兜底' : item.code === editForm.model_code ? ' · 默认' : ''}`" :value="item.code" />
                        </el-select>
                        <div class="field-tip">每个客户可选模型独立保存参数售价；兜底模型不会再继承默认模型积分。</div>
                    </el-form-item>
                    <el-form-item v-if="!isVideoScene" :label="isDetailPage ? '单段积分价格' : '积分价格'" class="billing-field">
                        <el-input-number v-model="activeBaseCredits" :min="0" :max="1000000" :precision="2" :step="1" />
                        <div v-if="isDetailPage" class="field-tip">套餐额度可用时按实际段落数消耗生成额度；套餐额度不足时，按“单段积分价格 × 已选段落数”扣除用户积分，任务失败自动退回。</div>
                        <div v-else class="field-tip">套餐对应额度可用时优先消耗套餐额度；套餐额度不足时按此价格扣除用户积分，任务失败自动退回。</div>
                    </el-form-item>
                    <el-form-item v-if="isImageScene" label="批量生成并发数" class="billing-field">
                        <el-input-number v-model="executionConfig.image_batch_concurrency" :min="1" :max="10" :step="1" />
                        <div class="field-tip">普通生图默认按本次选择数量全部并发（最多 10 张）；详情长图每批最多并发 10 段，超出后自动续批。</div>
                    </el-form-item>
                    <div v-if="isVideoScene" class="video-price-editor">
                        <div class="video-price-head">
                            <div>
                                <strong>清晰度 × 视频时长售价</strong>
                                <span>选项来自当前计价模型自己的已核验技术能力；不同模型的秒数和清晰度互不复用。每条视频按所选组合售价扣积分，多条生成按条数相乘。</span>
                            </div>
                            <el-tag effect="plain">{{ videoCreditMatrix.filter((item) => item.enabled).length }} 个组合</el-tag>
                        </div>
                        <div v-if="!videoCreditMatrix.length" class="video-price-empty">
                            请先到“模型能力”中为当前模型配置清晰度和视频时长。
                        </div>
                        <div v-else class="video-price-table">
                            <div class="video-price-row is-head"><span>启用</span><span>清晰度</span><span>时长</span><span>售价（积分/条）</span></div>
                            <div v-for="item in videoCreditMatrix" :key="`${item.resolution}-${item.duration}`" class="video-price-row">
                                <el-checkbox v-model="item.enabled" :aria-label="`启用 ${item.resolution} ${item.duration}秒售价`" />
                                <span>{{ item.resolution }}</span>
                                <span>{{ item.duration }} 秒</span>
                                <el-input-number v-model="item.credits" :disabled="!item.enabled" :min="0" :max="1000000" :precision="2" :step="1" controls-position="right" />
                            </div>
                        </div>
                        <div class="field-tip">套餐视频额度可用时优先消耗套餐额度；不足时按“组合售价 × 生成条数”扣除用户积分，任务失败自动退回。</div>
                    </div>
                </div>

                <el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.ai_scene_assignment/status']" :active-value="1" :inactive-value="0" /></el-form-item>
                <el-form-item label="备注"><el-input v-model="editForm.remark" type="textarea" :rows="2" /></el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="showEdit = false">取消</el-button>
                <el-button type="primary" @click="handleSave">保存</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup>
import { computed, reactive, ref, onMounted } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { aiModelOptions, aiSceneAssignmentLists, aiSceneAssignmentAdd, aiSceneAssignmentEdit, aiSceneAssignmentDelete, aiSceneAssignmentStatus, specOptions } from '../../api/ecom_design'

const FASHION_FIXED_TASKS = ['fashion_try_on', 'model_background', 'pose_variation']
const FASHION_MODEL_CODE = 'builtin_image'
const isFashionTask = (taskType) => FASHION_FIXED_TASKS.includes(String(taskType || ''))
const taskSceneOptions = [
    { label: '主图生成', value: 'main_image', scene_type: 'image', skill_code: 'main_image', material_type: 'main_image', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_4_3'], base_credits: 6 },
    { label: '参考仿制', value: 'reference_clone', scene_type: 'image', skill_code: 'reference_clone', material_type: 'main_image', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_4_3', 'image_16_9'], base_credits: 8 },
    { label: '详情长图', value: 'detail_page', scene_type: 'image', skill_code: 'detail_seg', material_type: 'detail_page', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_slice', 'image_3_4', 'image_16_9'], base_credits: 10 },
    { label: 'SKU 换色', value: 'sku_image', scene_type: 'image', skill_code: 'sku_recolor', material_type: 'sku_image', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_1_1'], base_credits: 8 },
    { label: '背景替换', value: 'bg_replace', scene_type: 'image', skill_code: 'bg_replace', material_type: 'main_image', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_4_3'], base_credits: 5 },
    { label: '局部重绘', value: 'inpaint', scene_type: 'image', skill_code: 'inpaint', material_type: 'main_image', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_4_3'], base_credits: 5 },
    { label: 'Banner 生成', value: 'banner', scene_type: 'image', skill_code: 'banner_gen', material_type: 'banner', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_16_9', 'image_4_3'], base_credits: 8 },
    { label: 'AI 换装', value: 'fashion_try_on', scene_type: 'image', skill_code: 'fashion_try_on', material_type: 'fashion_try_on', platform_code: '', model_code: FASHION_MODEL_CODE, fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_4_3', 'image_9_16'], base_credits: 6 },
    { label: '模特换背景', value: 'model_background', scene_type: 'image', skill_code: 'model_background', material_type: 'model_background', platform_code: '', model_code: FASHION_MODEL_CODE, fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_4_3', 'image_9_16'], base_credits: 6 },
    { label: '动作裂变', value: 'pose_variation', scene_type: 'image', skill_code: 'pose_variation', material_type: 'pose_variation', platform_code: '', model_code: FASHION_MODEL_CODE, fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_4_3', 'image_9_16'], base_credits: 6 },
    { label: '主图预测', value: 'main_image_predict', scene_type: 'analysis', skill_code: 'main_image_predict', material_type: 'main_image', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4'], base_credits: 3 },
    { label: '详情页分析', value: 'detail_page_analyze', scene_type: 'analysis', skill_code: 'detail_page_analyze', material_type: 'detail_page', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_slice', 'image_3_4', 'image_16_9'], base_credits: 5 },
    { label: '店铺图片分析', value: 'store_image_analyze', scene_type: 'analysis', skill_code: 'store_image_analyze', material_type: 'custom_material', platform_code: '', model_code: '', fallback_model_code: '', spec_codes: ['image_1_1', 'image_3_4', 'image_16_9'], base_credits: 5 },
    { label: '产品短视频', value: 'product_video', scene_type: 'video', skill_code: 'video', material_type: 'product_video', platform_code: 'douyin', model_code: '', fallback_model_code: '', spec_codes: ['video_9_16', 'video_16_9', 'video_1_1'], base_credits: 20 },
    { label: '爆款视频复刻', value: 'viral_video_remix', scene_type: 'video', skill_code: 'video', material_type: 'viral_video_remix', platform_code: 'douyin', model_code: '', fallback_model_code: '', spec_codes: ['video_9_16', 'video_16_9'], base_credits: 28 }
]
const taskSceneMeta = (value) => taskSceneOptions.find((item) => item.value === value)
const taskSceneLabel = (value) => taskSceneMeta(value)?.label || value || '-'
const formData = reactive({ name: '', scene_type: '', task_type: '', model_code: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: aiSceneAssignmentLists, params: formData })
const showEdit = ref(false)
const modelOptions = ref([])
const availableSpecOptions = ref([])
const rawExtraConfig = ref('{}')
const executionConfig = reactive({ image_batch_concurrency: 10 })
const selectableModelCodes = ref([])
const pricingModelCode = ref('')
const modelPricingEditors = reactive({})
const defaultForm = {
    id: 0,
    code: '',
    name: '',
    scene_type: 'image',
    skill_code: '',
    task_type: '',
    material_type: '',
    platform_code: '',
    spec_codes: [],
    model_code: '',
    fallback_model_code: '',
    priority: 100,
    extra_config: '{}',
    remark: '',
    sort: 0,
    status: 1
}
const editForm = reactive({ ...defaultForm })
const isDetailPage = computed(() => editForm.task_type === 'detail_page' || (editForm.material_type === 'detail_page' && editForm.skill_code === 'detail_seg'))
const isVideoScene = computed(() => editForm.scene_type === 'video')
const isImageScene = computed(() => editForm.scene_type === 'image')
const singleModelScene = (sceneType, taskType) => taskType === 'background_remove' || isFashionTask(taskType) || ['analysis', 'copywriting'].includes(sceneType)
const isSingleModelScene = computed(() => singleModelScene(editForm.scene_type, editForm.task_type))
const isFashionFixedScene = computed(() => isFashionTask(editForm.task_type))
const requiresSpecs = computed(() => ['image', 'video'].includes(editForm.scene_type) && editForm.task_type !== 'background_remove')
const filteredSpecOptions = computed(() => {
    var expectedKind = editForm.scene_type === 'video' ? 'video' : 'image'
    return availableSpecOptions.value.filter((item) => item.kind === expectedKind)
})
const filteredModelOptions = computed(() => {
    return modelOptions.value.filter((item) => {
        if (item.scene_compatible === false) return false
        if (item.available === false && item.code !== editForm.model_code) return false
        return true
    })
})
const availableModelOptions = computed(() => filteredModelOptions.value.filter((item) => item.available !== false))
const selectedModel = computed(() => modelOptions.value.find((item) => item.code === editForm.model_code))
const selectableModelOptions = computed(() => filteredModelOptions.value.filter((item) => item.available !== false))
const pricingModelOptions = computed(() => selectableModelCodes.value
    .map((code) => modelOptions.value.find((item) => item.code === code && item.available !== false))
    .filter(Boolean))
const activePricingEditor = computed(() => modelPricingEditors[pricingModelCode.value] || { base_credits: 0, video_credit_matrix: [] })
const activeBaseCredits = computed({
    get: () => Number(activePricingEditor.value.base_credits || 0),
    set: (value) => { if (modelPricingEditors[pricingModelCode.value]) modelPricingEditors[pricingModelCode.value].base_credits = Number(value || 0) }
})
const videoCreditMatrix = computed(() => activePricingEditor.value.video_credit_matrix || [])
const normalizeResult = (result) => Array.isArray(result) ? result : (Array.isArray(result?.data) ? result.data : [])
const parseJsonObject = (value, fallback = {}) => {
    if (value && typeof value === 'object' && !Array.isArray(value)) return value
    try {
        var parsed = JSON.parse(String(value || '').trim() || '{}')
        return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : fallback
    } catch (e) {
        return fallback
    }
}
const normalizeList = (value) => {
    if (Array.isArray(value)) return value.map(String).filter(Boolean)
    try {
        var parsed = JSON.parse(String(value || '[]'))
        return Array.isArray(parsed) ? parsed.map(String).filter(Boolean) : []
    } catch (e) {
        return []
    }
}
const configFromExtra = (value) => {
    var config = parseJsonObject(value, {})
    var credit = parseJsonObject(config.credit_rule || config.credits, {})
    return {
        config,
        credit,
        base_credits: Number(credit.base_credits || 0),
        image_batch_concurrency: Number(config.image_batch_concurrency || 10)
    }
}
const optionName = (options, code, emptyLabel = '-') => options.find((item) => item.code === code)?.name || code || emptyLabel
const modelOptionLabel = (item) => `${item.name} / ${item.model_name || item.code}`
const specOptionLabel = (item) => `${item.name || item.code} · ${item.ratio || '-'}${item.scene ? ` · ${item.scene}` : ''}`
const modelCapabilityValues = (model, key) => {
    var params = parseJsonObject(model?.default_params, {})
    var schema = parseJsonObject(params.param_schema || params, {})
    return Array.from(new Set((Array.isArray(schema[key]) ? schema[key] : [])
        .map((item) => String(item?.value ?? item ?? '').trim())
        .filter(Boolean)))
}
const videoCapabilityPairs = (model) => {
    var params = parseJsonObject(model?.default_params, {})
    var schema = parseJsonObject(params.param_schema || params, {})
    var profile = parseJsonObject(schema.provider_profile, {})
    var combinations = Array.isArray(profile.video_combinations) ? profile.video_combinations : []
    var verifiedPairs = combinations.map((item) => ({
        resolution: String(item?.resolution || item?.quality || '').trim(),
        duration: String(item?.duration || '').trim()
    })).filter((item) => item.resolution && item.duration)
    var pairs = verifiedPairs.length
        ? verifiedPairs
        : modelCapabilityValues(model, 'qualities').flatMap((resolution) => modelCapabilityValues(model, 'durations').map((duration) => ({ resolution, duration })))
    var unique = new Map()
    pairs.forEach((item) => unique.set(`${item.resolution.toLowerCase()}|${item.duration}`, item))
    return Array.from(unique.values())
}
const defaultCreditsForRule = (rule, fallback = 0) => {
    var rules = Array.isArray(rule?.video_credit_rules) ? rule.video_credit_rules : []
    var prices = rules.map((item) => Number(item?.credits)).filter((value) => Number.isFinite(value) && value >= 0)
    return prices.length ? prices[0] : Number(rule?.base_credits ?? fallback ?? 0)
}
const buildPricingEditor = (code, rule = {}, fallbackCredits = 0, autoEnable = false) => {
    var model = modelOptions.value.find((item) => item.code === code)
    var configuredRules = Array.isArray(rule?.video_credit_rules) ? rule.video_credit_rules : []
    var configured = new Map(configuredRules.map((item) => [`${String(item.resolution || item.quality || '').toLowerCase()}|${String(item.duration || '')}`, item]))
    var defaultCredits = defaultCreditsForRule(rule, fallbackCredits)
    return {
        base_credits: Number(rule?.base_credits ?? fallbackCredits ?? 0),
        unit: String(rule?.unit || (isDetailPage.value ? 'image' : 'task')),
        legacy_rule: { ...parseJsonObject(rule, {}) },
        video_credit_matrix: videoCapabilityPairs(model).map((pair) => {
            var row = configured.get(`${pair.resolution.toLowerCase()}|${pair.duration}`)
            return {
                resolution: pair.resolution,
                duration: pair.duration,
                credits: Number(row?.credits ?? defaultCredits ?? 0),
                enabled: Boolean(row) || autoEnable
            }
        })
    }
}
const resetPricingEditors = () => Object.keys(modelPricingEditors).forEach((code) => delete modelPricingEditors[code])
const ensurePricingEditor = (code, rule = null, fallbackRule = {}) => {
    if (!code || modelPricingEditors[code]) return
    var source = rule && typeof rule === 'object' ? rule : fallbackRule
    modelPricingEditors[code] = buildPricingEditor(
        code,
        source,
        defaultCreditsForRule(fallbackRule, taskSceneMeta(editForm.task_type)?.base_credits || 0),
        !rule
    )
}
const syncSelectableModels = () => {
    var allowed = new Set(selectableModelOptions.value.map((item) => item.code))
    if (isSingleModelScene.value) {
        if (isFashionFixedScene.value) editForm.model_code = FASHION_MODEL_CODE
        editForm.fallback_model_code = ''
        selectableModelCodes.value = editForm.model_code && allowed.has(editForm.model_code)
            ? [editForm.model_code]
            : []
        var fixedRule = configFromExtra(rawExtraConfig.value).credit
        selectableModelCodes.value.forEach((code) => ensurePricingEditor(code, null, fixedRule))
        pricingModelCode.value = selectableModelCodes.value[0] || ''
        return
    }
    var codes = selectableModelCodes.value.filter((code) => allowed.has(code))
    for (var code of [editForm.model_code, editForm.fallback_model_code]) {
        if (code && allowed.has(code) && !codes.includes(code)) codes.push(code)
    }
    selectableModelCodes.value = codes
    var fallbackRule = configFromExtra(rawExtraConfig.value).credit
    codes.forEach((code) => ensurePricingEditor(code, null, fallbackRule))
    if (!codes.includes(pricingModelCode.value)) pricingModelCode.value = editForm.model_code && codes.includes(editForm.model_code) ? editForm.model_code : (codes[0] || '')
}
const creditSummary = (value, taskType = '', sceneType = '') => {
    var parsed = configFromExtra(value)
    var modelRules = parseJsonObject(parsed.config.model_credit_rules, {})
    var rules = Object.keys(modelRules).length ? Object.values(modelRules) : [parsed.credit]
    if (sceneType === 'video') {
        var combinations = rules.flatMap((rule) => Array.isArray(rule?.video_credit_rules) ? rule.video_credit_rules : [])
        if (!combinations.length) return '未配置视频组合售价'
        var prices = combinations.map((item) => Number(item.credits || 0))
        return `${rules.length} 个模型 · ${Math.min(...prices)}-${Math.max(...prices)} 积分/条`
    }
    var prices = rules.map((rule) => Number(rule?.base_credits || 0))
    var priceText = prices.length > 1 ? `${Math.min(...prices)}-${Math.max(...prices)}` : `${prices[0] || 0}`
    return taskType === 'detail_page'
        ? `${rules.length} 个模型 · 单段 ${priceText} 积分`
        : `${rules.length} 个模型 · ${priceText} 积分`
}
const openEdit = async (row) => {
    Object.assign(editForm, defaultForm, row || {})
    editForm.spec_codes = normalizeList(editForm.spec_codes)
    var preliminary = configFromExtra(editForm.extra_config)
    var includeCodes = [
        editForm.model_code,
        editForm.fallback_model_code,
        ...normalizeList(preliminary.config.selectable_model_codes)
    ].map(String).filter(Boolean)
    if (editForm.task_type) {
        var meta = taskSceneMeta(editForm.task_type)
        editForm.scene_type = editForm.scene_type === 'task' ? (meta?.scene_type || 'image') : (editForm.scene_type || meta?.scene_type || 'image')
        if (isFashionTask(editForm.task_type)) {
            editForm.model_code = FASHION_MODEL_CODE
            editForm.fallback_model_code = ''
        }
    }
    if (isFashionTask(editForm.task_type) && !includeCodes.includes(FASHION_MODEL_CODE)) includeCodes.push(FASHION_MODEL_CODE)
    await loadModelOptions(includeCodes)
    if (!availableSpecOptions.value.length) await loadSpecOptions()
    var parsed = configFromExtra(editForm.extra_config)
    rawExtraConfig.value = JSON.stringify(parsed.config || {})
    executionConfig.image_batch_concurrency = Math.max(1, Math.min(10, Math.floor(parsed.image_batch_concurrency || 10)))
    resetPricingEditors()
    var configuredCodes = normalizeList(parsed.config.selectable_model_codes)
    selectableModelCodes.value = configuredCodes.length
        ? configuredCodes
        : filteredModelOptions.value.filter((item) => item.available !== false).map((item) => item.code)
    for (var code of [editForm.model_code, editForm.fallback_model_code]) {
        if (code && !selectableModelCodes.value.includes(code)) selectableModelCodes.value.push(code)
    }
    var modelRules = parseJsonObject(parsed.config.model_credit_rules, {})
    selectableModelCodes.value.forEach((code) => ensurePricingEditor(code, modelRules[code] || null, parsed.credit))
    pricingModelCode.value = editForm.model_code || selectableModelCodes.value[0] || ''
    syncSelectableModels()
    showEdit.value = true
}
const handleTaskTypeChange = async (value) => {
    var meta = taskSceneMeta(value)
    if (!meta) return
    editForm.name = editForm.name || `${meta.label}场景`
    editForm.scene_type = meta.scene_type
    editForm.skill_code = meta.skill_code
    editForm.material_type = meta.material_type
    editForm.platform_code = meta.platform_code
    if (isFashionTask(value)) {
        editForm.model_code = FASHION_MODEL_CODE
        editForm.fallback_model_code = ''
        selectableModelCodes.value = [FASHION_MODEL_CODE]
    }
    await loadModelOptions([editForm.model_code, editForm.fallback_model_code, ...selectableModelCodes.value])
    editForm.model_code = filteredModelOptions.value.some((item) => item.code === editForm.model_code)
        && selectedModel.value?.available !== false
        ? editForm.model_code
        : (filteredModelOptions.value.some((item) => item.code === meta.model_code && item.available !== false) ? meta.model_code : '')
    editForm.fallback_model_code = !isSingleModelScene.value && selectableModelOptions.value.some((item) => item.code === editForm.fallback_model_code)
        ? editForm.fallback_model_code
        : (!isSingleModelScene.value && selectableModelOptions.value.some((item) => item.code === meta.fallback_model_code) ? meta.fallback_model_code : '')
    editForm.spec_codes = [...meta.spec_codes]
    executionConfig.image_batch_concurrency = 10
    resetPricingEditors()
    selectableModelCodes.value = filteredModelOptions.value.filter((item) => item.available !== false).map((item) => item.code)
    selectableModelCodes.value.forEach((code) => ensurePricingEditor(code, null, { base_credits: meta.base_credits, unit: isDetailPage.value ? 'image' : 'task' }))
    pricingModelCode.value = editForm.model_code || selectableModelCodes.value[0] || ''
    syncSelectableModels()
}
const handleModelChange = () => {
    syncSelectableModels()
    pricingModelCode.value = editForm.model_code || pricingModelCode.value
}
const handleFallbackModelChange = () => syncSelectableModels()
const handleSelectableModelsChange = () => syncSelectableModels()
const loadModelOptions = async (includeCodes = []) => {
    modelOptions.value = normalizeResult(await aiModelOptions({
        status: 1,
        scene_type: editForm.scene_type,
        task_type: editForm.task_type,
        include_codes: Array.from(new Set(includeCodes.map(String).filter(Boolean))).join(',')
    }))
}
const loadSpecOptions = async () => {
    availableSpecOptions.value = normalizeResult(await specOptions({ status: 1 }))
}
const makeCode = (prefix, value) => {
    var code = (value || '').trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
    return (code ? `${prefix}_${code}` : `${prefix}_${Date.now()}`).slice(0, 64)
}
const buildExtraConfig = () => {
    var config = parseJsonObject(rawExtraConfig.value, {})
    var modelCreditRules = {}
    selectableModelCodes.value.forEach((code) => {
        var editor = modelPricingEditors[code] || buildPricingEditor(code, {}, taskSceneMeta(editForm.task_type)?.base_credits || 0, true)
        // 非视频场景只提交页面上可见的最终单价，不能把历史隐藏加价带回服务端。
        // 视频仍保留旧规则中的参数白名单，并继续使用“清晰度 × 时长”组合售价。
        var creditRule = isVideoScene.value
            ? {
                ...parseJsonObject(editor.legacy_rule, {}),
                base_credits: Number(editor.base_credits || 0),
                unit: editor.unit || 'task'
            }
            : {
                base_credits: Number(editor.base_credits || 0),
                unit: isDetailPage.value ? 'image' : (editor.unit || 'task')
            }
        if (isVideoScene.value) {
            delete creditRule.qualities
            delete creditRule.durations
            creditRule.base_credits = 0
            creditRule.unit = 'task'
            creditRule.video_credit_rules = (editor.video_credit_matrix || [])
                .filter((item) => item.enabled)
                .map((item) => ({ resolution: item.resolution, duration: String(item.duration), credits: Number(item.credits || 0) }))
        } else {
            delete creditRule.video_credit_rules
        }
        modelCreditRules[code] = creditRule
    })
    var primaryRule = modelCreditRules[editForm.model_code]
        || modelCreditRules[selectableModelCodes.value[0]]
        || parseJsonObject(config.credit_rule || config.credits, {})
    return JSON.stringify({
        ...config,
        selectable_model_codes: [...selectableModelCodes.value],
        model_credit_rules: modelCreditRules,
        ...(isImageScene.value ? {
            image_batch_concurrency: Math.max(1, Math.min(10, Math.floor(Number(executionConfig.image_batch_concurrency) || 10)))
        } : {}),
        credit_rule: primaryRule
    })
}
const handleSave = async () => {
    var meta = taskSceneMeta(editForm.task_type)
    if (requiresSpecs.value && !normalizeList(editForm.spec_codes).length) {
        return feedback.msgError('请至少选择一个允许规格')
    }
    syncSelectableModels()
    var selectedModel = modelOptions.value.find((item) => item.code === editForm.model_code)
    if (!selectedModel || selectedModel.available === false || selectedModel.scene_compatible === false) {
        return feedback.msgError('暂无可用主模型，请先完成 AI 接口和模型能力配置')
    }
    editForm.model_code = selectedModel.code
    var fallbackModel = isSingleModelScene.value
        ? null
        : modelOptions.value.find((item) => item.code === editForm.fallback_model_code && item.available !== false && item.scene_compatible !== false)
    for (var code of [selectedModel.code, fallbackModel?.code]) {
        if (code && !selectableModelCodes.value.includes(code)) selectableModelCodes.value.push(code)
    }
    syncSelectableModels()
    if (!selectableModelCodes.value.length) return feedback.msgError('请至少选择一个客户可用模型')
    if (isVideoScene.value) {
        for (var code of selectableModelCodes.value) {
            var editor = modelPricingEditors[code]
            if (!editor?.video_credit_matrix?.length) return feedback.msgError(`请先为 ${optionName(modelOptions, code)} 配置清晰度和视频时长能力`)
            var enabledRules = editor.video_credit_matrix.filter((item) => item.enabled)
            if (!enabledRules.length) return feedback.msgError(`请至少为 ${optionName(modelOptions, code)} 启用一个视频售价组合`)
            if (enabledRules.some((item) => !Number.isFinite(Number(item.credits)) || Number(item.credits) < 0)) {
                return feedback.msgError(`${optionName(modelOptions, code)} 的视频组合售价必须大于或等于 0`)
            }
        }
    } else if (selectableModelCodes.value.some((code) => !Number.isFinite(Number(modelPricingEditors[code]?.base_credits)) || Number(modelPricingEditors[code]?.base_credits) < 0)) {
        return feedback.msgError('每个客户可用模型都必须设置大于或等于 0 的积分价格')
    }
    var payload = {
        ...editForm,
        code: editForm.code || makeCode('ai_scene', editForm.task_type || editForm.name || editForm.scene_type),
        name: editForm.name || (meta ? `${meta.label}场景` : ''),
        scene_type: editForm.scene_type || meta?.scene_type || 'image',
        skill_code: editForm.skill_code || meta?.skill_code || '',
        material_type: editForm.material_type || meta?.material_type || '',
        platform_code: editForm.platform_code || meta?.platform_code || '',
        model_code: selectedModel.code,
        fallback_model_code: fallbackModel?.code || '',
        spec_codes: JSON.stringify(normalizeList(editForm.spec_codes)),
        extra_config: buildExtraConfig(),
        priority: editForm.priority || 100
    }
    payload.id ? await aiSceneAssignmentEdit(payload) : await aiSceneAssignmentAdd(payload)
    feedback.msgSuccess('保存成功')
    showEdit.value = false
    getLists()
}
const handleStatus = async (row) => {
    await aiSceneAssignmentStatus({ id: [row.id], status: row.status })
    feedback.msgSuccess('状态已更新')
}
const handleDelete = async (id) => {
    await feedback.confirm('确定要删除该场景分配吗？')
    await aiSceneAssignmentDelete({ id: [id] })
    feedback.msgSuccess('删除成功')
    getLists()
}
onMounted(() => {
    getLists()
    loadModelOptions()
    loadSpecOptions()
})
</script>

<style scoped>
.scene-assignment-page { color: #1f2937; }
.model-reuse-guide { margin-bottom: 16px; }
.toolbar-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
.toolbar-title { font-size: 16px; font-weight: 700; color: #182230; }
.toolbar-sub { margin-top: 4px; color: #667085; font-size: 13px; }
.scene-cell { display: flex; flex-direction: column; gap: 4px; }
.scene-cell strong { color: #182230; font-weight: 700; }
.scene-cell span,
.muted { color: #667085; font-size: 12px; }
.model-binding-cell { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; min-width: 0; }
.model-binding-primary { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.model-binding-cell .muted { flex: 0 0 auto; }
.scene-model-mobile { display: none; }
.form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: 18px; }
.form-grid-wide { grid-column: 1 / -1; }
.billing-card { margin: 4px 0 18px; padding: 16px; border: 1px solid #e4e7ec; border-radius: 8px; background: #fbfcfe; }
.billing-copy strong { display: block; color: #182230; }
.billing-copy span { display: block; margin-top: 4px; color: #667085; font-size: 13px; line-height: 20px; }
.billing-field { margin: 16px 0 0; }
.video-price-editor { margin-top: 16px; }
.video-price-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
.video-price-head > div { display: grid; gap: 4px; }
.video-price-head strong { color: #182230; }
.video-price-head span { color: #667085; font-size: 12px; line-height: 1.55; }
.video-price-table { margin-top: 12px; overflow: hidden; border: 1px solid #e4e7ec; border-radius: 8px; background: #fff; }
.video-price-row { display: grid; grid-template-columns: 56px minmax(88px, 1fr) minmax(88px, 1fr) minmax(160px, 1.2fr); align-items: center; gap: 12px; min-height: 48px; padding: 8px 12px; border-top: 1px solid #eef1f5; }
.video-price-row:first-child { border-top: 0; }
.video-price-row.is-head { min-height: 38px; color: #667085; background: #f8fafc; font-size: 12px; }
.video-price-empty { margin-top: 12px; padding: 14px; border-radius: 8px; color: var(--el-color-warning); background: var(--el-color-warning-light-9); font-size: 13px; }
.field-tip { width: 100%; margin-top: 6px; color: #667085; font-size: 12px; line-height: 1.5; }
.field-tip--warning { color: var(--el-color-warning); }
.fixed-model-policy { width: 100%; box-sizing: border-box; border: 1px solid var(--el-border-color-lighter); border-radius: 6px; padding: 9px 12px; color: #475467; background: #f8fafc; font-size: 13px; line-height: 1.5; }
@media (max-width: 1100px) {
    .form-grid { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
    .scene-model-mobile { display: flex; align-items: center; width: fit-content; margin-top: 2px; }
    .scene-model-mobile--warning { color: var(--el-color-warning); }
}
</style>
