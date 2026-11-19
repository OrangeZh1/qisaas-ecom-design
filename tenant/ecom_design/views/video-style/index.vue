<template>
    <div class="video-style-page">
        <el-card shadow="never" class="!border-none">
            <el-form inline class="video-style-search">
                <el-form-item label="关键词">
                    <el-input v-model="formData.name" placeholder="风格名称 / 编码 / 镜头" clearable class="w-[240px]" />
                </el-form-item>
                <el-form-item label="比例">
                    <el-select v-model="formData.ratio" clearable placeholder="请选择比例" class="w-[140px]" style="width: 150px">
                        <el-option v-for="item in ratioOptions" :key="item" :label="item" :value="item" />
                    </el-select>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <div class="video-style-toolbar">
                <el-button type="primary" v-perms="['app.ecom_design.video_style/add']" @click="openEdit()">新增视频风格</el-button>
            </div>
            <el-table v-loading="pager.loading" :data="pager.lists" class="video-style-table">
                <el-table-column label="风格信息" min-width="240">
                    <template #default="{ row }">
                        <div class="style-info">
                            <div class="style-copy">
                                <div class="style-name">{{ row.name || '-' }}</div>
                                <div class="style-code">{{ row.code || '-' }}</div>
                                <div class="style-scene">{{ styleScene(row) }}</div>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="画面规格" min-width="190">
                    <template #default="{ row }">
                        <div class="spec-stack">
                            <el-tag effect="light" type="primary">{{ row.ratio || '-' }}</el-tag>
                            <el-tag effect="light">{{ row.resolution || '-' }}</el-tag>
                            <el-tag effect="light" type="info">{{ durationText(row.duration) }}</el-tag>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="镜头语言" min-width="180">
                    <template #default="{ row }">
                        <span class="camera-text">{{ row.camera || '-' }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="适用平台" min-width="220">
                    <template #default="{ row }">
                        <div class="platform-tags">
                            <el-tag v-for="item in platformSummary(row).visible" :key="item" size="small" effect="plain">{{ platformName(item) }}</el-tag>
                            <span v-if="platformSummary(row).more > 0" class="more-pill">+{{ platformSummary(row).more }}</span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="排序" width="80" align="center">
                    <template #default="{ row }">
                        <span class="sort-value">{{ row.sort }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="状态" width="90">
                    <template #default="{ row }">
                        <el-switch v-model="row.status" v-perms="['app.ecom_design.video_style/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="120">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.video_style/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.video_style/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showEdit" :title="editForm.id ? '编辑视频风格' : '新增视频风格'" width="860px" class="video-style-dialog">
            <el-form label-width="110px" class="video-style-form">
                <div class="form-section">
                    <div class="section-title">基础信息</div>
                    <el-row :gutter="16">
                        <el-col :span="12">
                            <el-form-item label="风格编码" required>
                                <el-input v-model="editForm.code" placeholder="如 clean_show / fast_cut" />
                                <div class="field-tip">用于任务和接口识别，建议小写英文、数字和下划线。</div>
                            </el-form-item>
                        </el-col>
                        <el-col :span="12">
                            <el-form-item label="风格名称" required>
                                <el-input v-model="editForm.name" placeholder="如 极简展示 / 快剪卖点" />
                            </el-form-item>
                        </el-col>
                    </el-row>
                </div>

                <div class="form-section">
                    <div class="section-head">
                        <div>
                            <div class="section-title">画面与镜头</div>
                            <div class="section-desc">定义视频默认画幅、清晰度、时长和镜头语言，供生成场景选择。</div>
                        </div>
                        <div class="preset-actions">
                            <el-button size="small" @click="applyPreset('short')">短视频带货</el-button>
                            <el-button size="small" @click="applyPreset('product')">商品展示</el-button>
                            <el-button size="small" @click="applyPreset('brand')">品牌质感</el-button>
                        </div>
                    </div>
                    <el-row :gutter="16">
                        <el-col :span="8">
                            <el-form-item label="画面比例">
                                <el-select v-model="editForm.ratio" filterable allow-create default-first-option>
                                    <el-option v-for="item in ratioOptions" :key="item" :label="item" :value="item" />
                                </el-select>
                            </el-form-item>
                        </el-col>
                        <el-col :span="8">
                            <el-form-item label="分辨率">
                                <el-select v-model="editForm.resolution" filterable allow-create default-first-option>
                                    <el-option v-for="item in resolutionOptions" :key="item" :label="item" :value="item" />
                                </el-select>
                            </el-form-item>
                        </el-col>
                        <el-col :span="8">
                            <el-form-item label="时长秒">
                                <el-input-number v-model="editForm.duration" :min="1" :max="600" class="duration-input" />
                            </el-form-item>
                        </el-col>
                        <el-col :span="24">
                            <el-form-item label="镜头语言">
                                <el-select v-model="editForm.camera" filterable allow-create default-first-option placeholder="请选择或输入镜头语言">
                                    <el-option v-for="item in cameraOptions" :key="item" :label="item" :value="item" />
                                </el-select>
                            </el-form-item>
                        </el-col>
                    </el-row>
                </div>

                <div class="form-section">
                    <div class="section-head platform-section-head">
                        <div>
                            <div class="section-title">适用平台</div>
                            <div class="section-desc">选择这个风格适合使用的平台，保存后会以平台编码 JSON 存储。</div>
                        </div>
                        <el-button v-if="platformValues.length" link type="primary" @click="clearPlatforms">清空已选</el-button>
                    </div>
                    <div class="platform-selector">
                        <button
                            v-for="item in platformOptions"
                            :key="item.value"
                            type="button"
                            class="platform-option"
                            :class="{ 'is-active': isPlatformChecked(item.value) }"
                            @click="togglePlatform(item.value)"
                        >
                            <span class="platform-option-check"></span>
                            <span class="platform-option-label">{{ item.label }}</span>
                            <span class="platform-option-code">{{ item.value }}</span>
                        </button>
                    </div>
                    <div class="platform-selected-tip">已选择 {{ platformValues.length }} 个平台</div>
                </div>

                <el-row :gutter="16">
                    <el-col :span="12">
                        <el-form-item label="排序">
                            <el-input-number v-model="editForm.sort" :min="0" class="sort-input" />
                        </el-form-item>
                    </el-col>
                    <el-col :span="12">
                        <el-form-item label="状态">
                                <el-switch v-model="editForm.status" v-perms="['app.ecom_design.video_style/status']" :active-value="1" :inactive-value="0" />
                        </el-form-item>
                    </el-col>
                </el-row>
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
import { platformOptions as loadPlatformOptionsApi, videoStyleLists, videoStyleAdd, videoStyleEdit, videoStyleDelete, videoStyleStatus } from '../../api/ecom_design'

const formData = reactive({ name: '', ratio: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: videoStyleLists, params: formData })
const showEdit = ref(false)
const defaultForm = { id: 0, code: '', name: '', ratio: '9:16', resolution: '1080x1920', duration: 15, camera: '推拉跟拍', platforms: '[]', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const platformValues = ref<string[]>([])
const platformOptions = ref<Array<{ label: string; value: string }>>([])

const ratioOptions = ['9:16', '16:9', '1:1', '3:4', '4:3', '4:5']
const resolutionOptions = ['1080x1920', '1920x1080', '1080x1080', '900x1200', '1200x900', '1080p', '720p']
const cameraOptions = ['推拉跟拍', '环绕推拉', '快切定格', '微距细节', '第一视角', '俯拍开箱', '手持 vlog', '慢动作特写', '三维旋转', '静物布光']
const fallbackPlatformOptions = [
    { label: '淘宝', value: 'taobao' },
    { label: '天猫', value: 'tmall' },
    { label: '京东', value: 'jd' },
    { label: '拼多多', value: 'pdd' },
    { label: '抖音电商', value: 'douyin' },
    { label: '快手电商', value: 'kuaishou' },
    { label: '小红书', value: 'xiaohongshu' },
    { label: '得物', value: 'dewu' },
    { label: '唯品会', value: 'vip' },
    { label: '苏宁易购', value: 'suning' },
    { label: '闲鱼', value: 'xianyu' },
    { label: 'Amazon', value: 'amazon' },
    { label: 'TikTok Shop', value: 'tiktok_shop' },
    { label: 'Shopee', value: 'shopee' },
    { label: 'Lazada', value: 'lazada' },
    { label: '阿里巴巴国际站', value: 'alibaba' },
    { label: '速卖通', value: 'aliexpress' },
    { label: 'SHEIN', value: 'shein' },
    { label: 'Walmart', value: 'walmart' },
    { label: 'Wayfair', value: 'wayfair' },
    { label: 'Etsy', value: 'etsy' },
    { label: 'eBay', value: 'ebay' },
    { label: 'Temu', value: 'temu' },
    { label: '日本乐天', value: 'rakuten' },
    { label: 'Coupang', value: 'coupang' },
    { label: 'Ozon', value: 'ozon' },
    { label: 'Mercado Libre', value: 'mercado_libre' },
    { label: 'Allegro', value: 'allegro' },
    { label: 'Zalando', value: 'zalando' },
    { label: 'Instagram', value: 'instagram' },
    { label: 'Facebook', value: 'facebook' }
]
const presetMap: Record<string, any> = {
    short: { ratio: '9:16', resolution: '1080x1920', duration: 15, camera: '快切定格', platforms: ['douyin', 'kuaishou', 'tiktok_shop'] },
    product: { ratio: '1:1', resolution: '1080x1080', duration: 20, camera: '环绕推拉', platforms: ['taobao', 'tmall', 'jd', 'amazon'] },
    brand: { ratio: '16:9', resolution: '1920x1080', duration: 30, camera: '慢动作特写', platforms: ['tmall', 'amazon', 'facebook', 'instagram'] }
}

const parsePlatforms = (value: any) => {
    if (Array.isArray(value)) return value.map((item) => String(item)).filter(Boolean)
    const raw = String(value || '').trim()
    if (!raw) return []
    try {
        const parsed = JSON.parse(raw)
        if (Array.isArray(parsed)) return parsed.map((item) => String(item)).filter(Boolean)
    } catch (e) {
        return raw.split(',').map((item) => item.trim()).filter(Boolean)
    }
    return []
}
const normalizePlatformList = (res: any) => {
    const raw = res?.lists || res?.data?.lists || res?.data || res || []
    return Array.isArray(raw)
        ? raw
            .map((item: any) => ({ label: String(item.name || item.label || item.code || '').trim(), value: String(item.code || item.value || '').trim() }))
            .filter((item: any) => item.label && item.value)
        : []
}
const loadPlatformOptions = async () => {
    try {
        const res = await loadPlatformOptionsApi({ status: 1 })
        const list = normalizePlatformList(res)
        platformOptions.value = list.length ? list : fallbackPlatformOptions
    } catch (e) {
        platformOptions.value = fallbackPlatformOptions
    }
}
const platformName = (code: string) => platformOptions.value.find((item) => item.value === code)?.label || code
const platformSummary = (row: any) => {
    const list = parsePlatforms(row.platforms)
    return { visible: list.slice(0, 3), more: Math.max(0, list.length - 3) }
}
const isPlatformChecked = (value: string) => platformValues.value.includes(value)
const togglePlatform = (value: string) => {
    platformValues.value = isPlatformChecked(value)
        ? platformValues.value.filter((item) => item !== value)
        : [...platformValues.value, value]
}
const clearPlatforms = () => { platformValues.value = [] }
const durationText = (value: any) => `${Number(value || 0)}秒`
const styleScene = (row: any) => {
    const list = parsePlatforms(row.platforms).map(platformName)
    return list.length ? `适用 ${list.slice(0, 2).join(' / ')}${list.length > 2 ? ' 等' : ''}` : '未选择平台'
}
const openEdit = (row?: any) => {
    Object.assign(editForm, defaultForm, row || {})
    platformValues.value = parsePlatforms(editForm.platforms)
    showEdit.value = true
}
const applyPreset = (type: string) => {
    const preset = presetMap[type]
    if (!preset) return
    Object.assign(editForm, {
        ratio: preset.ratio,
        resolution: preset.resolution,
        duration: preset.duration,
        camera: preset.camera
    })
    platformValues.value = [...preset.platforms]
}
const handleSave = async () => {
    editForm.code = String(editForm.code || '').trim()
    editForm.name = String(editForm.name || '').trim()
    editForm.ratio = String(editForm.ratio || '').trim()
    editForm.resolution = String(editForm.resolution || '').trim()
    editForm.camera = String(editForm.camera || '').trim()
    editForm.platforms = JSON.stringify(platformValues.value)
    if (!editForm.code) return feedback.msgError('请填写风格编码')
    if (!editForm.name) return feedback.msgError('请填写风格名称')
    if (!editForm.ratio) return feedback.msgError('请选择画面比例')
    if (!editForm.resolution) return feedback.msgError('请选择分辨率')
    if (!editForm.camera) return feedback.msgError('请选择或填写镜头语言')
    editForm.id ? await videoStyleEdit(editForm) : await videoStyleAdd(editForm)
    feedback.msgSuccess('保存成功')
    showEdit.value = false
    getLists()
}
const handleStatus = async (row: any) => { await videoStyleStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该视频风格吗？'); await videoStyleDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(() => {
    loadPlatformOptions()
    getLists()
})
</script>

<style scoped>
.video-style-search :deep(.el-form-item) {
    margin-bottom: 0;
}
.video-style-toolbar {
    margin-bottom: 16px;
}
.video-style-table :deep(.el-table__cell) {
    padding: 12px 8px;
}
.style-info {
    display: flex;
    align-items: center;
    min-height: 58px;
}
.style-copy {
    min-width: 0;
}
.style-name {
    color: #1f2937;
    font-weight: 600;
}
.style-code,
.style-scene {
    color: #8a94a6;
    font-size: 12px;
}
.style-scene {
    margin-top: 2px;
}
.spec-stack,
.platform-tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.camera-text {
    color: #596273;
}
.more-pill {
    display: inline-flex;
    align-items: center;
    height: 24px;
    padding: 0 8px;
    border-radius: 4px;
    color: #8a94a6;
    font-size: 12px;
    background: #f4f6f8;
}
.sort-value {
    color: #596273;
}
.form-section {
    padding: 4px 0 18px;
}
.section-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    margin-bottom: 12px;
}
.section-title {
    color: #1f2937;
    font-weight: 600;
    margin-bottom: 8px;
}
.section-desc,
.field-tip {
    color: #8a94a6;
    font-size: 12px;
    line-height: 20px;
}
.field-tip {
    margin-top: 4px;
}
.preset-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.platform-section-head {
    margin-bottom: 12px;
}
.duration-input,
.sort-input {
    width: 100%;
}
.platform-selector {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 8px;
    max-height: 310px;
    overflow-y: auto;
    padding-right: 4px;
}
.platform-option {
    min-width: 0;
    height: 48px;
    padding: 7px 9px;
    border: 1px solid #e5e7eb;
    border-radius: 6px;
    background: #fff;
    cursor: pointer;
    display: grid;
    grid-template-columns: 18px minmax(0, 1fr);
    grid-template-rows: 18px 16px;
    column-gap: 8px;
    row-gap: 2px;
    text-align: left;
    color: #596273;
    transition: border-color .16s ease, background-color .16s ease, box-shadow .16s ease;
}
.platform-option:hover {
    border-color: #c9d2e3;
    background: #fafafa;
}
.platform-option.is-active {
    border-color: #8a94a6;
    background: #f8fafc;
    box-shadow: inset 0 0 0 1px rgba(138, 148, 166, .18);
}
.platform-option-check {
    grid-row: 1 / span 2;
    width: 18px;
    height: 18px;
    margin-top: 2px;
    border: 1px solid #c9d2e3;
    border-radius: 50%;
    background: #fff;
    position: relative;
}
.platform-option.is-active .platform-option-check {
    border-color: #596273;
    background: #596273;
}
.platform-option.is-active .platform-option-check::after {
    content: '';
    position: absolute;
    left: 5px;
    top: 2px;
    width: 5px;
    height: 9px;
    border: solid #fff;
    border-width: 0 2px 2px 0;
    transform: rotate(45deg);
}
.platform-option-label {
    min-width: 0;
    color: #1f2937;
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.platform-option-code {
    min-width: 0;
    color: #8a94a6;
    font-size: 12px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.platform-selected-tip {
    margin-top: 10px;
    color: #8a94a6;
    font-size: 12px;
}
@media (max-width: 900px) {
    .platform-selector {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
</style>
