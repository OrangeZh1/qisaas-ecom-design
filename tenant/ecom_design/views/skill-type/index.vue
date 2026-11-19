<template>
    <div class="ecom-config-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy"><span class="ecom-config-hero__eyebrow">GLOBAL GENERATION SKILLS</span><h1>Skill 类型</h1><p>把全局生图、分析、视频和文案能力分组，统一约束 Skill 可处理的任务与输入素材。</p></div>
            <div class="ecom-config-hero__impact"><span>影响范围</span><strong>能力分组 · 输入来源</strong></div>
        </section>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.keyword" placeholder="类型名称 / 编码" clearable @keyup.enter="resetPage" /></el-form-item>
                <el-form-item label="任务类型"><el-select v-model="formData.task_kind" clearable placeholder="全部类型" style="width: 150px"><el-option v-for="item in taskKindOptions" :key="item.value" :label="item.label" :value="item.value" /></el-select></el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>
        <el-card shadow="never" class="!border-none mt-4">
            <div class="skill-type-toolbar">
                <div class="skill-type-toolbar__actions"><el-button type="primary" v-perms="['app.ecom_design.skill_type/add']" @click="openEdit()">新增 Skill 类型</el-button></div>
                <span class="skill-type-toolbar__note">按任务形态统一管理能力分组和输入来源。</span>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无 Skill 类型">
                <el-table-column label="Skill 类型" min-width="220"><template #default="{ row }"><div class="type-name"><strong>{{ row.name }}</strong><small>{{ row.code }}</small></div></template></el-table-column>
                <el-table-column label="任务类型" width="110"><template #default="{ row }"><el-tag :type="taskKindTagType(row.task_kind)" effect="plain" round>{{ taskKindName(row.task_kind) }}</el-tag></template></el-table-column>
                <el-table-column label="所属业务" prop="business" min-width="130" />
                <el-table-column label="前台输入素材" min-width="250">
                    <template #default="{ row }">
                        <div v-if="sourceNames(row.source_types).length" class="source-tags" :title="sourceSummary(row.source_types)">
                            <el-tag v-for="source in sourceNames(row.source_types)" :key="source" :type="sourceTagType(source)" effect="plain" round>{{ source }}</el-tag>
                        </div>
                        <span v-else class="muted">按具体 Skill 决定</span>
                    </template>
                </el-table-column>
                <el-table-column label="风险边界" prop="risk_policy" min-width="240" show-overflow-tooltip />
                <el-table-column label="排序" prop="sort" width="80" />
                <el-table-column label="状态" width="100"><template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.skill_type/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template></el-table-column>
                <el-table-column label="操作" width="150" fixed="right"><template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.skill_type/edit']" @click="openEdit(row)">编辑</el-button><el-button link type="danger" v-perms="['app.ecom_design.skill_type/delete']" @click="handleDelete(row)">删除</el-button></template></el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup ref="popupRef" :title="popupTitle" :async="true" width="560px" @confirm="handleSave" @close="handleClose">
            <el-form ref="formRef" :model="editForm" :rules="formRules" label-width="96px">
                <el-form-item label="类型名称" prop="name"><el-input v-model="editForm.name" maxlength="128" placeholder="例如：电商生图" clearable /></el-form-item>
                <el-form-item label="类型编码" prop="code"><div class="w-full"><el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" maxlength="64" placeholder="例如 ecom" clearable /><div class="form-tips">用于 Skill 归类，建议使用简短英文，创建后不可修改</div></div></el-form-item>
                <el-form-item label="任务类型" prop="task_kind"><el-radio-group v-model="editForm.task_kind"><el-radio-button v-for="item in taskKindOptions" :key="item.value" :value="item.value">{{ item.label }}</el-radio-button></el-radio-group></el-form-item>
                <el-form-item label="所属业务"><el-select v-model="editForm.business" filterable allow-create default-first-option class="w-full"><el-option label="电商设计" value="电商设计" /><el-option label="广告营销" value="广告营销" /><el-option label="跨境电商" value="跨境电商" /><el-option label="智能工具" value="智能工具" /></el-select></el-form-item>
                <el-form-item label="支持输入"><div class="w-full"><el-select v-model="sourceValues" multiple clearable placeholder="选择允许用户提交的输入来源" class="w-full"><el-option v-for="item in sourceOptions" :key="item.value" :label="item.label" :value="item.value" /></el-select><div class="form-tips">例如参考仿制可同时允许上传图片和公开 URL</div></div></el-form-item>
                <el-form-item label="显示图标">
                    <div class="icon-picker-field">
                        <span class="icon-picker-preview" aria-hidden="true" v-html="iconPreviewSvg(editForm.icon)" />
                        <el-select v-model="editForm.icon" filterable class="w-full" placeholder="请选择图标">
                            <el-option v-for="item in availableIconOptions" :key="item.value" :label="item.label" :value="item.value">
                                <div class="icon-option"><span class="icon-option__preview" aria-hidden="true" v-html="iconPreviewSvg(item.value)" /><span>{{ item.label }}</span></div>
                            </el-option>
                        </el-select>
                    </div>
                </el-form-item>
                <el-form-item label="风险边界"><el-input v-model="editForm.risk_policy" type="textarea" :rows="3" maxlength="512" show-word-limit placeholder="说明该类能力禁止处理的内容或素材边界" /></el-form-item>
                <el-row :gutter="16"><el-col :span="12"><el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" class="w-full" /></el-form-item></el-col><el-col :span="12"><el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.skill_type/status']" :active-value="1" :inactive-value="0" /></el-form-item></el-col></el-row>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { skillTypeLists, skillTypeAdd, skillTypeEdit, skillTypeDelete, skillTypeStatus } from '../../api/ecom_design'

const taskKindOptions = [{ label: '图片', value: 'image' }, { label: '分析', value: 'analysis' }, { label: '视频', value: 'video' }, { label: '文案', value: 'copywriting' }]
const sourceOptions = [
    { label: '商品图片', value: 'product_image' },
    { label: '参考图片', value: 'reference_images' },
    { label: '上传图片', value: 'image_upload' },
    { label: '参考视频', value: 'reference_video' },
    { label: '商品信息', value: 'product_info' },
    { label: '商品名称 / 文本', value: 'product_name' },
    { label: '文本内容', value: 'text' },
    { label: '公开 URL', value: 'public_url' }
]
const iconOptions = [{ label: '通用能力', value: 'i-lucide-sparkles' }, { label: '电商设计', value: 'i-lucide-shopping-bag' }, { label: '智能工具', value: 'i-lucide-wrench' }, { label: '文案生成', value: 'i-lucide-pen-line' }, { label: '视频生成', value: 'i-lucide-clapperboard' }, { label: '广告营销', value: 'i-lucide-megaphone' }, { label: '数据分析', value: 'i-lucide-chart-no-axes-combined' }]
const iconPathMap: Record<string, string> = {
    'i-lucide-sparkles': '<path d="m12 3-1.7 4.6L6 9.3l4.3 1.7 1.7 4.6 1.7-4.6L18 9.3l-4.3-1.7Z"/><path d="M5 3v4M3 5h4M19 17v4M17 19h4"/>',
    'i-lucide-shopping-bag': '<path d="M6 7 8 3h8l2 4"/><path d="M5 7h14l-1 14H6Z"/><path d="M9 11a3 3 0 0 0 6 0"/>',
    'i-lucide-wrench': '<path d="M14.7 6.3a4 4 0 0 0-5-5L12 3.6 9.6 6 7.3 3.7a4 4 0 0 0 5 5L4 17a2.1 2.1 0 0 0 3 3l8.3-8.3a4 4 0 0 0-.6-5.4Z"/>',
    'i-lucide-pen-line': '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
    'i-lucide-clapperboard': '<path d="M4 6h16v14H4Z"/><path d="m4 10 4-4M9 10l4-4M14 10l4-4M4 6l2-3h16l-2 3"/>',
    'i-lucide-megaphone': '<path d="m3 11 18-5v12L3 14Z"/><path d="M11.6 16.4 13 21H7l-1.6-6"/>',
    'i-lucide-chart-no-axes-combined': '<path d="m3 17 5-5 4 4 8-10"/><path d="M14 6h6v6"/>'
}
const iconPreviewSvg = (value: string) => `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${iconPathMap[value] || iconPathMap['i-lucide-sparkles']}</svg>`
const formData = reactive({ keyword: '', task_kind: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: skillTypeLists, params: formData })
const popupRef = ref<any>()
const formRef = ref<any>()
const sourceValues = ref<string[]>([])
const defaultForm = { id: 0, code: '', name: '', icon: 'i-lucide-sparkles', task_kind: 'image', business: '电商设计', source_types: '', risk_policy: '', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const availableIconOptions = computed(() => iconOptions.some((item) => item.value === editForm.icon) || !editForm.icon ? iconOptions : [{ label: '当前自定义图标', value: editForm.icon }, ...iconOptions])
const popupTitle = computed(() => editForm.id ? '编辑 Skill 类型' : '新增 Skill 类型')
const formRules = { name: [{ required: true, message: '请输入类型名称', trigger: 'blur' }], code: [{ required: true, message: '请输入类型编码', trigger: 'blur' }], task_kind: [{ required: true, message: '请选择任务类型', trigger: 'change' }] }
const splitValues = (value: any) => Array.isArray(value) ? value : String(value || '').split(/[,，、]/).map((item) => item.trim()).filter(Boolean)
const taskKindName = (value: string) => taskKindOptions.find((item) => item.value === value)?.label || value || '-'
const taskKindTagType = (value: string) => ({ image: 'primary', analysis: 'success', video: 'warning', copywriting: 'info' }[value] || 'info')
const sourceNames = (value: any) => splitValues(value).map((code) => sourceOptions.find((item) => item.value === code)?.label || `其他输入（${code}）`)
const sourceSummary = (value: any) => sourceNames(value).join(' · ') || '按 Skill 决定'
const sourceTagType = (label: string) => label.includes('图片') ? 'primary' : label.includes('视频') ? 'warning' : label.includes('URL') ? 'success' : 'info'
const openEdit = async (row?: any) => { Object.assign(editForm, defaultForm, row || {}); sourceValues.value = splitValues(editForm.source_types); popupRef.value?.open(); await nextTick(); formRef.value?.clearValidate() }
const handleSave = async () => { try { await formRef.value?.validate() } catch (_error) { return }; editForm.source_types = sourceValues.value.join(','); editForm.id ? await skillTypeEdit(editForm) : await skillTypeAdd(editForm); feedback.msgSuccess(editForm.id ? 'Skill 类型已更新' : 'Skill 类型已创建'); popupRef.value?.close(); getLists() }
const handleClose = () => { formRef.value?.resetFields(); Object.assign(editForm, defaultForm); sourceValues.value = [] }
const handleStatus = async (row: any) => { try { await skillTypeStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') } catch (error) { row.status = row.status ? 0 : 1; throw error } }
const handleDelete = async (row: any) => { await feedback.confirm(`确定删除 Skill 类型“${row.name}”吗？请先确认没有 Skill 使用该类型。`); await skillTypeDelete({ id: [row.id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(getLists)
</script>

<style scoped>
.skill-type-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
.skill-type-toolbar__actions { display: flex; align-items: center; gap: 10px; }
.skill-type-toolbar__note { color: var(--el-text-color-secondary); font-size: 13px; }
.type-name { display: grid; gap: 3px; }
.type-name small, .muted { color: var(--el-text-color-secondary); }
.source-tags { display: flex; flex-wrap: wrap; gap: 6px; }
.icon-picker-field { display: grid; grid-template-columns: 38px minmax(0, 1fr); gap: 10px; width: 100%; }.icon-picker-preview { display: inline-flex; width: 38px; height: 32px; align-items: center; justify-content: center; border: 1px solid var(--el-border-color); border-radius: 6px; background: var(--el-fill-color-lighter); color: var(--el-color-primary); }.icon-picker-preview :deep(svg),.icon-option__preview :deep(svg) { display: block; width: 18px; height: 18px; }.icon-option { display: flex; align-items: center; gap: 9px; color: var(--el-text-color-primary); }.icon-option__preview { display: inline-flex; align-items: center; justify-content: center; color: var(--el-color-primary); }
@media (max-width: 700px) {
    .skill-type-toolbar { align-items: stretch; flex-direction: column; }
    .skill-type-toolbar .el-button { align-self: flex-start; }
}
</style>
