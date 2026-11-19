<template>
    <div class="ecom-config-page detail-segment-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy"><span class="ecom-config-hero__eyebrow">PC CREATION CONFIG</span><h1>画面模块</h1><p>维护详情页和营销画面可组合的内容段，行业配置可预选这些模块作为默认结构。</p></div>
            <div class="ecom-config-hero__impact"><span>影响范围</span><strong>详情页结构 · 行业模板</strong></div>
        </section>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.keyword" placeholder="名称 / 编码" clearable /></el-form-item>
                <el-form-item label="默认启用">
                    <el-select v-model="formData.enabled" clearable placeholder="请选择状态" class="w-[120px]" style="width: 132px">
                        <el-option label="是" :value="1" />
                        <el-option label="否" :value="0" />
                    </el-select>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>
        <el-card shadow="never" class="!border-none mt-4">
            <div class="mb-4"><el-button type="primary" v-perms="['app.ecom_design.detail_segment/add']" @click="openEdit()">新增画面模块</el-button></div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="编码" prop="code" min-width="150" />
                <el-table-column label="名称" prop="name" min-width="160" />
                <el-table-column label="图标" min-width="180">
                    <template #default="{ row }">{{ iconText(row.icon) }}</template>
                </el-table-column>
                <el-table-column label="默认启用" min-width="100">
                    <template #default="{ row }"><el-tag :type="row.enabled ? 'success' : 'info'">{{ row.enabled ? '是' : '否' }}</el-tag></template>
                </el-table-column>
                <el-table-column label="排序" prop="sort" min-width="80" />
                <el-table-column label="状态" width="100">
                    <template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.detail_segment/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template>
                </el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.detail_segment/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.detail_segment/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>
        <el-dialog v-model="showEdit" title="画面模块" width="680px">
            <div class="preset-grid">
                <button v-for="item in segmentPresets" :key="item.code" type="button" class="preset-btn" @click="applyPreset(item)">
                    <span>{{ item.name }}</span>
                    <small>{{ item.code }}</small>
                </button>
            </div>
            <el-form label-width="96px">
                <el-row :gutter="16">
                    <el-col :span="12"><el-form-item label="编码"><el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" /></el-form-item></el-col>
                    <el-col :span="12"><el-form-item label="名称"><el-input v-model="editForm.name" /></el-form-item></el-col>
                </el-row>
                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="图标">
                            <el-select v-model="editForm.icon" filterable allow-create default-first-option>
                                <el-option v-for="item in iconOptions" :key="item.value" :label="item.label" :value="item.value" />
                            </el-select>
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="默认启用"><el-switch v-model="editForm.enabled" :active-value="1" :inactive-value="0" /></el-form-item>
                    </el-col>
                </el-row>
                <el-row :gutter="16">
                    <el-col :span="12"><el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" /></el-form-item></el-col>
                    <el-col :span="12"><el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.detail_segment/status']" :active-value="1" :inactive-value="0" /></el-form-item></el-col>
                </el-row>
            </el-form>
            <template #footer><el-button @click="showEdit = false">取消</el-button><el-button type="primary" :loading="saving" @click="handleSave">保存</el-button></template>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup>
import { reactive, ref, onMounted } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { detailSegmentLists, detailSegmentAdd, detailSegmentEdit, detailSegmentDelete, detailSegmentStatus } from '../../api/ecom_design'

const formData = reactive({ keyword: '', enabled: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: detailSegmentLists, params: formData })
const showEdit = ref(false)
const saving = ref(false)
const defaultForm = { id: 0, code: '', name: '', icon: 'i-lucide-star', enabled: 1, sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const iconOptions = [
    { label: '星标', value: 'i-lucide-star' },
    { label: '图片', value: 'i-lucide-image' },
    { label: '文字', value: 'i-lucide-type' },
    { label: '列表', value: 'i-lucide-list' },
    { label: '盾牌', value: 'i-lucide-shield-check' },
    { label: '卡片', value: 'i-lucide-layout-template' }
]
const segmentPresets = [
    { code: 'hero', name: '首屏图', icon: 'i-lucide-star', enabled: 1, sort: 100 },
    { code: 'structure', name: '结构展示', icon: 'i-lucide-list', enabled: 1, sort: 90 },
    { code: 'details', name: '细节特写', icon: 'i-lucide-image', enabled: 1, sort: 80 },
    { code: 'usage', name: '场景展示', icon: 'i-lucide-layout-template', enabled: 1, sort: 70 },
    { code: 'info', name: '信息说明', icon: 'i-lucide-shield-check', enabled: 1, sort: 60 }
]
const iconText = (value: string) => iconOptions.find((item) => item.value === value)?.label || value || '-'
const applyPreset = (item: any) => Object.assign(editForm, { ...item, status: 1 })
const openEdit = (row?: any) => { Object.assign(editForm, defaultForm, row || {}); showEdit.value = true }
const handleSave = async () => {
    if (saving.value) return
    if (!editForm.code) return feedback.msgError('请填写编码')
    if (!editForm.name) return feedback.msgError('请填写名称')
    saving.value = true
    try {
        editForm.id ? await detailSegmentEdit(editForm) : await detailSegmentAdd(editForm)
        feedback.msgSuccess('保存成功')
        showEdit.value = false
        getLists()
    } finally {
        saving.value = false
    }
}
const handleStatus = async (row: any) => { await detailSegmentStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该画面模块吗？'); await detailSegmentDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(getLists)
</script>

<style scoped>
.preset-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 8px;
    margin-bottom: 18px;
}
.preset-btn {
    display: flex;
    min-height: 60px;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
    border: 1px solid #dcdfe6;
    border-radius: 6px;
    padding: 10px;
    background: #fff;
    cursor: pointer;
}
.preset-btn:hover {
    border-color: #3b63f6;
    background: #f5f7ff;
}
.preset-btn span {
    font-weight: 600;
}
.preset-btn small {
    margin-top: 4px;
    color: #667085;
}
</style>
