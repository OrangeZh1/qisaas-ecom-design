<template>
    <div>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="卡密"><el-input v-model="formData.code" placeholder="卡密编号" clearable @keyup.enter="resetPage" /></el-form-item>
                <el-form-item label="方案">
                    <el-select v-model="formData.package_code" clearable placeholder="请选择方案" style="width: 160px">
                        <el-option v-for="item in packageOptionsList" :key="item.code" :label="item.name" :value="item.code" />
                    </el-select>
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="请选择状态" style="width: 132px">
                        <el-option label="未使用" :value="0" />
                        <el-option label="已使用" :value="1" />
                        <el-option label="已作废" :value="2" />
                    </el-select>
                </el-form-item>
                <el-form-item label="批次号"><el-input v-model="formData.batch_no" placeholder="请输入批次号" clearable @keyup.enter="resetPage" /></el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <div class="mb-4 flex flex-wrap gap-2">
                <el-button type="primary" v-perms="['app.ecom_design.card_code/generate']" @click="openGenerate">
                    <template #icon><icon name="el-icon-Plus" /></template>
                    批量生成
                </el-button>
                <el-button v-perms="['app.ecom_design.card_code/export']" :loading="exporting" @click="handleExport">导出卡密</el-button>
                <el-button v-perms="['app.ecom_design.card_code/export']" :loading="copying" @click="handleCopyAll">复制卡密</el-button>
                <el-button type="warning" v-perms="['app.ecom_design.card_code/disable']" :disabled="!selectedIds.length" @click="handleDisable">作废</el-button>
                <el-button type="danger" v-perms="['app.ecom_design.card_code/delete']" :disabled="!selectedIds.length" @click="handleDelete">删除</el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无卡密" @selection-change="handleSelectionChange">
                <el-table-column type="selection" width="50" />
                <el-table-column label="卡密编号" min-width="220">
                    <template #default="{ row }">
                        <span class="ecom-card-code">{{ row.code }}</span>
                        <el-button link type="primary" size="small" v-copy="row.code">复制</el-button>
                    </template>
                </el-table-column>
                <el-table-column label="方案" min-width="160">
                    <template #default="{ row }"><div class="ecom-card-package"><strong>{{ row.package_name || '-' }}</strong><small>{{ row.package_code || '-' }}</small></div></template>
                </el-table-column>
                <el-table-column label="批次号" prop="batch_no" min-width="190" />
                <el-table-column label="状态" width="100">
                    <template #default="{ row }"><el-tag :type="statusTag(row.status)" effect="plain">{{ row.status_text }}</el-tag></template>
                </el-table-column>
                <el-table-column label="使用次数" width="100">
                    <template #default="{ row }">{{ Number(row.use_count || 0) }} / {{ Number(row.max_use_count || 1) }}</template>
                </el-table-column>
                <el-table-column label="有效期" min-width="170"><template #default="{ row }">{{ row.expire_time || '永不过期' }}</template></el-table-column>
                <el-table-column label="使用用户" min-width="150"><template #default="{ row }">{{ row.nickname || row.account || (row.use_user_id ? `用户 ${row.use_user_id}` : '-') }}</template></el-table-column>
                <el-table-column label="使用时间" min-width="170"><template #default="{ row }">{{ row.use_time || '-' }}</template></el-table-column>
                <el-table-column label="备注" prop="remark" min-width="160" show-overflow-tooltip />
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button v-if="row.status === 0" link type="warning" v-perms="['app.ecom_design.card_code/disable']" @click="handleDisableSingle(row)">作废</el-button>
                        <el-button v-if="row.status !== 1" link type="danger" v-perms="['app.ecom_design.card_code/delete']" @click="handleDeleteSingle(row)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup ref="cardPopupRef" title="批量生成卡密" :async="true" width="550px" @confirm="handleGenerate" @close="handleGenerateClose">
            <el-form ref="cardFormRef" :model="generateForm" :rules="generateRules" label-width="90px">
                <el-form-item label="绑定方案" prop="package_code">
                    <el-select v-model="generateForm.package_code" class="w-full" placeholder="请选择方案">
                        <el-option v-for="item in packageOptionsList" :key="item.code" :label="`${item.name}（${item.code}）`" :value="item.code" />
                    </el-select>
                </el-form-item>
                <el-form-item label="生成数量" prop="quantity"><el-input-number v-model="generateForm.quantity" :min="1" :max="1000" class="w-full" /></el-form-item>
                <el-form-item label="卡密前缀" prop="prefix">
                    <div class="w-full"><el-input v-model="generateForm.prefix" maxlength="8" placeholder="默认 ED" /><div class="form-tips">仅支持字母和数字，最长 8 位</div></div>
                </el-form-item>
                <el-form-item label="有效期"><el-date-picker v-model="generateForm.expire_time" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="留空表示永不过期" class="w-full" /></el-form-item>
                <el-form-item label="备注"><el-input v-model="generateForm.remark" type="textarea" :rows="3" maxlength="200" show-word-limit /></el-form-item>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { packageOptions, cardCodeLists, cardCodeGenerate, cardCodeExport, cardCodeDisable, cardCodeDelete } from '../../api/ecom_design'

const formData = reactive({ code: '', package_code: '', status: null, batch_no: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: cardCodeLists, params: formData })
const packageOptionsList = ref<any[]>([])
const selectedIds = ref<number[]>([])
const cardPopupRef = ref<any>()
const cardFormRef = ref<any>()
const generating = ref(false)
const exporting = ref(false)
const copying = ref(false)
const defaultGenerateForm = { package_code: '', quantity: 10, prefix: 'ED', expire_time: '', remark: '' }
const generateForm = reactive<any>({ ...defaultGenerateForm })
const generateRules = reactive({
    package_code: [{ required: true, message: '请选择绑定方案', trigger: 'change' }],
    quantity: [{ required: true, message: '请输入生成数量', trigger: 'change' }],
    prefix: [{ pattern: /^[A-Za-z0-9]{1,8}$/, message: '前缀仅支持1-8位字母或数字', trigger: ['blur', 'change'] }]
})
const normalizeOptions = (result: any) => Array.isArray(result) ? result : (Array.isArray(result?.data) ? result.data : [])
const loadPackageOptions = async () => {
    packageOptionsList.value = normalizeOptions(await packageOptions({ status: 1 }))
}
const statusTag = (status: number) => status === 1 ? 'success' : status === 2 ? 'danger' : 'info'
const handleSelectionChange = (rows: any[]) => { selectedIds.value = rows.map((row) => Number(row.id)) }
const openGenerate = async () => {
    Object.assign(generateForm, defaultGenerateForm)
    cardPopupRef.value?.open()
    await nextTick()
    cardFormRef.value?.clearValidate()
}
const handleGenerate = async () => {
    if (generating.value) return
    try {
        await cardFormRef.value?.validate()
    } catch (_error) {
        return
    }
    generating.value = true
    try {
        const result = await cardCodeGenerate(generateForm)
        feedback.msgSuccess(`成功生成 ${result?.count || generateForm.quantity} 张卡密，批次号：${result?.batch_no || '-'}`)
        cardPopupRef.value?.close()
        getLists()
    } finally {
        generating.value = false
    }
}
const handleGenerateClose = () => {
    cardFormRef.value?.resetFields()
    Object.assign(generateForm, defaultGenerateForm)
}
const getExportRows = async () => {
    const result = await cardCodeExport({ ...formData })
    const rows = Array.isArray(result?.lists) ? result.lists : []
    if (!rows.length) {
        feedback.msgWarning('暂无可导出的卡密')
        return []
    }
    if (result?.truncated) feedback.msgWarning(`当前结果共 ${result.count} 条，本次最多处理 ${result.limit} 条，请缩小筛选条件`)
    return rows
}
const csvCell = (value: any) => {
    let text = String(value ?? '')
    // Excel/表格软件会把 =、+、-、@（含前导空白/制表符）解析为公式。
    // 在 CSV 单元格前加文本标记，避免运营可编辑字段触发公式执行。
    if (/^[\t\r\n ]*[=+\-@]/.test(text)) text = `'${text}`
    return `"${text.replace(/"/g, '""')}"`
}
const buildCsv = (rows: any[]) => {
    const header = ['卡密编号', '方案名称', '方案编码', '状态', '使用次数', '批次号', '有效期', '使用用户ID', '使用时间', '备注']
    const body = rows.map((row) => [row.code, row.package_name, row.package_code, row.status_text, `${Number(row.use_count || 0)}/${Number(row.max_use_count || 1)}`, row.batch_no, row.expire_time || '永不过期', row.use_user_id || '', row.use_time || '', row.remark || ''])
    return [header, ...body].map((row) => row.map(csvCell).join(',')).join('\r\n')
}
const downloadCsv = (content: string, filename: string) => {
    const blob = new Blob(['\ufeff' + content], { type: 'text/csv;charset=utf-8;' })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = filename
    document.body.appendChild(link)
    link.click()
    document.body.removeChild(link)
    URL.revokeObjectURL(url)
}
const copyText = async (text: string) => {
    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text)
            return
        } catch (_error) {}
    }
    const textarea = document.createElement('textarea')
    textarea.value = text
    textarea.style.position = 'fixed'
    textarea.style.left = '-9999px'
    document.body.appendChild(textarea)
    textarea.select()
    document.execCommand('copy')
    document.body.removeChild(textarea)
}
const handleExport = async () => {
    exporting.value = true
    try {
        const rows = await getExportRows()
        if (!rows.length) return
        const suffix = new Date().toISOString().slice(0, 19).replace(/[-:T]/g, '')
        downloadCsv(buildCsv(rows), `ecom-card-codes-${suffix}.csv`)
        feedback.msgSuccess(`已导出 ${rows.length} 条卡密`)
    } finally {
        exporting.value = false
    }
}
const handleCopyAll = async () => {
    copying.value = true
    try {
        const rows = await getExportRows()
        if (!rows.length) return
        await copyText(rows.map((row) => String(row.code || '')).filter(Boolean).join('\n'))
        feedback.msgSuccess(`已复制 ${rows.length} 条卡密`)
    } finally {
        copying.value = false
    }
}
const handleDisable = async () => {
    await feedback.confirm(`确定作废选中的 ${selectedIds.value.length} 张卡密吗？`)
    await cardCodeDisable({ ids: selectedIds.value })
    feedback.msgSuccess('作废成功')
    selectedIds.value = []
    getLists()
}
const handleDelete = async () => {
    await feedback.confirm(`确定删除选中的 ${selectedIds.value.length} 张未使用或已作废卡密吗？`)
    await cardCodeDelete({ ids: selectedIds.value })
    feedback.msgSuccess('删除成功')
    selectedIds.value = []
    getLists()
}
const handleDisableSingle = async (row: any) => {
    await feedback.confirm(`确定作废卡密“${row.code}”吗？`)
    await cardCodeDisable({ ids: [row.id] })
    feedback.msgSuccess('作废成功')
    getLists()
}
const handleDeleteSingle = async (row: any) => {
    await feedback.confirm(`确定删除卡密“${row.code}”吗？`)
    await cardCodeDelete({ ids: [row.id] })
    feedback.msgSuccess('删除成功')
    getLists()
}
onMounted(async () => {
    await loadPackageOptions()
    getLists()
})
</script>

<style scoped>
.ecom-card-code {
    margin-right: 8px;
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 13px;
}

.ecom-card-package {
    display: grid;
    gap: 3px;
}

.ecom-card-package strong {
    color: var(--el-text-color-primary, #1f2937);
    font-weight: 600;
}

.ecom-card-package small {
    color: var(--el-text-color-secondary, #7a8499);
}
</style>
