<template>
    <div class="ecom-config-page spec-page">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy"><span class="ecom-config-hero__eyebrow">PC CREATION CONFIG</span><h1>通用规格库</h1><p>统一维护可复用的图片与视频比例、尺寸和使用场景；平台规范只做推荐，场景配置只选择这里已有的规格。</p></div>
            <div class="ecom-config-hero__impact"><span>影响范围</span><strong>图片生成 · 视频生成</strong></div>
        </section>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词">
                    <el-input v-model="formData.keyword" placeholder="规格名称 / 编码" clearable />
                </el-form-item>
                <el-form-item label="类型">
                    <el-select v-model="formData.kind" clearable placeholder="请选择类型" class="w-[130px]" style="width: 150px">
                        <el-option label="图片" value="image" />
                        <el-option label="视频" value="video" />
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
                <el-button type="primary" v-perms="['app.ecom_design.spec/add']" @click="openEdit()">新增规格</el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists">
                <el-table-column label="编码" prop="code" min-width="140" />
                <el-table-column label="名称" prop="name" min-width="150" />
                <el-table-column label="类型" min-width="90">
                    <template #default="{ row }">
                        <el-tag :type="row.kind === 'video' ? 'warning' : 'success'">{{ kindText(row.kind) }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="比例" min-width="100">
                    <template #default="{ row }">
                        <span class="ratio-chip">{{ row.ratio || '-' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="场景" min-width="220">
                    <template #default="{ row }">
                        <el-space wrap :size="6">
                            <el-tag v-for="item in splitScene(row.scene)" :key="item" effect="plain">{{ item }}</el-tag>
                            <span v-if="!splitScene(row.scene).length" class="muted">-</span>
                        </el-space>
                    </template>
                </el-table-column>
                <el-table-column label="尺寸" min-width="260">
                    <template #default="{ row }">
                        <el-space wrap :size="6">
                            <el-tag v-for="item in parseSizes(row.sizes)" :key="item" type="info">{{ item }}</el-tag>
                            <span v-if="!parseSizes(row.sizes).length" class="muted">未配置</span>
                        </el-space>
                    </template>
                </el-table-column>
                <el-table-column label="排序" prop="sort" min-width="80" />
                <el-table-column label="状态" width="100">
                    <template #default="{ row }">
                        <el-switch v-model="row.status" v-perms="['app.ecom_design.spec/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="150" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.spec/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.spec/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showEdit" title="图片/视频规格" width="860px">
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
                        <el-form-item label="比例">
                            <el-select v-model="editForm.ratio" filterable allow-create default-first-option @change="handleRatioChange">
                                <el-option v-for="item in currentRatioOptions" :key="item.value" :label="item.label" :value="item.value" />
                            </el-select>
                        </el-form-item>
                    </el-col>
                </el-row>

                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="编码">
                            <el-input v-model="editForm.code" :disabled="Boolean(editForm.id)" placeholder="例如 image_1_1" />
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="名称">
                            <el-input v-model="editForm.name" placeholder="例如 1:1 方图" />
                        </el-form-item>
                    </el-col>
                </el-row>

                <el-form-item label="使用场景">
                    <div class="scene-selector">
                        <button
                            v-for="item in currentSceneOptions"
                            :key="item"
                            type="button"
                            class="scene-option"
                            :class="{ active: isSceneSelected(item) }"
                            @click="toggleScene(item)"
                        >
                            {{ item }}
                        </button>
                    </div>
                </el-form-item>

                <el-form-item label="尺寸">
                    <div class="size-editor">
                        <div class="size-toolbar">
                            <el-button size="small" @click="applySizePreset">按比例补全</el-button>
                            <el-button size="small" @click="addSizeRow()">添加尺寸</el-button>
                            <el-button size="small" @click="clearSizeRows">清空</el-button>
                        </div>
                        <div v-for="(item, index) in sizeRows" :key="index" class="size-row">
                            <span class="size-label">宽</span>
                            <el-input v-model="item.width" inputmode="numeric" />
                            <span class="size-x">x</span>
                            <span class="size-label">高</span>
                            <el-input v-model="item.height" inputmode="numeric" />
                            <el-button link type="danger" @click="removeSizeRow(index)">删除</el-button>
                        </div>
                    </div>
                </el-form-item>

                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="排序">
                            <el-input-number v-model="editForm.sort" :min="0" />
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="状态">
                                <el-switch v-model="editForm.status" v-perms="['app.ecom_design.spec/status']" :active-value="1" :inactive-value="0" />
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
import { specLists, specAdd, specEdit, specDelete, specStatus } from '../../api/ecom_design'

const formData = reactive({ keyword: '', kind: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: specLists, params: formData })
const showEdit = ref(false)
const saving = ref(false)
const defaultForm = { id: 0, code: '', name: '', kind: 'image', ratio: '1:1', scene: '', sizes: '[]', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const sceneValues = ref([])
const sizeRows = ref<any[]>([])

const ratioOptions = {
    image: [
        { label: '1:1 方图', value: '1:1', code: 'image_1_1', name: '1:1 方图' },
        { label: '3:4 长主图', value: '3:4', code: 'image_3_4', name: '3:4 长主图' },
        { label: '2:3 商品长图', value: '2:3', code: 'image_2_3', name: '2:3 商品长图' },
        { label: '4:3 横图', value: '4:3', code: 'image_4_3', name: '4:3 横图' },
        { label: '4:5 社媒竖图', value: '4:5', code: 'image_4_5', name: '4:5 社媒竖图' },
        { label: '16:9 横幅', value: '16:9', code: 'image_16_9', name: '16:9 横幅' },
        { label: '详情页切片', value: 'slice', code: 'image_slice', name: '详情页切片' }
    ],
    video: [
        { label: '9:16 短视频', value: '9:16', code: 'video_9_16', name: '9:16 短视频' },
        { label: '16:9 横版视频', value: '16:9', code: 'video_16_9', name: '16:9 横版视频' },
        { label: '1:1 方形视频', value: '1:1', code: 'video_1_1', name: '1:1 方形视频' },
        { label: '3:4 竖版视频', value: '3:4', code: 'video_3_4', name: '3:4 竖版视频' }
    ]
}

const sceneOptions = {
    image: ['主图', '商品长图', '详情页', '社媒图', '广告图', '店铺图'],
    video: ['商品展示竖版', '商品展示横版', '口播视频', '爆款复刻', '广告视频']
}

const sizePresets = {
    'image:1:1': ['800x800', '1000x1000', '1600x1600', '2000x2000'],
    'image:3:4': ['750x1000', '900x1200', '1080x1440'],
    'image:2:3': ['850x1275', '1200x1800', '1700x2550'],
    'image:4:3': ['1200x900', '1600x1200', '3000x2250'],
    'image:4:5': ['1080x1350'],
    'image:16:9': ['1280x720', '1920x1080', '1920x650'],
    'image:slice': ['750x790'],
    'video:9:16': ['720x1280', '1080x1920'],
    'video:16:9': ['1280x720', '1920x1080'],
    'video:1:1': ['720x720', '1080x1080'],
    'video:3:4': ['900x1200', '1080x1440']
}

const currentRatioOptions = computed(() => ratioOptions[editForm.kind] || ratioOptions.image)
const currentSceneOptions = computed(() => sceneOptions[editForm.kind] || sceneOptions.image)

const kindText = (kind: string) => kind === 'video' ? '视频' : '图片'
const splitScene = (value: string) => String(value || '').split(/[,，、/]/).map((item) => item.trim()).filter(Boolean)
const parseSizes = (value: any) => {
    if (Array.isArray(value)) return value.map((item) => String(item)).filter(Boolean)
    try {
        var parsed = JSON.parse(value || '[]')
        return Array.isArray(parsed) ? parsed.map((item) => String(item)).filter(Boolean) : []
    } catch (e) {
        return String(value || '').split(/[,，\n]/).map((item) => item.trim()).filter(Boolean)
    }
}
const parseSizeRows = (value: any) => parseSizes(value).map((item: string) => {
    var match = item.match(/(\d+)\s*[xX*]\s*(\d+)/)
    return { width: match ? String(match[1]) : '', height: match ? String(match[2]) : '' }
}).filter((item) => item.width && item.height)
const addSizeRow = (value?: string) => {
    var match = String(value || '').match(/(\d+)\s*[xX*]\s*(\d+)/)
    sizeRows.value.push({ width: match ? String(match[1]) : '800', height: match ? String(match[2]) : '800' })
}
const removeSizeRow = (index: number) => sizeRows.value.splice(index, 1)
const clearSizeRows = () => { sizeRows.value = [] }
const applySizePreset = () => {
    var key = `${editForm.kind}:${editForm.ratio}`
    var preset = sizePresets[key] || []
    sizeRows.value = preset.map((item) => {
        var match = item.match(/(\d+)x(\d+)/)
        return { width: String(match?.[1] || 800), height: String(match?.[2] || 800) }
    })
}
const isSceneSelected = (item: string) => sceneValues.value.includes(item)
const toggleScene = (item: string) => {
    if (isSceneSelected(item)) {
        sceneValues.value = sceneValues.value.filter((value) => value !== item)
        return
    }
    sceneValues.value = [...sceneValues.value, item]
}
const fillByRatio = () => {
    var found = currentRatioOptions.value.find((item: any) => item.value === editForm.ratio)
    if (!found) return
    if (!editForm.code) editForm.code = found.code
    if (!editForm.name) editForm.name = found.name
}
const handleRatioChange = () => {
    fillByRatio()
    if (!sizeRows.value.length) applySizePreset()
}
const handleKindChange = () => {
    editForm.ratio = editForm.kind === 'video' ? '9:16' : '1:1'
    sceneValues.value = []
    if (!editForm.id) {
        editForm.code = ''
        editForm.name = ''
    }
    fillByRatio()
    applySizePreset()
}
const openEdit = (row?: any) => {
    Object.assign(editForm, defaultForm, row || {})
    sceneValues.value = splitScene(editForm.scene)
    sizeRows.value = parseSizeRows(editForm.sizes)
    if (!sizeRows.value.length) applySizePreset()
    showEdit.value = true
}
const handleSave = async () => {
    if (saving.value) return
    if (!editForm.code) return feedback.msgError('请填写编码')
    if (!editForm.name) return feedback.msgError('请填写名称')
    if (!editForm.ratio) return feedback.msgError('请选择比例')
    var sizes = sizeRows.value
        .map((item) => ({ width: String(item.width || '').trim(), height: String(item.height || '').trim() }))
        .filter((item) => /^\d+$/.test(item.width) && /^\d+$/.test(item.height))
        .map((item) => `${item.width}x${item.height}`)
    if (!sizes.length) return feedback.msgError('请至少配置一个尺寸')
    saving.value = true
    try {
        editForm.scene = sceneValues.value.join('、')
        editForm.sizes = JSON.stringify(sizes)
        editForm.id ? await specEdit(editForm) : await specAdd(editForm)
        feedback.msgSuccess('保存成功')
        showEdit.value = false
        getLists()
    } finally {
        saving.value = false
    }
}
const handleStatus = async (row: any) => { await specStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该规格吗？'); await specDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(getLists)
</script>

<style scoped>
.spec-page :deep(.el-dialog__body) {
    padding-top: 10px;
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
.muted {
    color: #909399;
}
.scene-selector {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.scene-option {
    height: 32px;
    border: 1px solid #dcdfe6;
    border-radius: 4px;
    padding: 0 14px;
    background: #fff;
    color: #4b5563;
    cursor: pointer;
    transition: border-color .16s ease, color .16s ease, background-color .16s ease;
}
.scene-option:hover {
    border-color: #4c63ff;
    color: #3347d6;
}
.scene-option.active {
    border-color: #4c63ff;
    background: #eef2ff;
    color: #3347d6;
    font-weight: 600;
}
.size-editor {
    width: 100%;
    border: 1px solid #ebeef5;
    border-radius: 6px;
    padding: 12px;
    background: #fafafa;
}
.size-toolbar {
    display: flex;
    gap: 8px;
    margin-bottom: 10px;
}
.size-row {
    display: grid;
    grid-template-columns: 28px 120px 18px 28px 120px 48px;
    gap: 8px;
    align-items: center;
    margin-top: 8px;
    max-width: 410px;
}
.size-x {
    color: #606266;
    text-align: center;
}
.size-label {
    color: #606266;
    text-align: right;
}
</style>
