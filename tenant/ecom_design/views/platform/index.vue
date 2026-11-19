<template>
    <div class="platform-page">
        <el-card shadow="never" class="!border-none">
            <el-form inline class="platform-search">
                <el-form-item label="关键词">
                    <el-input v-model="formData.name" placeholder="平台名称 / 编码" clearable class="w-[240px]" />
                </el-form-item>
                <el-form-item label="类型">
                    <el-select v-model="formData.market" clearable placeholder="请选择类型" class="w-[150px]" style="width: 150px">
                        <el-option label="境内" value="domestic" />
                        <el-option label="境外" value="cross_border" />
                        <el-option label="内容平台" value="social" />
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
            <div class="platform-toolbar">
                <el-button type="primary" v-perms="['app.ecom_design.platform/add']" @click="openEdit()">新增平台</el-button>
            </div>
            <el-table ref="platformTable" v-loading="pager.loading" :data="pager.lists" row-key="id" class="platform-table" :expand-row-keys="expandedRowKeys" @expand-change="handleExpandChange">
                <el-table-column type="expand" width="46">
                    <template #default="{ row }">
                        <div class="platform-expand ecom-platform-own-layout">
                            <div class="capability-panel language">
                                <div class="capability-head">
                                    <div>
                                        <span class="capability-kicker">LANGUAGE</span>
                                        <strong>语言支持</strong>
                                    </div>
                                    <span>{{ platformLanguages(row).length }} 项</span>
                                </div>
                                <div class="language-expand-list">
                                    <el-tag v-for="item in platformLanguages(row)" :key="'expand-lang-' + item" size="small" effect="plain">{{ item }}</el-tag>
                                    <span class="default-language">默认：{{ defaultLanguage(row) }}</span>
                                </div>
                            </div>
                            <div class="capability-panel image">
                                <div class="capability-head">
                                    <div>
                                        <span class="capability-kicker">IMAGE</span>
                                        <strong>平台图片规范</strong>
                                    </div>
                                    <span>{{ parseSpecs(row.image_specs).length }} 项</span>
                                </div>
                                <div class="capability-grid">
                                    <div v-for="(item, index) in parseSpecs(row.image_specs)" :key="'expand-image-' + index" class="capability-card">
                                        <div class="capability-name">{{ imageSpecLabel(item) }}</div>
                                        <div class="capability-meta">
                                            <span>{{ specDetail(item, 'image').ratio }}</span>
                                            <span>上限 {{ specDetail(item, 'image').limit }}</span>
                                            <span>{{ specDetail(item, 'image').size }}</span>
                                        </div>
                                        <p>{{ imageSpecTip(item, row) }}</p>
                                    </div>
                                    <span v-if="!parseSpecs(row.image_specs).length" class="muted">未配置图片规格</span>
                                </div>
                            </div>
                            <div class="capability-panel video">
                                <div class="capability-head">
                                    <div>
                                        <span class="capability-kicker">VIDEO</span>
                                        <strong>平台视频规范</strong>
                                    </div>
                                    <span>{{ parseSpecs(row.video_specs).length }} 项</span>
                                </div>
                                <div class="capability-grid">
                                    <div v-for="(item, index) in parseSpecs(row.video_specs)" :key="'expand-video-' + index" class="capability-card">
                                        <div class="capability-name">{{ videoSpecLabel(item) }}</div>
                                        <div class="capability-meta">
                                            <span>{{ specDetail(item, 'video').ratio }}</span>
                                            <span>{{ specDetail(item, 'video').resolution }}</span>
                                            <span>{{ specDetail(item, 'video').duration }}</span>
                                        </div>
                                        <p>{{ videoSpecTip(item, row) }}</p>
                                    </div>
                                    <span v-if="!parseSpecs(row.video_specs).length" class="muted">未配置视频规格</span>
                                </div>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="平台信息" min-width="250">
                    <template #default="{ row }">
                        <div class="platform-info">
                            <div class="platform-logo" :class="{ 'has-icon': !!platformIcon(row) }" :style="platformLogoStyle(row)">
                                <img v-if="platformIcon(row)" :src="platformIcon(row)" @error="markIconFailed(row)" />
                                <span v-else>{{ platformBadge(row) }}</span>
                            </div>
                            <div>
                                <div class="platform-name">{{ row.name || '-' }}</div>
                                <div class="platform-code">{{ row.code || '-' }}</div>
                                <div v-if="row.note" class="platform-note">{{ row.note }}</div>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="类型" width="82">
                    <template #default="{ row }">
                        <el-tag :type="marketTag(row.market)" effect="light">{{ marketLabel(row.market) }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="支持语言" min-width="150">
                    <template #default="{ row }">
                        <div class="language-list">
                            <el-tag v-for="item in languageSummary(row).visible" :key="item" size="small" effect="plain">{{ item }}</el-tag>
                            <span v-if="languageSummary(row).more > 0" class="spec-more is-clickable" @click.stop="toggleRow(row)">+{{ languageSummary(row).more }}</span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="默认语言" width="92">
                    <template #default="{ row }">{{ defaultLanguage(row) }}</template>
                </el-table-column>
                <el-table-column label="图片规范" min-width="210">
                    <template #default="{ row }">
                        <div class="spec-list">
                            <template v-if="parseSpecs(row.image_specs).length">
                                <span v-for="(item, index) in parseSpecs(row.image_specs).slice(0, 2)" :key="'image-' + index" class="spec-pill image">
                                    <strong>{{ imageSpecLabel(item) }}</strong>
                                    <em>{{ specDetail(item, 'image').ratio }} / 上限{{ specDetail(item, 'image').limit }}</em>
                                </span>
                                <span v-if="parseSpecs(row.image_specs).length > 2" class="spec-more is-clickable" @click.stop="toggleRow(row)">+{{ parseSpecs(row.image_specs).length - 2 }}项</span>
                            </template>
                            <span v-else class="muted">未配置</span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="视频规范" min-width="220">
                    <template #default="{ row }">
                        <div class="spec-list">
                            <template v-if="parseSpecs(row.video_specs).length">
                                <span v-for="(item, index) in parseSpecs(row.video_specs).slice(0, 2)" :key="'video-' + index" class="spec-pill video">
                                    <strong>{{ videoSpecLabel(item) }}</strong>
                                    <em>{{ specDetail(item, 'video').ratio }} / {{ specDetail(item, 'video').resolution }}</em>
                                </span>
                                <span v-if="parseSpecs(row.video_specs).length > 2" class="spec-more is-clickable" @click.stop="toggleRow(row)">+{{ parseSpecs(row.video_specs).length - 2 }}项</span>
                            </template>
                            <span v-else class="muted">未配置</span>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="排序" width="72" align="center">
                    <template #default="{ row }">
                        <span class="sort-value">{{ row.sort }}</span>
                    </template>
                </el-table-column>
                <el-table-column label="状态" width="82">
                    <template #default="{ row }">
                        <el-switch v-model="row.status" v-perms="['app.ecom_design.platform/status']" :active-value="1" :inactive-value="0" @change="handleStatus(row)" />
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="112">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.platform/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.platform/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-dialog v-model="showEdit" :title="editForm.id ? '编辑平台' : '新增平台'" width="1080px" class="platform-dialog">
            <el-form label-width="110px" class="platform-form">
                <div class="form-section">
                    <div class="section-title">平台信息</div>
                    <el-row :gutter="16">
                        <el-col :span="12">
                            <el-form-item label="平台代码" required>
                                <el-input v-model="editForm.code" placeholder="如 taobao / amazon / tiktok_shop" />
                                <div class="field-tip">用于接口和任务识别，建议使用小写英文、数字和下划线。</div>
                            </el-form-item>
                        </el-col>
                        <el-col :span="12">
                            <el-form-item label="平台名称" required>
                                <el-input v-model="editForm.name" placeholder="如 淘宝 / Amazon / TikTok Shop" />
                            </el-form-item>
                        </el-col>
                        <el-col :span="12">
                            <el-form-item label="类型">
                                <el-radio-group v-model="editForm.market">
                                    <el-radio-button label="domestic">境内</el-radio-button>
                                    <el-radio-button label="cross_border">境外</el-radio-button>
                                    <el-radio-button label="social">内容平台</el-radio-button>
                                </el-radio-group>
                            </el-form-item>
                        </el-col>
                        <el-col :span="24">
                            <el-form-item label="平台图标">
                                <div class="logo-field">
                                    <div class="logo-picker">
                                        <material-picker v-model="editForm.logo" :limit="1" />
                                    </div>
                                </div>
                                <div class="field-tip">上传后会优先显示；未上传或图片加载失败时，自动使用系统内置品牌图标。</div>
                            </el-form-item>
                        </el-col>
                        <el-col :span="24">
                            <el-form-item label="备注">
                                <el-input v-model="editForm.note" type="textarea" :rows="2" placeholder="可填写平台投放要求、图片注意事项或运营备注" />
                            </el-form-item>
                        </el-col>
                    </el-row>
                </div>

                <div class="form-section">
                    <div class="section-head">
                        <div>
                            <div class="section-title">平台图片规范</div>
                            <div class="section-desc">记录该平台推荐的比例、像素上限和上架说明；通用可选规格仍在“图片视频规格”统一维护。</div>
                        </div>
                        <div class="preset-actions">
                            <el-button size="small" @click="applyPreset('image', imagePresetBasic)">常用主图</el-button>
                            <el-button size="small" @click="applyPreset('image', imagePresetFull)">电商全套</el-button>
                        </div>
                    </div>
                    <div class="spec-editor">
                        <div v-for="(item, index) in imageSpecRows" :key="'image-edit-' + index" class="spec-row image-row">
                            <el-input v-model="item.name" placeholder="用途名称，如 商品主图" />
                            <el-select v-model="item.ratio" filterable allow-create default-first-option placeholder="比例">
                                <el-option v-for="ratio in imageRatioOptions" :key="ratio" :label="ratio" :value="ratio" />
                            </el-select>
                            <el-input v-model="item.limit" placeholder="上限" />
                            <el-input v-model="item.size" placeholder="推荐尺寸，如 1024x1024" />
                            <el-input v-model="item.note" placeholder="说明，如 白底图/场景图要求" />
                            <el-button link type="danger" @click="removeSpec('image', index)">删除</el-button>
                        </div>
                        <el-button plain @click="addSpec('image')">+ 添加图片规格</el-button>
                    </div>
                </div>

                <div class="form-section">
                    <div class="section-head">
                        <div>
                            <div class="section-title">平台视频规范</div>
                            <div class="section-desc">记录该平台推荐的比例、分辨率、时长和上架说明，不在这里创建通用规格。</div>
                        </div>
                        <div class="preset-actions">
                            <el-button size="small" @click="applyPreset('video', videoPresetBasic)">短视频常用</el-button>
                            <el-button size="small" @click="applyPreset('video', videoPresetFull)">视频全套</el-button>
                        </div>
                    </div>
                    <div class="spec-editor">
                        <div v-for="(item, index) in videoSpecRows" :key="'video-edit-' + index" class="spec-row video-row">
                            <el-input v-model="item.name" placeholder="用途名称，如 主视频" />
                            <el-select v-model="item.ratio" filterable allow-create default-first-option placeholder="比例">
                                <el-option v-for="ratio in videoRatioOptions" :key="ratio" :label="ratio" :value="ratio" />
                            </el-select>
                            <el-input v-model="item.resolution" placeholder="分辨率，如 1080p" />
                            <el-input v-model="item.duration" placeholder="时长，如 最长4分钟" />
                            <el-input v-model="item.note" placeholder="说明，如 Feed/Reels/Shop 视频" />
                            <el-button link type="danger" @click="removeSpec('video', index)">删除</el-button>
                        </div>
                        <el-button plain @click="addSpec('video')">+ 添加视频规格</el-button>
                    </div>
                </div>

                <el-form-item label="排序">
                    <el-input-number v-model="editForm.sort" :min="0" />
                </el-form-item>

                <el-form-item label="状态" class="status-item">
                                <el-switch v-model="editForm.status" v-perms="['app.ecom_design.platform/status']" :active-value="1" :inactive-value="0" />
                </el-form-item>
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
import { platformLists, platformAdd, platformEdit, platformDelete, platformStatus } from '../../api/ecom_design'

const formData = reactive({ name: '', market: '', status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: platformLists, params: formData })
const showEdit = ref(false)
const platformTable = ref()
const expandedRowKeys = ref<Array<number | string>>([])
const defaultForm = { id: 0, code: '', name: '', logo: '', market: 'domestic', color: '#2563eb', note: '', image_specs: '[]', video_specs: '[]', score_rule_code: 'default_ecommerce_page_score', sort: 0, status: 1 }
const editForm = reactive<any>({ ...defaultForm })
const imageSpecRows = ref<any[]>([])
const videoSpecRows = ref<any[]>([])
const failedIcons = ref<Record<string, boolean>>({})
const imageRatioOptions = ['1:1', '3:4', '4:3', '4:5', '16:9', '9:16', '2:3', '3:2', '2:1']
const videoRatioOptions = ['9:16', '16:9', '1:1', '3:4', '4:3', '4:5', '2:3']
const imagePresetBasic = [
    { name: '商品主图', ratio: '1:1', limit: 10, size: '1024x1024', note: '商品清晰居中，适合搜索和商品卡。' },
    { name: '竖版图', ratio: '3:4', limit: 10, size: '900x1200', note: '适合移动端长主图和场景图。' }
]
const imagePresetFull = [
    { name: '商品主图', ratio: '1:1', limit: 10, size: '1024x1024', note: '商品清晰居中，适合搜索和商品卡。' },
    { name: '白底图', ratio: '1:1', limit: 5, size: '1024x1024', note: '白底或浅底，适合货架、目录和规范主图。' },
    { name: '场景图', ratio: '3:4', limit: 10, size: '900x1200', note: '生活场景、模特展示或使用场景。' },
    { name: '广告图', ratio: '16:9', limit: 10, size: '1920x1080', note: '活动横幅、频道推荐和投放图。' },
    { name: '详情图', ratio: '9:16', limit: 10, size: '1080x1920', note: '详情页长图、卖点说明和移动端首屏。' }
]
const videoPresetBasic = [
    { name: '主视频', ratio: '9:16', resolution: '1080p', duration: '最长4分钟', note: '竖屏短视频和移动端信息流。' },
    { name: '横版视频', ratio: '16:9', resolution: '1080p', duration: '建议30-60秒', note: '店铺、品牌页和横版展示。' }
]
const videoPresetFull = [
    { name: '主视频', ratio: '9:16', resolution: '1080p', duration: '最长4分钟', note: '竖屏短视频和移动端信息流。' },
    { name: '横版视频', ratio: '16:9', resolution: '1080p', duration: '建议30-60秒', note: '店铺、品牌页和横版展示。' },
    { name: '方版视频', ratio: '1:1', resolution: '1080p', duration: '建议15-45秒', note: 'Feed 商品卡和方版内容。' },
    { name: '种草视频', ratio: '3:4', resolution: '720p', duration: '建议15-60秒', note: '笔记、穿搭和生活方式内容。' }
]
const platformIconAssetMap: Record<string, string> = {
    alibaba: '/resource/image/ecom_design/platform/alibaba.svg',
    aliexpress: '/resource/image/ecom_design/platform/aliexpress.svg',
    allegro: '/resource/image/ecom_design/platform/allegro.svg',
    amazon: '/resource/image/ecom_design/platform/amazon.svg',
    coupang: '/resource/image/ecom_design/platform/coupang.ico',
    dewu: '/resource/image/ecom_design/platform/dewu.ico',
    douyin: '/resource/image/ecom_design/platform/douyin.ico',
    ebay: '/resource/image/ecom_design/platform/ebay.svg',
    etsy: '/resource/image/ecom_design/platform/etsy.svg',
    facebook: '/resource/image/ecom_design/platform/facebook.svg',
    instagram: '/resource/image/ecom_design/platform/instagram.svg',
    jd: '/resource/image/ecom_design/platform/jd.ico',
    kuaishou: '/resource/image/ecom_design/platform/kuaishou.svg',
    lazada: '/resource/image/ecom_design/platform/lazada.png',
    mercado_libre: '/resource/image/ecom_design/platform/mercado_libre.ico',
    pdd: '/resource/image/ecom_design/platform/pdd.png',
    rakuten: '/resource/image/ecom_design/platform/rakuten-ichiba.jpg',
    shein: '/resource/image/ecom_design/platform/shein.ico',
    shopee: '/resource/image/ecom_design/platform/shopee.svg',
    suning: '/resource/image/ecom_design/platform/suning.ico',
    taobao: '/resource/image/ecom_design/platform/taobao.svg',
    tmall: '/resource/image/ecom_design/platform/tmall.jpg',
    tiktok_shop: '/resource/image/ecom_design/platform/tiktok_shop.svg',
    vip: '/resource/image/ecom_design/platform/vip-app.jpg',
    walmart: '/resource/image/ecom_design/platform/walmart.svg',
    wayfair: '/resource/image/ecom_design/platform/wayfair.ico',
    xianyu: '/resource/image/ecom_design/platform/xianyu.png',
    xiaohongshu: '/resource/image/ecom_design/platform/xiaohongshu.svg',
    zalando: '/resource/image/ecom_design/platform/zalando.svg',
    ozon: '/resource/image/ecom_design/platform/ozon-app.jpg'
}
const brandIconMap: Record<string, { bg: string; fg?: string; text: string }> = {
    taobao: { bg: '#ff5000', text: '淘' },
    tmall: { bg: '#ff0036', text: '天猫' },
    jd: { bg: '#e1251b', text: 'JD' },
    pdd: { bg: '#e22e1f', text: '拼' },
    douyin: { bg: '#161823', fg: '#ffffff', text: '抖' },
    kuaishou: { bg: '#ff5000', text: '快' },
    xiaohongshu: { bg: '#ff2442', text: '小' },
    dewu: { bg: '#111111', fg: '#ffffff', text: '得物' },
    vip: { bg: '#d72b77', text: '唯品' },
    suning: { bg: '#f6b900', fg: '#1f2937', text: '苏宁' },
    xianyu: { bg: '#f7d11e', fg: '#1f2937', text: '闲' },
    amazon: { bg: '#ff9900', text: 'a' },
    tiktok_shop: { bg: '#111111', text: '♪' },
    shopee: { bg: '#ee4d2d', text: 'S' },
    lazada: { bg: '#0f146d', text: 'L' },
    aliexpress: { bg: '#e62e04', text: 'AE' },
    alibaba: { bg: '#ff6a00', text: '阿里' },
    shein: { bg: '#111111', fg: '#ffffff', text: 'SHEIN' },
    walmart: { bg: '#0071ce', text: 'W' },
    wayfair: { bg: '#7f187f', text: 'W' },
    etsy: { bg: '#f16521', text: 'E' },
    ebay: { bg: '#86b817', text: 'eBay' },
    temu: { bg: '#ff6a00', text: 'TEMU' },
    rakuten: { bg: '#bf0000', text: 'R' },
    coupang: { bg: '#d9252a', text: 'C' },
    ozon: { bg: '#005bff', text: 'OZ' },
    mercado_libre: { bg: '#fff159', fg: '#1f2937', text: 'ML' },
    allegro: { bg: '#ff5a00', text: 'a' },
    zalando: { bg: '#ff6900', text: 'Z' },
    facebook: { bg: '#1877f2', text: 'f' },
    instagram: { bg: '#e4405f', text: 'IG' }
}
const languageMap: Record<string, string[]> = {
    domestic: ['中文', '简体中文', '繁体中文'],
    cross_border: ['英语', '中文', '德语', '法语', '西班牙语'],
    social: ['中文', '英语']
}
const platformLanguageMap: Record<string, string[]> = {
    amazon: ['英语', '德语', '法语', '西班牙语', '日语'],
    tiktok_shop: ['英语', '中文', '印尼语', '泰语'],
    shopee: ['英语', '中文', '印尼语', '泰语', '马来语'],
    lazada: ['英语', '印尼语', '泰语', '越南语'],
    aliexpress: ['英语', '中文', '西班牙语', '葡萄牙语'],
    alibaba: ['英语', '中文', '西班牙语', '法语'],
    shein: ['英语', '中文', '法语', '德语'],
    walmart: ['英语', '西班牙语'],
    facebook: ['英语', '中文', '德语', '法语', '西班牙语'],
    instagram: ['英语', '中文', '日语', '韩语'],
    mercado_libre: ['西班牙语', '葡萄牙语', '英语'],
    zalando: ['德语', '英语', '法语'],
    allegro: ['波兰语', '英语'],
    ozon: ['俄语', '英语'],
    coupang: ['韩语', '英语'],
    rakuten: ['日语', '英语'],
    etsy: ['英语', '法语', '德语']
}

const marketLabel = (market: string) => {
    const map: any = { domestic: '境内', cross_border: '境外', social: '内容平台' }
    return map[market] || market || '-'
}
const marketTag = (market: string) => {
    const map: any = { domestic: 'primary', cross_border: 'warning', social: 'success' }
    return map[market] || 'info'
}
const platformInitial = (row: any) => (row.name || row.code || 'P').slice(0, 1).toUpperCase()
const platformBrand = (row: any) => brandIconMap[String(row.code || '').toLowerCase()]
const normalizeIconUrl = (value: any) => {
    const raw = String(value || '').trim()
    if (!raw) return ''
    if (/^(https?:)?\/\//.test(raw) || raw.startsWith('/') || raw.startsWith('data:image/')) return raw
    return raw.startsWith('resource/') ? `/${raw}` : raw
}
const iconFailKey = (row: any, url: string) => `${String(row.code || row.id || 'platform').toLowerCase()}::${url}`
const platformIcon = (row: any) => {
    const code = String(row.code || '').toLowerCase()
    const custom = normalizeIconUrl(row.logo)
    if (custom && !failedIcons.value[iconFailKey(row, custom)]) return custom
    const preset = platformIconAssetMap[code] || ''
    if (preset && !failedIcons.value[iconFailKey(row, preset)]) return preset
    return ''
}
const platformBadge = (row: any) => platformBrand(row)?.text || platformInitial(row)
const platformLogoStyle = (row: any) => {
    if (platformIcon(row)) return {}
    const brand = platformBrand(row)
    return {
        backgroundColor: brand?.bg || row.color || '#2563eb',
        color: brand?.fg || '#ffffff'
    }
}
const markIconFailed = (row: any, url?: string) => {
    const source = url || platformIcon(row)
    if (source) failedIcons.value[iconFailKey(row, source)] = true
}
const platformLanguages = (row: any) => {
    const code = String(row.code || '').toLowerCase()
    return platformLanguageMap[code] || languageMap[row.market] || ['中文']
}
const languageSummary = (row: any) => {
    const list = platformLanguages(row)
    return { visible: list.slice(0, 2), more: Math.max(0, list.length - 2) }
}
const defaultLanguage = (row: any) => {
    const code = String(row.code || '').toLowerCase()
    if (['taobao', 'tmall', 'jd', 'pdd', 'douyin', 'xiaohongshu', 'vip', 'suning', 'dewu', 'kuaishou'].includes(code)) return '中文'
    const list = platformLanguageMap[code] || languageMap[row.market] || ['中文']
    return list[0] || '中文'
}
const normalizeSpecValue = (item: any) => {
    if (typeof item === 'string') return item
    if (item && typeof item === 'object') return item.ratio || item.value || item.name || ''
    return ''
}
const defaultImageSize = (ratio: string) => {
    const map: Record<string, string> = { '1:1': '1024x1024', '3:4': '900x1200', '4:3': '1200x900', '4:5': '1080x1350', '16:9': '1920x1080', '9:16': '1080x1920', '2:1': '1600x800' }
    return map[ratio] || '1024x1024'
}
const defaultVideoResolution = (ratio: string) => {
    const map: Record<string, string> = { '9:16': '1080p', '16:9': '1080p', '1:1': '1080p', '3:4': '720p', '4:3': '720p', '4:5': '1080p' }
    return map[ratio] || '1080p'
}
const defaultSpecName = (ratio: string, kind: string) => {
    if (kind === 'image') {
        const map: Record<string, string> = { '1:1': '商品主图', '3:4': '竖版图', '4:3': '横版图', '4:5': '场景图', '16:9': '广告图', '9:16': '详情图', '2:1': '横幅图' }
        return map[ratio] || '图片规格'
    }
    const map: Record<string, string> = { '9:16': '主视频', '16:9': '横版视频', '1:1': '方版视频', '3:4': '竖版视频', '4:3': '横版视频', '4:5': '种草视频' }
    return map[ratio] || '视频规格'
}
const normalizeSpecObject = (item: any, kind: string) => {
    const ratio = normalizeSpecValue(item) || (kind === 'image' ? '1:1' : '9:16')
    const source = item && typeof item === 'object' ? item : {}
    if (kind === 'image') {
        return {
            name: source.name || source.label || defaultSpecName(ratio, kind),
            ratio,
            limit: Number(source.limit || source.max || source.count || 10),
            size: source.size || source.resolution || defaultImageSize(ratio),
            note: source.note || source.desc || imageSpecTip(ratio, {})
        }
    }
    return {
        name: source.name || source.label || defaultSpecName(ratio, kind),
        ratio,
        resolution: source.resolution || source.size || defaultVideoResolution(ratio),
        duration: source.duration || source.max_duration || '建议15-60秒',
        note: source.note || source.desc || videoSpecTip(ratio, {})
    }
}
const specDetail = (item: any, kind: string) => normalizeSpecObject(item, kind)
const parseSpecs = (value: any) => {
    if (Array.isArray(value)) return value.filter((item) => normalizeSpecValue(item))
    const raw = String(value || '').trim()
    if (!raw) return []
    try {
        const parsed = JSON.parse(raw)
        if (Array.isArray(parsed)) return parsed.filter((item) => normalizeSpecValue(item))
    } catch (e) {
        return raw.split(',').map((item) => item.trim()).filter(Boolean)
    }
    return []
}
const specName = (item: any, fallback: string) => {
    if (item && typeof item === 'object') return item.name || item.label || fallback
    return fallback
}
const imageSpecLabel = (item: any) => {
    const ratio = normalizeSpecValue(item)
    const map: any = { '1:1': '商品主图 1:1', '3:4': '竖版图 3:4', '4:3': '横版图 4:3', '16:9': '场景图 16:9', '9:16': '竖版海报 9:16' }
    return specName(item, map[ratio] || `图片 ${ratio || '-'}`)
}
const videoSpecLabel = (item: any) => {
    const ratio = normalizeSpecValue(item)
    const map: any = { '9:16': '主视频 9:16', '16:9': '横版视频 16:9', '1:1': '方版视频 1:1', '3:4': '竖版视频 3:4', '4:3': '横版视频 4:3' }
    return specName(item, map[ratio] || `视频 ${ratio || '-'}`)
}
const imageSpecTip = (item: any, row: any) => {
    const ratio = normalizeSpecValue(item)
    if (item && typeof item === 'object' && item.note) return item.note
    const map: Record<string, string> = {
        '1:1': '适合商品主图、商品卡片和方图素材。',
        '3:4': '适合竖版主图、详情页首屏和生活场景。',
        '4:3': '适合横向场景图、信息流展示和营销页。',
        '16:9': '适合横版广告图、频道横幅和视频封面。',
        '9:16': '适合竖版海报、短视频封面和移动端首屏。'
    }
    return map[ratio] || row.note || '可用于平台图片生成规格。'
}
const videoSpecTip = (item: any, row: any) => {
    const ratio = normalizeSpecValue(item)
    if (item && typeof item === 'object' && item.note) return item.note
    const map: Record<string, string> = {
        '9:16': '适合竖屏短视频、直播切片和移动端信息流。',
        '16:9': '适合主视频、横版广告和店铺展示视频。',
        '1:1': '适合方版视频、社媒 Feed 和商品卡视频。',
        '3:4': '适合竖版产品演示、穿搭和场景展示。',
        '4:3': '适合横版讲解、评测和传统展示视频。'
    }
    return map[ratio] || row.note || '可用于平台视频生成规格。'
}
const specRowsToJson = (rows: any[]) => {
    const seen = new Set<string>()
    const values = rows.map((item) => {
        const ratio = String(item.ratio || '').trim()
        if (!ratio) return null
        const key = `${String(item.name || '').trim()}-${ratio}`
        if (seen.has(key)) return null
        seen.add(key)
        const normalized = { ...item, ratio }
        Object.keys(normalized).forEach((field) => {
            if (typeof normalized[field] === 'string') normalized[field] = normalized[field].trim()
        })
        return normalized
    }).filter(Boolean)
    return JSON.stringify(values, null, 0)
}
const openEdit = (row?: any) => {
    Object.assign(editForm, defaultForm, row || {})
    imageSpecRows.value = parseSpecs(editForm.image_specs).map((item) => normalizeSpecObject(item, 'image'))
    videoSpecRows.value = parseSpecs(editForm.video_specs).map((item) => normalizeSpecObject(item, 'video'))
    if (!imageSpecRows.value.length) imageSpecRows.value = imagePresetBasic.map((item) => ({ ...item }))
    if (!videoSpecRows.value.length) videoSpecRows.value = videoPresetBasic.map((item) => ({ ...item }))
    showEdit.value = true
}
const addSpec = (type: string) => {
    if (type === 'image') imageSpecRows.value.push(normalizeSpecObject({ ratio: '1:1' }, 'image'))
    if (type === 'video') videoSpecRows.value.push(normalizeSpecObject({ ratio: '9:16' }, 'video'))
}
const removeSpec = (type: string, index: number) => {
    if (type === 'image') imageSpecRows.value.splice(index, 1)
    if (type === 'video') videoSpecRows.value.splice(index, 1)
}
const applyPreset = (type: string, ratios: any[]) => {
    if (type === 'image') imageSpecRows.value = ratios.map((item: any) => normalizeSpecObject(item, 'image'))
    if (type === 'video') videoSpecRows.value = ratios.map((item: any) => normalizeSpecObject(item, 'video'))
}
const rowKey = (row: any) => row.id || row.code
const handleExpandChange = (row: any, rows: any[]) => {
    expandedRowKeys.value = rows.map((item) => rowKey(item))
}
const toggleRow = (row: any) => {
    const key = rowKey(row)
    const open = expandedRowKeys.value.includes(key)
    expandedRowKeys.value = open ? expandedRowKeys.value.filter((item) => item !== key) : [...expandedRowKeys.value, key]
    platformTable.value?.toggleRowExpansion(row, !open)
}
const collapseRow = (row: any) => {
    expandedRowKeys.value = expandedRowKeys.value.filter((item) => item !== rowKey(row))
    platformTable.value?.toggleRowExpansion(row, false)
}
const handleSave = async () => {
    editForm.code = String(editForm.code || '').trim()
    editForm.name = String(editForm.name || '').trim()
    editForm.logo = normalizeIconUrl(editForm.logo)
    editForm.color = String(editForm.color || '#2563eb').trim()
    editForm.image_specs = specRowsToJson(imageSpecRows.value)
    editForm.video_specs = specRowsToJson(videoSpecRows.value)
    if (!editForm.code) return feedback.msgError('请填写平台代码')
    if (!editForm.name) return feedback.msgError('请填写平台名称')
    if (!imageSpecRows.value.length) return feedback.msgError('请至少添加一个图片规格')
    editForm.id ? await platformEdit(editForm) : await platformAdd(editForm)
    feedback.msgSuccess('保存成功')
    showEdit.value = false
    getLists()
}
const handleStatus = async (row: any) => { await platformStatus({ id: [row.id], status: row.status }); feedback.msgSuccess('状态已更新') }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该平台吗？'); await platformDelete({ id: [id] }); feedback.msgSuccess('删除成功'); getLists() }
onMounted(getLists)
</script>

<style scoped>
.platform-toolbar {
    margin-bottom: 16px;
}
.platform-search :deep(.el-form-item) {
    margin-bottom: 0;
}
.platform-table {
    width: 100%;
}
.platform-table :deep(.el-table__cell) {
    padding: 10px 8px;
}
.platform-table :deep(.el-table__expanded-cell) {
    padding: 0;
    background: #f6f8fb;
}
.platform-table :deep(.el-table__expand-icon) {
    width: 22px;
    height: 22px;
    border-radius: 4px;
    color: #409eff;
    background: #eaf4ff;
}
.platform-info {
    display: flex;
    align-items: center;
    gap: 12px;
    min-height: 56px;
    min-width: 218px;
}
.platform-logo {
    flex: 0 0 42px;
    width: 42px;
    height: 42px;
    border-radius: 8px;
    color: #fff;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    overflow: hidden;
    background: #fff;
    box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .28);
}
.platform-logo.has-icon {
    background: #fff;
    box-shadow: inset 0 0 0 1px #e8edf5;
}
.platform-logo img {
    width: 34px;
    height: 34px;
    object-fit: contain;
    padding: 0;
    border-radius: 6px;
    background: #fff;
    box-sizing: border-box;
}
.platform-logo span {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 100%;
    height: 100%;
    padding: 0 4px;
    font-size: 13px;
    line-height: 1;
    text-align: center;
    box-sizing: border-box;
}
.platform-name {
    font-weight: 600;
    color: #1f2937;
}
.platform-code,
.platform-note,
.muted {
    color: #8a94a6;
    font-size: 12px;
}
.platform-note {
    max-width: 210px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.color-chip {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: #596273;
}
.color-chip i {
    width: 14px;
    height: 14px;
    flex: 0 0 14px;
    border-radius: 50%;
    box-shadow: 0 0 0 1px #e5e7eb;
}
.language-list {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    cursor: default;
    user-select: none;
}
.language-list :deep(.el-tag) {
    cursor: default;
}
.spec-list {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 6px;
    cursor: default;
    user-select: none;
}
.spec-pill {
    display: inline-flex;
    flex-direction: column;
    align-items: flex-start;
    min-height: 34px;
    padding: 4px 8px;
    border-radius: 4px;
    font-size: 12px;
    line-height: 18px;
    white-space: nowrap;
    cursor: default;
}
.spec-pill strong,
.spec-pill em {
    display: block;
    font-style: normal;
}
.spec-pill strong {
    font-weight: 500;
}
.spec-pill em {
    opacity: .72;
}
.spec-pill.image {
    color: #2474cf;
    background: #eaf4ff;
}
.spec-pill.video {
    color: #b46a12;
    background: #fff4e5;
}
.spec-more {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    align-self: flex-start;
    height: 24px;
    min-height: 24px;
    padding: 0 8px;
    border-radius: 4px;
    font-size: 12px;
    line-height: 24px;
    color: #8a94a6;
    background: #f4f6f8;
    white-space: nowrap;
    cursor: default;
    user-select: none;
}
.spec-more.is-clickable {
    cursor: pointer;
    transition: color .15s ease, background-color .15s ease;
}
.spec-more.is-clickable:hover {
    color: #2563eb;
    background: #eaf2ff;
}
.platform-expand {
    display: grid;
    grid-template-columns: 220px minmax(0, 1fr) minmax(0, 1fr);
    gap: 16px;
    padding: 16px 22px 18px 38px;
    background: #f6f8fb;
}
.capability-panel {
    min-width: 0;
    border: 1px solid #e7ecf3;
    border-radius: 8px;
    background: #fff;
    overflow: hidden;
}
.capability-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 14px;
    border-bottom: 1px solid #edf1f6;
}
.capability-head strong,
.capability-head span {
    display: block;
}
.capability-head strong {
    margin-top: 2px;
    color: #1f2937;
    font-weight: 600;
}
.capability-head > span {
    color: #8a94a6;
    font-size: 12px;
}
.capability-kicker {
    color: #9aa4b2;
    font-size: 11px;
    line-height: 1;
}
.capability-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 10px;
    padding: 12px;
}
.capability-card {
    min-height: 104px;
    padding: 12px;
    border-radius: 6px;
    border: 1px solid #edf1f6;
    background: #fafcff;
}
.capability-panel.video .capability-card {
    background: #fffaf4;
}
.capability-name {
    color: #1f2937;
    font-weight: 600;
}
.capability-meta {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    margin-top: 8px;
}
.capability-meta span {
    padding: 2px 6px;
    border-radius: 4px;
    color: #596273;
    font-size: 12px;
    background: #eef4fb;
}
.capability-panel.video .capability-meta span {
    background: #fff0dc;
}
.capability-card p {
    margin: 8px 0 0;
    color: #8a94a6;
    font-size: 12px;
    line-height: 18px;
}
.language-expand-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 12px;
    cursor: default;
    user-select: none;
}
.language-expand-list :deep(.el-tag) {
    cursor: default;
}
.default-language {
    width: 100%;
    margin-top: 4px;
    color: #596273;
    font-size: 12px;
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
.logo-field {
    display: flex;
    align-items: flex-start;
    width: 100%;
}
.logo-picker {
    min-width: 118px;
}
.color-input {
    display: flex;
    width: 100%;
    gap: 10px;
}
.color-input input[type="color"] {
    width: 44px;
    height: 32px;
    padding: 0;
    border: 1px solid #dcdfe6;
    border-radius: 4px;
    background: #fff;
}
.spec-editor {
    border: 1px solid #ebeef5;
    border-radius: 6px;
    padding: 12px;
    background: #fbfcfe;
    overflow: hidden;
}
.spec-row {
    display: grid;
    gap: 8px;
    align-items: center;
    margin-bottom: 10px;
}
.image-row {
    grid-template-columns: minmax(150px, 1.1fr) 108px 76px 150px minmax(220px, 1.4fr) 42px;
}
.video-row {
    grid-template-columns: minmax(150px, 1.1fr) 108px 120px 150px minmax(220px, 1.4fr) 42px;
}
.spec-row :deep(.el-input-number) {
    width: 100%;
}
.spec-row :deep(.el-button) {
    padding-left: 0;
    padding-right: 0;
}
.spec-row-desc {
    color: #596273;
}
.preset-actions {
    display: flex;
    gap: 8px;
}
.advanced-collapse {
    border-top: 0;
    border-bottom: 0;
}
.status-item {
    margin-top: 12px;
}
@media (max-width: 1280px) {
    .platform-expand {
        grid-template-columns: 1fr;
    }
    .spec-row {
        grid-template-columns: 1fr 110px;
    }
    .image-row,
    .video-row {
        grid-template-columns: 1fr 110px;
    }
}
</style>
