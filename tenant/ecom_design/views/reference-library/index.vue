<template>
    <div>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.title" placeholder="标题" clearable /></el-form-item>
                <el-form-item label="来源"><el-select v-model="formData.source_type" clearable placeholder="请选择来源" class="w-[150px]" style="width: 150px"><el-option label="上传图片" value="image_upload" /><el-option label="公开 URL" value="public_url" /></el-select></el-form-item>
                <el-form-item label="状态"><el-select v-model="formData.status" clearable placeholder="请选择状态" class="w-[120px]" style="width: 132px"><el-option label="启用" :value="1" /><el-option label="禁用" :value="0" /></el-select></el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>
        <el-card shadow="never" class="!border-none mt-4">
            <div class="mb-4"><el-button type="primary" v-perms="['app.ecom_design.reference_asset/add']" @click="openEdit()">新增参考素材</el-button></div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="标题" prop="title" min-width="180" />
                <el-table-column label="来源" prop="source_type" min-width="120" />
                <el-table-column label="文件" prop="file_url" min-width="220" show-overflow-tooltip />
                <el-table-column label="URL" prop="source_url" min-width="220" show-overflow-tooltip />
                <el-table-column label="平台" prop="platform_code" min-width="110" />
                <el-table-column label="行业" prop="industry_code" min-width="110" />
                <el-table-column label="物料" prop="material_type" min-width="120" />
                <el-table-column label="风险标记" prop="risk_flags" min-width="180" show-overflow-tooltip />
                <el-table-column label="排序" prop="sort" min-width="80" />
                <el-table-column label="状态" width="100"><template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.reference_asset/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template></el-table-column>
                <el-table-column label="操作" width="190" fixed="right"><template #default="{ row }"><el-button link type="primary" @click="openDetail(row)">详情</el-button><el-button link type="primary" v-perms="['app.ecom_design.reference_asset/edit']" @click="openEdit(row)">编辑</el-button><el-button link type="danger" v-perms="['app.ecom_design.reference_asset/delete']" @click="handleDelete(row.id)">删除</el-button></template></el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>
        <el-dialog v-model="showEdit" title="参考素材" width="680px">
            <el-form label-width="110px">
                <el-form-item label="标题"><el-input v-model="editForm.title" /></el-form-item>
                <el-form-item label="来源"><el-radio-group v-model="editForm.source_type"><el-radio label="image_upload">上传图片</el-radio><el-radio label="public_url">公开 URL</el-radio></el-radio-group></el-form-item>
                <el-form-item v-if="editForm.source_type === 'image_upload'" label="上传图片"><material-picker v-model="editForm.file_url" :limit="1" /></el-form-item>
                <el-form-item v-if="editForm.source_type === 'public_url'" label="公开 URL"><el-input v-model="editForm.source_url" placeholder="http(s)://example.com/item" /></el-form-item>
                <el-form-item label="平台编码"><el-input v-model="editForm.platform_code" /></el-form-item>
                <el-form-item label="行业编码"><el-input v-model="editForm.industry_code" /></el-form-item>
                <el-form-item label="语言编码"><el-input v-model="editForm.language_code" /></el-form-item>
                <el-form-item label="物料类型"><el-input v-model="editForm.material_type" /></el-form-item>
                <el-form-item label="风险标记"><el-input v-model="editForm.risk_flags" placeholder="logo,watermark" /></el-form-item>
                <el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" /></el-form-item>
                <el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.reference_asset/status']" :active-value="1" :inactive-value="0" /></el-form-item>
            </el-form>
            <template #footer><el-button @click="showEdit = false">取消</el-button><el-button type="primary" @click="handleSave">保存</el-button></template>
        </el-dialog>
        <el-drawer v-model="showDetail" title="参考素材详情" size="520px"><pre class="whitespace-pre-wrap text-sm">{{ detailText }}</pre></el-drawer>
    </div>
</template>

<script lang="ts" setup>
import { reactive, ref, onMounted } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { referenceAssetLists, referenceAssetAdd, referenceAssetEdit, referenceAssetDelete, referenceAssetStatus } from '../../api/ecom_design'
const formData = reactive({ title: '', source_type: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: referenceAssetLists, params: formData })
const showEdit = ref(false)
const showDetail = ref(false)
const detailText = ref('')
const defaultForm = { id: 0, title: '', source_type: 'image_upload', source_url: '', file_url: '', platform_code: '', industry_code: '', language_code: '', material_type: '', risk_flags: '', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const openEdit = (row?: any) => { Object.assign(editForm, defaultForm, row || {}); showEdit.value = true }
const openDetail = (row: any) => { detailText.value = JSON.stringify(row, null, 2); showDetail.value = true }
const handleSave = async () => {
    if (editForm.source_type === 'image_upload' && !editForm.file_url) return feedback.msgError('请上传图片')
    if (editForm.source_type === 'public_url' && !editForm.source_url) return feedback.msgError('请填写公开 URL')
    editForm.id ? await referenceAssetEdit(editForm) : await referenceAssetAdd(editForm)
    feedback.msgSuccess('保存成功')
    showEdit.value = false
    getLists()
}
const handleStatus = async (row: any) => { await referenceAssetStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该参考素材吗？'); await referenceAssetDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(getLists)
</script>
