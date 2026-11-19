<template>
    <div class="language-page">
        <el-card shadow="never" class="!border-none">
            <el-form inline class="language-search">
                <el-form-item label="语言代码">
                    <el-input v-model="formData.code" placeholder="如 zh / en / ja" clearable class="w-[170px]" />
                </el-form-item>
                <el-form-item label="语言名称">
                    <el-input v-model="formData.name" placeholder="中文名 / 本地名 / 英文名" clearable class="w-[230px]" />
                </el-form-item>
                <el-form-item label="默认语言">
                    <el-select v-model="formData.is_default" clearable placeholder="请选择默认状态" class="w-[130px]" style="width: 150px">
                        <el-option label="默认" :value="1" />
                        <el-option label="非默认" :value="0" />
                    </el-select>
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="请选择状态" class="w-[120px]" style="width: 132px">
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
            <div class="language-toolbar">
                <el-button type="primary" v-perms="['app.ecom_design.language/add']" @click="openEdit()">新增语言</el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" class="language-table">
                <el-table-column label="语言信息" min-width="250">
                    <template #default="{ row }">
                        <div class="language-info">
                            <div class="flag-badge">{{ flagText(row) }}</div>
                            <div>
                                <div class="language-title">
                                    <span>{{ row.name || '-' }}</span>
                                    <el-tag v-if="Number(row.is_default) === 1" size="small" type="success" effect="light">默认</el-tag>
                                </div>
                                <div class="language-sub">{{ row.native_name || '-' }} · {{ row.english_name || '-' }}</div>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="语言代码" min-width="120">
                    <template #default="{ row }">
                        <span class="code-pill">{{ row.code || '-' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="区域 / 提示词" min-width="210">
                    <template #default="{ row }">
                        <div class="locale-stack">
                            <span>{{ row.locale || '-' }}</span>
                            <em>{{ row.prompt_locale || '-' }}</em>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="排序" width="80" align="center">
                    <template #default="{ row }">
                        <span class="sort-value">{{ row.sort }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="状态" width="92" align="center">
                    <template #default="{ row }">
                        <el-switch v-model="row.status" v-perms="['app.ecom_design.language/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="120" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.language/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.language/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showEdit" :title="editForm.id ? '编辑语言' : '新增语言'" width="760px" class="language-dialog">
            <el-form label-width="110px" class="language-form">
                <div class="form-section">
                    <div class="section-title">基础信息</div>
                    <el-row :gutter="16">
                        <el-col :span="12">
                            <el-form-item label="语言代码" required>
                                <el-input v-model="editForm.code" placeholder="如 zh / en / ja / ar" />
                                <div class="field-tip">用于平台、任务和提示词关联，建议使用 BCP 47 简写或项目内约定代码。</div>
                            </el-form-item>
                        </el-col>
                        <el-col :span="12">
                            <el-form-item label="中文名称" required>
                                <el-input v-model="editForm.name" placeholder="如 英语 / 日语 / 阿拉伯语" />
                            </el-form-item>
                        </el-col>
                        <el-col :span="12">
                            <el-form-item label="本地名称">
                                <el-input v-model="editForm.native_name" placeholder="如 English / 日本語 / العربية" />
                            </el-form-item>
                        </el-col>
                        <el-col :span="12">
                            <el-form-item label="英文名称">
                                <el-input v-model="editForm.english_name" placeholder="如 English / Japanese / Arabic" />
                            </el-form-item>
                        </el-col>
                    </el-row>
                </div>

                <div class="form-section">
                    <div class="section-title">区域与生成偏好</div>
                    <el-row :gutter="16">
                        <el-col :span="8">
                            <el-form-item label="旗标">
                                <el-input v-model="editForm.flag" placeholder="如 CN / US / JP 或 emoji" />
                            </el-form-item>
                        </el-col>
                        <el-col :span="8">
                            <el-form-item label="Locale">
                                <el-input v-model="editForm.locale" placeholder="如 zh-CN / en-US" />
                            </el-form-item>
                        </el-col>
                        <el-col :span="8">
                            <el-form-item label="提示词语言">
                                <el-input v-model="editForm.prompt_locale" placeholder="如 Chinese / English" />
                            </el-form-item>
                        </el-col>
                    </el-row>
                    <div class="config-hints">
                        <div class="hint-card">
                            <strong>Locale</strong>
                            <span>用于区域格式、平台默认语言和后续多语言素材匹配。</span>
                        </div>
                        <div class="hint-card">
                            <strong>提示词语言</strong>
                            <span>用于告诉大模型按哪种语言生成标题、卖点、说明文案。</span>
                        </div>
                    </div>
                </div>

                <div class="form-section compact">
                    <el-form-item label="默认语言">
                        <el-switch v-model="editForm.is_default" :active-value="1" :inactive-value="0" />
                        <span class="switch-tip">建议全局只保留一个默认语言。</span>
                    </el-form-item>
                    <el-form-item label="排序">
                        <el-input-number v-model="editForm.sort" :min="0" />
                    </el-form-item>
                    <el-form-item label="状态">
                        <el-switch v-model="editForm.status" v-perms="['app.ecom_design.language/status']" :active-value="1" :inactive-value="0" />
                    </el-form-item>
                </div>
            </el-form>
            <template #footer>
                <el-button @click="showEdit = false">取消</el-button>
                <el-button type="primary" @click="handleSave">保存</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup>
import { reactive, ref, onMounted } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { languageLists, languageAdd, languageEdit, languageDelete, languageStatus } from '../../api/ecom_design'

const formData = reactive({ code: '', name: '', is_default: null, status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: languageLists, params: formData })
const showEdit = ref(false)
const defaultForm = { id: 0, code: '', name: '', native_name: '', english_name: '', flag: '', locale: '', prompt_locale: '', rtl: 0, is_default: 0, sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })

const flagText = (row: any) => {
    const flag = String(row.flag || '').trim()
    if (flag) return flag
    return String(row.code || '?').slice(0, 2).toUpperCase()
}
const openEdit = (row?: any) => {
    Object.assign(editForm, defaultForm, row || {})
    showEdit.value = true
}
const handleSave = async () => {
    editForm.id ? await languageEdit(editForm) : await languageAdd(editForm)
    feedback.msgSuccess('保存成功')
    showEdit.value = false
    getLists()
}
const handleStatus = async (row: any) => {
    await languageStatus({ id: [row.id], status: row.status })
    feedback.msgSuccess('状态已更新')
}
const handleDelete = async (id: number) => {
    await feedback.confirm('确定要删除该语言吗？')
    await languageDelete({ id: [id] })
    feedback.msgSuccess('删除成功')
    getLists()
}
onMounted(getLists)
</script>

<style scoped>
.language-toolbar {
    margin-bottom: 16px;
}
.language-search :deep(.el-form-item) {
    margin-bottom: 0;
}
.language-table :deep(.el-table__cell) {
    padding: 11px 8px;
}
.language-info {
    display: flex;
    align-items: center;
    gap: 12px;
    min-height: 46px;
}
.flag-badge {
    flex: 0 0 42px;
    width: 42px;
    height: 42px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
    color: #1f2937;
    font-size: 18px;
    font-weight: 700;
    background: #f6f8fb;
    box-shadow: inset 0 0 0 1px #e7ecf3;
}
.language-title {
    display: flex;
    align-items: center;
    gap: 8px;
    color: #1f2937;
    font-weight: 600;
}
.language-sub,
.locale-stack em,
.field-tip,
.switch-tip {
    color: #8a94a6;
    font-size: 12px;
}
.language-sub {
    margin-top: 4px;
}
.code-pill {
    display: inline-flex;
    align-items: center;
    height: 28px;
    padding: 0 10px;
    border-radius: 4px;
    color: #2563eb;
    font-weight: 600;
    background: #eaf2ff;
}
.locale-stack {
    display: flex;
    flex-direction: column;
    gap: 3px;
}
.locale-stack span {
    color: #1f2937;
}
.locale-stack em {
    font-style: normal;
}
.sort-value {
    color: #596273;
}
.form-section {
    padding: 4px 0 18px;
}
.form-section.compact {
    padding-bottom: 0;
}
.section-title {
    margin-bottom: 12px;
    color: #1f2937;
    font-weight: 600;
}
.field-tip {
    margin-top: 4px;
    line-height: 20px;
}
.config-hints {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
    margin-left: 110px;
}
.hint-card {
    padding: 10px 12px;
    border: 1px solid #e7ecf3;
    border-radius: 6px;
    background: #fbfcfe;
}
.hint-card strong {
    display: block;
    margin-bottom: 4px;
    color: #1f2937;
}
.hint-card span {
    color: #8a94a6;
    font-size: 12px;
    line-height: 18px;
}
.switch-tip {
    margin-left: 10px;
}
@media (max-width: 960px) {
    .config-hints {
        grid-template-columns: 1fr;
        margin-left: 0;
    }
}
</style>
