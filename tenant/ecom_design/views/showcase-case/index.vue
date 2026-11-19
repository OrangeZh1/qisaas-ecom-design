<template>
    <div>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.title" placeholder="案例标题/编码" clearable /></el-form-item>
                <el-form-item label="案例类型"><el-select v-model="formData.case_type" clearable placeholder="请选择类型" style="width: 150px"><el-option v-for="item in caseTypeOptions" :key="item.value" :label="item.label" :value="item.value" /></el-select></el-form-item>
                <el-form-item label="平台"><el-select v-model="formData.platform_code" clearable filterable placeholder="请选择平台" style="width: 150px"><el-option v-for="item in platformOptions" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item>
                <el-form-item label="状态"><el-select v-model="formData.status" clearable placeholder="请选择状态" style="width: 132px"><el-option label="启用" :value="1" /><el-option label="禁用" :value="0" /></el-select></el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <div class="mb-4 flex items-center justify-between">
                <el-button type="primary" v-perms="['app.ecom_design.showcase_case/add']" @click="openEdit()">新增案例</el-button>
                <span class="text-xs text-gray-400">启用后的案例按排序值显示在 PC 首页案例墙</span>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="预览" width="92"><template #default="{ row }"><el-image :src="row.image_url" :preview-src-list="[row.image_url]" preview-teleported fit="cover" class="rounded" style="width: 48px; height: 64px" /></template></el-table-column>
                <el-table-column label="标题" prop="title" min-width="170" />
                <el-table-column label="编码" prop="code" min-width="130" show-overflow-tooltip />
                <el-table-column label="类型" width="120"><template #default="{ row }"><el-tag :type="caseTypeMeta(row.case_type).tag">{{ caseTypeMeta(row.case_type).label }}</el-tag></template></el-table-column>
                <el-table-column label="平台" prop="platform_code" min-width="110"><template #default="{ row }">{{ platformName(row.platform_code) }}</template></el-table-column>
                <el-table-column label="关联类目" prop="category_code" min-width="120"><template #default="{ row }">{{ categoryName(row.category_code) }}</template></el-table-column>
                <el-table-column label="提示词" prop="prompt" min-width="220" show-overflow-tooltip />
                <el-table-column label="跳转路径" prop="target_path" min-width="150" show-overflow-tooltip />
                <el-table-column label="排序" prop="sort" width="80" />
                <el-table-column label="状态" width="100"><template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.showcase_case/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template></el-table-column>
                <el-table-column label="操作" width="150" fixed="right"><template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.showcase_case/edit']" @click="openEdit(row)">编辑</el-button><el-button link type="danger" v-perms="['app.ecom_design.showcase_case/delete']" @click="handleDelete(row.id)">删除</el-button></template></el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showEdit" :title="editForm.id ? '编辑精选案例' : '新增精选案例'" width="720px">
            <el-form label-width="110px">
                <el-form-item label="案例编码" required><el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" placeholder="英文编码，如 detail_taobao_01" /></el-form-item>
                <el-form-item label="案例标题" required><el-input v-model="editForm.title" placeholder="鼠标悬停时显示" /></el-form-item>
                <el-form-item label="案例类型" required><el-select v-model="editForm.case_type" class="w-full" @change="handleCaseTypeChange"><el-option v-for="item in caseTypeOptions" :key="item.value" :label="item.label" :value="item.value" /></el-select></el-form-item>
                <el-form-item label="案例图片" required><material-picker v-model="editForm.image_url" :limit="1" /><div class="mt-1 text-xs text-gray-400">{{ caseTypeMeta(editForm.case_type).hint }}</div></el-form-item>
                <el-form-item label="平台"><el-select v-model="editForm.platform_code" clearable filterable placeholder="请选择平台" class="w-full"><el-option v-for="item in platformOptions" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item>
                <el-form-item label="关联类目"><el-select v-model="editForm.category_code" clearable filterable placeholder="可选，用于后续定向展示" class="w-full"><el-option v-for="item in categoryOptionsData" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item>
                <el-form-item label="案例提示词" required><el-input v-model="editForm.prompt" type="textarea" :rows="5" maxlength="4000" show-word-limit placeholder="填写客户可复制、可带入工作台继续编辑的完整提示词" /></el-form-item>
                <el-form-item label="点击跳转" required><el-select v-model="editForm.target_path" class="w-full"><el-option v-for="item in studioTargetOptions" :key="item.value" :label="item.label" :value="item.value" /></el-select></el-form-item>
                <el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" :max="9999" /></el-form-item>
                <el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.showcase_case/status']" :active-value="1" :inactive-value="0" /></el-form-item>
            </el-form>
            <template #footer><el-button @click="showEdit = false">取消</el-button><el-button type="primary" @click="handleSave">保存</el-button></template>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup>
import { onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { showcaseCaseLists, showcaseCaseAdd, showcaseCaseEdit, showcaseCaseDelete, showcaseCaseStatus, platformOptions as loadPlatformOptionsApi, pcCategoryOptions } from '../../api/ecom_design'

const caseTypeOptions = [
    { label: '商品主图', value: 'main', tag: 'success', path: '/studio/image', hint: '建议上传 1:1 或 3:4 图片，用于展示平台商品主图效果。' },
    { label: '详情页', value: 'detail', tag: 'warning', path: '/studio/detail', hint: '可上传详情长图，PC 端悬停时会自动从顶部浏览到底部。' },
    { label: '营销海报', value: 'poster', tag: 'danger', path: '/studio/promo', hint: '建议上传 3:4 或竖版海报，突出活动主题和商品卖点。' },
    { label: '活动 Banner', value: 'banner', tag: 'primary', path: '/studio/banner', hint: '建议上传横版 Banner，展示店铺活动和大促氛围。' },
    { label: '社媒配图', value: 'social', tag: 'info', path: '/studio/promo', hint: '建议上传适合社媒信息流的方图或竖图。' },
    { label: '视频封面', value: 'video_cover', tag: '', path: '/studio/video', hint: '建议上传 9:16 或 16:9 封面，突出视频主题和主体。' }
]
const studioTargetOptions = [
    { label: '主图工作室', value: '/studio/image' },
    { label: '详情页工作室', value: '/studio/detail' },
    { label: 'SKU 套图工作室', value: '/studio/sku' },
    { label: '推广图工作室', value: '/studio/promo' },
    { label: 'Banner 工作室', value: '/studio/banner' },
    { label: '短视频工作室', value: '/studio/video' },
    { label: '竞品复刻工作室', value: '/studio/replica' }
]
const formData = reactive({ title: '', case_type: '', platform_code: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: showcaseCaseLists, params: formData })
const showEdit = ref(false)
const platformOptions = ref<any[]>([])
const categoryOptionsData = ref<any[]>([])
const defaultForm = { id: 0, code: '', title: '', case_type: 'main', image_url: '', platform_code: '', category_code: '', target_path: '/studio/image', prompt: '', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })

const rowsFrom = (res: any) => {
    const rows = res?.lists || res?.data?.lists || res?.data || res || []
    return Array.isArray(rows) ? rows : []
}
const loadOptions = async () => {
    const [platforms, categories] = await Promise.all([loadPlatformOptionsApi({ status: 1 }), pcCategoryOptions({ status: 1 })])
    platformOptions.value = rowsFrom(platforms)
    categoryOptionsData.value = (categories || []).filter((item: any) => Boolean(item.parent_code))
}
const platformName = (code: string) => platformOptions.value.find((item) => item.code === code)?.name || code || '通用'
const categoryName = (code: string) => categoryOptionsData.value.find((item) => item.code === code)?.name || code || '全部类目'
const caseTypeMeta = (value: string) => caseTypeOptions.find((item) => item.value === value) || caseTypeOptions[0]
const handleCaseTypeChange = (value: string) => { editForm.target_path = caseTypeMeta(value).path }
const openEdit = (row?: any) => { Object.assign(editForm, defaultForm, row || {}); showEdit.value = true }
const handleSave = async () => {
    if (!String(editForm.code || '').trim()) return feedback.msgError('请填写案例编码')
    if (!String(editForm.title || '').trim()) return feedback.msgError('请填写案例标题')
    if (!editForm.image_url) return feedback.msgError('请上传案例图片')
    if (!String(editForm.prompt || '').trim()) return feedback.msgError('请填写客户可复用的案例提示词')
    editForm.id ? await showcaseCaseEdit(editForm) : await showcaseCaseAdd(editForm)
    feedback.msgSuccess('保存成功')
    showEdit.value = false
    getLists()
}
const handleStatus = async (row: any) => { await showcaseCaseStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该精选案例吗？'); await showcaseCaseDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(async () => { await getLists(); await loadOptions() })
</script>
