<template>
    <div class="generation-task-page image-task-page">
        <section class="task-intro">
            <div class="task-intro__mark"><span></span><span></span><span></span></div>
            <div>
                <p class="task-intro__eyebrow">IMAGE PIPELINE</p>
                <h2>图片生成记录</h2>
                <p>追踪 Skill 解析、模型分配、套餐生成额度和图片结果回写。</p>
            </div>
            <div class="task-intro__flow">
                <span>Skill</span><i></i><span>场景</span><i></i><span>模型</span><i></i><span>结果</span>
            </div>
        </section>

        <el-card shadow="never" class="filter-card !border-none">
            <el-form inline>
                <el-form-item label="任务编号"><el-input v-model="formData.task_no" placeholder="输入任务编号" clearable /></el-form-item>
                <el-form-item label="中转任务 ID"><el-input v-model="formData.external_task_id" placeholder="输入真实任务 ID" clearable /></el-form-item>
                <el-form-item label="Skill"><el-input v-model="formData.skill_code" placeholder="如 main_image" clearable /></el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable class="w-[150px]" placeholder="请选择状态" style="width: 150px">
                        <el-option label="排队中" value="queued" />
                        <el-option label="处理中" value="processing" />
                        <el-option label="提交中" value="submitting" />
                        <el-option label="保存中" value="persisting" />
                        <el-option label="成功" value="succeeded" />
                        <el-option label="失败" value="failed" />
                        <el-option label="已取消" value="cancelled" />
                    </el-select>
                </el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="table-card !border-none mt-4">
            <div class="table-toolbar">
                <span>{{ selectedTaskIds.length ? `已选择 ${selectedTaskIds.length} 条任务` : '勾选任务后可批量删除' }}</span>
                <el-button type="danger" plain :disabled="!selectedTaskIds.length" v-perms="['app.ecom_design.generation_image/delete']" @click="handleBatchDelete">批量删除</el-button>
            </div>
            <el-table ref="tableRef" v-loading="pager.loading" :data="pager.lists" row-key="id" @selection-change="handleSelectionChange">
                <el-table-column type="selection" width="48" fixed="left" />
                <el-table-column label="任务" min-width="175">
                    <template #default="{ row }">
                        <div class="task-cell"><strong>{{ row.task_no }}</strong><span>{{ row.skill_code || row.task_type || '未记录 Skill' }}</span></div>
                    </template>
                </el-table-column>
                <el-table-column label="场景 / 模型" min-width="175">
                    <template #default="{ row }">
                        <div class="resolution-cell"><b>{{ sceneText(row.scene_code || row.task_type) }}</b><span>{{ row.model_code || '-' }}</span></div>
                    </template>
                </el-table-column>
                <el-table-column label="中转任务 ID" min-width="220" show-overflow-tooltip>
                    <template #default="{ row }">
                        <div v-if="row.external_task_id" class="external-task-cell">
                            <code>{{ row.external_task_id }}</code>
                        </div>
                        <span v-else class="external-task-empty">尚未取得</span>
                    </template>
                </el-table-column>
                <el-table-column label="使用接口" min-width="190" show-overflow-tooltip>
                    <template #default="{ row }">
                        <div v-if="row.interface_code" class="interface-cell">
                            <strong>{{ row.interface_name || '未命名接口' }}</strong>
                            <code>{{ row.interface_code }}</code>
                        </div>
                        <span v-else class="external-task-empty">未记录</span>
                    </template>
                </el-table-column>
                <el-table-column label="平台/规格" min-width="140">
                    <template #default="{ row }"><span>{{ row.platform_code || '通用' }}</span><small class="subtle-line">{{ row.spec_code || row.ratio || '-' }}</small></template>
                </el-table-column>
                <el-table-column label="数量" prop="generate_count" width="70" align="center" />
                <el-table-column label="状态" width="95">
                    <template #default="{ row }"><el-tag :type="statusType(row.status, row.phase)" effect="light">{{ statusText(row.status, row.phase) }}</el-tag></template>
                </el-table-column>
                <el-table-column label="创建时间" prop="create_time" min-width="155" />
                <el-table-column label="操作" width="120" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.generation_image/detail']" @click="openDetail(row)">详情</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.generation_image/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-drawer v-model="showDetail" title="图片生成任务详情" size="760px">
            <div class="detail-stack">
                <el-alert
                    :title="partialSummary || detail.result_summary || '等待任务执行'"
                    :description="isBillingManualReview ? '已保留结果，计费异常已转人工核对，不会自动退款或重复扣费' : isPartial ? (detail.fail_reason || '未完成部分已停止，已成功结果仍可查看和下载') : detail.status === 'failed' ? (detail.fail_reason || '任务未记录具体报错，请检查 Worker 运行日志') : ''"
                    :type="isBillingManualReview || isPartial ? 'warning' : detail.status === 'failed' ? 'error' : 'info'"
                    :closable="false"
                    show-icon
                />
                <el-descriptions :column="2" border>
                    <el-descriptions-item label="任务编号" :span="2">{{ detail.task_no || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="中转真实任务 ID" :span="2">
                        <div class="external-task-detail">
                            <code v-if="detail.external_task_id">{{ detail.external_task_id }}</code>
                            <span v-else>尚未取得（任务可能未成功提交或接口同步返回）</span>
                            <el-button v-if="detail.external_task_id" link type="primary" @click="copyExternalTaskId(detail.external_task_id)">复制</el-button>
                        </div>
                    </el-descriptions-item>
                    <el-descriptions-item label="Skill">{{ detail.skill_code || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="场景">{{ sceneText(detail.scene_code || detail.task_type) }}</el-descriptions-item>
                    <el-descriptions-item label="执行状态">{{ statusText(detail.status, detail.phase) }}</el-descriptions-item>
                    <el-descriptions-item label="执行阶段">{{ detail.phase || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="主模型">{{ detail.model_code || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="兜底模型">{{ detail.fallback_model_code || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="使用接口">
                        <div class="interface-detail">
                            <span>{{ detail.interface_name || (detail.interface_code ? '未命名接口' : '-') }}</span>
                            <code v-if="detail.interface_code">{{ detail.interface_code }}</code>
                        </div>
                    </el-descriptions-item>
                    <el-descriptions-item label="执行尝试">{{ attempts.length ? `第 ${detail.execution_attempt.attempt_no} 次 / 共 ${attempts.length} 次` : '未创建' }}</el-descriptions-item>
                    <el-descriptions-item label="AiKey 状态" :span="2">
                        <el-tag :type="snapshot.interface && snapshot.interface.configured ? 'success' : 'warning'">{{ snapshot.interface && snapshot.interface.configured ? '已配置' : '待配置' }}</el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item v-if="detail.status === 'failed' || detail.fail_reason" label="报错信息" :span="2">
                        <span class="failure-copy">{{ detail.fail_reason || '未记录具体报错' }}</span>
                    </el-descriptions-item>
                </el-descriptions>
                <div class="reference-panel">
                    <div class="result-panel__head"><strong>任务参考图</strong><span>{{ referenceImages.length }} 张</span></div>
                    <div v-if="referenceImages.length" class="reference-list">
                        <a v-for="(image, index) in referenceImages" :key="image" :href="image" target="_blank" rel="noopener noreferrer" class="reference-item">
                            <img :src="image" :alt="`任务参考图 ${index + 1}`" />
                            <span>参考图 {{ index + 1 }}</span>
                        </a>
                    </div>
                    <el-empty v-else description="该任务未提交参考图" :image-size="64" />
                </div>
                <div class="attempt-panel">
                    <div class="result-panel__head"><strong>中转执行记录</strong><span>{{ attempts.length }} 次</span></div>
                    <div v-if="attempts.length" class="attempt-list">
                        <div v-for="attempt in attempts" :key="attempt.id" class="attempt-item">
                            <div class="attempt-item__top">
                                <strong>第 {{ attempt.attempt_no }} 次 · {{ attempt.interface_name || attempt.interface_code || '未记录接口' }}</strong>
                                <el-tag size="small" :type="statusType(attempt.status)">{{ statusText(attempt.status) }}</el-tag>
                            </div>
                            <div class="attempt-item__id">
                                <code v-if="attempt.external_task_id">{{ attempt.external_task_id }}</code>
                                <span v-else>中转站未返回任务 ID</span>
                                <el-button v-if="attempt.external_task_id" link type="primary" @click="copyExternalTaskId(attempt.external_task_id)">复制</el-button>
                            </div>
                            <small>接口 {{ attempt.interface_code || '-' }} · 模型 {{ attempt.model_code || '-' }} · 模板 {{ attempt.template_code || '-' }}</small>
                            <p v-if="attempt.error_message">{{ attempt.error_code ? `[${attempt.error_code}] ` : '' }}{{ attempt.error_message }}</p>
                        </div>
                    </div>
                    <el-empty v-else description="尚未创建中转执行记录" :image-size="64" />
                </div>
                <div class="result-panel">
                    <div class="result-panel__head"><strong>生成结果</strong><span>{{ resultSummaryText }}</span></div>
                    <div v-if="results.length" class="result-gallery">
                        <section v-if="compositeResult" class="composite-result">
                            <div class="result-gallery__title">
                                <div><strong>拼接后的详情长图</strong><span>{{ resultDimensions(compositeResult) }}</span></div>
                                <el-tag size="small" type="success">最终长图</el-tag>
                            </div>
                            <a
                                v-if="safeFileUrl(compositeResult.file_url)"
                                :href="safeFileUrl(compositeResult.file_url)"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="composite-result__viewport"
                                title="点击查看原始长图"
                            >
                                <img :src="safeFileUrl(compositeResult.file_url)" alt="拼接后的详情长图" loading="lazy" />
                            </a>
                            <div v-else class="result-file-missing">长图文件地址不可用</div>
                            <div class="composite-result__actions">
                                <span>可在框内滚动查看整张长图样式</span>
                                <a v-if="safeFileUrl(compositeResult.file_url)" :href="safeFileUrl(compositeResult.file_url)" target="_blank" rel="noopener noreferrer">查看原图</a>
                            </div>
                        </section>
                        <section v-if="segmentResults.length" class="segment-results">
                            <div class="result-gallery__title">
                                <div><strong>详情分段图</strong><span>共 {{ segmentResults.length }} 张</span></div>
                            </div>
                            <div class="segment-result-grid">
                                <a
                                    v-for="(item, index) in segmentResults"
                                    :key="item.id"
                                    :href="safeFileUrl(item.file_url) || undefined"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="segment-result-card"
                                >
                                    <img v-if="safeFileUrl(item.file_url)" :src="safeFileUrl(item.file_url)" :alt="resultLabel(item, index)" loading="lazy" />
                                    <div v-else class="result-file-missing">文件不可用</div>
                                    <strong>{{ resultLabel(item, index) }}</strong>
                                    <span>{{ resultDimensions(item) }}</span>
                                </a>
                            </div>
                        </section>
                        <section v-if="otherResults.length" class="other-results">
                            <div v-for="(item, index) in otherResults" :key="item.id" class="result-item">
                                <span>{{ resultLabel(item, index) }}</span><el-tag size="small" :type="item.status === 'succeeded' ? 'success' : 'info'">{{ item.status }}</el-tag>
                                <a v-if="safeFileUrl(item.file_url)" :href="safeFileUrl(item.file_url)" target="_blank" rel="noopener noreferrer">查看文件</a>
                            </div>
                        </section>
                    </div>
                    <el-empty v-else description="暂未写入图片结果" :image-size="72" />
                </div>
            </div>
        </el-drawer>
    </div>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { generationImageDelete, generationImageDetail, generationImageLists } from '../../api/ecom_design'

const formData = reactive({ task_no: '', external_task_id: '', skill_code: '', status: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: generationImageLists, params: formData })
const tableRef = ref<any>()
const selectedRows = ref<any[]>([])
const selectedTaskIds = computed(() => selectedRows.value.map((row) => Number(row.id)).filter((id) => id > 0))
const showDetail = ref(false)
const detail = ref<any>({})
const sceneText = (code: string) => ({
    main_image: '主图生成', reference_clone: '参考仿制', detail_page: '详情长图',
    sku_image: 'SKU 换色', bg_replace: '背景替换', inpaint: '局部重绘',
    banner: 'Banner 生成', fashion_try_on: 'AI 换装', model_background: '模特换背景',
    pose_variation: '动作裂变', background_remove: '背景移除', long_image: '长图生成',
    size_chart: '尺码表生成', param_image: '参数图生成', ad_image: '广告图生成'
}[code] || code || '未记录场景')
const safeJson = (value: any) => { try { return typeof value === 'string' ? JSON.parse(value || '{}') : (value || {}) } catch { return {} } }
const safeFileUrl = (value) => {
    const raw = String(value ?? '').trim()
    if (!raw || raw.startsWith('//') || raw.includes('\\')) return ''

    try {
        const resolved = new URL(raw, `${window.location.origin}/`)
        const hasScheme = /^[a-z][a-z\d+.-]*:/i.test(raw)
        if (resolved.username || resolved.password) return ''
        if (hasScheme) return ['http:', 'https:'].includes(resolved.protocol) ? resolved.href : ''
        if (resolved.origin !== window.location.origin) return ''
        return `${resolved.pathname}${resolved.search}${resolved.hash}`
    } catch {
        return ''
    }
}
const snapshot = computed(() => safeJson(detail.value.execution_snapshot))
const results = computed(() => Array.isArray(detail.value.results) ? detail.value.results : [])
const resultRole = (item: any) => String(item?.role || safeJson(item?.placeholder_meta).role || '')
const compositeResult = computed(() => results.value.find((item: any) => resultRole(item) === 'composite'))
const segmentResults = computed(() => results.value
    .filter((item: any) => resultRole(item) === 'segment')
    .sort((left: any, right: any) => Number(left.segment_index || 0) - Number(right.segment_index || 0)))
const otherResults = computed(() => results.value.filter((item: any) => !['composite', 'segment'].includes(resultRole(item))))
const resultSummaryText = computed(() => compositeResult.value
    ? `1 张长图 + ${segmentResults.value.length} 张分段图`
    : `${results.value.length} 项`)
const resultDimensions = (item: any) => Number(item?.width || 0) > 0 && Number(item?.height || 0) > 0
    ? `${Number(item.width).toLocaleString()} × ${Number(item.height).toLocaleString()}`
    : '尺寸未记录'
const resultLabel = (item: any, index: number) => {
    if (resultRole(item) === 'composite') return '拼接后的详情长图'
    if (resultRole(item) === 'segment') return item.segment_name || `分段图 ${Number(item.segment_index ?? index) + 1}`
    return item.result_type === 'image' ? `生成图片 ${index + 1}` : (item.result_type || `结果 ${index + 1}`)
}
const isPartial = computed(() => ['partial_failed', 'partial_cancelled'].includes(String(detail.value.phase || '')))
const isBillingManualReview = computed(() => String(detail.value.phase || '') === 'billing_manual_review')
const preservedCount = computed(() => results.value.filter((item: any) => item.status !== 'failed' && Boolean(safeFileUrl(item.file_url))).length)
const partialSummary = computed(() => isPartial.value
    ? `已保留 ${preservedCount.value}/${Math.max(preservedCount.value, Number(detail.value.generate_count || 1))} 张，按实际成功张数结算`
    : '')
const attempts = computed(() => Array.isArray(detail.value.execution_attempts) ? detail.value.execution_attempts : [])
const referenceImages = computed(() => Array.isArray(detail.value.reference_images) ? detail.value.reference_images.map(safeFileUrl).filter(Boolean) : [])
const statusText = (status: string, phase = '') => phase === 'partial_failed'
    ? '部分完成'
    : phase === 'partial_cancelled'
        ? '部分完成并取消'
        : phase === 'billing_manual_review'
            ? '计费待核对'
        : ({ queued: '排队中', submitting: '提交中', processing: '处理中', persisting: '保存中', succeeded: '成功', failed: '失败', cancelled: '已取消' }[status] || status || '未知')
const statusType = (status: string, phase = '') => ['partial_failed', 'partial_cancelled', 'billing_manual_review'].includes(phase)
    ? 'warning'
    : ({ queued: 'info', submitting: 'warning', processing: 'warning', persisting: 'warning', succeeded: 'success', failed: 'danger', cancelled: 'info' }[status] || 'info')
const copyExternalTaskId = async (value: string) => { try { await navigator.clipboard.writeText(value); feedback.msgSuccess('中转任务 ID 已复制') } catch { feedback.msgError('复制失败，请手动选择任务 ID') } }
const openDetail = async (row: any) => { detail.value = await generationImageDetail({ id: row.id }); showDetail.value = true }
const clearSelection = () => { selectedRows.value = []; tableRef.value?.clearSelection() }
const handleSelectionChange = (rows: any[]) => { selectedRows.value = rows }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除这条图片生成记录吗？'); await generationImageDelete({ id: [id] }); feedback.msgSuccess('删除成功'); clearSelection(); getLists() }
const handleBatchDelete = async () => {
    const ids = [...selectedTaskIds.value]
    if (!ids.length) return feedback.msgWarning('请先勾选要删除的图片任务')
    await feedback.confirm(`确定批量删除已选择的 ${ids.length} 条图片任务吗？`)
    await generationImageDelete({ id: ids })
    feedback.msgSuccess(`已删除 ${ids.length} 条图片任务`)
    clearSelection()
    getLists()
}
onMounted(getLists)
</script>

<style scoped>
.generation-task-page { --task-accent: #315efb; --task-soft: #eef3ff; }
.task-intro { display: grid; grid-template-columns: 46px minmax(300px, 1fr) auto; align-items: center; gap: 18px; padding: 22px 24px; border: 1px solid #e7eaf0; border-radius: 10px; background: #fff; }
.task-intro__mark { display: grid; gap: 5px; width: 42px; height: 42px; padding: 10px; border-radius: 9px; background: var(--task-soft); }
.task-intro__mark span { display: block; height: 3px; border-radius: 9px; background: var(--task-accent); }
.task-intro__mark span:nth-child(2) { width: 72%; }.task-intro__mark span:nth-child(3) { width: 42%; }
.task-intro__eyebrow { margin: 0 0 2px; color: var(--task-accent); font-size: 11px; font-weight: 700; letter-spacing: .14em; }
.task-intro h2 { margin: 0; color: #20242c; font-size: 20px; }.task-intro p:last-child { margin: 6px 0 0; color: #7a8394; font-size: 13px; }
.task-intro__flow { display: flex; align-items: center; gap: 8px; color: #5f6878; font-size: 12px; }.task-intro__flow span { padding: 6px 9px; border-radius: 5px; background: #f6f7f9; }.task-intro__flow i { width: 14px; height: 1px; background: #cdd3dd; }
.filter-card { margin-top: 16px; }.table-card :deep(.el-card__body) { padding-top: 12px; }.table-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; color: #8991a0; font-size: 12px; }
.task-cell,.resolution-cell { display: flex; flex-direction: column; gap: 4px; }.task-cell strong { color: #232832; font-weight: 600; }.task-cell span,.resolution-cell span,.subtle-line { color: #8991a0; font-size: 12px; }.resolution-cell b { color: #485163; font-weight: 600; }
.external-task-cell { display: flex; min-width: 0; flex-direction: column; gap: 4px; }.external-task-cell code,.external-task-detail code,.attempt-item__id code,.interface-cell code,.interface-detail code { color: #315efb; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; word-break: break-all; }.external-task-empty,.external-task-detail span { color: #8991a0; font-size: 12px; }.external-task-detail,.attempt-item__id { display: flex; min-width: 0; align-items: center; gap: 8px; }.interface-cell,.interface-detail { display: flex; min-width: 0; flex-direction: column; gap: 4px; }.interface-cell strong,.interface-detail span { color: #485163; font-size: 13px; font-weight: 600; }.attempt-panel { overflow: hidden; border: 1px solid #e7eaf0; border-radius: 8px; }.attempt-list { padding: 6px 15px; }.attempt-item { display: grid; gap: 6px; padding: 12px 0; border-bottom: 1px solid #eef0f3; }.attempt-item:last-child { border-bottom: 0; }.attempt-item__top { display: flex; align-items: center; justify-content: space-between; gap: 12px; }.attempt-item__top strong { color: #485163; font-size: 13px; }.attempt-item small { color: #8991a0; }.attempt-item p { margin: 0; color: #d92d20; font-size: 12px; line-height: 1.6; word-break: break-word; }
.subtle-line { display: block; margin-top: 3px; }.credit-number { color: #c47b16; font-weight: 700; font-variant-numeric: tabular-nums; }
.detail-stack { display: grid; gap: 18px; }.result-panel,.reference-panel { border: 1px solid #e7eaf0; border-radius: 8px; overflow: hidden; }.result-panel__head { display: flex; justify-content: space-between; padding: 13px 15px; background: #f8f9fb; }.result-panel__head span { color: #8a92a1; font-size: 12px; }.result-gallery { display: grid; gap: 18px; padding: 15px; }.result-gallery__title { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }.result-gallery__title > div { display: grid; gap: 3px; }.result-gallery__title strong { color: #303746; font-size: 14px; }.result-gallery__title span { color: #8a92a1; font-size: 12px; }.composite-result,.segment-results { display: grid; gap: 12px; }.composite-result__viewport { display: block; max-height: 560px; overflow: auto; border: 1px solid #dfe4ec; border-radius: 8px; background: #f5f7fa; scrollbar-gutter: stable; }.composite-result__viewport img { display: block; width: 100%; height: auto; }.composite-result__actions { display: flex; align-items: center; justify-content: space-between; gap: 12px; color: #8a92a1; font-size: 12px; }.composite-result__actions a,.result-item a { color: var(--task-accent); }.segment-result-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }.segment-result-card { display: grid; min-width: 0; gap: 6px; border: 1px solid #e7eaf0; border-radius: 8px; padding: 8px; color: #596273; text-decoration: none; }.segment-result-card img { width: 100%; aspect-ratio: 4 / 3; border-radius: 6px; object-fit: cover; background: #f4f6f8; }.segment-result-card strong { overflow: hidden; color: #485163; font-size: 13px; text-overflow: ellipsis; white-space: nowrap; }.segment-result-card span { color: #8a92a1; font-size: 12px; }.other-results { border-top: 1px solid #eef0f3; }.result-item { display: flex; align-items: center; gap: 10px; padding: 10px 0; border-bottom: 1px solid #eef0f3; }.result-item:last-child { border-bottom: 0; }.result-item a { margin-left: auto; }.result-file-missing { display: grid; min-height: 92px; place-items: center; color: #9aa2af; background: #f5f7fa; }.reference-list { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; padding: 14px; }.reference-item { display: grid; gap: 6px; color: #596273; font-size: 12px; text-decoration: none; }.reference-item img { width: 100%; aspect-ratio: 1; border: 1px solid #e7eaf0; border-radius: 7px; object-fit: cover; background: #f4f6f8; }
.failure-copy { color: #d92d20; line-height: 1.65; white-space: pre-wrap; word-break: break-word; }
@media (max-width: 980px) { .task-intro { grid-template-columns: 42px 1fr; }.task-intro__flow { grid-column: 1 / -1; }.task-intro__flow i { flex: 1; }.segment-result-grid { grid-template-columns: 1fr; } }
</style>
