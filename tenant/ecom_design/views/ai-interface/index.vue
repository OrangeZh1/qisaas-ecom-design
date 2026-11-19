<template>
    <div>
        <el-card shadow="never" class="!border-none operation-card">
            <div class="operation-head">
                <div>
                    <h3>AI 接口运营模式</h3>
                    <p>国内模式仅允许国内接口；国外模式可同时使用国内与国外接口。切换不会删除已有配置。</p>
                </div>
                <el-radio-group v-model="operationRegion" v-perms="['app.ecom_design.ai_interface/operationRegionSave']" :disabled="savingRegion" @change="handleRegionChange">
                    <el-radio-button v-for="item in operationRegionOptions" :key="item.value" :value="item.value">{{ item.label }}</el-radio-button>
                </el-radio-group>
            </div>
            <el-alert
                class="recommended-interface-alert"
                type="info"
                :closable="false"
                show-icon
                title="按服务商连接，一次填写即可覆盖多项 AI 能力"
                description="选择服务商和需要的图片、视频、文本或视觉分析能力，系统会自动创建模型与场景配置。"
            />
            <el-alert
                class="recommended-interface-alert"
                type="success"
                :closable="false"
                show-icon
                title="同一服务商的 API Key 只需填写一次"
                description="再次开通同一账号下的其他能力时，系统会自动复用已保存连接，无需重复填写。"
            />
        </el-card>

        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词">
                    <el-input v-model="formData.name" placeholder="服务名称" clearable />
                </el-form-item>
                <el-form-item label="服务商">
                    <el-select v-model="formData.provider" clearable placeholder="请选择服务商" class="w-[170px]" style="width: 180px">
                        <el-option v-for="item in providerOptions" :key="item.value" :label="item.label" :value="item.value" />
                    </el-select>
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="请选择状态" class="w-[110px]" style="width: 132px">
                        <el-option label="启用" :value="1" />
                        <el-option label="禁用" :value="0" />
                    </el-select>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <div class="interface-toolbar mb-4">
                <div class="interface-toolbar__actions">
                    <el-button type="primary" v-perms="['app.ecom_design.ai_interface/add']" @click="openConnectionWizard">连接 AI 服务商</el-button>
                    <el-button v-perms="['app.ecom_design.ai_interface/add']" @click="openEdit()">自定义接口 / 高级配置</el-button>
                </div>
                <span>普通配置只需选择能力并填写一次 API Key。</span>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="服务能力" min-width="230">
                    <template #default="{ row }">
                        <div class="service-name">
                            <strong>{{ row.template_name || row.name }}</strong>
                            <small>{{ row.has_api_key ? (row.auth_source_code ? '同账号能力已自动复用' : '服务商账号已连接') : '待连接服务商账号' }}</small>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="区域" width="110">
                    <template #default="{ row }">
                        <el-tag :type="row.operation_region_available ? (row.operation_region === 'foreign' ? 'warning' : 'primary') : 'danger'">
                            {{ row.operation_region_label || '待确认' }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="连接状态" width="120">
                    <template #default="{ row }">
                        <el-tag :type="row.has_api_key ? 'success' : 'info'">{{ row.has_api_key ? '已配置' : '未配置' }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="已覆盖能力" min-width="260">
                    <template #default="{ row }">
                        <div class="capability-tags">
                            <el-tag v-for="item in interfaceCapabilitySummary(row).visible" :key="item" effect="plain">{{ capabilityName(item) }}</el-tag>
                            <span v-if="interfaceCapabilitySummary(row).more > 0" class="more-pill">+{{ interfaceCapabilitySummary(row).more }}</span>
                            <span v-if="!interfaceCapabilitySummary(row).visible.length">-</span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="状态" width="100">
                    <template #default="{ row }">
                        <el-switch v-model="row.status" v-perms="['app.ecom_design.ai_interface/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.ai_interface/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.ai_interface/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showConnectionWizard" title="连接 AI 服务商" width="880px" class="provider-wizard-dialog">
            <div class="provider-wizard">
                <div class="provider-wizard__intro">
                    <div>
                        <strong>选择一个服务商账号</strong>
                        <span>同一个账号下可一次开通多项能力，后续新增能力也会自动复用。</span>
                    </div>
                    <el-tag effect="plain">{{ operationRegion === 'foreign' ? '国外运营' : '国内运营' }}</el-tag>
                </div>

                <div class="provider-grid">
                    <button
                        v-for="group in providerGroups"
                        :key="group.code"
                        type="button"
                        :class="['provider-card', { 'is-active': connectionForm.provider_group === group.code, 'is-complete': !group.remaining_count && !group.pending_documentation_count, 'is-pending': !group.ready_count }]"
                        @click="selectProviderGroup(group)"
                    >
                        <span class="provider-card__mark">{{ group.short_name }}</span>
                        <span class="provider-card__body">
                            <strong>{{ group.name }}</strong>
                            <small>{{ group.description }}</small>
                        </span>
                        <el-tag v-if="!group.ready_count" type="warning" effect="plain" size="small">待官方文档核验</el-tag>
                        <el-tag v-else-if="!group.remaining_count" type="success" size="small">已全部连接</el-tag>
                        <el-tag v-else-if="group.configured_count" type="success" effect="plain" size="small">可继续开通</el-tag>
                        <el-tag v-else effect="plain" size="small">{{ group.remaining_count }} 项能力</el-tag>
                    </button>
                </div>

                <div v-if="selectedProviderGroup" class="provider-setup">
                    <div class="provider-setup__heading">
                        <div>
                            <strong>选择要开通的能力</strong>
                            <span>系统会自动创建或复用对应模型与业务场景。</span>
                        </div>
                    </div>
                    <el-checkbox-group v-model="connectionForm.template_codes" class="template-choice-grid">
                        <el-checkbox
                            v-for="template in selectedProviderGroup.templates"
                            :key="template.code"
                            :value="template.code"
                            :disabled="isTemplateConfigured(template.code) || !isTemplateTurnkeyReady(template)"
                            border
                            :class="['template-choice', { 'is-documentation-pending': !isTemplateTurnkeyReady(template) }]"
                        >
                            <span class="template-choice__content">
                                <strong>{{ template.name }}</strong>
                                <small>{{ templateBusinessLabel(template) }}</small>
                            </span>
                            <span v-if="!isTemplateTurnkeyReady(template)" class="template-choice__status template-choice__status--pending">待官方文档核验</span>
                            <span v-else-if="isTemplateConfigured(template.code)" class="template-choice__status">已开通</span>
                        </el-checkbox>
                    </el-checkbox-group>

                    <el-alert
                        v-if="selectedProviderGroup.pending_documentation_count"
                        type="warning"
                        :closable="false"
                        show-icon
                        title="待官方文档核验"
                        description="未核验模型已暂停一键开通；已存在的客户配置不会被覆盖或删除。"
                    />

                    <div v-if="selectedProviderGroup.ready_count && selectedCredentialSource" class="credential-reuse-panel">
                        <el-alert
                            class="credential-reuse-alert"
                            type="success"
                            :closable="false"
                            show-icon
                            title="已自动复用，无需重复填写"
                            :description="`将复用 ${selectedProviderGroup.name} 已保存的账号连接，新开能力无需再次填写 API Key。`"
                        />
                        <div v-if="!credentialEditing" class="credential-reuse-actions">
                            <span>需要换新密钥时，可在这里一次更新同账号下的全部能力。</span>
                            <el-button type="primary" plain @click="startCredentialRotation">更换 API Key</el-button>
                        </div>
                        <div v-else class="provider-key-field provider-key-field--rotation">
                            <div class="provider-key-heading">
                                <label>新 API Key</label>
                                <el-button link @click="cancelCredentialRotation">取消更换</el-button>
                            </div>
                            <el-input
                                v-model="connectionForm.api_key"
                                type="text"
                                class="provider-key-input"
                                name="provider-api-key"
                                autocomplete="off"
                                autocapitalize="off"
                                spellcheck="false"
                                :placeholder="`填写新的 ${selectedProviderGroup.name} API Key`"
                            />
                            <span>保存后会同步到复用此账号的全部能力；旧密钥不会显示或写入浏览器密码库。</span>
                        </div>
                    </div>
                    <div v-else-if="selectedProviderGroup.ready_count" class="provider-key-field">
                        <label>{{ selectedProviderGroup.code === KOUKOUTU_TEMPLATE_CODE ? 'X-API-Key' : 'API Key' }}</label>
                        <el-input
                            v-model="connectionForm.api_key"
                            type="text"
                            class="provider-key-input"
                            name="provider-api-key"
                            autocomplete="off"
                            autocapitalize="off"
                            spellcheck="false"
                            :placeholder="`填写 ${selectedProviderGroup.name} 的 API Key`"
                        />
                        <span>只保存在租户后端，不会下发到 PC 前台或写入浏览器日志。</span>
                    </div>
                </div>

                <el-empty v-else-if="!providerGroups.length" description="当前运营区域暂无可连接的内置服务商" />
            </div>
            <template #footer>
                <el-button @click="showConnectionWizard = false">取消</el-button>
                <el-button type="primary" :loading="connectionSaving" :disabled="connectionSubmitDisabled" @click="saveProviderConnection">{{ connectionSubmitLabel }}</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="showEdit" :title="isKoukoutuTemplate ? '配置抠图 API' : (editForm.id ? '编辑 AI 接口' : '自定义接口 / 高级配置')" width="820px">
            <el-form label-width="120px">
                <div v-if="isKoukoutuTemplate" class="koukoutu-dialog-summary">
                    <strong>抠抠图背景移除</strong>
                    <span>上传、任务创建、结果保存均由服务端处理；前台不会接触供应商密钥。</span>
                </div>
                <el-form-item v-if="!isKoukoutuTemplate" label="名称"><el-input v-model="editForm.name" placeholder="例如 默认 OpenAI 兼容接口" /></el-form-item>
                <el-form-item label="接口模板">
                    <el-select v-model="editForm.template_code" class="w-full" placeholder="请选择模板" @change="handleTemplateChange">
                        <el-option v-for="item in templateOptions" :key="item.code" :label="item.name" :value="item.code" :disabled="!item.current_available">
                            <span>{{ item.name }}</span><span class="template-region">{{ item.operation_region === 'foreign' ? '国外' : (item.operation_region === 'domestic' ? '国内' : '可选') }}</span>
                        </el-option>
                    </el-select>
                </el-form-item>
                <el-form-item v-if="!isKoukoutuTemplate && !selectedTemplate.custom" label="API Key 来源">
                    <el-radio-group v-model="credentialMode" @change="handleCredentialModeChange">
                        <el-radio value="new">填写新连接</el-radio>
                        <el-radio value="reuse" :disabled="!reusableCredentialOptions.length">复用已保存连接</el-radio>
                    </el-radio-group>
                    <div class="field-tip">同一阿里、火山或多米账号的接口可共用 API Key；修改源连接后，引用它的接口会自动同步。</div>
                </el-form-item>
                <el-form-item v-if="credentialMode === 'reuse' && !isKoukoutuTemplate && !selectedTemplate.custom" label="已保存连接">
                    <el-select v-model="editForm.auth_source_code" filterable class="w-full" placeholder="选择同一服务商的连接">
                        <el-option v-for="item in reusableCredentialOptions" :key="item.code" :label="`${item.name} · ${item.template_name}`" :value="item.code" />
                    </el-select>
                    <div class="field-tip field-tip--success">只复用服务商账号凭据；当前模板的请求地址、模型协议和业务能力仍各自独立。</div>
                </el-form-item>
                <el-form-item v-if="selectedTemplate.custom" label="接口区域">
                    <el-radio-group v-model="editForm.operation_region">
                        <el-radio value="domestic">国内接口</el-radio>
                        <el-radio v-if="operationRegion === 'foreign'" value="foreign">国外接口</el-radio>
                    </el-radio-group>
                </el-form-item>
                <el-form-item v-if="!isKoukoutuTemplate" label="Base URL">
                    <el-input v-model="editForm.base_url" :disabled="!selectedTemplate.custom" placeholder="http(s)://api.example.com/v1/images/generations" />
                    <div v-if="selectedTemplate.custom" class="field-tip">HTTP/HTTPS 均可使用；HTTP 会明文传输 API Key 和任务内容，请仅配置可信接口。</div>
                </el-form-item>
                <el-form-item v-else label="服务地址">
                    <span class="fixed-endpoint">{{ editForm.base_url }}</span>
                    <div class="field-tip">系统内置固定地址，无需修改。</div>
                </el-form-item>
                <el-form-item v-if="credentialMode !== 'reuse' || isKoukoutuTemplate || selectedTemplate.custom" :label="isKoukoutuTemplate ? '抠抠图 API Key' : 'API Key'">
                    <el-input v-model="editForm.api_key" type="password" show-password>
                        <template #append v-if="editForm.id && !isKoukoutuTemplate">
                            <el-button
                                v-perms="['app.ecom_design.ai_interface/edit', 'app.ecom_design.ai_interface/view_credential']"
                                :loading="revealingCredential"
                                @click="handleRevealCredential"
                            >读取已保存凭据</el-button>
                        </template>
                    </el-input>
                    <div v-if="isKoukoutuTemplate" class="field-tip">只填写抠抠图控制台的 X-API-Key。已保存密钥不可读取；如需更换，直接输入新密钥保存。凭证仅保存在服务端，不会下发到 PC 前台或写入浏览器日志。</div>
                </el-form-item>
                <el-form-item v-if="selectedTemplate.custom" label="异步查询地址">
                    <el-input v-model="customExtra.query_api_url" placeholder="留空使用同步模式；填写后使用异步查询" />
                </el-form-item>
                <el-form-item v-if="!isKoukoutuTemplate" label="能力分配">
                    <el-checkbox-group v-model="capabilityValues" class="capability-grid">
                        <el-checkbox v-for="item in capabilityOptions" :key="item.value" :value="item.value">{{ item.label }}</el-checkbox>
                    </el-checkbox-group>
                    <div class="field-tip">一个接口可同时提供多项能力，并可在“模型能力库”中重复绑定给多个模型；图片、视频、文本和分析业务无需重复创建连接。</div>
                </el-form-item>
                <el-form-item v-if="!isKoukoutuTemplate" label="默认服务"><el-switch v-model="editForm.is_default" :active-value="1" :inactive-value="0" /></el-form-item>
                <el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.ai_interface/status']" :active-value="1" :inactive-value="0" /></el-form-item>
                <el-form-item v-if="!isKoukoutuTemplate" label="备注"><el-input v-model="editForm.remark" type="textarea" :rows="2" /></el-form-item>
                <el-collapse v-if="!isKoukoutuTemplate" v-model="advancedNames">
                    <el-collapse-item title="高级配置" name="advanced">
                        <el-form-item label="编码"><el-input v-model="editForm.code" placeholder="留空自动生成" /></el-form-item>
                        <el-form-item label="Secret Key"><el-input v-model="editForm.secret_key" show-password /></el-form-item>
                        <el-form-item label="扩展配置 JSON">
                            <el-input v-model="editForm.extra_config" type="textarea" :rows="4" placeholder='{"headers":{},"proxy":""}' />
                        </el-form-item>
                        <el-form-item label="超时秒数">
                            <el-input-number v-model="editForm.timeout" :min="1" :max="7200" />
                            <div v-if="selectedTemplate.task_timeout" class="field-tip">当前模板建议 {{ selectedTemplate.task_timeout }} 秒；仍可按实际供应商响应时间自行调整。</div>
                        </el-form-item>
                        <el-form-item label="重试次数"><el-input-number v-model="editForm.max_retries" :min="0" :max="10" /></el-form-item>
                        <el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" /></el-form-item>
                    </el-collapse-item>
                </el-collapse>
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
import { aiInterfaceLists, aiInterfaceAdd, aiInterfaceEdit, aiInterfaceDelete, aiInterfaceStatus, aiInterfaceConfig, aiInterfaceOperationRegionSave, aiInterfaceViewCredential } from '../../api/ecom_design'

const providerOptions = [
    { label: '抠抠图背景移除', value: 'koukoutu' },
    { label: 'OpenAI 兼容', value: 'openai_compatible' },
    { label: '阿里 Wan', value: 'dashscope_image' },
    { label: '阿里 HappyHorse', value: 'dashscope_video' },
    { label: '火山 Seedream', value: 'volcengine_image' },
    { label: 'Seedance', value: 'seedance' },
    { label: '多米 Banana', value: 'banana_compatible' },
    { label: '多米 Midjourney', value: 'duomi_midjourney' },
    { label: '多米视频', value: 'duomi_video' }
]
const KOUKOUTU_TEMPLATE_CODE = 'koukoutu_background_removal'
const KOUKOUTU_INTERFACE_CODE = 'background_remove_api'
const KOUKOUTU_INTERFACE_NAME = '抠抠图背景移除接口'
const formData = reactive({ name: '', provider: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: aiInterfaceLists, params: formData })
const showEdit = ref(false)
const showConnectionWizard = ref(false)
const connectionSaving = ref(false)
const credentialEditing = ref(false)
const revealingCredential = ref(false)
const advancedNames = ref<string[]>([])
const operationRegion = ref('domestic')
const savingRegion = ref(false)
const operationRegionOptions = ref<any[]>([])
const templateOptions = ref<any[]>([])
const credentialSources = ref<any[]>([])
const configuredTemplateCodes = ref<string[]>([])
const credentialMode = ref<'new' | 'reuse'>('new')
const customExtra = reactive<any>({ query_api_url: '' })
const connectionForm = reactive<any>({
    provider_group: '',
    template_codes: [],
    api_key: ''
})
const defaultForm = {
    id: 0,
    code: '',
    name: '',
    template_code: '',
    operation_region: 'domestic',
    provider: 'openai_compatible',
    base_url: '',
    api_key: '',
    secret_key: '',
    capabilities: '[]',
    extra_config: '{}',
    timeout: 60,
    max_retries: 1,
    is_default: 0,
    remark: '',
    sort: 0,
    status: 1,
    auth_source_code: ''
}
const editForm = reactive<any>({ ...defaultForm })
const capabilityValues = ref<string[]>([])
const capabilityOptions = [
    { label: '文本模型', value: 'text' },
    { label: '图片模型', value: 'image' },
    { label: '视觉模型', value: 'vision' },
    { label: '视频模型', value: 'video' },
    { label: '多模态模型', value: 'multimodal' }
]
const selectedTemplate = computed<any>(() => templateOptions.value.find((item) => item.code === editForm.template_code) || {})
const isKoukoutuTemplate = computed(() => selectedTemplate.value.provider_type === 'koukoutu')
const reusableCredentialOptions = computed<any[]>(() => credentialSources.value.filter((item: any) => {
    return item.credential_group
        && item.credential_group === selectedTemplate.value.credential_group
        && item.code !== editForm.code
}))
const providerMeta: Record<string, any> = {
    duomi: { name: '多米 AI', short_name: '多米', description: '图片生成、图片编辑与视频生成' },
    aliyun_dashscope: { name: '阿里百炼', short_name: '阿里', description: 'Wan 图片与 HappyHorse 视频' },
    volcengine_ark: { name: '火山方舟', short_name: '火山', description: 'Seedream 图片与 Seedance 视频' },
    koukoutu_background_removal: { name: '抠抠图', short_name: '抠图', description: '商品图片背景移除' },
    deepseek_chat: { name: 'DeepSeek', short_name: 'DS', description: '文本生成与电商文案' },
    zhipu_glm: { name: '智谱 AI', short_name: '智谱', description: '视觉理解与商品分析' }
}
const wizardTemplatePriority: Record<string, number> = {
    duomi_image2: 100,
    duomi_veo_grok_video: 95,
    duomi_seedance2: 90,
    zhipu_glm: 90,
    deepseek_chat: 90,
    koukoutu_background_removal: 90
}
const providerGroups = computed<any[]>(() => {
    const groups = new Map<string, any>()
    templateOptions.value
        .filter((item: any) => !item.custom && item.current_available)
        .forEach((template: any) => {
            const code = String(template.credential_group || template.code || '')
            if (!code) return
            if (!groups.has(code)) {
                const meta = providerMeta[code] || {
                    name: String(template.name || 'AI 服务商').replace(/\s+(生图|视频|文本|背景移除).*$/u, ''),
                    short_name: String(template.name || 'AI').slice(0, 2),
                    description: '系统内置 AI 能力'
                }
                groups.set(code, { code, ...meta, templates: [] })
            }
            groups.get(code).templates.push(template)
        })
    return [...groups.values()].map((group: any) => {
        group.templates.sort((left: any, right: any) => {
            return Number(wizardTemplatePriority[right.code] || 0) - Number(wizardTemplatePriority[left.code] || 0)
        })
        group.ready_count = group.templates.filter((item: any) => isTemplateTurnkeyReady(item)).length
        group.pending_documentation_count = group.templates.length - group.ready_count
        group.configured_count = group.templates.filter((item: any) => isTemplateTurnkeyReady(item) && configuredTemplateCodes.value.includes(item.code)).length
        group.remaining_count = group.ready_count - group.configured_count
        return group
    }).sort((left: any, right: any) => {
        if (left.remaining_count !== right.remaining_count) return Number(Boolean(right.remaining_count)) - Number(Boolean(left.remaining_count))
        return String(left.name).localeCompare(String(right.name), 'zh-CN')
    })
})
const selectedProviderGroup = computed<any>(() => {
    return providerGroups.value.find((group: any) => group.code === connectionForm.provider_group) || null
})
const selectedCredentialSource = computed<any>(() => {
    return credentialSources.value.find((source: any) => source.credential_group === connectionForm.provider_group) || null
})
const pendingTemplateCodes = computed<string[]>(() => {
    return connectionForm.template_codes.filter((code: string) => {
        const template = templateOptions.value.find((item: any) => item.code === code)
        return isTemplateTurnkeyReady(template) && !isTemplateConfigured(code)
    })
})
const connectionSubmitDisabled = computed(() => {
    const hasNewKey = Boolean(String(connectionForm.api_key || '').trim())
    if (credentialEditing.value) return !hasNewKey
    if (!pendingTemplateCodes.value.length) return true
    return !selectedCredentialSource.value && !hasNewKey
})
const connectionSubmitLabel = computed(() => {
    if (credentialEditing.value) return '保存新密钥'
    return selectedCredentialSource.value ? '确认开通' : '保存并开通'
})
const legacyCapabilityNames: Record<string, string> = {
    analysis: '商品分析',
    copywriting: '卖点文案',
    image_generation: '图片生成',
    image_edit: '图片编辑',
    image_analysis: '图片分析',
    background_removal: '背景移除',
    video_generation: '视频生成',
    translation: '翻译改写',
    embedding: '向量检索'
}
const parseStringList = (value: any) => {
    if (Array.isArray(value)) return value.map((item) => String(item)).filter(Boolean)
    const raw = String(value || '').trim()
    if (!raw) return []
    try {
        const parsed = JSON.parse(raw)
        if (Array.isArray(parsed)) return parsed.map((item) => String(item)).filter(Boolean)
    } catch (e) {
        return raw.split(',').map((item) => item.trim()).filter(Boolean)
    }
    return []
}
const capabilityName = (value: string) => capabilityOptions.find((item) => item.value === value)?.label || legacyCapabilityNames[value] || value
const capabilitySummary = (value: any) => {
    const list = parseStringList(value)
    return { visible: list.slice(0, 4), more: Math.max(0, list.length - 4) }
}
const interfaceCapabilitySummary = (row: any) => row?.template_code === KOUKOUTU_TEMPLATE_CODE
    ? capabilitySummary(['background_removal', 'image_edit'])
    : capabilitySummary(row?.capabilities)
const isTemplateConfigured = (code: string) => configuredTemplateCodes.value.includes(code)
const isTemplateTurnkeyReady = (template: any) => Boolean(template?.turnkey_ready)
    && template?.turnkey_status === 'ready'
    && template?.documentation_status === 'verified'
const templateBusinessLabel = (template: any) => {
    if (template.code === KOUKOUTU_TEMPLATE_CODE) return '背景移除'
    if (template.code === 'zhipu_glm') return '视觉分析'
    if (template.code === 'deepseek_chat') return '文本与文案'
    const labels = parseStringList(template.capabilities).map((item: string) => capabilityName(item))
    return labels.length ? labels.join(' · ') : 'AI 能力'
}
const selectProviderGroup = (group: any) => {
    connectionForm.provider_group = group.code
    connectionForm.template_codes = group.templates
        .filter((item: any) => isTemplateTurnkeyReady(item))
        .map((item: any) => item.code)
    connectionForm.api_key = ''
    credentialEditing.value = false
}
const startCredentialRotation = () => {
    connectionForm.api_key = ''
    credentialEditing.value = true
}
const cancelCredentialRotation = () => {
    connectionForm.api_key = ''
    credentialEditing.value = false
}
const openConnectionWizard = () => {
    const preferred = providerGroups.value.find((group: any) => group.remaining_count > 0) || providerGroups.value[0]
    connectionForm.provider_group = ''
    connectionForm.template_codes = []
    connectionForm.api_key = ''
    credentialEditing.value = false
    if (preferred) selectProviderGroup(preferred)
    showConnectionWizard.value = true
}
const openEdit = (row?: any) => {
    if (row?.template_code) {
        const template = templateOptions.value.find((item: any) => item.code === row.template_code)
        const providerGroup = template?.custom
            ? null
            : providerGroups.value.find((group: any) => group.code === template?.credential_group)
        const credentialSource = providerGroup
            ? credentialSources.value.find((source: any) => source.credential_group === providerGroup.code)
            : null
        if (providerGroup && credentialSource?.id) {
            // 编辑已连接服务商时先进入凭据复用状态：新增能力可以直接确认开通，
            // 只有用户明确点击“更换 API Key”后才要求填写并保存新密钥。
            selectProviderGroup(providerGroup)
            showConnectionWizard.value = true
            return
        }
    }
    Object.assign(editForm, defaultForm, row || {})
    editForm.capabilities = editForm.capabilities || '[]'
    editForm.extra_config = editForm.extra_config || '{}'
    capabilityValues.value = parseStringList(editForm.capabilities)
    credentialMode.value = editForm.auth_source_code ? 'reuse' : 'new'
    try {
        const extra = JSON.parse(editForm.extra_config || '{}')
        customExtra.query_api_url = extra.query_api_url || ''
    } catch (e) {
        customExtra.query_api_url = ''
    }
    advancedNames.value = []
    showEdit.value = true
}
const handleRevealCredential = async () => {
    if (!editForm.id || isKoukoutuTemplate.value) return
    if (revealingCredential.value) return
    revealingCredential.value = true
    try {
        const credential: any = normalizeData(await aiInterfaceViewCredential({ id: editForm.id }))
        editForm.base_url = credential.base_url || editForm.base_url || ''
        editForm.api_key = credential.api_key || ''
        editForm.secret_key = credential.secret_key || ''
        editForm.extra_config = credential.extra_config || '{}'
        try {
            const extra = JSON.parse(editForm.extra_config || '{}')
            customExtra.query_api_url = extra.query_api_url || ''
        } catch (e) {
            customExtra.query_api_url = ''
        }
        feedback.msgSuccess('已读取当前接口凭据')
    } catch (error) {
        // 请求层已统一显示一次错误；在此收敛 Promise，避免控制台产生 unhandled rejection。
    } finally {
        revealingCredential.value = false
    }
}
const handleTemplateChange = () => {
    const item = selectedTemplate.value
    if (!item.code) return
    const previousName = String(editForm.name || '').trim()
    editForm.provider = item.provider_type || 'openai_compatible'
    editForm.operation_region = item.operation_region || operationRegion.value
    editForm.base_url = item.api_url || editForm.base_url
    capabilityValues.value = [...(item.capabilities || [])]
    customExtra.query_api_url = item.custom ? customExtra.query_api_url : (item.query_api_url || '')
    editForm.timeout = Math.max(1, Number(item.task_timeout || editForm.timeout || 60))
    if (item.custom || item.provider_type === 'koukoutu') {
        credentialMode.value = 'new'
        editForm.auth_source_code = ''
    } else {
        const compatible = reusableCredentialOptions.value.some((source: any) => source.code === editForm.auth_source_code)
        if (!compatible) editForm.auth_source_code = reusableCredentialOptions.value[0]?.code || ''
        credentialMode.value = editForm.auth_source_code ? 'reuse' : 'new'
    }
    if (item.code === KOUKOUTU_TEMPLATE_CODE) {
        // 新增通用接口切换到抠抠图模板时使用模板一致的固定名称，避免把其他供应商名称误存为抠图接口。
        if (!editForm.id) editForm.name = KOUKOUTU_INTERFACE_NAME
        editForm.remark = editForm.remark || 'AI 工具背景移除专用接口；API Key 仅保存在租户后端。'
    } else if (!editForm.id && previousName === KOUKOUTU_INTERFACE_NAME) {
        editForm.name = item.name ? `${item.name}接口` : ''
    }
}
const handleCredentialModeChange = (value: string) => {
    if (value === 'reuse') {
        editForm.auth_source_code = reusableCredentialOptions.value.some((item: any) => item.code === editForm.auth_source_code)
            ? editForm.auth_source_code
            : (reusableCredentialOptions.value[0]?.code || '')
        return
    }
    editForm.auth_source_code = ''
}
const normalizeData = (result: any) => result?.data && !Array.isArray(result.data) ? result.data : (result || {})
const loadConfig = async () => {
    const data: any = normalizeData(await aiInterfaceConfig())
    operationRegion.value = data.operation_region || 'domestic'
    operationRegionOptions.value = data.operation_regions || []
    templateOptions.value = [...(data.templates || [])].sort((left: any, right: any) => {
        return Number(right.code === KOUKOUTU_TEMPLATE_CODE) - Number(left.code === KOUKOUTU_TEMPLATE_CODE)
    })
    credentialSources.value = data.credential_sources || []
    configuredTemplateCodes.value = [...new Set((data.configured_template_codes || []).map((code: any) => String(code)).filter(Boolean))]
}
const handleRegionChange = async (value: string) => {
    const previous = value === 'domestic' ? 'foreign' : 'domestic'
    try {
        if (value === 'domestic') {
            await feedback.confirm('切换为国内运营后，尚未提交的国外接口任务会立即取消；已提交任务仍会继续收取结果。确定切换吗？')
        }
        savingRegion.value = true
        await aiInterfaceOperationRegionSave({ operation_region: value })
        feedback.msgSuccess('运营模式已更新')
        await loadConfig()
        getLists()
    } catch (e) {
        operationRegion.value = previous
    } finally {
        savingRegion.value = false
    }
}
const makeCode = (prefix: string, value: string) => {
    const code = (value || '').trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
    return (code ? `${prefix}_${code}` : `${prefix}_${Date.now()}`).slice(0, 64)
}
const validJson = (value: string, label: string) => {
    try {
        JSON.parse(value || '{}')
        return true
    } catch (e) {
        feedback.msgError(label + '格式错误')
        return false
    }
}
const handleSave = async () => {
    if (!editForm.template_code) return feedback.msgError('请选择接口模板')
    if (isKoukoutuTemplate.value && !editForm.id && !String(editForm.api_key || '').trim()) return feedback.msgError('请填写抠抠图 API Key')
    if (credentialMode.value === 'reuse' && !String(editForm.auth_source_code || '').trim()) return feedback.msgError('请选择要复用的已保存连接')
    if (!capabilityValues.value.length) return feedback.msgError('请至少选择一项接口能力')
    if (!validJson(editForm.extra_config || '{}', '扩展配置 JSON ')) return
    const payload: any = { ...editForm }
    payload.auth_source_code = credentialMode.value === 'reuse' ? editForm.auth_source_code : ''
    payload.code = isKoukoutuTemplate.value
        ? KOUKOUTU_INTERFACE_CODE
        : (payload.code || makeCode('ai_key', payload.name || payload.provider))
    payload.capabilities = JSON.stringify(capabilityValues.value)
    const extra = JSON.parse(payload.extra_config || '{}')
    extra.query_api_url = selectedTemplate.value.custom ? (customExtra.query_api_url || '') : (selectedTemplate.value.query_api_url || '')
    delete extra.allow_insecure_http
    payload.extra_config = JSON.stringify(extra)
    payload.timeout = payload.timeout || 60
    if (payload.max_retries === undefined || payload.max_retries === null) {
        payload.max_retries = 1
    }
    const isCredentialMask = (value: any) => /^[*•●]{3,}$/u.test(String(value || '').trim())
    if (isCredentialMask(payload.api_key)) delete payload.api_key
    if (isCredentialMask(payload.secret_key)) delete payload.secret_key
    payload.id ? await aiInterfaceEdit(payload) : await aiInterfaceAdd(payload)
    feedback.msgSuccess(isKoukoutuTemplate.value ? '抠图 API 已保存，现在可以直接使用智能抠图' : '保存成功')
    showEdit.value = false
    await loadConfig()
    getLists()
}
const saveProviderConnection = async () => {
    if (!selectedProviderGroup.value) return feedback.msgError('请选择 AI 服务商')
    if (credentialEditing.value) {
        if (!selectedCredentialSource.value?.id) return feedback.msgError('未找到可更新的服务商账号连接')
        const nextKey = String(connectionForm.api_key || '').trim()
        if (!nextKey) return feedback.msgError(`请填写新的 ${selectedProviderGroup.value.name} API Key`)
        connectionSaving.value = true
        try {
            await aiInterfaceEdit({ id: selectedCredentialSource.value.id, api_key: nextKey })
            feedback.msgSuccess(`${selectedProviderGroup.value.name} API Key 已更新并同步`)
            showConnectionWizard.value = false
            await loadConfig()
            getLists()
        } finally {
            connectionSaving.value = false
        }
        return
    }
    if (!pendingTemplateCodes.value.length) return feedback.msgError('请至少选择一项需要开通的能力')
    if (!selectedCredentialSource.value && !String(connectionForm.api_key || '').trim()) {
        return feedback.msgError(`请填写 ${selectedProviderGroup.value.name} 的 API Key`)
    }
    connectionSaving.value = true
    try {
        const payload: any = { template_codes: [...pendingTemplateCodes.value] }
        if (selectedCredentialSource.value) {
            payload.auth_source_code = selectedCredentialSource.value.code
        } else {
            payload.api_key = String(connectionForm.api_key || '').trim()
        }
        await aiInterfaceAdd(payload)
        feedback.msgSuccess('服务商连接已保存，模型与业务场景已自动配置')
        showConnectionWizard.value = false
        await loadConfig()
        getLists()
    } finally {
        connectionSaving.value = false
    }
}
const handleStatus = async (row: any) => {
    await aiInterfaceStatus({ id: [row.id], status: row.status })
    await loadConfig()
    feedback.msgSuccess('状态已更新')
}
const handleDelete = async (id: number) => {
    await feedback.confirm('确定要删除该 AI 接口吗？')
    await aiInterfaceDelete({ id: [id] })
    await loadConfig()
    feedback.msgSuccess('删除成功')
    getLists()
}
onMounted(async () => {
    await loadConfig()
    getLists()
})
</script>

<style scoped>
.capability-tags,
.capability-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.capability-grid {
    padding: 8px 0 2px;
}
.more-pill {
    display: inline-flex;
    align-items: center;
    height: 24px;
    padding: 0 8px;
    border-radius: 4px;
    color: #8a94a6;
    font-size: 12px;
    background: #f4f6f8;
}
.field-tip {
    width: 100%;
    margin-top: 6px;
    color: #8a94a6;
    font-size: 12px;
    line-height: 20px;
}
.field-tip--success { color: var(--el-color-success); }
.operation-card { margin-bottom: 16px; }
.interface-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.interface-toolbar__actions { display: flex; align-items: center; gap: 10px; }
.interface-toolbar > span { color: var(--el-text-color-secondary); font-size: 13px; }
.operation-head { display: flex; align-items: center; justify-content: space-between; gap: 24px; }
.operation-head h3 { margin: 0 0 6px; font-size: 18px; color: #1d2433; }
.operation-head p { margin: 0; color: #7d8799; line-height: 22px; }
.recommended-interface-alert { margin-top: 16px; }
.template-region { float: right; margin-left: 24px; color: #9aa3b2; font-size: 12px; }
.koukoutu-dialog-summary { display: flex; flex-direction: column; gap: 6px; margin: 0 0 20px 120px; padding: 14px 16px; border-radius: 8px; color: #475569; background: #f6f8fb; }
.koukoutu-dialog-summary strong { color: #1d2433; }
.fixed-endpoint { color: #475569; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; word-break: break-all; }
.service-name { display: grid; gap: 4px; }
.service-name strong { color: var(--el-text-color-primary); font-size: 14px; }
.service-name small { color: var(--el-text-color-secondary); font-size: 12px; }
.provider-wizard { display: grid; gap: 20px; }
.provider-wizard__intro,
.provider-setup__heading { display: flex; align-items: center; justify-content: space-between; gap: 20px; }
.provider-wizard__intro > div,
.provider-setup__heading > div { display: grid; gap: 5px; }
.provider-wizard__intro strong,
.provider-setup__heading strong { color: var(--el-text-color-primary); font-size: 15px; }
.provider-wizard__intro span,
.provider-setup__heading span { color: var(--el-text-color-secondary); font-size: 12px; }
.provider-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
.provider-card { display: grid; grid-template-columns: 42px minmax(0, 1fr); align-items: center; gap: 11px; min-height: 82px; border: 1px solid var(--el-border-color); border-radius: 10px; padding: 13px; color: inherit; background: var(--el-bg-color); cursor: pointer; text-align: left; transition: border-color .18s, box-shadow .18s, background .18s; }
.provider-card:hover { border-color: var(--el-color-primary-light-5); }
.provider-card.is-active { border-color: var(--el-color-primary); background: var(--el-color-primary-light-9); box-shadow: 0 8px 22px rgba(74, 93, 255, .10); }
.provider-card.is-complete { opacity: .72; }
.provider-card.is-pending { border-color: var(--el-color-warning-light-7); background: var(--el-color-warning-light-9); }
.provider-card__mark { display: grid; width: 42px; height: 42px; place-items: center; border-radius: 10px; color: var(--el-color-primary); background: var(--el-color-primary-light-9); font-size: 12px; font-weight: 700; }
.provider-card__body { display: grid; min-width: 0; gap: 5px; }
.provider-card__body strong,
.provider-card__body small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.provider-card__body strong { color: var(--el-text-color-primary); font-size: 14px; }
.provider-card__body small { color: var(--el-text-color-secondary); font-size: 11px; }
.provider-card > .el-tag { grid-column: 1 / -1; justify-self: start; margin-top: -2px; }
.provider-setup { display: grid; gap: 16px; border: 1px solid var(--el-border-color-lighter); border-radius: 12px; padding: 18px; background: var(--el-fill-color-lighter); }
.template-choice-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.template-choice { display: flex !important; box-sizing: border-box; width: 100%; height: auto; min-height: 76px; align-items: center !important; margin: 0 !important; padding: 14px 16px !important; background: var(--el-bg-color); }
.template-choice .el-checkbox__input { flex: 0 0 auto; align-self: center; }
.template-choice .el-checkbox__label { display: grid; min-width: 0; flex: 1; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 16px; padding-left: 12px; white-space: normal; }
.template-choice__content { display: grid; min-width: 0; gap: 4px; }
.template-choice__content strong,
.template-choice__content small { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.template-choice__content strong { color: var(--el-text-color-primary); font-size: 14px; line-height: 20px; }
.template-choice__content small { color: var(--el-text-color-secondary); font-size: 12px; line-height: 18px; }
.template-choice__status { display: inline-flex; flex: 0 0 auto; align-items: center; justify-content: center; border-radius: 4px; padding: 3px 8px; color: var(--el-color-success); background: var(--el-color-success-light-9); font-size: 12px; line-height: 18px; }
.template-choice__status--pending { color: var(--el-color-warning-dark-2); background: var(--el-color-warning-light-9); }
.template-choice.is-disabled { opacity: 1; border-color: var(--el-color-success-light-7); background: var(--el-color-success-light-9); }
.template-choice.is-disabled .el-checkbox__inner { border-color: var(--el-color-success); background: var(--el-color-success); }
.template-choice.is-disabled .el-checkbox__inner::after { border-color: #fff; }
.template-choice.is-disabled .el-checkbox__label { color: inherit; }
.template-choice.is-documentation-pending { border-color: var(--el-color-warning-light-7); background: var(--el-color-warning-light-9); }
.template-choice.is-documentation-pending .el-checkbox__inner { border-color: var(--el-border-color); background: var(--el-fill-color-light); }
.template-choice.is-documentation-pending .el-checkbox__inner::after { display: none; }
.credential-reuse-panel { display: grid; gap: 12px; }
.credential-reuse-alert { margin-top: 2px; }
.credential-reuse-actions { display: flex; align-items: center; justify-content: space-between; gap: 16px; border-top: 1px solid var(--el-border-color-lighter); padding-top: 12px; }
.credential-reuse-actions span { color: var(--el-text-color-secondary); font-size: 12px; line-height: 20px; }
.provider-key-field { display: grid; gap: 8px; border-top: 1px solid var(--el-border-color-lighter); padding-top: 16px; }
.provider-key-field--rotation { padding-top: 12px; }
.provider-key-heading { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.provider-key-field label { color: var(--el-text-color-primary); font-size: 13px; font-weight: 600; }
.provider-key-field > span { color: var(--el-text-color-secondary); font-size: 12px; }
.provider-key-input .el-input__inner { -webkit-text-security: disc; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
@media (max-width: 768px) {
    .operation-head { align-items: stretch; flex-direction: column; gap: 16px; }
    .interface-toolbar { align-items: stretch; flex-direction: column; }
    .interface-toolbar__actions { flex-wrap: wrap; }
    .credential-reuse-actions { align-items: stretch; flex-direction: column; }
    .credential-reuse-actions .el-button { align-self: flex-start; }
    .koukoutu-dialog-summary { margin-left: 0; }
    .provider-grid,
    .template-choice-grid { grid-template-columns: 1fr; }
}
</style>
