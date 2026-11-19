<template>
    <div class="ecom-config-page material-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy"><span class="ecom-config-hero__eyebrow">PC TOOL VISIBILITY</span><h1>AI 工具开关</h1><p>按当前客户实际需要启用或停用工具；关闭后将从 PC 的 AI 工具页和首页快捷工具区隐藏。</p></div>
            <div class="ecom-config-hero__impact"><span>影响范围</span><strong>PC AI 工具页 · 首页快捷工具</strong></div>
        </section>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词">
                    <el-input v-model="formData.keyword" placeholder="名称 / 编码" clearable />
                </el-form-item>
                <el-form-item label="类型">
                    <el-select v-model="formData.kind" clearable placeholder="请选择类型" class="w-[130px]" style="width: 150px">
                        <el-option label="图片" value="image" />
                        <el-option label="视频" value="video" />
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
            <div class="mb-4">
                <el-button type="primary" v-perms="['app.ecom_design.material_type/add']" @click="openEdit()">新增工具配置</el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="编码" prop="code" min-width="150" />
                <el-table-column label="名称" prop="name" min-width="140" />
                <el-table-column label="说明" prop="desc" min-width="220" show-overflow-tooltip />
                <el-table-column label="类型" min-width="90">
                    <template #default="{ row }">
                        <el-tag :type="row.kind === 'video' ? 'warning' : 'success'">{{ kindText(row.kind) }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="入口" min-width="160">
                    <template #default="{ row }">{{ routeText(row.route) }}</template>
                </el-table-column>
                <el-table-column label="默认比例" min-width="100">
                    <template #default="{ row }"><span class="ratio-chip">{{ row.default_ratio || '-' }}</span></template>
                </el-table-column>
                <el-table-column label="排序" prop="sort" min-width="80" />
                <el-table-column label="状态" width="100">
                    <template #default="{ row }">
                        <el-switch
                            v-model="row.status"
                            v-perms="['app.ecom_design.material_type/status']"
                            :active-value="1"
                            :inactive-value="0"
                            :loading="Boolean(statusSaving[row.id])"
                            :disabled="Boolean(statusSaving[row.id])"
                            @change="handleStatus(row)"
                        />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.material_type/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.material_type/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showEdit" title="工具配置" width="780px">
            <div class="preset-grid">
                <button v-for="item in materialPresets" :key="item.code" type="button" class="preset-btn" @click="applyPreset(item)">
                    <span>{{ item.name }}</span>
                    <small>{{ kindText(item.kind) }} · {{ item.default_ratio }}</small>
                </button>
            </div>
            <el-form label-width="96px">
                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="类型">
                            <el-radio-group v-model="editForm.kind" @change="handleKindChange">
                                <el-radio-button label="image">图片</el-radio-button>
                                <el-radio-button label="video">视频</el-radio-button>
                            </el-radio-group>
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="默认比例">
                            <el-select v-model="editForm.default_ratio" filterable allow-create default-first-option>
                                <el-option v-for="item in currentRatioOptions" :key="item" :label="item" :value="item" />
                            </el-select>
                        </el-form-item>
                    </el-col>
                </el-row>

                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="编码">
                            <el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" placeholder="例如 main_image" />
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="名称">
                            <el-input v-model="editForm.name" placeholder="例如 主图生成" />
                        </el-form-item>
                    </el-col>
                </el-row>

                <el-form-item label="说明">
                    <el-input v-model="editForm.desc" type="textarea" :rows="2" maxlength="120" show-word-limit />
                </el-form-item>

                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="入口">
                            <el-select v-model="editForm.route" filterable>
                                <el-option v-for="item in routeOptions" :key="item.value" :label="item.label" :value="item.value" />
                            </el-select>
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="图标">
                            <el-select v-model="editForm.icon" filterable allow-create default-first-option>
                                <el-option v-for="item in iconOptions" :key="item.value" :label="item.label" :value="item.value" />
                            </el-select>
                        </el-form-item>
                    </el-col>
                </el-row>

                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="排序">
                            <el-input-number v-model="editForm.sort" :min="0" />
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="状态">
                                <el-switch v-model="editForm.status" v-perms="['app.ecom_design.material_type/status']" :active-value="1" :inactive-value="0" />
                        </el-form-item>
                    </el-col>
                </el-row>
            </el-form>
            <template #footer>
                <el-button @click="showEdit = false">取消</el-button>
                <el-button type="primary" :loading="saving" @click="handleSave">保存</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup>
import { computed, reactive, ref, onMounted } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { materialTypeLists, materialTypeAdd, materialTypeEdit, materialTypeDelete, materialTypeStatus } from '../../api/ecom_design'

const formData = reactive({ keyword: '', kind: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: materialTypeLists, params: formData })
const showEdit = ref(false)
const saving = ref(false)
const statusSaving = reactive<Record<number, boolean>>({})
const defaultForm = { id: 0, code: '', name: '', desc: '', icon: 'i-lucide-image', kind: 'image', route: '/studio/image', default_ratio: '1:1', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })

const ratioOptions = {
    image: ['1:1', '3:4', '2:3', '4:3', '4:5', '16:9', '详情切片'],
    video: ['9:16', '16:9', '1:1', '3:4']
}
const routeOptions = [
    { label: '图片生成工作台', value: '/studio/image' },
    { label: '详情页工作台', value: '/studio/detail' },
    { label: 'SKU 工作台', value: '/studio/sku' },
    { label: '推广图工作台', value: '/studio/promo' },
    { label: 'Banner 工作台', value: '/studio/banner' },
    { label: '视频生成工作台', value: '/studio/video' },
    { label: '参考仿制工作台', value: '/studio/replica' },
    { label: '页面分析', value: '/analysis' },
    { label: 'AI 智能抠图', value: '/tools/background-remove' },
    { label: 'AI 换装工作台', value: '/tools/ai-fashion' }
]
const iconOptions = [
    { label: '图片', value: 'i-lucide-image' },
    { label: '视频', value: 'i-lucide-video' },
    { label: '图层', value: 'i-lucide-layers' },
    { label: '素材盒', value: 'i-lucide-package' },
    { label: '魔法棒', value: 'i-lucide-wand' },
    { label: '星光', value: 'i-lucide-sparkles' },
    { label: '影片', value: 'i-lucide-film' },
    { label: '标签', value: 'i-lucide-tag' }
]
const materialPresets = [
    { code: 'main_image', name: '主图生成', desc: '用于生成标准方图、白底图和多角度主图', icon: 'i-lucide-image', kind: 'image', route: '/studio/image', default_ratio: '1:1', sort: 100 },
    { code: 'detail_page', name: '详情长图', desc: '用于生成详情页切片、模块图和长图', icon: 'i-lucide-layers', kind: 'image', route: '/studio/detail', default_ratio: '详情切片', sort: 90 },
    { code: 'scene_image', name: '场景图', desc: '用于生成使用场景、氛围图和横幅图', icon: 'i-lucide-sparkles', kind: 'image', route: '/studio/image', default_ratio: '4:5', sort: 80 },
    { code: 'product_video', name: '产品视频', desc: '用于生成产品展示、参考复刻和平台短视频', icon: 'i-lucide-video', kind: 'video', route: '/studio/video', default_ratio: '9:16', sort: 70 }
]

const currentRatioOptions = computed(() => ratioOptions[editForm.kind] || ratioOptions.image)
const kindText = (kind: string) => kind === 'video' ? '视频' : '图片'
const routeText = (route: string) => routeOptions.find((item) => item.value === route)?.label || route || '-'
const applyPreset = (item: any) => {
    Object.assign(editForm, {
        code: item.code,
        name: item.name,
        desc: item.desc,
        icon: item.icon,
        kind: item.kind,
        route: item.route,
        default_ratio: item.default_ratio,
        sort: item.sort,
        status: 1
    })
}
const handleKindChange = () => {
    editForm.route = editForm.kind === 'video' ? '/studio/video' : '/studio/image'
    editForm.default_ratio = editForm.kind === 'video' ? '9:16' : '1:1'
    editForm.icon = editForm.kind === 'video' ? 'i-lucide-video' : 'i-lucide-image'
}
const openEdit = (row?: any) => {
    Object.assign(editForm, defaultForm, row || {})
    showEdit.value = true
}
const handleSave = async () => {
    if (saving.value) return
    if (!editForm.code) return feedback.msgError('请填写编码')
    if (!editForm.name) return feedback.msgError('请填写名称')
    if (!editForm.default_ratio) return feedback.msgError('请选择默认比例')
    saving.value = true
    try {
        editForm.id ? await materialTypeEdit(editForm) : await materialTypeAdd(editForm)
        feedback.msgSuccess('保存成功')
        showEdit.value = false
        getLists()
    } finally {
        saving.value = false
    }
}
const handleStatus = async (row: any) => {
    const id = Number(row.id || 0)
    const targetStatus = Number(row.status) === 1 ? 1 : 0
    if (!id || statusSaving[id]) return
    statusSaving[id] = true
    try {
        await materialTypeStatus({ id: [id], status: targetStatus })
        feedback.msgSuccess(targetStatus === 1 ? '工具已启用' : '工具已关闭并从 PC 隐藏')
    } catch {
        row.status = targetStatus === 1 ? 0 : 1
        feedback.msgError('状态更新失败，已恢复原状态')
    } finally {
        delete statusSaving[id]
    }
}
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该生成类型吗？'); await materialTypeDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(getLists)
</script>

<style scoped>
.material-page :deep(.el-dialog__body) {
    padding-top: 10px;
}
.preset-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
    margin-bottom: 18px;
}
.preset-btn {
    display: flex;
    min-height: 64px;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
    border: 1px solid #dcdfe6;
    border-radius: 6px;
    padding: 10px 12px;
    background: #fff;
    color: #1f2a44;
    cursor: pointer;
    transition: border-color .16s ease, background-color .16s ease;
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
.ratio-chip {
    display: inline-flex;
    min-width: 54px;
    height: 28px;
    align-items: center;
    justify-content: center;
    border: 1px solid #dcdfe6;
    border-radius: 4px;
    color: #1f2a44;
    background: #f7f8fa;
    font-weight: 600;
}
</style>
