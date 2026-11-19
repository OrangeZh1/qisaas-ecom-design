<template>
    <div class="model-capability-page">
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.name" placeholder="名称 / 服务商模型名" clearable /></el-form-item>
                <el-form-item label="模型类型">
                    <el-select v-model="formData.model_type" clearable placeholder="全部类型" style="width: 150px">
                        <el-option v-for="item in modelTypeOptions" :key="item.value" :label="item.label" :value="item.value" />
                    </el-select>
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="全部状态" style="width: 132px">
                        <el-option label="启用" :value="1" /><el-option label="禁用" :value="0" />
                    </el-select>
                </el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <el-alert
                class="reuse-guide"
                type="success"
                :closable="false"
                show-icon
                title="模型不会重复保存 API Key"
                description="选择一个已配置的服务商连接即可。同一连接可以添加多个模型，随后供图片、视频、文本、分析 Skill 和场景共同复用。"
            />
            <div class="toolbar-row">
                <div>
                    <div class="toolbar-title">模型能力库</div>
                    <div class="toolbar-sub">先选模型类型，再复用一个已保存连接；业务用途由 Skill 和场景匹配。</div>
                </div>
                <el-button type="primary" v-perms="['app.ecom_design.ai_model/add']" @click="openEdit()">新增模型能力</el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="模型" min-width="220">
                    <template #default="{ row }"><div class="model-cell"><strong>{{ row.name }}</strong><span>{{ modelTypeName(row.model_type) }} / {{ row.model_name || '-' }}</span></div></template>
                </el-table-column>
                <el-table-column label="所属接口" min-width="180" show-overflow-tooltip>
                    <template #default="{ row }"><span :class="{ 'pending-connection': !hasConnectedInterface(row.interface_code) }">{{ modelInterfaceName(row.interface_code) }}</span></template>
                </el-table-column>
                <el-table-column label="技术职责" min-width="150">
                    <template #default="{ row }"><div class="tag-line"><el-tag v-for="role in modelRoleTags(row)" :key="role.label" :type="role.tagType" effect="plain" round>{{ role.label }}</el-tag><el-tag v-if="hasProductAnalysis(row.capabilities)" type="success" effect="plain" round>商品分析</el-tag></div></template>
                </el-table-column>
                <el-table-column label="规格来源" min-width="240">
                    <template #default="{ row }"><div class="spec-cell"><strong>{{ specHeadline(row) }}</strong><span>{{ specSubline(row) }}</span></div></template>
                </el-table-column>
                <el-table-column label="状态" width="100"><template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.ai_model/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template></el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.ai_model/edit']" @click="openEdit(row)">编辑</el-button><el-button link type="danger" v-perms="['app.ecom_design.ai_model/delete']" @click="handleDelete(row.id)">删除</el-button></template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup ref="modelPopupRef" :title="editForm.id ? '编辑模型能力' : '新增模型能力'" :async="true" confirm-button-text="保存" width="760px" @confirm="handleSave" @close="handleEditClose">
            <el-form class="model-form" label-width="104px">
                <div class="form-section-heading"><strong>基础信息</strong><span>登记模型名称、类型与服务商接口</span></div>
                <div class="form-grid">
                    <el-form-item label="名称"><el-input v-model="editForm.name" placeholder="例如 GPT 图片生成" /></el-form-item>
                    <el-form-item label="模型类型">
                        <el-select v-model="editForm.model_type" class="w-full" @change="handleModelTypeChange">
                            <el-option v-for="item in modelTypeOptions" :key="item.value" :label="item.label" :value="item.value" />
                            <el-option v-if="editForm.model_type === 'embedding'" label="向量（历史兼容）" value="embedding" disabled />
                        </el-select>
                    </el-form-item>
                    <el-form-item label="服务商模型名">
                        <el-select v-if="providerModelOptions.length" v-model="editForm.model_name" filterable class="w-full" placeholder="请选择模板支持的模型" @change="handleProviderModelChange">
                            <el-option v-for="item in providerModelOptions" :key="item.value" :label="item.label" :value="item.value" />
                        </el-select>
                        <el-input v-else v-model="editForm.model_name" placeholder="自定义接口模型名，如 gpt-image-1" />
                    </el-form-item>
                    <el-form-item label="所属接口">
                        <el-select v-model="editForm.interface_code" filterable class="w-full" placeholder="选择可复用的已配置连接" @change="handleInterfaceChange">
                            <el-option v-for="item in filteredInterfaceOptions" :key="item.code" :label="item.name" :value="item.code">
                                <span>{{ item.name }}</span><span class="interface-capability">{{ interfaceCapabilityLabel(item) }}</span>
                            </el-option>
                        </el-select>
                        <div class="field-tip">列表只显示支持“{{ modelTypeName(editForm.model_type) }}”的连接；同一个连接可被多个模型重复选择。</div>
                    </el-form-item>
                </div>

                <section class="role-summary">
                    <div class="role-summary__copy"><strong>{{ modelRoleForRow(editForm).label }}</strong><span>{{ modelRoleForRow(editForm).description }}</span></div>
                    <el-tag :type="modelRoleForRow(editForm).tagType" effect="plain" round>模型职责</el-tag>
                </section>
                <div v-if="analysisEligible" class="analysis-row"><el-checkbox v-model="supportsProductAnalysis">{{ analysisCapabilityLabel }}</el-checkbox><span>{{ analysisCapabilityHint }}</span></div>

                <section v-if="outputSpecFields.length" class="spec-section">
                    <div class="form-section-heading form-section-heading--spec">
                        <div><strong>输出规格</strong><span>仅填写当前模型真实支持的参数</span></div>
                        <small>优先使用接口能力</small>
                    </div>
                    <div class="spec-grid">
                        <label v-for="field in outputSpecFields" :key="field.key" class="spec-control">
                            <span>{{ field.label }}</span>
                            <el-select v-model="specValues[field.key]" multiple filterable :allow-create="!verifiedOutputProfile" :disabled="Boolean(verifiedOutputProfile)" default-first-option collapse-tags :max-collapse-tags="2" class="w-full" :placeholder="field.placeholder">
                                <el-option v-for="option in specOptions(field.key)" :key="option" :label="option" :value="option" />
                            </el-select>
                        </label>
                    </div>
                    <p class="section-help">{{ outputSpecHelp }}</p>
                </section>

                <section v-if="referenceImageCapability.supported" class="spec-policy-row">
                    <div>
                        <strong>参考图输入</strong>
                        <span>{{ referenceImageCapability.multiple ? `模型支持多图输入；当前有效上限 ${referenceImageCapability.max_count} 张` : '模型仅支持单图输入' }}，单张不超过 {{ referenceImageMaxMb }}MB，支持 {{ referenceImageFormats }}。</span>
                    </div>
                    <el-tag effect="plain" type="success">跟随真实模型</el-tag>
                </section>

                <section v-else class="spec-policy-row">
                    <div><strong>{{ specHeadline(editForm) }}</strong><span>{{ formSpecDescription }}</span></div>
                    <el-tag effect="plain" type="info">{{ formSpecBadge }}</el-tag>
                </section>

                <div class="form-grid form-grid--footer">
                    <el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.ai_model/status']" :active-value="1" :inactive-value="0" /></el-form-item>
                    <span></span>
                    <el-form-item label="备注" class="form-grid__wide"><el-input v-model="editForm.remark" type="textarea" :rows="2" placeholder="记录模型版本、适用范围或停用原因" /></el-form-item>
                </div>

                <el-collapse v-model="advancedNames" class="advanced-collapse">
                    <el-collapse-item title="高级配置" name="advanced">
                        <el-form-item label="编码"><el-input v-model="editForm.code" placeholder="留空自动生成" /></el-form-item>
                        <el-form-item label="上下文长度"><el-input-number v-model="editForm.context_length" :min="0" :max="10000000" /></el-form-item>
                        <el-form-item label="最大输出"><el-input-number v-model="editForm.max_output" :min="0" :max="10000000" /></el-form-item>
                        <el-form-item label="接口附加参数"><el-input v-model="rawExtraParams" type="textarea" :rows="4" placeholder='{"temperature":0.7}' /></el-form-item>
                        <el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" /></el-form-item>
                    </el-collapse-item>
                </el-collapse>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { aiInterfaceOptions, aiModelAdd, aiModelDelete, aiModelEdit, aiModelLists, aiModelStatus } from '../../api/ecom_design'

const modelTypeOptions = [
    { label: '文本', value: 'text' },
    { label: '图片', value: 'image' },
    { label: '视觉', value: 'vision' },
    { label: '视频', value: 'video' },
    { label: '多模态', value: 'multimodal' }
]
const modelRoles = {
    text: { label: '文本生成', description: '处理自然语言指令并输出文本；商品分析由下方明确勾选，卖点生成、翻译和提示词优化由前端对应 Skill 调用。', tagType: 'primary' },
    image: { label: '图片生成', description: '负责图片生成；输出规格与参考图能力取所属接口和服务商模型的真实支持交集。', tagType: 'success' },
    vision: { label: '图像理解', description: '读取和理解图片内容，为分析 Skill 提供视觉信息，不直接生成图片。', tagType: 'warning' },
    video: { label: '视频生成', description: '负责视频生成；比例、时长、清晰度等规格由服务商模型能力决定。', tagType: 'danger' },
    multimodal: { label: '多模态处理', description: '同时处理文本与图像等输入，具体输出形态由所属接口和业务场景决定。', tagType: 'info' },
    embedding: { label: '向量检索（历史）', description: '用于知识库语义检索和相似度搜索，当前电商生成链路不开放新增配置。', tagType: 'info' },
    background_removal: { label: '背景移除', description: '接收单张商品图片并输出透明背景结果，不属于普通图片生成模型。', tagType: 'success' },
    image_edit: { label: '图片编辑', description: '基于输入图片执行编辑或变换。', tagType: 'warning' },
    vision_capability: { label: '图像理解', description: '读取并理解图片内容。', tagType: 'warning' }
}
const defaultCapabilities = { text: ['text'], image: ['image_generation'], vision: ['vision'], video: ['video_generation'], multimodal: ['multimodal'] }
const technicalCapabilities = new Set(['text', 'image_generation', 'image_edit', 'vision', 'video_generation', 'multimodal'])
const specFieldDefinitions = {
    ratios: { key: 'ratios', label: '支持比例', placeholder: '选择或输入，如 1:1' },
    sizes: { key: 'sizes', label: '支持尺寸', placeholder: '选择或输入，如 1024x1024' },
    qualities: { key: 'qualities', label: '清晰度', placeholder: '选择或输入，如 hd' },
    durations: { key: 'durations', label: '视频时长', placeholder: '选择或输入秒数' },
    modes: { key: 'modes', label: '生成方式', placeholder: '选择或输入接口参数值' }
}
const specKeysByType = { image: ['ratios', 'sizes', 'qualities', 'modes'], video: ['ratios', 'qualities', 'durations', 'modes'], multimodal: ['ratios', 'sizes', 'qualities', 'modes'] }
const commonSpecOptions = {
    ratios: ['1:1', '3:4', '4:3', '16:9', '9:16'],
    sizes: ['1024x1024', '1536x1024', '1024x1536', '1536x1536', '2048x2048'],
    qualities: ['standard', 'hd', 'high'],
    durations: ['5', '10', '15']
}
const formData = reactive({ name: '', interface_code: '', model_type: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: aiModelLists, params: formData })
const modelPopupRef = ref<any>()
const advancedNames = ref([])
const interfaceOptions = ref([])
const rawExtraParams = ref('{}')
const preservedDefaultParams = ref({})
const supportsProductAnalysis = ref(false)
const saving = ref(false)
const specValues = reactive({ ratios: [], sizes: [], qualities: [], durations: [], modes: [] })
const defaultForm = { id: 0, code: '', name: '', interface_code: '', model_name: '', model_type: 'text', capabilities: '[]', default_params: '{}', context_length: 0, max_output: 0, unit_cost: 0, remark: '', sort: 0, status: 1 }
const editForm = reactive({ ...defaultForm })
const selectedInterface = computed<any>(() => interfaceOptions.value.find((item: any) => item.code === editForm.interface_code) || {})
const filteredInterfaceOptions = computed<any[]>(() => interfaceOptions.value.filter((item: any) => {
    const capabilities = parseStringList(item.capabilities)
    return !editForm.model_type || capabilities.includes(editForm.model_type)
}))
const providerModelOptions = computed<any[]>(() => {
    try {
        const extra = typeof selectedInterface.value.extra_config === 'string' ? JSON.parse(selectedInterface.value.extra_config || '{}') : (selectedInterface.value.extra_config || {})
        return Array.isArray(extra.model_options) ? extra.model_options : []
    } catch { return [] }
})
const verifiedCapabilityProfile = computed<any>(() => {
    const profiles = selectedInterface.value?.model_capabilities
    return profiles && typeof profiles === 'object' ? (profiles[editForm.model_name] || null) : null
})
// input_verified 只代表参考图输入协议已核验，不能据此覆盖或锁定模型输出规格。
const verifiedOutputProfile = computed<any>(() => verifiedCapabilityProfile.value?.verified === true ? verifiedCapabilityProfile.value : null)
const referenceImageCapability = computed<any>(() => verifiedCapabilityProfile.value?.inputs?.reference_images || {})
const outputSpecHelp = computed(() => verifiedOutputProfile.value
    ? `已按接口模板核验的真实模型输出能力锁定（${verifiedOutputProfile.value.source}）`
    : verifiedCapabilityProfile.value?.input_verified
        ? '参考图输入能力已核验；输出规格继续保留当前模型配置，可按服务商文档维护。'
        : '接口不能返回输出能力时，再按服务商文档录入；常用选项只作输入辅助，场景使用哪个模型仍在“场景与模型”维护。')
const referenceImageMaxMb = computed(() => Math.max(1, Math.round(Number(referenceImageCapability.value.max_bytes || 0) / 1024 / 1024)))
const referenceImageFormats = computed(() => (referenceImageCapability.value.extensions || []).map((item) => String(item).replace(/^\./, '').toUpperCase()).join(' / ') || '接口声明格式')
const normalizeResult = (result) => Array.isArray(result) ? result : (Array.isArray(result?.data) ? result.data : [])
const modelTypeName = (value) => modelTypeOptions.find((item) => item.value === value)?.label || (value === 'embedding' ? '向量（历史）' : value || '-')
const modelRole = (value) => modelRoles[value] || { label: '未识别类型', description: '请重新选择当前系统支持的模型类型。', tagType: 'info' }
const optionName = (options, code) => options.find((item) => item.code === code)?.name || code || '-'
const hasConnectedInterface = (code) => interfaceOptions.value.some((item: any) => item.code === code)
const modelInterfaceName = (code) => hasConnectedInterface(code) ? optionName(interfaceOptions.value, code) : '待连接服务商'
const parseJsonObject = (value, fallback = {}) => {
    if (value && typeof value === 'object' && !Array.isArray(value)) return value
    try { const parsed = JSON.parse(String(value || '').trim() || '{}'); return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : fallback } catch { return fallback }
}
const parseStringList = (value) => {
    if (Array.isArray(value)) return value.map(String).filter(Boolean)
    try { const parsed = JSON.parse(String(value || '[]')); return Array.isArray(parsed) ? parsed.map(String).filter(Boolean) : [] } catch { return [] }
}
const interfaceCapabilityLabel = (row) => parseStringList(row?.capabilities).map(modelTypeName).join(' / ') || '未声明能力'
const hasCapability = (row, capability) => parseStringList(row?.capabilities).includes(capability)
const isBackgroundRemovalRow = (row) => row?.code === 'background_remove_model'
    || row?.model_name === 'background-removal'
    || hasCapability(row, 'background_removal')
const modelRoleForRow = (row) => isBackgroundRemovalRow(row) ? modelRoles.background_removal : modelRole(row?.model_type)
const modelRoleTags = (row) => {
    if (isBackgroundRemovalRow(row)) return [modelRoles.background_removal, modelRoles.image_edit]
    const roles = [modelRole(row?.model_type)]
    if (hasCapability(row, 'image_edit') && row?.model_type !== 'image') roles.push(modelRoles.image_edit)
    if (hasCapability(row, 'vision') && !['vision', 'multimodal'].includes(row?.model_type)) roles.push(modelRoles.vision_capability)
    return roles
}
const hasProductAnalysis = (value) => { const list = parseStringList(value); return list.includes('analysis') || list.includes('image_analysis') }
const analysisEligible = computed(() => ['text', 'vision', 'multimodal'].includes(editForm.model_type))
const analysisCapabilityLabel = computed(() => editForm.model_type === 'text' ? '支持商品信息分析' : '支持商品图片分析')
const analysisCapabilityHint = computed(() => editForm.model_type === 'text'
    ? '允许分析商品名称、参数和文字信息；文本模型不能因此获得图片理解能力。'
    : '启用后可进入主图、详情页和店铺图片等视觉分析场景的候选模型。')
const paramSummary = (value) => {
    const params = parseJsonObject(value, {})
    const schema = parseJsonObject(params.param_schema || params, {})
    const parts = []
    if (Array.isArray(schema.ratios) && schema.ratios.length) parts.push(`比例 ${schema.ratios.length}`)
    if (Array.isArray(schema.sizes) && schema.sizes.length) parts.push(`尺寸 ${schema.sizes.length}`)
    if (Array.isArray(schema.qualities) && schema.qualities.length) parts.push(`清晰度 ${schema.qualities.length}`)
    if (Array.isArray(schema.durations) && schema.durations.length) parts.push(`时长 ${schema.durations.length}`)
    if (Array.isArray(schema.modes) && schema.modes.length) parts.push(`方式 ${schema.modes.length}`)
    return parts.join(' / ') || '无历史规格'
}
const outputSpecFields = computed(() => isBackgroundRemovalRow(editForm) ? [] : (specKeysByType[editForm.model_type] || []).map((key) => specFieldDefinitions[key]))
const specOptions = (key) => {
    if (verifiedOutputProfile.value) {
        const output = verifiedOutputProfile.value.output || {}
        const map = { ratios: 'business_ratios', sizes: 'sizes', qualities: 'qualities', durations: 'durations', modes: 'modes' }
        const values = Array.from(new Set((output[map[key]] || []).map(String).filter(Boolean)))
        return key === 'ratios' ? values.filter((value) => value !== 'slice') : values
    }
    var modes = editForm.model_type === 'video'
        ? ['text_to_video', 'image_to_video', 'reference_to_video']
        : editForm.model_type === 'image'
            ? ['text_to_image', 'image_to_image', 'reference_clone']
            : ['multimodal_generate']
    var suggested = key === 'modes'
        ? modes
        : (key === 'qualities' && editForm.model_type === 'video' ? ['480p', '720p', '1080p', '2160p'] : (commonSpecOptions[key] || []))
    return Array.from(new Set([...suggested, ...(specValues[key] || [])]))
}
const readParamSchema = (params) => parseJsonObject(params.param_schema || params, {})
const loadSpecValues = (params) => {
    var schema = readParamSchema(params)
    Object.keys(specValues).forEach((key) => {
        specValues[key] = Array.isArray(schema[key]) ? schema[key].map((item) => String(item?.value ?? item ?? '')).filter(Boolean) : []
    })
}
const applyVerifiedSpecValues = () => {
    if (!verifiedOutputProfile.value) return
    const output = verifiedOutputProfile.value.output || {}
    const map = { ratios: 'business_ratios', sizes: 'sizes', qualities: 'qualities', durations: 'durations', modes: 'modes' }
    Object.keys(specValues).forEach((key) => {
        const values = Array.from(new Set((output[map[key]] || []).map(String).filter(Boolean)))
        specValues[key] = key === 'ratios' ? values.filter((value) => value !== 'slice') : values
    })
}
const specRowsFromValues = (key, schema) => {
    var existing = new Map((Array.isArray(schema[key]) ? schema[key] : []).map((item) => [String(item?.value ?? item ?? ''), item]))
    return Array.from(new Set((specValues[key] || []).map(String).filter(Boolean))).map((value) => {
        var row = existing.get(value)
        // 模型能力只登记技术支持范围，售价统一在“场景与模型”维护。
        if (row && typeof row === 'object') {
            var capability = { ...row }
            delete capability.credits
            return { ...capability, value }
        }
        return { label: value, value }
    })
}
const applySpecValues = (params) => {
    if (!outputSpecFields.value.length) return params
    var schema = { ...readParamSchema(params) }
    var defaults = { ...parseJsonObject(schema.defaults, {}) }
    var defaultMap = { ratios: 'ratio', sizes: 'size', qualities: 'quality', durations: 'duration', modes: 'mode' }
    outputSpecFields.value.forEach((field) => {
        schema[field.key] = specRowsFromValues(field.key, schema)
        var values = specValues[field.key] || []
        var defaultKey = defaultMap[field.key]
        if (defaultKey && !values.includes(String(defaults[defaultKey] || ''))) defaults[defaultKey] = values[0] || ''
    })
    schema.defaults = defaults
    if (Object.prototype.hasOwnProperty.call(params, 'param_schema')) params.param_schema = schema
    else Object.assign(params, schema)
    return params
}
const specHeadline = (row) => isBackgroundRemovalRow(row)
    ? '背景移除固定协议'
    : row?.model_type === 'text'
        ? '文本模型参数'
        : row?.model_type === 'vision'
            ? '图像输入能力'
            : row?.model_type === 'embedding'
                ? '当前不开放'
                : '模型专属输出规格'
const specSubline = (row) => row.model_type === 'text'
    ? '上下文长度、最大输出与采样参数由模型接口提供'
    : isBackgroundRemovalRow(row)
        ? '单张图片输入，保持原图尺寸并输出透明背景'
        : row.model_type === 'vision'
        ? '图片数量、分辨率与格式限制由模型接口提供'
        : row.model_type === 'embedding'
            ? '当前电商生成链路不使用'
            : (paramSummary(row.default_params) === '无历史规格' ? '尚未配置，可从接口同步或按服务商文档填写' : `当前记录：${paramSummary(row.default_params)}`)
const existingParamSummary = computed(() => paramSummary(editForm.default_params))
const formSpecDescription = computed(() => isBackgroundRemovalRow(editForm)
    ? '背景移除只接收单张图片并输出透明背景，不使用普通生图比例、尺寸、清晰度或生成方式。'
    : editForm.model_type === 'text'
    ? '文本模型不使用图片/视频比例与时长；上下文长度、最大输出和采样参数应由所属接口与真实模型能力提供。'
    : editForm.model_type === 'vision'
        ? '视觉模型关注图片输入数量、分辨率、格式和上下文限制，这些能力应由所属接口返回。'
        : editForm.model_type === 'embedding'
            ? '向量模型用于知识库语义检索，当前电商生成链路不开放新增。'
            : '比例、尺寸、清晰度和时长不再手工堆配置；应由所属接口与服务商模型的真实能力返回。已有兼容数据会继续保留。')
const formSpecBadge = computed(() => {
    if (isBackgroundRemovalRow(editForm)) return '单图输入 / 透明背景输出'
    if (editForm.model_type === 'text') {
        var parts = []
        if (Number(editForm.context_length || 0) > 0) parts.push(`上下文 ${editForm.context_length}`)
        if (Number(editForm.max_output || 0) > 0) parts.push(`输出 ${editForm.max_output}`)
        return parts.join(' / ') || '等待接口返回'
    }
    if (editForm.model_type === 'vision') return '跟随模型接口'
    if (editForm.model_type === 'embedding') return '当前不开放'
    return existingParamSummary.value
})
const alignProviderModel = () => {
    const values = providerModelOptions.value.map((item) => String(item.value || '')).filter(Boolean)
    if (!values.length || values.includes(String(editForm.model_name || ''))) return
    editForm.model_name = values.length === 1 ? values[0] : ''
}
const openEdit = async (row) => {
    if (!interfaceOptions.value.length) await loadInterfaceOptions()
    Object.assign(editForm, defaultForm, row || {})
    alignProviderModel()
    const params = parseJsonObject(editForm.default_params, {})
    preservedDefaultParams.value = JSON.parse(JSON.stringify(params))
    rawExtraParams.value = JSON.stringify(parseJsonObject(params.extra, {}), null, 2)
    loadSpecValues(params)
    applyVerifiedSpecValues()
    supportsProductAnalysis.value = hasProductAnalysis(editForm.capabilities)
    advancedNames.value = []
    modelPopupRef.value?.open()
}
const handleModelTypeChange = (type) => {
    editForm.capabilities = JSON.stringify(defaultCapabilities[type] || [])
    supportsProductAnalysis.value = ['text', 'vision', 'multimodal'].includes(type)
    if (!filteredInterfaceOptions.value.some((item) => item.code === editForm.interface_code)) {
        editForm.interface_code = filteredInterfaceOptions.value.length === 1 ? filteredInterfaceOptions.value[0].code : ''
        alignProviderModel()
    }
}
const handleInterfaceChange = () => { alignProviderModel(); applyVerifiedSpecValues() }
const handleProviderModelChange = () => { applyVerifiedSpecValues() }
const makeCode = (prefix, value) => {
    const code = String(value || '').trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
    return (code ? `${prefix}_${code}` : `${prefix}_${Date.now()}`).slice(0, 64)
}
const loadInterfaceOptions = async () => { interfaceOptions.value = normalizeResult(await aiInterfaceOptions({ status: 1 })) }
const validJson = (value, label) => { try { JSON.parse(value || '{}'); return true } catch { feedback.msgError(label + '格式错误'); return false } }
const handleSave = async () => {
    if (saving.value) return
    saving.value = true
    try {
        if (!validJson(rawExtraParams.value || '{}', '接口附加参数')) return
        const allowedModels = providerModelOptions.value.map((item) => String(item.value || '')).filter(Boolean)
        if (allowedModels.length && !allowedModels.includes(String(editForm.model_name || ''))) {
            feedback.msgError('请选择当前接口模板支持的服务商模型')
            return
        }
        editForm.code = editForm.code || makeCode('ai_model', editForm.name || editForm.model_name)
        if (!editForm.interface_code) {
            feedback.msgError('请选择已配置的 AI 接口')
            return
        }
        const savedTechnical = parseStringList(editForm.capabilities).filter((item) => technicalCapabilities.has(item))
        if (supportsProductAnalysis.value && analysisEligible.value) savedTechnical.push('analysis')
        editForm.capabilities = JSON.stringify(savedTechnical.length ? savedTechnical : (defaultCapabilities[editForm.model_type] || []))
        const params = { ...preservedDefaultParams.value }
        const extra = parseJsonObject(rawExtraParams.value, {})
        if (Object.keys(extra).length || Object.prototype.hasOwnProperty.call(params, 'extra')) params.extra = extra
        editForm.default_params = JSON.stringify(applySpecValues(params))
        editForm.id ? await aiModelEdit(editForm) : await aiModelAdd(editForm)
        feedback.msgSuccess('保存成功')
        modelPopupRef.value?.close()
        getLists()
    } finally {
        saving.value = false
    }
}
const handleEditClose = () => { Object.assign(editForm, defaultForm); supportsProductAnalysis.value = false; advancedNames.value = [] }
const handleStatus = async (row) => { await aiModelStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id) => {
    await feedback.confirm('确定要删除该模型配置吗？有可用兜底时会自动切换；没有兜底时将停用依赖该模型的场景。')
    await aiModelDelete({ id: [id] })
    feedback.msgSuccess('删除成功，相关场景已安全处理')
    getLists()
}
onMounted(() => { getLists(); loadInterfaceOptions() })
</script>

<style scoped>
.model-capability-page { color: var(--el-text-color-primary); }
.reuse-guide { margin-bottom: 16px; }
.toolbar-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 16px; }.toolbar-title { color: var(--el-text-color-primary); font-size: 16px; font-weight: 700; }.toolbar-sub { margin-top: 4px; color: var(--el-text-color-secondary); font-size: 13px; }
.model-cell,.spec-cell { display: flex; flex-direction: column; gap: 4px; }.model-cell strong,.spec-cell strong { color: var(--el-text-color-primary); font-weight: 600; }.model-cell span,.spec-cell span { color: var(--el-text-color-secondary); font-size: 12px; }
.tag-line { display: flex; flex-wrap: wrap; gap: 6px; }
.model-form { padding: 2px 4px 0; }
.form-section-heading { display: flex; align-items: baseline; gap: 10px; margin: 0 0 16px; padding-bottom: 10px; border-bottom: 1px solid var(--el-border-color-lighter); }.form-section-heading strong { color: var(--el-text-color-primary); font-size: 14px; }.form-section-heading span,.form-section-heading small { color: var(--el-text-color-secondary); font-size: 12px; font-weight: 400; }
.form-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); column-gap: 18px; }.form-grid--footer { margin-top: 20px; padding-top: 18px; border-top: 1px solid var(--el-border-color-lighter); }.form-grid__wide { grid-column: 1 / -1; }
.role-summary { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 16px; margin-top: 2px; padding: 14px 0; border-top: 1px solid var(--el-border-color-lighter); border-bottom: 1px solid var(--el-border-color-lighter); }.role-summary__copy { display: grid; gap: 3px; min-width: 0; }.role-summary__copy strong { color: var(--el-text-color-primary); font-size: 14px; }.role-summary__copy span { color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.55; }
.analysis-row { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: 14px; padding: 12px 0 0; }.analysis-row span { color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.5; }
.spec-section { margin-top: 20px; }.form-section-heading--spec { justify-content: space-between; align-items: center; margin-bottom: 14px; }.form-section-heading--spec > div { display: flex; align-items: baseline; gap: 10px; }.spec-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 18px; }.spec-control { display: grid; gap: 7px; min-width: 0; }.spec-control > span { color: var(--el-text-color-regular); font-size: 13px; font-weight: 500; }.section-help { margin: 12px 0 0; color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.6; }
.spec-policy-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-top: 18px; padding: 12px 0; border-top: 1px solid var(--el-border-color-lighter); border-bottom: 1px solid var(--el-border-color-lighter); }.spec-policy-row > div { display: grid; gap: 4px; min-width: 0; }.spec-policy-row strong { color: var(--el-text-color-primary); font-size: 13px; }.spec-policy-row span { color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.6; }
.advanced-collapse { margin: 0; }
.interface-capability { float: right; margin-left: 24px; color: var(--el-text-color-secondary); font-size: 12px; }
.pending-connection { color: var(--el-color-warning); }
.field-tip { width: 100%; margin-top: 6px; color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.5; }
@media (max-width: 820px) { .form-grid,.spec-grid { grid-template-columns: 1fr; }.role-summary { grid-template-columns: 1fr; }.role-summary > .el-tag { display: none; }.analysis-row { grid-template-columns: 1fr; }.spec-policy-row { align-items: flex-start; flex-direction: column; } }
</style>
