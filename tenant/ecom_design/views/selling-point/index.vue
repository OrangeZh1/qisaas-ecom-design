<template>
    <div class="ecom-config-page selling-point-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy"><span class="ecom-config-hero__eyebrow">PC CREATION CONFIG</span><h1>提示标签</h1><p>维护用户可选择的标签及其 AI 视觉指令；生成时会把指令而不是内部编码发送给模型。</p></div>
            <div class="ecom-config-hero__impact"><span>影响范围</span><strong>生成提示 · 创作风格</strong></div>
        </section>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.keyword" placeholder="名称 / 编码 / 标签" clearable /></el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>
        <el-card shadow="never" class="!border-none mt-4">
            <div class="mb-4"><el-button type="primary" v-perms="['app.ecom_design.selling_point/add']" @click="openEdit()">新增提示标签</el-button></div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="编码" prop="code" min-width="150" />
                <el-table-column label="名称" prop="name" min-width="160" />
                <el-table-column label="提示标签" min-width="180">
                    <template #default="{ row }"><el-tag effect="plain">{{ row.label || row.name }}</el-tag></template>
                </el-table-column>
                <el-table-column label="AI 视觉指令" min-width="320" show-overflow-tooltip prop="prompt_instruction" />
                <el-table-column label="排序" prop="sort" min-width="80" />
                <el-table-column label="状态" width="100">
                    <template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.selling_point/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template>
                </el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.selling_point/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.selling_point/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>
        <el-dialog v-model="showEdit" title="提示标签" width="760px">
            <div class="preset-grid">
                <button v-for="item in tagPresets" :key="item.code" type="button" class="preset-btn" @click="applyPreset(item)">
                    <span>{{ item.label }}</span>
                    <small>{{ item.name }}</small>
                </button>
            </div>
            <el-form label-width="96px">
                <el-row :gutter="16">
                    <el-col :span="12"><el-form-item label="编码"><el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" /></el-form-item></el-col>
                    <el-col :span="12"><el-form-item label="名称"><el-input v-model="editForm.name" /></el-form-item></el-col>
                </el-row>
                <el-form-item label="提示标签"><el-input v-model="editForm.label" maxlength="16" show-word-limit /></el-form-item>
                <el-form-item label="AI 视觉指令">
                    <el-input v-model="editForm.prompt_instruction" type="textarea" :rows="4" maxlength="1000" show-word-limit placeholder="说明模型应如何调整构图、光影、背景或信息层级；不要写未经证实的价格、认证或保障。留空时后端会按名称生成安全通用指令。" />
                </el-form-item>
                <el-row :gutter="16">
                    <el-col :span="12"><el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" /></el-form-item></el-col>
                    <el-col :span="12"><el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.selling_point/status']" :active-value="1" :inactive-value="0" /></el-form-item></el-col>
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
import { sellingPointLists, sellingPointAdd, sellingPointEdit, sellingPointDelete, sellingPointStatus } from '../../api/ecom_design'

const formData = reactive({ keyword: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: sellingPointLists, params: formData })
const showEdit = ref(false)
const saving = ref(false)
const defaultForm = { id: 0, code: '', name: '', label: '', prompt_instruction: '', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const tagPresets = [
    { code: 'new', name: '新品视觉', label: '新品视觉', prompt_instruction: '营造新品首发、清新前沿的视觉感受，通过留白、光影与层次突出商品首次亮相；不得虚构首发时间或新品资质。', sort: 100 },
    { code: 'hot', name: '主视觉', label: '主视觉', prompt_instruction: '将商品作为唯一视觉核心，增强主体占比、视觉层次与聚焦效果；不得添加未经提供的销量、排行、评价或热销文字。', sort: 95 },
    { code: 'discount', name: '活动氛围', label: '活动氛围', prompt_instruction: '通过醒目配色、动势构图与促销版式营造活动氛围；仅使用用户明确提供的真实活动、价格和折扣信息。', sort: 90 },
    { code: 'quality', name: '高清质感', label: '高清质感', prompt_instruction: '强化商品清晰度、材质纹理、边缘细节与商业摄影质感；不得伪造实物不存在的结构或材质。', sort: 85 },
    { code: 'free_ship', name: '干净背景', label: '干净背景', prompt_instruction: '使用简洁、低干扰背景和充足留白突出商品；干净背景只控制画面，不表达或暗示包邮、物流承诺。', sort: 80 },
    { code: 'eco', name: '材质细节', label: '材质细节', prompt_instruction: '使用近景和细节光影突出商品真实材质、纹理与表面工艺；不得虚构环保属性、材料成分或认证。', sort: 75 },
    { code: 'handmade', name: '手作工艺', label: '手作工艺', prompt_instruction: '突出可见的工艺细节、制作痕迹与手作温度；不得虚构手工制作过程、产地、证书或认证。', sort: 70 },
    { code: 'gift', name: '礼盒场景', label: '礼盒场景', prompt_instruction: '采用礼盒陈列、精致包装与送礼氛围；仅使用用户提供的真实包装、节日和赠品信息。', sort: 65 },
    { code: 'warranty', name: '信息图标', label: '信息图标', prompt_instruction: '为用户已提供且可核实的信息预留统一的图标加短文案版式区域；只规划信息层级，不虚构认证、参数、正品或保障承诺，也不依赖模型生成精确可读文字。', sort: 60 },
    { code: 'trend', name: '潮流风格', label: '潮流风格', prompt_instruction: '使用当下流行的配色、构图与视觉元素提升时尚感；不得模仿或复制受保护品牌、角色或专属设计。', sort: 55 }
]
const applyPreset = (item: any) => Object.assign(editForm, { ...item, status: 1 })
const openEdit = (row?: any) => { Object.assign(editForm, defaultForm, row || {}); showEdit.value = true }
const handleSave = async () => {
    if (saving.value) return
    if (!editForm.name && editForm.label) editForm.name = editForm.label
    if (!editForm.label && editForm.name) editForm.label = editForm.name
    if (!editForm.code) return feedback.msgError('请填写编码')
    if (!editForm.name) return feedback.msgError('请填写名称')
    saving.value = true
    try {
        editForm.id ? await sellingPointEdit(editForm) : await sellingPointAdd(editForm)
        feedback.msgSuccess('保存成功')
        showEdit.value = false
        getLists()
    } finally {
        saving.value = false
    }
}
const handleStatus = async (row: any) => { await sellingPointStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该提示标签吗？'); await sellingPointDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(getLists)
</script>

<style scoped>
.preset-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
    margin-bottom: 18px;
}
.preset-btn {
    display: flex;
    min-height: 58px;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
    border: 1px solid #dcdfe6;
    border-radius: 6px;
    padding: 10px 12px;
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
