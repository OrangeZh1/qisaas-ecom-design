<template>
    <div class="ecom-config-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy"><span class="ecom-config-hero__eyebrow">PC CHANNEL SETTINGS</span><h1>PC 类目导航</h1><p>维护 PC 首页现有的大类与子类目。子类目只负责导航，并映射到已有行业配置，不会重复创建行业。</p></div>
            <div class="ecom-config-hero__impact"><span>影响范围</span><strong>PC 首页类目 · 创作台行业</strong></div>
        </section>

        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.keyword" placeholder="类目名称 / 编码" clearable @keyup.enter="resetPage" /></el-form-item>
                <el-form-item label="上级大类"><el-select v-model="formData.parent_code" clearable placeholder="全部类目" style="width: 170px"><el-option v-for="item in groupOptions" :key="item.code" :label="`${item.name}的子类`" :value="item.code" /></el-select></el-form-item>
                <el-form-item label="状态"><el-select v-model="formData.status" clearable placeholder="全部状态" style="width: 132px"><el-option label="启用" :value="1" /><el-option label="禁用" :value="0" /></el-select></el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <div class="toolbar-row">
                <div class="toolbar-actions"><el-button type="primary" v-perms="['app.ecom_design.pc_category/add']" @click="openEdit(undefined, 'group')">新增大类</el-button><el-button v-perms="['app.ecom_design.pc_category/add']" @click="openEdit(undefined, 'child')">新增子类目</el-button></div>
                <span>先维护大类，再为子类目选择上级和映射行业；停用后 PC 不再展示。</span>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无 PC 类目">
                <el-table-column label="类目" min-width="250"><template #default="{ row }"><div class="category-name"><strong>{{ row.name }}</strong><small>{{ row.code }}</small></div></template></el-table-column>
                <el-table-column label="层级 / 上级" min-width="160"><template #default="{ row }"><el-tag :type="row.parent_code ? 'info' : 'primary'" effect="plain">{{ row.parent_code ? '子类目' : '大类' }}</el-tag><span class="parent-name">{{ row.parent_code ? groupName(row.parent_code) : 'PC 一级导航' }}</span></template></el-table-column>
                <el-table-column label="映射行业" min-width="160"><template #default="{ row }">{{ row.parent_code ? industryName(row.industry_code) : '—' }}</template></el-table-column>
                <el-table-column label="说明" prop="description" min-width="230" show-overflow-tooltip />
                <el-table-column label="排序" prop="sort" width="80" />
                <el-table-column label="状态" width="100"><template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.pc_category/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template></el-table-column>
                <el-table-column label="操作" width="150" fixed="right"><template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.pc_category/edit']" @click="openEdit(row)">编辑</el-button><el-button link type="danger" v-perms="['app.ecom_design.pc_category/delete']" @click="handleDelete(row)">删除</el-button></template></el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup ref="popupRef" :title="popupTitle" :async="true" width="680px" @confirm="handleSave" @close="handleClose">
            <el-form ref="formRef" :model="editForm" :rules="formRules" label-width="104px">
                <el-form-item label="类目层级"><el-radio-group v-model="editKind" :disabled="Boolean(editForm.id)" @change="handleKindChange"><el-radio value="group">大类</el-radio><el-radio value="child">子类目</el-radio></el-radio-group></el-form-item>
                <el-form-item v-if="editKind === 'child'" label="上级大类" prop="parent_code"><el-select v-model="editForm.parent_code" filterable placeholder="请选择 PC 大类" class="w-full"><el-option v-for="item in groupOptions" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item>
                <el-form-item label="类目名称" prop="name"><el-input v-model="editForm.name" maxlength="128" placeholder="例如：时尚穿搭 / 服饰鞋包" /></el-form-item>
                <el-form-item label="类目编码" prop="code"><div class="w-full"><el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" maxlength="64" placeholder="英文编码，如 fashion" /><div class="form-tips">用于 PC 路由和内容关联，创建后不可修改</div></div></el-form-item>
                <el-form-item v-if="editKind === 'child'" label="映射行业"><div class="w-full"><el-select v-model="editForm.industry_code" clearable filterable placeholder="留空表示使用通用创作参数" class="w-full"><el-option v-for="item in industryOptionsData" :key="item.code" :label="item.name" :value="item.code" /></el-select><div class="form-tips">这里只引用“行业分类”，不会新建另一套行业数据</div></div></el-form-item>
                <el-form-item label="显示图标"><el-input v-model="editForm.icon" maxlength="128" placeholder="例如 i-lucide-shirt" /></el-form-item>
                <el-form-item label="类目说明"><el-input v-model="editForm.description" maxlength="255" placeholder="例如 男装 / 女装 / 内衣" /></el-form-item>
                <el-form-item label="类目封面"><div class="w-full"><material-picker v-model="editForm.cover" :limit="1" /><div class="form-tips">用于 PC 类目展示，后台列表不重复显示封面缩略图</div></div></el-form-item>
                <el-row :gutter="16"><el-col :span="12"><el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" class="w-full" /></el-form-item></el-col><el-col :span="12"><el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.pc_category/status']" :active-value="1" :inactive-value="0" /></el-form-item></el-col></el-row>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { pcCategoryLists, pcCategoryAdd, pcCategoryEdit, pcCategoryDelete, pcCategoryStatus, pcCategoryOptions, industryOptions } from '../../api/ecom_design'

const formData = reactive<any>({ keyword: '', parent_code: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: pcCategoryLists, params: formData })
const popupRef = ref<any>()
const formRef = ref<any>()
const categoryOptionsData = ref<any[]>([])
const industryOptionsData = ref<any[]>([])
const editKind = ref<'group' | 'child'>('group')
const groupOptions = computed(() => categoryOptionsData.value.filter((item) => !item.parent_code))
const defaultForm = { id: 0, code: '', name: '', parent_code: '', industry_code: '', description: '', icon: 'i-lucide-layout-grid', cover: '', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const popupTitle = computed(() => editForm.id ? `编辑${editKind.value === 'group' ? '大类' : '子类目'}` : `新增${editKind.value === 'group' ? '大类' : '子类目'}`)
const formRules = { name: [{ required: true, message: '请输入类目名称', trigger: 'blur' }], code: [{ required: true, message: '请输入类目编码', trigger: 'blur' }], parent_code: [{ validator: (_rule, value, callback) => editKind.value === 'child' && !value ? callback(new Error('请选择上级大类')) : callback(), trigger: 'change' }] }
const loadOptions = async () => { const [categories, industries] = await Promise.all([pcCategoryOptions({}), industryOptions({ status: 1 })]); categoryOptionsData.value = categories || []; industryOptionsData.value = industries || [] }
const groupName = (code: string) => groupOptions.value.find((item) => item.code === code)?.name || code
const industryName = (code: string) => code ? (industryOptionsData.value.find((item) => item.code === code)?.name || code) : '通用参数'
const openEdit = async (row, kind) => { Object.assign(editForm, defaultForm, row || {}); editKind.value = kind || (editForm.parent_code ? 'child' : 'group'); popupRef.value?.open(); await nextTick(); formRef.value?.clearValidate() }
const handleKindChange = () => { if (editKind.value === 'group') { editForm.parent_code = ''; editForm.industry_code = '' } }
const handleSave = async () => { try { await formRef.value?.validate() } catch (_error) { return }; if (editKind.value === 'group') { editForm.parent_code = ''; editForm.industry_code = '' }; editForm.id ? await pcCategoryEdit(editForm) : await pcCategoryAdd(editForm); feedback.msgSuccess(editForm.id ? 'PC 类目已更新' : 'PC 类目已创建'); popupRef.value?.close(); await loadOptions(); getLists() }
const handleClose = () => { formRef.value?.resetFields(); Object.assign(editForm, defaultForm); editKind.value = 'group' }
const handleStatus = async (row: any) => { try { await pcCategoryStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新'); await loadOptions() } catch (error) { row.status = row.status ? 0 : 1; throw error } }
const handleDelete = async (row: any) => { await feedback.confirm(`确定删除${row.parent_code ? '子类目' : '大类'}“${row.name}”吗？`); await pcCategoryDelete({ id: [row.id] }); feedback.msgSuccess('删除成功'); await loadOptions(); getLists() }
onMounted(async () => { await loadOptions(); getLists() })
</script>

<style scoped>
.toolbar-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 16px; color: var(--el-text-color-secondary); font-size: 12px; }
.toolbar-actions { display: flex; gap: 8px; }
.category-name { display: grid; gap: 3px; }
.category-name small, .muted { color: var(--el-text-color-secondary); }
.parent-name { margin-left: 8px; color: var(--el-text-color-regular); }
@media (max-width: 900px) { .toolbar-row { align-items: flex-start; flex-direction: column; } }
</style>
