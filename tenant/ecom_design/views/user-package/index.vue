<template>
    <div>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词">
                    <el-input v-model="formData.name" placeholder="套餐名称/编码" clearable @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item label="方案类型">
                    <el-select v-model="formData.product_type" clearable placeholder="全部方案" style="width: 132px">
                        <el-option v-for="item in productTypeOptions" :key="item.value" :label="item.label" :value="item.value" />
                    </el-select>
                </el-form-item>
                <el-form-item label="周期">
                    <el-select v-model="formData.billing_cycle" clearable placeholder="请选择周期" style="width: 150px">
                        <el-option v-for="item in billingCycleOptions" :key="item.value" :label="item.label" :value="item.value" />
                    </el-select>
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="请选择状态" style="width: 132px">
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
            <div class="mb-4">
                <el-button type="primary" v-perms="['app.ecom_design.package/add']" @click="openEdit()">
                    <template #icon><icon name="el-icon-Plus" /></template>
                    新增方案
                </el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无套餐">
                <el-table-column label="套餐" min-width="210">
                    <template #default="{ row }">
                        <div class="ecom-package-summary">
                            <div class="ecom-package-cover">
                                <el-image v-if="row.icon" :src="row.icon" fit="cover" />
                                <icon v-else name="el-icon-Picture" />
                            </div>
                            <div class="ecom-package-name">
                                <div class="ecom-package-title">
                                    <strong>{{ row.name }}</strong>
                                    <el-tag
                                        v-if="row.tag"
                                        size="small"
                                        effect="dark"
                                        class="ecom-package-tag"
                                        :style="{ backgroundColor: safeTagColor(row.tag_color), borderColor: safeTagColor(row.tag_color) }"
                                    >{{ row.tag }}</el-tag>
                                </div>
                                <small>{{ row.code }}</small>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="类型" width="90">
                    <template #default="{ row }">
                        <el-tag :type="row.product_type === 'credit' ? 'warning' : 'primary'" effect="plain">
                            {{ row.product_type === 'credit' ? '积分' : '套餐' }}
                        </el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="价格 / 周期" width="150">
                    <template #default="{ row }">
                        <strong class="ecom-package-price">￥{{ Number(row.price || 0).toFixed(2) }}</strong>
                        <span class="ecom-package-period"> / {{ shortCycle(row.billing_cycle, row.price) }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="核心权益" width="170">
                    <template #default="{ row }">
                        <strong v-if="row.product_type === 'credit'">{{ Number(row.credit_amount || 0).toLocaleString() }} 积分</strong>
                        <span v-else>{{ Number(row.generation_quota || 0) }} 张 / {{ quotaCycle(row.billing_cycle) }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="套餐权益" min-width="280">
                    <template #default="{ row }">
                        <div v-if="benefitsOf(row.features).length" class="ecom-package-benefits">
                            <span v-for="item in benefitsOf(row.features).slice(0, 3)" :key="item">{{ item }}</span>
                            <small v-if="benefitsOf(row.features).length > 3">等 {{ benefitsOf(row.features).length }} 项</small>
                        </div>
                        <span v-else class="ecom-package-empty">未设置</span>
                    </template>
                </el-table-column>
                <el-table-column label="状态" width="100">
                    <template #default="{ row }">
                        <el-switch
                            v-model="row.status"
                            v-perms="['app.ecom_design.package/status']"
                            :active-value="1"
                            :inactive-value="0"
                            @change="handleStatus(row)"
                        />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.package/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.package/delete']" @click="handleDelete(row)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup
            ref="packagePopupRef"
            :title="popupTitle"
            :async="true"
            width="660px"
            @confirm="handleSave"
            @close="handleClose"
        >
            <el-form ref="packageFormRef" :model="editForm" :rules="formRules" label-width="104px">
                <el-alert
                    :title="editForm.product_type === 'credit' ? '积分方案展示设置' : '套餐卡展示设置'"
                    description="图片、角标文案和角标颜色会原样下发给 PC 与后续小程序端，请按真实客户端展示效果配置。"
                    type="info"
                    :closable="false"
                    show-icon
                    class="mb-4"
                />
                <el-form-item label="方案类型" prop="product_type">
                    <el-radio-group v-model="editForm.product_type" :disabled="Boolean(editForm.id)">
                        <el-radio-button v-for="item in productTypeOptions" :key="item.value" :value="item.value">{{ item.label }}</el-radio-button>
                    </el-radio-group>
                    <div class="form-tips">套餐提供周期额度；积分方案一次购买、积分长期累加。创建后不可修改类型。</div>
                </el-form-item>
                <el-form-item label="方案名称" prop="name"><el-input v-model="editForm.name" maxlength="128" placeholder="例如：专业版" clearable /></el-form-item>
                <el-form-item label="方案图片" prop="icon">
                    <div>
                        <material-picker v-model="editForm.icon" :limit="1" />
                        <div class="form-tips">建议上传正方形图片，用于 PC、小程序等客户端方案卡片展示。</div>
                    </div>
                </el-form-item>
                <el-form-item label="角标文案" prop="tag">
                    <el-input v-model="editForm.tag" maxlength="10" show-word-limit placeholder="例如：推荐；不需要可留空" clearable />
                </el-form-item>
                <el-form-item label="角标颜色" prop="tag_color">
                    <el-color-picker v-model="editForm.tag_color" />
                    <span class="ml-3 text-xs text-gray-500">PC 与小程序端均使用此颜色</span>
                </el-form-item>
                <div class="ecom-package-form-grid">
                    <el-form-item label="价格" prop="price"><el-input-number v-model="editForm.price" :min="0" :precision="2" class="w-full" /></el-form-item>
                    <el-form-item v-if="editForm.product_type === 'package'" label="计费周期" prop="billing_cycle">
                        <el-select v-model="editForm.billing_cycle" class="w-full">
                            <el-option v-for="item in billingCycleOptions" :key="item.value" :label="item.label" :value="item.value" />
                        </el-select>
                    </el-form-item>
                    <el-form-item v-else label="到账积分" prop="credit_amount">
                        <el-input-number v-model="editForm.credit_amount" :min="1" :max="4294967295" class="w-full" />
                    </el-form-item>
                </div>
                <el-form-item v-if="editForm.product_type === 'package'" label="图片额度" prop="generation_quota">
                    <div class="w-full">
                        <el-input-number v-model="editForm.generation_quota" :min="0" class="w-full" />
                        <div class="form-tips">前台显示为“{{ quotaPrefix(editForm.billing_cycle) }} {{ Number(editForm.generation_quota || 0) }} 张”。</div>
                    </div>
                </el-form-item>
                <template v-if="editForm.product_type === 'package'">
                    <div class="ecom-package-form-grid">
                        <el-form-item label="有效天数" prop="duration_days">
                            <el-input-number v-model="editForm.duration_days" :min="0" class="w-full" />
                            <div class="form-tips">填写 0 表示长期有效。</div>
                        </el-form-item>
                        <el-form-item label="任务并发数" prop="concurrent_limit">
                            <el-input-number v-model="editForm.concurrent_limit" :min="1" class="w-full" />
                        </el-form-item>
                    </div>
                    <div class="ecom-package-form-grid">
                        <el-form-item label="分析额度" prop="analysis_quota"><el-input-number v-model="editForm.analysis_quota" :min="0" class="w-full" /></el-form-item>
                        <el-form-item label="视频额度" prop="video_quota"><el-input-number v-model="editForm.video_quota" :min="0" class="w-full" /></el-form-item>
                    </div>
                </template>
                <el-form-item label="方案权益" prop="features">
                    <el-input
                        v-model="editForm.features"
                        type="textarea"
                        :rows="5"
                        maxlength="4000"
                        show-word-limit
                        placeholder="每行填写一项，只填写当前系统已真实接入的能力"
                    />
                    <div class="form-tips">未填写时 PC 方案卡会显示“暂无权益说明”，不会补前端默认文案。</div>
                </el-form-item>

                <el-divider content-position="left">发布设置</el-divider>
                <div class="ecom-package-form-grid">
                    <el-form-item label="排序" prop="sort"><el-input-number v-model="editForm.sort" :min="0" class="w-full" /></el-form-item>
                    <el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.package/status']" :active-value="1" :inactive-value="0" /></el-form-item>
                </div>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { packageLists, packageAdd, packageEdit, packageDelete, packageStatus } from '../../api/ecom_design'

const billingCycleOptions = [
    { label: '免费体验', value: 'trial' },
    { label: '月付', value: 'monthly' },
    { label: '季付', value: 'quarterly' },
    { label: '年付', value: 'yearly' },
    { label: '永久', value: 'lifetime' }
]
const productTypeOptions = [
    { label: '套餐', value: 'package' },
    { label: '积分', value: 'credit' }
]
const cycleLabels: Record<string, string> = { monthly: '月', quarterly: '季', yearly: '年', lifetime: '永久', trial: '体验期', one_time: '一次性' }
const quotaPrefixLabels: Record<string, string> = { monthly: '每月', quarterly: '每季', yearly: '每年', lifetime: '长期', trial: '体验期' }
const labelBy = (options, value) => options.find((item) => item.value === value)?.label || value || '-'
const shortCycle = (value, price) => {
    if (Number(price || 0) === 0) return '免费'
    return cycleLabels[value] || labelBy(billingCycleOptions, value)
}
const quotaCycle = (value) => cycleLabels[value] || '周期'
const quotaPrefix = (value) => quotaPrefixLabels[value] || '每周期'
const benefitsOf = (value) => String(value || '')
    .split(/\r?\n|[；;]/)
    .map((item) => item.trim())
    .filter(Boolean)
const formData = reactive({ name: '', product_type: '', billing_cycle: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: packageLists, params: formData })
const packagePopupRef = ref<any>()
const packageFormRef = ref<any>()
const saving = ref(false)
const defaultForm = {
    id: 0,
    code: '',
    name: '',
    product_type: 'package',
    icon: '',
    tag: '',
    tag_color: '#6654ff',
    price: 0,
    credit_amount: 0,
    billing_cycle: 'monthly',
    duration_days: 30,
    generation_quota: 0,
    analysis_quota: 0,
    video_quota: 0,
    concurrent_limit: 1,
    features: '',
    desc: '',
    sort: 0,
    status: 1
}
const editForm = reactive<any>({ ...defaultForm })
const formRules = reactive({
    name: [{ required: true, message: '请输入方案名称', trigger: ['blur', 'change'] }],
    product_type: [{ required: true, message: '请选择方案类型', trigger: 'change' }],
    code: [{ required: true, message: '请输入套餐编码', trigger: ['blur', 'change'] }],
    billing_cycle: [{ required: true, message: '请选择计费周期', trigger: 'change' }],
    concurrent_limit: [{ required: true, message: '请输入并发数', trigger: 'change' }],
    credit_amount: [{
        validator: (_rule, value, callback) => {
            if (editForm.product_type === 'credit' && Number(value || 0) < 1) return callback(new Error('到账积分至少为1'))
            callback()
        },
        trigger: ['blur', 'change']
    }],
    features: [{
        validator: (_rule, value, callback) => {
            const items = benefitsOf(value)
            if (items.length > 30) return callback(new Error('套餐权益最多填写30条'))
            if (items.some((item) => Array.from(item).length > 100)) return callback(new Error('单条套餐权益不能超过100个字符'))
            callback()
        },
        trigger: ['blur', 'change']
    }]
})
const popupTitle = computed(() => editForm.id ? '编辑方案' : '新增方案')
const makeCode = (value: string) => {
    const code = String(value || '').trim().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
    return (code ? `pkg_${code}` : `pkg_${Date.now()}`).slice(0, 64)
}
const openEdit = async (row?: any) => {
    Object.assign(editForm, defaultForm, row || {})
    packagePopupRef.value?.open()
    await nextTick()
    packageFormRef.value?.clearValidate()
}
const handleSave = async () => {
    if (saving.value) return
    editForm.name = String(editForm.name || '').trim()
    editForm.code = String(editForm.code || '').trim() || makeCode(editForm.name)
    if (editForm.product_type === 'credit') {
        editForm.billing_cycle = 'one_time'
        editForm.duration_days = 0
        editForm.generation_quota = 0
        editForm.analysis_quota = 0
        editForm.video_quota = 0
        editForm.concurrent_limit = 1
    } else {
        editForm.credit_amount = 0
    }
    editForm.features = Array.from(new Set(benefitsOf(editForm.features))).join('\n')
    try {
        await packageFormRef.value?.validate()
    } catch (_error) {
        return
    }
    saving.value = true
    try {
        editForm.id ? await packageEdit(editForm) : await packageAdd(editForm)
        feedback.msgSuccess(editForm.id ? '方案已更新' : '方案已创建')
        packagePopupRef.value?.close()
        getLists()
    } finally {
        saving.value = false
    }
}
const handleClose = () => {
    packageFormRef.value?.resetFields()
    Object.assign(editForm, defaultForm)
}
const handleStatus = async (row: any) => {
    try {
        await packageStatus({ id: [row.id], status: row.status })
        feedback.msgSuccess('状态已更新')
    } catch (error) {
        row.status = row.status === 1 ? 0 : 1
        throw error
    }
}
const handleDelete = async (row: any) => {
    await feedback.confirm(`确定删除方案“${row.name}”吗？仅未关联用户、订单和卡密的方案可以删除。`)
    await packageDelete({ id: [row.id] })
    feedback.msgSuccess('删除成功')
    getLists()
}
onMounted(getLists)

const safeTagColor = (value: string) => /^#[0-9a-f]{6}$/i.test(String(value || '')) ? String(value) : '#6654ff'
</script>

<style scoped>
.ecom-package-name {
    display: grid;
    gap: 3px;
    min-width: 0;
}

.ecom-package-summary {
    display: flex;
    align-items: center;
    gap: 10px;
}

.ecom-package-cover {
    display: grid;
    flex: none;
    width: 44px;
    height: 44px;
    place-items: center;
    overflow: hidden;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 8px;
    color: var(--el-text-color-placeholder);
    background: var(--el-fill-color-light);
}

.ecom-package-cover :deep(.el-image),
.ecom-package-cover :deep(img) {
    width: 100%;
    height: 100%;
}

.ecom-package-title {
    display: flex;
    align-items: center;
    gap: 6px;
    min-width: 0;
}

.ecom-package-tag {
    flex: none;
    border: none;
}

.ecom-package-name strong {
    color: var(--el-text-color-primary, #1f2937);
    font-weight: 600;
}

.ecom-package-name small {
    color: var(--el-text-color-secondary, #7a8499);
}

.ecom-package-price {
    color: var(--el-text-color-primary);
    font-weight: 600;
}

.ecom-package-period,
.ecom-package-empty {
    color: var(--el-text-color-secondary);
}

.ecom-package-benefits {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 8px;
    color: var(--el-text-color-regular);
    font-size: 13px;
}

.ecom-package-benefits span::before {
    content: '✓';
    margin-right: 4px;
    color: var(--el-color-success);
}

.ecom-package-benefits small {
    color: var(--el-text-color-secondary);
}

.ecom-package-form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 16px;
}

@media (max-width: 760px) {
    .ecom-package-form-grid {
        grid-template-columns: 1fr;
    }
}
</style>
