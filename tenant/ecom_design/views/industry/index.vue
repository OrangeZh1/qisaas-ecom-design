<template>
    <div class="ecom-config-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy"><span class="ecom-config-hero__eyebrow">PC CREATION CONFIG</span><h1>行业分类</h1><p>维护 PC 创作时可选的商品行业，并为详情页工作台预设常用画面模块。</p></div>
            <div class="ecom-config-hero__impact"><span>影响范围</span><strong>PC 行业选择 · 详情页默认结构</strong></div>
        </section>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.keyword" placeholder="行业名称 / 编码" clearable @keyup.enter="resetPage" /></el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="全部状态" style="width: 132px">
                        <el-option label="启用" :value="1" /><el-option label="禁用" :value="0" />
                    </el-select>
                </el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <div class="mb-4">
                <el-button type="primary" v-perms="['app.ecom_design.industry/add']" @click="openEdit()">
                    <template #icon><icon name="el-icon-Plus" /></template>新增行业
                </el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无行业配置">
                <el-table-column label="行业" min-width="210">
                    <template #default="{ row }"><div class="industry-name"><strong>{{ row.name }}</strong><small>{{ row.code }}</small></div></template>
                </el-table-column>
                <el-table-column label="上级行业" min-width="150"><template #default="{ row }">{{ parentName(row.parent_id) }}</template></el-table-column>
                <el-table-column label="详情画面" min-width="240">
                    <template #default="{ row }"><el-space wrap :size="6"><el-tag v-for="item in detailNames(row.detail_module_config)" :key="item" effect="plain">{{ item }}</el-tag><span v-if="!detailNames(row.detail_module_config).length" class="muted">使用全局默认</span></el-space></template>
                </el-table-column>
                <el-table-column label="排序" prop="sort" width="80" />
                <el-table-column label="状态" width="100"><template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.industry/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template></el-table-column>
                <el-table-column label="操作" width="150" fixed="right"><template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.industry/edit']" @click="openEdit(row)">编辑</el-button><el-button link type="danger" v-perms="['app.ecom_design.industry/delete']" @click="handleDelete(row)">删除</el-button></template></el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup ref="popupRef" :title="popupTitle" :async="true" width="640px" @confirm="handleSave" @close="handleClose">
            <el-form ref="formRef" :model="editForm" :rules="formRules" label-width="96px">
                <el-form-item label="行业名称" prop="name"><el-input v-model="editForm.name" maxlength="128" placeholder="例如：服饰鞋包" clearable /></el-form-item>
                <el-form-item label="行业编码" prop="code">
                    <div class="w-full"><el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" maxlength="64" placeholder="例如 apparel" clearable /><div class="form-tips">用于 PC 和任务数据关联，建议使用简短英文，创建后不可修改</div></div>
                </el-form-item>
                <el-form-item label="上级行业"><el-select v-model="editForm.parent_id" filterable class="w-full"><el-option label="一级行业" :value="0" /><el-option v-for="item in parentOptions" :key="item.id" :label="item.name" :value="item.id" /></el-select></el-form-item>
                <el-form-item label="显示图标"><el-select v-model="editForm.icon" filterable allow-create default-first-option class="w-full"><el-option v-for="item in iconOptions" :key="item.value" :label="item.label" :value="item.value" /></el-select></el-form-item>
                <el-form-item label="详情画面">
                    <div class="w-full"><el-select v-model="detailCodes" multiple filterable clearable placeholder="不选则使用全局默认画面模块" class="w-full"><el-option v-for="item in detailOptions" :key="item.code" :label="item.name" :value="item.code" /></el-select><div class="form-tips">仅需选择该行业详情页常用的画面模块</div></div>
                </el-form-item>
                <el-row :gutter="16"><el-col :span="12"><el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" class="w-full" /></el-form-item></el-col><el-col :span="12"><el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.industry/status']" :active-value="1" :inactive-value="0" /></el-form-item></el-col></el-row>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { industryLists, industryAdd, industryEdit, industryDelete, industryStatus, industryOptions, detailSegmentOptions } from '../../api/ecom_design'

const formData = reactive({ keyword: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: industryLists, params: formData })
const popupRef = ref<any>()
const formRef = ref<any>()
const parentOptions = ref<any[]>([])
const detailOptions = ref<any[]>([])
const detailCodes = ref<string[]>([])
const defaultForm = { id: 0, code: '', name: '', icon: 'i-lucide-tags', parent_id: 0, detail_module_config: '[]', dimension_config: '{"fields":[]}', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const popupTitle = computed(() => editForm.id ? '编辑行业' : '新增行业')
const formRules = { name: [{ required: true, message: '请输入行业名称', trigger: 'blur' }], code: [{ required: true, message: '请输入行业编码', trigger: 'blur' }] }
const iconOptions = [
    { label: '服饰', value: 'i-lucide-shirt' }, { label: '美妆', value: 'i-lucide-spray-can' }, { label: '数码', value: 'i-lucide-smartphone' },
    { label: '家居', value: 'i-lucide-sofa' }, { label: '食品', value: 'i-lucide-utensils' }, { label: '母婴', value: 'i-lucide-baby' },
    { label: '运动', value: 'i-lucide-dumbbell' }, { label: '珠宝', value: 'i-lucide-gem' }, { label: '通用标签', value: 'i-lucide-tags' }
]
const parseJson = (value: any, fallback: any) => { if (typeof value === 'object' && value !== null) return value; try { return JSON.parse(value || '') } catch (_error) { return fallback } }
const parentName = (id: number) => id ? (parentOptions.value.find((item) => Number(item.id) === Number(id))?.name || `ID ${id}`) : '一级行业'
const detailNames = (value: any) => (Array.isArray(parseJson(value, [])) ? parseJson(value, []) : []).map((code) => detailOptions.value.find((item) => item.code === code)?.name || code)
const loadOptions = async () => { const [parents, details] = await Promise.all([industryOptions({ status: 1 }), detailSegmentOptions({ status: 1 })]); parentOptions.value = parents || []; detailOptions.value = details || [] }
const openEdit = async (row?: any) => {
    Object.assign(editForm, defaultForm, row || {})
    detailCodes.value = parseJson(editForm.detail_module_config, [])
    popupRef.value?.open(); await nextTick(); formRef.value?.clearValidate()
}
const handleSave = async () => {
    try { await formRef.value?.validate() } catch (_error) { return }
    editForm.detail_module_config = JSON.stringify(detailCodes.value)
    editForm.id ? await industryEdit(editForm) : await industryAdd(editForm)
    feedback.msgSuccess(editForm.id ? '行业已更新' : '行业已创建'); popupRef.value?.close(); await loadOptions(); getLists()
}
const handleClose = () => { formRef.value?.resetFields(); Object.assign(editForm, defaultForm); detailCodes.value = [] }
const handleStatus = async (row: any) => { try { await industryStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') } catch (error) { row.status = row.status ? 0 : 1; throw error } }
const handleDelete = async (row: any) => { await feedback.confirm(`确定删除行业“${row.name}”吗？删除后 PC 将不再提供该行业。`); await industryDelete({ id: [row.id] }); feedback.msgSuccess('删除成功'); await loadOptions(); getLists() }
onMounted(async () => { await loadOptions(); getLists() })
</script>

<style scoped>
.industry-name { display: grid; gap: 3px; }
.industry-name small, .muted { color: var(--el-text-color-secondary); }
</style>
