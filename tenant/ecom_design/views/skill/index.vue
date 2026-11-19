<template>
    <div class="ecom-config-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy">
                <span class="ecom-config-hero__eyebrow">GLOBAL GENERATION SKILL</span>
                <h1>Skill 管理</h1>
                <p>维护全局生成任务使用的提示词和业务匹配规则；模型、计费和输出参数由场景配置统一处理。</p>
            </div>
            <div class="ecom-config-hero__impact"><span>配置内容</span><strong>业务匹配 · 提示词</strong></div>
        </section>

        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词"><el-input v-model="formData.keyword" placeholder="Skill 名称 / 编码" clearable @keyup.enter="resetPage" /></el-form-item>
                <el-form-item label="Skill 类型"><el-select v-model="formData.skill_type_code" clearable filterable placeholder="全部类型" style="width: 170px"><el-option v-for="item in skillTypeOptionsData" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <div class="skill-toolbar">
                <div class="skill-toolbar__actions"><el-button type="primary" v-perms="['app.ecom_design.skill/add']" @click="openEdit()">新增 Skill</el-button></div>
                <span class="skill-toolbar__note">系统提示词提供专业规则，前台用户提示词补充本次需求。</span>
            </div>
            <div class="skill-principles">
                <span><icon name="el-icon-CollectionTag" />一个类型可包含多个 Skill</span>
                <span><icon name="el-icon-CircleCheck" />同一匹配业务仅允许 1 个启用 Skill</span>
                <span><icon name="el-icon-Connection" />系统提示词与用户提示词运行时自动合并</span>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无 Skill">
                <el-table-column label="Skill" min-width="220"><template #default="{ row }"><div class="skill-name"><strong>{{ row.name }}</strong><small>{{ row.code }}</small></div></template></el-table-column>
                <el-table-column label="能力说明" prop="desc" min-width="240" show-overflow-tooltip />
                <el-table-column label="类型" min-width="130"><template #default="{ row }">{{ optionName(skillTypeOptionsData, row.skill_type_code) }}</template></el-table-column>
                <el-table-column label="匹配业务" min-width="150"><template #default="{ row }"><el-tag effect="plain">{{ optionName(taskTypeOptions, row.task_type) }}</el-tag></template></el-table-column>
                <el-table-column label="提示词" min-width="260"><template #default="{ row }"><div class="prompt-summary"><span>{{ row.prompt_template || '尚未配置' }}</span><small v-if="row.negative_prompt">含负面提示词</small></div></template></el-table-column>
                <el-table-column label="排序" prop="sort" width="80" />
                <el-table-column label="状态" width="90"><template #default="{ row }"><el-switch v-model="row.status" v-perms="['app.ecom_design.skill/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" /></template></el-table-column>
                <el-table-column label="操作" width="150" fixed="right"><template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.skill/edit']" @click="openEdit(row)">编辑</el-button><el-button link type="danger" v-perms="['app.ecom_design.skill/delete']" @click="handleDelete(row)">删除</el-button></template></el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup ref="popupRef" :title="popupTitle" :async="true" width="720px" @confirm="handleSave" @close="handleClose">
            <el-form ref="formRef" :model="editForm" :rules="formRules" label-width="104px" class="skill-form">
                <el-row :gutter="16">
                    <el-col :span="12"><el-form-item label="Skill 名称" prop="name"><el-input v-model="editForm.name" maxlength="128" placeholder="例如：商品主图生成" /></el-form-item></el-col>
                    <el-col :span="12"><el-form-item label="Skill 类型" prop="skill_type_code"><el-select v-model="editForm.skill_type_code" filterable class="w-full"><el-option v-for="item in skillTypeOptionsData" :key="item.code" :label="item.name" :value="item.code" /></el-select></el-form-item></el-col>
                </el-row>
                <el-form-item label="Skill 编码" prop="code"><div class="w-full"><el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" maxlength="64" placeholder="例如 main_image" /><div class="form-tips">用于后台匹配业务场景，创建后不可修改。</div></div></el-form-item>
                <el-form-item label="能力说明"><el-input v-model="editForm.desc" type="textarea" :rows="2" maxlength="512" show-word-limit placeholder="说明该 Skill 能处理什么任务" /></el-form-item>
                <el-row :gutter="16">
                    <el-col :span="24"><el-form-item label="匹配业务" prop="task_type"><div class="w-full"><el-select v-model="editForm.task_type" filterable allow-create default-first-option class="w-full"><el-option v-for="item in taskTypeOptions" :key="item.code" :label="item.name" :value="item.code" /></el-select><div class="form-tips">一个 Skill 类型可以包含多个 Skill，但同一匹配业务只能启用一个 Skill，避免运行时冲突。</div></div></el-form-item></el-col>
                </el-row>
                <el-form-item label="系统提示词" prop="prompt_template">
                    <div class="w-full">
                        <el-input v-model="editForm.prompt_template" type="textarea" :rows="7" maxlength="2000" show-word-limit placeholder="配置长期稳定的专业角色、任务目标、约束和输出要求" />
                        <div class="form-tips">后台系统提示词会先替换变量，再追加前台用户填写的本次需求；两者不会互相覆盖。可用变量：{product_name}、{product_desc}、{platform_code}、{industry_code}、{ratio}、{size}</div>
                    </div>
                </el-form-item>
                <el-form-item label="负面提示词"><el-input v-model="editForm.negative_prompt" type="textarea" :rows="2" maxlength="1000" show-word-limit placeholder="例如：错误 Logo、水印、低清晰度、变形、文字乱码" /></el-form-item>
                <el-row :gutter="16">
                    <el-col :span="12"><el-form-item label="排序"><el-input-number v-model="editForm.sort" :min="0" class="w-full" /></el-form-item></el-col>
                    <el-col :span="12"><el-form-item label="状态"><el-switch v-model="editForm.status" v-perms="['app.ecom_design.skill/status']" :active-value="1" :inactive-value="0" inline-prompt active-text="启用" inactive-text="停用" /></el-form-item></el-col>
                </el-row>
            </el-form>
        </popup>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { skillLists, skillAdd, skillEdit, skillDelete, skillStatus, skillTypeOptions, materialTypeOptions } from '../../api/ecom_design'

const formData = reactive({ keyword: '', skill_type_code: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: skillLists, params: formData })
const popupRef = ref<any>()
const formRef = ref<any>()
const skillTypeOptionsData = ref<any[]>([])
const materialOptionsData = ref<any[]>([])
const analysisTaskOptions = [
    { code: 'reference_clone', name: '参考仿制' }, { code: 'main_image_predict', name: '主图预测' },
    { code: 'detail_page_analyze', name: '详情页分析' }, { code: 'store_image_analyze', name: '店铺图片分析' }
]
const utilityTaskOptions = [
    { code: 'bg_replace', name: '背景替换' }, { code: 'inpaint', name: '局部重绘' },
    { code: 'sellpoint_copy', name: '卖点文案' }, { code: 'translate', name: '多语言翻译' }
]
const taskTypeOptions = computed(() => [...materialOptionsData.value, ...[...utilityTaskOptions, ...analysisTaskOptions].filter((item) => !materialOptionsData.value.some((row) => row.code === item.code))])
const defaultForm = { id: 0, skill_type_code: '', code: '', name: '', desc: '', icon: 'i-lucide-wand', task_type: '', default_platform: '', default_language: '', context_menu: '', prompt_template: '', negative_prompt: '', default_ratio: '', default_size: '', generate_count: 1, sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const popupTitle = computed(() => editForm.id ? '编辑 Skill' : '新增 Skill')
const formRules = {
    name: [{ required: true, message: '请输入 Skill 名称', trigger: 'blur' }], code: [{ required: true, message: '请输入 Skill 编码', trigger: 'blur' }],
    skill_type_code: [{ required: true, message: '请选择 Skill 类型', trigger: 'change' }], task_type: [{ required: true, message: '请选择匹配业务', trigger: 'change' }],
    prompt_template: [{ required: true, message: '请输入系统提示词', trigger: 'blur' }]
}
const optionName = (options: any[], code: string) => options.find((item) => item.code === code)?.name || code || '-'
const loadOptions = async () => {
    const [types, materials] = await Promise.all([skillTypeOptions({ status: 1 }), materialTypeOptions({ status: 1 })])
    skillTypeOptionsData.value = types || []
    materialOptionsData.value = materials || []
}
const openEdit = async (row?: any) => { Object.assign(editForm, defaultForm, row || {}); popupRef.value?.open(); await nextTick(); formRef.value?.clearValidate() }
const handleSave = async () => { try { await formRef.value?.validate() } catch (_error) { return }; editForm.id ? await skillEdit(editForm) : await skillAdd(editForm); feedback.msgSuccess(editForm.id ? 'Skill 已更新' : 'Skill 已创建'); popupRef.value?.close(); getLists() }
const handleClose = () => { formRef.value?.resetFields(); Object.assign(editForm, defaultForm) }
const handleStatus = async (row: any) => { try { await skillStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') } catch (error) { row.status = row.status ? 0 : 1; throw error } }
const handleDelete = async (row: any) => { await feedback.confirm(`确定删除 Skill“${row.name}”吗？已绑定场景的 Skill 应先调整场景分配。`); await skillDelete({ id: [row.id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(async () => { await loadOptions(); getLists() })
</script>

<style scoped>
.skill-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 16px; }
.skill-toolbar__actions { display: flex; align-items: center; gap: 10px; }
.skill-toolbar__note { color: var(--el-text-color-secondary); font-size: 13px; }
.skill-toolbar .el-button { flex: 0 0 auto; }
.skill-principles { display: flex; flex-wrap: wrap; gap: 8px 18px; padding: 10px 12px; margin-bottom: 14px; border: 1px solid var(--el-border-color-lighter); border-radius: 7px; color: var(--el-text-color-regular); background: var(--el-fill-color-lighter); font-size: 12px; }
.skill-principles span { display: inline-flex; align-items: center; gap: 6px; }
.skill-principles svg { color: var(--el-color-primary); }
.skill-name, .prompt-summary { display: grid; gap: 3px; }
.skill-name small { color: var(--el-text-color-secondary); }
.prompt-summary span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.prompt-summary small { color: var(--el-color-success); }
.skill-form { padding-right: 4px; }
@media (max-width: 900px) {
    .skill-toolbar { align-items: flex-start; flex-direction: column; }
    .skill-toolbar .el-button { margin-left: 0; }
}
</style>
