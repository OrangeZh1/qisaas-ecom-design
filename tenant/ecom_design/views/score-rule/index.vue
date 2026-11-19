<template>
    <div class="score-rule-page">
        <section class="rule-hero">
            <div class="rule-hero__copy">
                <span class="rule-hero__eyebrow">EVIDENCE-BASED SCORING</span>
                <h1>分析能力</h1>
                <p>一次配置前台分析入口、Skill、执行场景和评分规则。维度与证据标准进入模型契约，最终总分由服务端重新计算。</p>
            </div>
            <div class="rule-hero__protocol">
                <span class="protocol-state"><i />权威评分链路</span>
                <strong>规则 → 证据 → 服务端重算</strong>
                <small>模型不能自定义维度，也不能自报最终总分</small>
            </div>
        </section>

        <section class="rule-principles" aria-label="可信评分原则">
            <article><span>01</span><div><strong>固定维度</strong><p>分析只能返回当前规则中的维度编码与名称</p></div></article>
            <article><span>02</span><div><strong>权重守恒</strong><p>启用前必须确保维度权重合计等于规则总分</p></div></article>
            <article><span>03</span><div><strong>证据优先</strong><p>每项判断需引用画面可见事实，未知信息不得当作缺失</p></div></article>
        </section>

        <el-card shadow="never" class="filter-card !border-none">
            <el-form inline class="rule-filter">
                <el-form-item label="搜索规则">
                    <el-input v-model="formData.keyword" placeholder="规则名称或编码" clearable @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item label="适用平台">
                    <el-select v-model="formData.platform_code" clearable filterable placeholder="全部平台" style="width: 190px">
                        <el-option v-for="item in platformOptionsData" :key="item.code" :label="item.name" :value="item.code" />
                    </el-select>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="rules-card !border-none">
            <div class="rules-toolbar">
                <div class="rules-toolbar__actions"><el-button type="primary" v-perms="['app.ecom_design.score_rule/add']" @click="openEdit()">新增分析能力</el-button></div>
                <p>共 {{ pager.count || 0 }} 套能力；保存后会同时生成 Skill、分析场景、评分规则与维度。</p>
            </div>

            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无评分规则" class="rules-table">
                <el-table-column label="评分协议" min-width="270">
                    <template #default="{ row }">
                        <div class="rule-identity">
                            <div class="rule-identity__top">
                                <strong>{{ row.name }}</strong>
                                <el-tag v-if="String(row.code || '').startsWith('default_')" size="small" effect="plain">标准</el-tag>
                            </div>
                            <code>{{ row.code }}</code>
                            <span>{{ scopeText(row) }}</span>
                        </div>
                    </template>
                </el-table-column>

                <el-table-column label="评分结构" min-width="330">
                    <template #default="{ row }">
                        <div class="calibration-cell">
                            <div class="calibration-cell__head">
                                <span><strong>{{ row.dimension_count || 0 }}</strong> 个维度</span>
                                <span :class="isCalibrated(row) ? 'is-valid' : 'is-invalid'">权重 {{ row.dimension_weight || 0 }} / {{ row.total_score }}</span>
                            </div>
                            <div class="weight-track"><i :class="{ 'is-error': !isCalibrated(row) }" :style="{ width: `${rowCalibrationPercent(row)}%` }" /></div>
                            <div v-if="row.dimension_preview?.length" class="dimension-preview">
                                <span v-for="dimension in row.dimension_preview.slice(0, 4)" :key="dimension.code">{{ dimension.name }} · {{ dimension.weight }}</span>
                                <span v-if="row.dimension_preview.length > 4">+{{ row.dimension_preview.length - 4 }}</span>
                            </div>
                            <div v-else class="dimension-preview dimension-preview--empty">尚未配置有效维度</div>
                        </div>
                    </template>
                </el-table-column>

                <el-table-column label="素材与 URL 口径" min-width="300">
                    <template #default="{ row }">
                        <div class="policy-cell">
                            <el-tag size="small" :type="policyTag(row.url_policy).type" effect="plain">{{ policyTag(row.url_policy).label }}</el-tag>
                            <p>{{ row.url_policy || '未配置素材与 URL 使用边界' }}</p>
                        </div>
                    </template>
                </el-table-column>

                <el-table-column label="校准状态" width="122" align="center">
                    <template #default="{ row }">
                        <span class="calibration-badge" :class="isCalibrated(row) ? 'is-valid' : 'is-invalid'">
                            <i />{{ isCalibrated(row) ? '已校准' : '待校准' }}
                        </span>
                    </template>
                </el-table-column>

                <el-table-column label="前台能力" min-width="155">
                    <template #default="{ row }">
                        <div class="capability-state" :class="row.analysis_ready ? 'is-valid' : 'is-invalid'">
                            <strong>{{ row.analysis_ready ? (row.analysis_name || '已发布') : '未绑定' }}</strong>
                            <small>{{ row.analysis_ready ? (row.analysis_skill_code || 'Skill 已就绪') : '编辑后可自动补齐' }}</small>
                        </div>
                    </template>
                </el-table-column>

                <el-table-column label="启用" width="88" align="center">
                    <template #default="{ row }">
                        <el-switch v-model="row.status" v-perms="['app.ecom_design.score_rule/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" />
                    </template>
                </el-table-column>

                <el-table-column label="操作" width="142" fixed="right" align="center">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.score_rule/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.score_rule/delete']" @click="handleDelete(row)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="rules-pagination"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup ref="popupRef" :title="popupTitle" :async="true" :confirm-button-text="popupConfirmText" custom-class="score-rule-editor-dialog" width="1040px" @confirm="handlePrimaryAction" @close="handleClose">
            <el-form ref="formRef" :model="editForm" :rules="formRules" label-position="top" class="rule-editor">
                <nav class="editor-step-nav" aria-label="分析能力配置步骤">
                    <button v-for="(step, index) in editorSteps" :key="step.value" type="button" :class="{ 'is-active': editorStep === step.value, 'is-done': editorStepIndex > index }" @click="selectEditorStep(step.value)">
                        <span>{{ editorStepIndex > index ? '✓' : index + 1 }}</span>
                        <div><strong>{{ step.label }}</strong><small>{{ step.desc }}</small></div>
                    </button>
                </nav>

                <div v-show="editorStep === 'basic'" class="editor-step-panel editor-step-panel--scroll editor-step-panel--stack">
                <div class="contract-callout">
                    <div class="contract-callout__icon"><icon name="el-icon-Lock" /></div>
                    <div><strong>一次保存，四项同步</strong><p>系统会在同一事务内保存前台分析入口、Skill、执行场景、评分规则与维度；任意一步失败都会整体回滚。</p></div>
                </div>

                <div v-if="!editForm.id" class="preset-panel">
                    <div><span>专业模板</span><p>先选择业务模板，再按实际页面与行业要求调整。</p></div>
                    <div class="preset-panel__actions">
                        <el-button @click="applyPreset('detail')">详情页转化</el-button>
                        <el-button @click="applyPreset('main')">主图预测</el-button>
                    </div>
                </div>

                <section class="editor-section">
                    <div class="editor-section__title"><span>01</span><div><strong>分析能力基本设置</strong><p>只填写业务名称和一个能力编码，Skill、场景及评分规则编码由系统自动生成。</p></div></div>
                    <el-row :gutter="18">
                        <el-col :xs="24" :sm="12"><el-form-item label="能力名称"><el-input v-model="capabilityForm.name" maxlength="80" placeholder="例如：商品包装诊断" @input="syncCapabilityIdentity" /></el-form-item></el-col>
                        <el-col :xs="24" :sm="12"><el-form-item label="能力编码"><el-input v-model="capabilityForm.code" :disabled="Boolean(editForm.id)" maxlength="48" placeholder="例如 package_quality" @input="syncCapabilityIdentity" /></el-form-item></el-col>
                        <el-col :span="24"><el-form-item label="前台说明"><el-input v-model="capabilityForm.description" type="textarea" :rows="2" maxlength="300" show-word-limit placeholder="告诉用户这项能力会分析什么、产出什么结果" /></el-form-item></el-col>
                        <el-col :xs="24" :sm="8"><el-form-item label="最少素材"><el-input-number v-model="capabilityForm.source_count_min" :min="1" :max="10" class="w-full" /></el-form-item></el-col>
                        <el-col :xs="24" :sm="8"><el-form-item label="最多素材"><el-input-number v-model="capabilityForm.source_count_max" :min="1" :max="10" class="w-full" /></el-form-item></el-col>
                        <el-col :xs="24" :sm="8"><el-form-item label="允许公开图片 URL"><div class="status-control"><el-switch v-model="capabilityForm.allow_public_url" :active-value="1" :inactive-value="0" /><span>{{ capabilityForm.allow_public_url ? '上传或 URL' : '仅上传图片' }}</span></div></el-form-item></el-col>
                        <el-col :span="24"><el-form-item label="执行模型（可选）"><el-select v-model="capabilityForm.model_code" clearable filterable placeholder="留空时自动使用默认视觉模型" class="w-full"><el-option v-for="item in modelOptionsData" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item></el-col>
                        <el-col :span="24"><div class="route-preview"><span>自动生成</span><code>规则 {{ editForm.code || '-' }}</code><code>Skill / 场景 {{ generatedSkillCode || '-' }}</code></div></el-col>
                    </el-row>
                </section>
                </div>

                <section v-show="editorStep === 'dimensions'" class="editor-section editor-step-panel dimension-editor-panel">
                    <div class="dimension-editor-head">
                        <div class="editor-section__title"><span>02</span><div><strong>评分维度与证据标准</strong><p>每个维度只承担一个明确判断目标，并写清可观察的判定依据。</p></div></div>
                        <div class="weight-gauge" :class="weightState">
                            <strong>{{ weightSum }}</strong><span>/ {{ editForm.total_score }}</span><small>{{ weightStatusText }}</small>
                        </div>
                    </div>

                    <div class="dimension-scroll-region">
                        <div class="dimension-list">
                            <div v-for="(item, index) in dimensions" :key="item.editorKey" class="dimension-row">
                                <div class="dimension-card-head">
                                    <span class="dimension-index">{{ String(index + 1).padStart(2, '0') }}</span>
                                    <div><strong>{{ item.name || `评分维度 ${index + 1}` }}</strong><small>{{ item.code || '等待填写维度编码' }}</small></div>
                                    <el-button class="dimension-remove" link type="danger" @click="dimensions.splice(index, 1)">删除</el-button>
                                </div>
                                <div class="dimension-fields">
                                    <label class="dimension-field dimension-name"><small>维度名称</small><el-input v-model="item.name" placeholder="例如：视觉层级" /></label>
                                    <label class="dimension-field dimension-code"><small>维度编码</small><el-input v-model="item.code" placeholder="如 visual_hierarchy" /></label>
                                    <label class="dimension-field dimension-weight"><small>权重</small><el-input-number v-model="item.weight" :min="1" :max="editForm.total_score" :controls="false" /></label>
                                    <label class="dimension-field dimension-criteria"><small>判定标准</small><el-input v-model="item.criteria" type="textarea" :rows="3" maxlength="500" resize="vertical" placeholder="写清检查对象、画面证据，以及怎样判定好或不好" /></label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <button type="button" class="add-dimension" @click="addDimension"><icon name="el-icon-Plus" />添加评分维度</button>
                </section>

                <section v-show="editorStep === 'publish'" class="editor-section editor-section--compact editor-step-panel editor-step-panel--scroll">
                    <div class="editor-section__title"><span>03</span><div><strong>发布确认</strong><p>确认总分、计费、使用范围和状态，保存后会同步发布全部底层配置。</p></div></div>
                    <el-row :gutter="18">
                        <el-col :xs="24" :sm="8"><el-form-item label="规则总分"><el-input-number v-model="editForm.total_score" :min="1" :max="1000" class="w-full" /></el-form-item></el-col>
                        <el-col :xs="24" :sm="8"><el-form-item label="每次积分"><el-input-number v-model="capabilityForm.base_credits" :min="0" :max="100000" class="w-full" /></el-form-item></el-col>
                        <el-col :xs="24" :sm="8"><el-form-item label="列表排序"><el-input-number v-model="editForm.sort" :min="0" class="w-full" /></el-form-item></el-col>
                        <el-col :xs="24" :sm="12"><el-form-item label="适用平台"><el-select v-model="editForm.platform_code" clearable filterable placeholder="全部平台通用" class="w-full"><el-option v-for="item in platformOptionsData" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item></el-col>
                        <el-col :xs="24" :sm="12"><el-form-item label="适用行业"><el-select v-model="editForm.industry_code" clearable filterable placeholder="全部行业通用" class="w-full"><el-option v-for="item in industryOptionsData" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item></el-col>
                        <el-col :span="24"><el-form-item label="启用状态"><div class="status-control"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.score_rule/status']" :active-value="1" :inactive-value="0" /><span>{{ editForm.status ? '保存后立即发布到前台' : '保存为停用状态，前台暂不展示' }}</span></div></el-form-item></el-col>
                        <el-col :span="24"><div class="route-preview"><span>自动生成</span><code>规则 {{ editForm.code || '-' }}</code><code>Skill {{ generatedSkillCode || '-' }}</code><code>场景 {{ generatedSkillCode || '-' }}</code></div></el-col>
                    </el-row>
                </section>

                <teleport v-if="editorFooterReady && editorStepIndex > 0" to=".score-rule-editor-dialog .el-dialog__footer .dialog-footer">
                    <el-button class="editor-footer-back" @click="goEditorStep(-1)">上一步</el-button>
                    <small class="editor-footer-note">第 {{ editorStepIndex + 1 }} / {{ editorSteps.length }} 步 · {{ editorSteps[editorStepIndex].label }}；{{ editorStepIndex < editorSteps.length - 1 ? '继续完成后续设置' : '确认无误后保存发布' }}</small>
                </teleport>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { scoreRuleLists, scoreRuleDetail, scoreRuleAdd, scoreRuleEdit, scoreRuleDelete, scoreRuleStatus, platformOptions, industryOptions, aiModelOptions } from '../../api/ecom_design'

const formData = reactive({ keyword: '', platform_code: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: scoreRuleLists, params: formData })
const popupRef = ref<any>()
const formRef = ref<any>()
const platformOptionsData = ref<any[]>([])
const industryOptionsData = ref<any[]>([])
const modelOptionsData = ref<any[]>([])
const dimensions = ref<any[]>([])
const defaultForm = { id: 0, code: '', name: '', platform_code: '', industry_code: '', total_score: 100, url_policy: '', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const defaultCapability = { enabled: 1, code: '', name: '', description: '', source_count_min: 1, source_count_max: 1, recommended_source_count: 1, allow_public_url: 0, model_code: '', base_credits: 5, skill_code: '', scene_code: '' }
const capabilityForm = reactive<any>({ ...defaultCapability })
const editorSteps = [
    { value: 'basic', label: '基本设置', desc: '名称、素材与模型' },
    { value: 'dimensions', label: '评分维度', desc: '权重与判定标准' },
    { value: 'publish', label: '发布确认', desc: '计费、范围与状态' },
]
const editorStep = ref('basic')
const editorFooterReady = ref(false)
const editorStepIndex = computed(() => Math.max(0, editorSteps.findIndex((item) => item.value === editorStep.value)))
const popupTitle = computed(() => editForm.id ? '编辑分析能力' : '新增分析能力')
const popupConfirmText = computed(() => editorStepIndex.value < editorSteps.length - 1 ? '下一步' : (editForm.id ? '保存更改' : '保存并发布'))
const generatedSkillCode = computed(() => capabilityForm.skill_code || (capabilityForm.code ? `${capabilityForm.code}${String(capabilityForm.code).endsWith('_analyze') ? '' : '_analyze'}` : ''))
const weightSum = computed(() => dimensions.value.reduce((sum, item) => sum + Number(item.weight || 0), 0))
const weightValid = computed(() => dimensions.value.length > 0 && weightSum.value === Number(editForm.total_score))
const weightState = computed(() => {
    if (weightValid.value) return 'is-valid'
    return weightSum.value > Number(editForm.total_score) ? 'is-over' : 'is-under'
})
const weightStatusText = computed(() => {
    if (weightState.value === 'is-valid') return '已校准'
    const difference = Math.abs(Number(editForm.total_score) - weightSum.value)
    return weightState.value === 'is-over' ? `超出 ${difference}` : `还差 ${difference}`
})
const formRules = {
    name: [{ required: true, message: '请输入规则名称', trigger: 'blur' }],
    code: [
        { required: true, message: '请输入规则编码', trigger: 'blur' },
        { pattern: /^[a-z][a-z0-9_]{1,63}$/, message: '编码需以小写字母开头，仅使用小写字母、数字和下划线', trigger: 'blur' }
    ]
}
const mainPreset = [
    { code: 'subject_recognition', name: '主体识别', weight: 24, criteria: '检查商品主体是否清楚、占比合理，关键特征在缩略图中是否仍可辨认。' },
    { code: 'visual_attention', name: '视觉注意', weight: 20, criteria: '检查焦点、色彩对比与浏览第一落点是否集中到商品和核心卖点。' },
    { code: 'composition', name: '构图稳定', weight: 20, criteria: '检查重心、留白、裁切和信息层级是否稳定且符合目标平台浏览习惯。' },
    { code: 'copy_readability', name: '文案可读', weight: 16, criteria: '检查文字大小、对比度、层级和卖点表达是否能在移动端快速理解。' },
    { code: 'texture_fidelity', name: '质感保真', weight: 20, criteria: '检查清晰度、材质、边缘、光影和商品结构是否真实准确。' }
]
const detailPreset = [
    { code: 'information_architecture', name: '信息架构', weight: 18, criteria: '检查首屏、卖点、场景、细节、参数、对比、保障和行动引导是否完整，浏览顺序是否符合购买决策。' },
    { code: 'first_screen_impact', name: '首屏承接', weight: 18, criteria: '检查首屏是否快速说明商品是什么、适合谁、核心价值是什么，并形成继续浏览的理由。' },
    { code: 'selling_point_evidence', name: '卖点与证据', weight: 18, criteria: '检查卖点是否具体、可验证，并通过参数、场景、细节或对比提供可信证据。' },
    { code: 'visual_hierarchy', name: '视觉层级', weight: 16, criteria: '检查标题、图片、说明和留白是否形成清晰层级，长页节奏是否稳定且无信息拥堵。' },
    { code: 'trust_conversion', name: '信任与转化', weight: 15, criteria: '检查品牌背书、服务保障、使用说明和行动引导是否降低购买疑虑。' },
    { code: 'brand_mobile_fit', name: '品牌与移动适配', weight: 15, criteria: '检查字体、配色和图形语言是否统一，移动端文字是否可读，关键内容是否避免过小或过密。' }
]

let dimensionEditorKeySeed = 0
const createDimensionEditorKey = () => `dimension-editor-${++dimensionEditorKeySeed}`
const optionName = (options: any[], code: string) => options.find((item) => item.code === code)?.name || code
const scopeText = (row: any) => `${row.platform_code ? optionName(platformOptionsData.value, row.platform_code) : '全部平台'} · ${row.industry_code ? optionName(industryOptionsData.value, row.industry_code) : '全部行业'}`
const normalizeRows = (rows: any[]) => (rows || []).map((item, index) => ({ editorKey: createDimensionEditorKey(), code: item.code || '', name: item.name || '', weight: Number(item.weight || 0), criteria: item.criteria || '', sort: Number(item.sort || (rows.length - index) * 10), status: item.status === 0 ? 0 : 1 }))
const serializeRows = (rows: any[]) => (rows || []).map((item, index) => ({ code: item.code || '', name: item.name || '', weight: Number(item.weight || 0), criteria: item.criteria || '', sort: Number(item.sort || (rows.length - index) * 10), status: item.status === 0 ? 0 : 1 }))
const isCalibrated = (row: any) => Number(row.dimension_count || 0) > 0 && Number(row.dimension_weight || 0) === Number(row.total_score || 0)
const rowCalibrationPercent = (row: any) => Math.max(0, Math.min(100, Math.round((Number(row.dimension_weight || 0) / Math.max(1, Number(row.total_score || 100))) * 100)))
const policyTag = (policy: string) => {
    const text = String(policy || '')
    if (/不要求\s*URL|仅.*上传/u.test(text)) return { label: '仅上传素材', type: 'success' }
    if (/公开|无需登录|URL/u.test(text)) return { label: '公开 URL / 上传', type: 'primary' }
    return { label: '待定义边界', type: 'warning' }
}
const applyPreset = (type: string) => {
    const detail = type === 'detail'
    Object.assign(editForm, {
        code: detail ? 'default_detail_page_score' : 'default_main_image_prediction',
        name: detail ? '详情页转化力评分' : '默认主图预测评分',
        total_score: 100,
        url_policy: detail
            ? '优先分析用户上传的详情长图或完整截图；URL 仅支持无需登录、验证码或 Cookie 的公开页面。'
            : '主图预测使用用户上传图片，不要求 URL。'
    })
    Object.assign(capabilityForm, {
        ...defaultCapability,
        code: detail ? 'detail_page' : 'main_image_prediction',
        name: detail ? '详情页转化力' : '主图预测',
        description: detail ? '分析详情长图或完整页面截图的结构、证据与转化表达。' : '预测单张商品主图的点击表现，分析主体、色彩、构图、文字与质感。',
        source_count_min: 1,
        source_count_max: detail ? 10 : 1,
        recommended_source_count: 1,
        allow_public_url: detail ? 1 : 0,
        base_credits: detail ? 5 : 3,
    })
    syncCapabilityIdentity()
    dimensions.value = normalizeRows(detail ? detailPreset : mainPreset)
}
const addDimension = () => dimensions.value.push({ editorKey: createDimensionEditorKey(), code: '', name: '', weight: 10, criteria: '', sort: Math.max(10, (dimensions.value.length + 1) * 10), status: 1 })
const syncCapabilityIdentity = () => {
    if (editForm.id) return
    const code = String(capabilityForm.code || '').trim()
    const name = String(capabilityForm.name || '').trim()
    editForm.code = code ? `${code}_score` : ''
    editForm.name = name ? `${name}评分` : ''
}
const stepError = (step, message) => {
    editorStep.value = step
    feedback.msgError(message)
    return false
}
const validateBasicStep = () => {
    syncCapabilityIdentity()
    if (!String(capabilityForm.name || '').trim()) return stepError('basic', '请输入分析能力名称')
    if (!/^[a-z][a-z0-9_]{1,47}$/.test(String(capabilityForm.code || '').trim())) return stepError('basic', '能力编码需以小写字母开头，仅使用小写字母、数字和下划线')
    if (Number(capabilityForm.source_count_min) < 1 || Number(capabilityForm.source_count_max) < 1) return stepError('basic', '素材数量不能小于 1')
    if (Number(capabilityForm.source_count_min) > Number(capabilityForm.source_count_max)) return stepError('basic', '最少素材数不能大于最多素材数')
    return true
}
const validateDimensionStep = () => {
    if (!dimensions.value.length) return stepError('dimensions', '请至少添加一个评分维度')
    if (dimensions.value.some((item) => !String(item.name || '').trim() || !String(item.code || '').trim())) return stepError('dimensions', '请填写每个评分维度的名称和编码')
    if (dimensions.value.some((item) => !/^[a-z][a-z0-9_]{1,63}$/.test(String(item.code || '').trim()))) return stepError('dimensions', '维度编码需以小写字母开头，仅使用小写字母、数字和下划线')
    if (dimensions.value.some((item) => !String(item.criteria || '').trim())) return stepError('dimensions', '请为每个评分维度填写可观察的判定标准')
    const codes = dimensions.value.map((item) => String(item.code || '').trim())
    if (new Set(codes).size !== codes.length) return stepError('dimensions', '评分维度编码不能重复')
    if (!weightValid.value) return stepError('dimensions', `当前权重合计为 ${weightSum.value}，必须等于总分 ${editForm.total_score}`)
    return true
}
const validatePublishStep = () => {
    if (Number(editForm.total_score) < 1) return stepError('publish', '规则总分不能小于 1')
    if (Number(capabilityForm.base_credits) < 0) return stepError('publish', '每次积分不能小于 0')
    if (Number(editForm.sort) < 0) return stepError('publish', '列表排序不能小于 0')
    return true
}
const validateEditorStep = (step) => step === 'basic' ? validateBasicStep() : (step === 'dimensions' ? validateDimensionStep() : validatePublishStep())
const selectEditorStep = async (target) => {
    const targetIndex = editorSteps.findIndex((item) => item.value === target)
    if (targetIndex <= editorStepIndex.value) {
        editorStep.value = target
        return
    }
    while (editorStepIndex.value < targetIndex) {
        if (!validateEditorStep(editorStep.value)) return
        editorStep.value = editorSteps[editorStepIndex.value + 1].value
        await nextTick()
    }
}
const goEditorStep = async (offset: number) => {
    const targetIndex = Math.max(0, Math.min(editorSteps.length - 1, editorStepIndex.value + offset))
    await selectEditorStep(editorSteps[targetIndex].value)
}
const loadOptions = async () => {
    const [platforms, industries, models] = await Promise.all([platformOptions({ status: 1 }), industryOptions({ status: 1 }), aiModelOptions({ status: 1 })])
    platformOptionsData.value = platforms || []
    industryOptionsData.value = industries || []
    modelOptionsData.value = models || []
}
const openEdit = async (row?: any) => {
    editorStep.value = 'basic'
    editorFooterReady.value = false
    Object.assign(editForm, defaultForm, row || {})
    Object.assign(capabilityForm, defaultCapability)
    dimensions.value = []
    popupRef.value?.open()
    if (row?.id) {
        const detail = await scoreRuleDetail({ id: row.id })
        Object.assign(editForm, defaultForm, detail || row)
        const capability = detail?.analysis_capability || {}
        Object.assign(capabilityForm, defaultCapability, capability, {
            code: capability.code || String(detail?.code || '').replace(/_score$/, ''),
            name: capability.name || String(detail?.name || '').replace(/评分$/, ''),
            description: capability.description || '',
        })
        dimensions.value = normalizeRows(detail?.dimensions || [])
    }
    await nextTick()
    formRef.value?.clearValidate()
    editorFooterReady.value = true
}
const handleSave = async () => {
    if (!validateBasicStep() || !validateDimensionStep() || !validatePublishStep()) return
    editForm.name = `${String(capabilityForm.name || '').trim()}评分`
    try { await formRef.value?.validate() } catch (_error) { return }
    editForm.url_policy = capabilityForm.allow_public_url
        ? `支持上传 ${capabilityForm.source_count_min} 至 ${capabilityForm.source_count_max} 张图片，或每次提交 1 个公开图片 URL；二者不能混用且不抓取 HTML 页面。`
        : `仅支持上传 ${capabilityForm.source_count_min} 至 ${capabilityForm.source_count_max} 张图片，不支持 URL。`
    const payload = { ...editForm, dimensions: serializeRows(dimensions.value), analysis_capability: { ...capabilityForm, recommended_source_count: Math.max(Number(capabilityForm.source_count_min), Math.min(Number(capabilityForm.source_count_max), Number(capabilityForm.recommended_source_count || capabilityForm.source_count_min))) } }
    editForm.id ? await scoreRuleEdit(payload) : await scoreRuleAdd(payload)
    feedback.msgSuccess(editForm.id ? '分析能力已更新，规则、场景和 Skill 已同步' : '分析能力已创建并发布到前台')
    editorFooterReady.value = false
    popupRef.value?.close()
    getLists()
}
const handlePrimaryAction = async () => {
    if (editorStepIndex.value < editorSteps.length - 1) return goEditorStep(1)
    return handleSave()
}
const handleClose = () => { editorFooterReady.value = false; editorStep.value = 'basic'; formRef.value?.resetFields(); Object.assign(editForm, defaultForm); Object.assign(capabilityForm, defaultCapability); dimensions.value = [] }
const handleStatus = async (row: any) => {
    if (row.status === 1 && !isCalibrated(row)) {
        row.status = 0
        feedback.msgError('该规则的维度权重尚未校准，不能启用')
        return
    }
    try {
        await scoreRuleStatus({ id: [row.id], status: row.status })
        feedback.msgSuccess(row.status ? '规则已启用，将参与分析任务匹配' : '规则已停用')
    } catch (error) {
        row.status = row.status ? 0 : 1
        throw error
    }
}
const handleDelete = async (row: any) => {
    await feedback.confirm(`确定删除评分规则“${row.name}”及其全部评分维度吗？`)
    await scoreRuleDelete({ id: [row.id] })
    feedback.msgSuccess('删除成功')
    getLists()
}
onMounted(async () => { await loadOptions(); getLists() })
</script>

<style scoped>
.score-rule-page { --rule-ink: #16251f; --rule-green: #087a62; --rule-mint: #dff4ec; --rule-line: #e5ebe8; display: grid; gap: 16px; }
.rule-hero { position: relative; display: flex; min-height: 164px; align-items: center; justify-content: space-between; gap: 28px; overflow: hidden; border: 1px solid #e3ebe7; border-radius: 16px; padding: 28px 30px; background: radial-gradient(circle at 82% 10%, rgba(22, 163, 122, .15), transparent 30%), linear-gradient(125deg, #fbfdfc 0%, #f2f8f5 100%); }
.rule-hero::before { position: absolute; inset: 0 auto 0 0; width: 4px; background: linear-gradient(#13a17e, #075f51); content: ''; }
.rule-hero__copy { max-width: 760px; }
.rule-hero__eyebrow { color: var(--rule-green); font-size: 11px; font-weight: 700; letter-spacing: .16em; }
.rule-hero h1 { margin: 8px 0 10px; color: var(--rule-ink); font-size: 27px; line-height: 1.2; letter-spacing: -.02em; }
.rule-hero p { margin: 0; color: #64716c; font-size: 14px; line-height: 1.8; }
.rule-hero__protocol { display: grid; min-width: 300px; gap: 7px; border: 1px solid rgba(8, 122, 98, .14); border-radius: 14px; padding: 17px 18px; background: rgba(255, 255, 255, .72); box-shadow: 0 16px 40px rgba(31, 72, 59, .08); backdrop-filter: blur(12px); }
.rule-hero__protocol strong { color: var(--rule-ink); font-size: 15px; }
.rule-hero__protocol small { color: #7a8782; line-height: 1.5; }
.protocol-state { display: flex; align-items: center; gap: 7px; color: var(--rule-green); font-size: 11px; font-weight: 700; }
.protocol-state i { width: 7px; height: 7px; border-radius: 50%; background: #15a77f; box-shadow: 0 0 0 4px rgba(21, 167, 127, .12); }
.rule-principles { display: grid; grid-template-columns: repeat(3, 1fr); overflow: hidden; border: 1px solid var(--rule-line); border-radius: 14px; background: #fff; }
.rule-principles article { display: grid; grid-template-columns: 34px 1fr; gap: 12px; padding: 18px 20px; }
.rule-principles article + article { border-left: 1px solid var(--rule-line); }
.rule-principles article > span { color: #8aa198; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 11px; }
.rule-principles strong { display: block; color: var(--rule-ink); font-size: 13px; }
.rule-principles p { margin: 5px 0 0; color: #7a8782; font-size: 12px; line-height: 1.55; }
.filter-card, .rules-card { border-radius: 14px; }
.rule-filter :deep(.el-form-item) { margin-bottom: 0; }
.rules-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 20px; margin-bottom: 18px; }
.rules-toolbar p { margin: 5px 0 0; color: #8a9691; font-size: 12px; }
.rules-toolbar__actions { display: flex; align-items: center; gap: 10px; }
.rule-identity { display: grid; gap: 5px; }
.rule-identity__top { display: flex; align-items: center; gap: 8px; }
.rule-identity strong { color: #24332d; font-size: 14px; }
.rule-identity code { width: fit-content; color: #6d7d76; font-size: 11px; }
.rule-identity > span { color: #929d99; font-size: 11px; }
.capability-state { display: grid; gap: 4px; }
.capability-state strong { overflow: hidden; font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
.capability-state small { overflow: hidden; color: #8a9691; font-size: 10px; text-overflow: ellipsis; white-space: nowrap; }
.route-preview { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; border: 1px dashed #cfdbd5; border-radius: 9px; padding: 10px 12px; background: #f7faf8; }
.route-preview span { color: var(--rule-green); font-size: 11px; font-weight: 700; }
.route-preview code { border-radius: 6px; padding: 4px 7px; color: #64716c; background: #fff; font-size: 10px; }
.calibration-cell { display: grid; gap: 8px; }
.calibration-cell__head { display: flex; align-items: center; justify-content: space-between; color: #697872; font-size: 11px; }
.calibration-cell__head strong { color: var(--rule-ink); font-size: 14px; }
.is-valid { color: #078366 !important; }
.is-invalid { color: #d14f45 !important; }
.weight-track { height: 5px; overflow: hidden; border-radius: 999px; background: #edf1ef; }
.weight-track i { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #1aa782, #087a62); }
.weight-track i.is-error { background: linear-gradient(90deg, #ef9b65, #d14f45); }
.dimension-preview { display: flex; flex-wrap: wrap; gap: 5px; }
.dimension-preview span { border-radius: 999px; padding: 3px 7px; background: #f2f6f4; color: #617069; font-size: 10px; }
.dimension-preview--empty { color: #d14f45; font-size: 11px; }
.policy-cell { display: grid; justify-items: start; gap: 7px; }
.policy-cell p { display: -webkit-box; margin: 0; overflow: hidden; color: #68766f; font-size: 12px; line-height: 1.6; -webkit-box-orient: vertical; -webkit-line-clamp: 2; }
.calibration-badge { display: inline-flex; align-items: center; gap: 6px; border-radius: 999px; padding: 5px 9px; background: #eef8f4; font-size: 11px; font-weight: 600; }
.calibration-badge.is-invalid { background: #fff2ef; }
.calibration-badge i { width: 6px; height: 6px; border-radius: 50%; background: currentcolor; }
.rules-pagination { margin-top: 18px; }
.score-rule-editor-dialog { display: flex; width: min(1040px, calc(100vw - 32px)) !important; max-height: calc(100vh - clamp(32px, 16vh, 192px)); box-sizing: border-box; flex-direction: column; margin: clamp(16px, 8vh, 96px) auto !important; overflow: hidden; }
.score-rule-editor-dialog .el-dialog__header, .score-rule-editor-dialog .el-dialog__footer { flex: 0 0 auto; }
.score-rule-editor-dialog .el-dialog__body { display: flex; width: 100%; min-width: 0; flex: 0 1 auto; min-height: 0; box-sizing: border-box; overflow: hidden; }
.score-rule-editor-dialog .el-dialog__footer { position: relative; z-index: 2; border-top: 1px solid var(--rule-line); background: #fff; }
.score-rule-editor-dialog .dialog-footer { display: flex; width: 100%; min-width: 0; align-items: center; justify-content: flex-end; gap: 10px; flex-wrap: nowrap; }
.score-rule-editor-dialog .dialog-footer > .el-button { margin-left: 0; }
.editor-footer-back { order: -2; flex: 0 0 auto; }
.editor-footer-note { order: -1; min-width: 0; flex: 1 1 auto; overflow: hidden; color: #8a9691; font-size: 10px; text-overflow: ellipsis; white-space: nowrap; }
@supports (height: 100dvh) {
    .score-rule-editor-dialog { max-height: calc(100dvh - clamp(32px, 16dvh, 192px)); }
}
.rule-editor { display: flex; width: 100%; max-height: 100%; min-width: 0; min-height: 0; flex: 1 1 auto; flex-direction: column; gap: 16px; overflow: hidden; }
.editor-step-nav { display: grid; flex: 0 0 auto; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; border-bottom: 1px solid var(--rule-line); padding-bottom: 16px; }
.editor-step-nav button { display: grid; grid-template-columns: 34px minmax(0, 1fr); align-items: center; gap: 10px; border: 1px solid #dfe7e3; border-radius: 11px; padding: 11px 12px; background: #fafcfb; color: #7b8983; cursor: pointer; text-align: left; transition: border-color .18s, background .18s, color .18s; }
.editor-step-nav button > span { display: grid; width: 32px; height: 32px; place-items: center; border-radius: 9px; background: #edf2f0; color: #718078; font-size: 11px; font-weight: 700; }
.editor-step-nav button div { display: grid; min-width: 0; gap: 3px; }
.editor-step-nav button strong { color: inherit; font-size: 12px; }
.editor-step-nav button small { overflow: hidden; color: #9aa59f; font-size: 10px; text-overflow: ellipsis; white-space: nowrap; }
.editor-step-nav button.is-active { border-color: rgba(8, 122, 98, .42); background: #eff9f5; color: var(--rule-green); box-shadow: 0 8px 22px rgba(8, 122, 98, .08); }
.editor-step-nav button.is-active > span, .editor-step-nav button.is-done > span { background: var(--rule-green); color: #fff; }
.editor-step-nav button.is-done { color: #3c7564; }
.editor-step-panel { min-height: 0; }
.editor-step-panel--scroll { flex: 1 1 auto; overflow-x: hidden; overflow-y: auto; overscroll-behavior: contain; }
.editor-step-panel--stack { display: grid; gap: 16px; }
.contract-callout { display: grid; grid-template-columns: 42px 1fr; gap: 13px; border: 1px solid #cfe8df; border-radius: 12px; padding: 15px 16px; background: #f0faf6; }
.contract-callout__icon { display: grid; width: 42px; height: 42px; place-items: center; border-radius: 12px; background: #087a62; color: white; }
.contract-callout strong { color: var(--rule-ink); font-size: 13px; }
.contract-callout p { margin: 5px 0 0; color: #63746d; font-size: 12px; line-height: 1.7; }
.preset-panel { display: flex; align-items: center; justify-content: space-between; gap: 18px; border: 1px dashed #cad8d2; border-radius: 12px; padding: 13px 15px; }
.preset-panel span { color: var(--rule-ink); font-size: 12px; font-weight: 700; }
.preset-panel p { margin: 3px 0 0; color: #8a9691; font-size: 11px; }
.preset-panel__actions { display: flex; gap: 8px; }
.editor-section { border: 1px solid var(--rule-line); border-radius: 14px; padding: 18px; }
.editor-section__title { display: grid; grid-template-columns: 28px 1fr; gap: 10px; margin-bottom: 17px; }
.editor-section__title > span { display: grid; width: 28px; height: 28px; place-items: center; border-radius: 8px; background: var(--rule-mint); color: var(--rule-green); font-size: 10px; font-weight: 700; }
.editor-section__title strong { color: var(--rule-ink); font-size: 14px; }
.editor-section__title p { margin: 4px 0 0; color: #87948e; font-size: 11px; }
.dimension-editor-panel { display: flex; width: 100%; min-width: 0; min-height: 0; flex: 1 1 auto; box-sizing: border-box; flex-direction: column; overflow: hidden; }
.dimension-editor-head { display: grid; width: 100%; min-width: 0; flex: 0 0 auto; grid-template-columns: minmax(0, 1fr) auto; align-items: start; gap: 16px; margin-bottom: 12px; }
.dimension-editor-head .editor-section__title { min-width: 0; margin-bottom: 0; }
.weight-gauge { display: inline-flex; max-width: 100%; min-width: 0; align-items: baseline; align-self: start; justify-self: end; gap: 3px; border: 1px solid #e3e9e6; border-radius: 999px; padding: 5px 9px; background: #f7f9f8; color: #65736d; text-align: right; white-space: nowrap; }
.weight-gauge.is-valid { border-color: #d5e9e1; background: #f2faf6; color: #14745e !important; }
.weight-gauge.is-under { border-color: #eee1c8; background: #fffaf1; color: #91651f; }
.weight-gauge.is-over { border-color: #ecd8d5; background: #fff8f7; color: #b44f46; }
.weight-gauge strong { font-size: 14px; line-height: 1; }
.weight-gauge span { font-size: 9px; }
.weight-gauge small { margin-left: 4px; border-left: 1px solid currentcolor; padding-left: 6px; font-size: 9px; font-weight: 600; }
.dimension-scroll-region { width: 100%; min-width: 0; min-height: 0; flex: 1 1 auto; box-sizing: border-box; overflow-x: hidden; overflow-y: auto; padding-right: 6px; overscroll-behavior: contain; scrollbar-gutter: stable; }
.dimension-list { display: grid; width: 100%; min-width: 0; grid-template-columns: minmax(0, 1fr); gap: 12px; }
.dimension-row { min-width: 0; overflow: hidden; border: 1px solid #e2e9e5; border-radius: 12px; background: #fbfdfc; }
.dimension-card-head { display: grid; grid-template-columns: 32px minmax(0, 1fr) auto; align-items: center; gap: 10px; border-bottom: 1px solid #e8eeeb; padding: 11px 12px; background: #f5f9f7; }
.dimension-card-head > div { display: grid; min-width: 0; gap: 2px; }
.dimension-card-head strong, .dimension-card-head small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.dimension-card-head strong { color: var(--rule-ink); font-size: 12px; }
.dimension-card-head small { color: #93a099; font-size: 9px; }
.dimension-index { display: grid; width: 30px; height: 30px; place-items: center; border-radius: 9px; background: #f1f5f3; color: #75847d; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 10px; }
.dimension-fields { display: grid; width: 100%; max-width: 100%; min-width: 0; box-sizing: border-box; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 132px; gap: 14px; padding: 13px; }
.dimension-field { display: grid; min-width: 0; gap: 6px; }
.dimension-field > small { color: #87938e; font-size: 10px; font-weight: 600; }
.dimension-weight { min-width: 0; }
.dimension-weight .el-input-number, .dimension-weight .el-input { width: 100%; min-width: 0; }
.dimension-fields .el-input, .dimension-fields .el-textarea, .dimension-fields .el-input-number { width: 100%; max-width: 100%; min-width: 0; }
.dimension-remove { justify-self: end; }
.dimension-criteria { grid-column: 1 / -1; }
.dimension-criteria .el-textarea, .dimension-criteria .el-textarea__inner { width: 100%; }
.add-dimension { display: flex; width: 100%; flex: 0 0 auto; align-items: center; justify-content: center; gap: 6px; margin-top: 12px; margin-bottom: 2px; border: 1px dashed #b9cdc5; border-radius: 10px; padding: 10px; background: #fbfdfc; color: var(--rule-green); cursor: pointer; font-size: 12px; }
.add-dimension:hover { border-color: var(--rule-green); background: #f1faf6; }
.status-control { display: flex; min-height: 32px; align-items: center; gap: 10px; color: #77847f; font-size: 11px; }
.editor-section--compact :deep(.el-form-item) { margin-bottom: 0; }
@media (max-width: 1000px) {
    .rule-hero { align-items: stretch; flex-direction: column; }
    .rule-hero__protocol { min-width: 0; }
    .rule-principles { grid-template-columns: 1fr; }
    .rule-principles article + article { border-top: 1px solid var(--rule-line); border-left: 0; }
    .dimension-list { grid-template-columns: 1fr; }
}
@media (max-width: 640px) {
    .rule-hero { padding: 22px 20px; }
    .rules-toolbar, .preset-panel { align-items: stretch; flex-direction: column; }
    .preset-panel__actions { display: grid; grid-template-columns: 1fr 1fr; }
    .editor-step-nav { grid-template-columns: 1fr; }
    .editor-step-nav button small { white-space: normal; }
    .dimension-editor-head { grid-template-columns: 1fr; align-items: stretch; }
    .weight-gauge { justify-self: start; }
    .dimension-fields { grid-template-columns: 1fr; }
    .dimension-weight { width: min(100%, 160px); }
    .dimension-criteria { grid-column: 1; }
    .editor-footer-note { display: none; }
}
</style>
