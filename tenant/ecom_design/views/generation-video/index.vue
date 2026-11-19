<template>
    <div class="generation-task-page video-task-page">
        <section class="task-intro">
            <div class="task-intro__mark"><span></span><span></span><span></span></div>
            <div>
                <p class="task-intro__eyebrow">VIDEO PIPELINE</p>
                <h2>视频生成记录</h2>
                <p>集中查看视频 Skill、时长规格、模型路由和结果状态；长耗时任务后续由异步执行器持续回写。</p>
            </div>
            <div class="task-intro__flow"><span>Skill</span><i></i><span>场景</span><i></i><span>视频模型</span><i></i><span>结果</span></div>
        </section>

        <el-card shadow="never" class="filter-card !border-none">
            <el-form inline>
                <el-form-item label="任务编号"><el-input v-model="formData.task_no" placeholder="输入任务编号" clearable /></el-form-item>
                <el-form-item label="中转任务 ID"><el-input v-model="formData.external_task_id" placeholder="输入真实任务 ID" clearable /></el-form-item>
                <el-form-item label="Skill"><el-input v-model="formData.skill_code" placeholder="如 product_video" clearable /></el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable class="w-[150px]" placeholder="请选择状态" style="width: 150px">
                        <el-option label="排队中" value="queued" /><el-option label="提交中" value="submitting" /><el-option label="处理中" value="processing" /><el-option label="保存中" value="persisting" /><el-option label="成功" value="succeeded" /><el-option label="失败" value="failed" /><el-option label="已取消" value="cancelled" />
                    </el-select>
                </el-form-item>
                <el-form-item><el-button type="primary" @click="resetPage">查询</el-button><el-button @click="resetParams">重置</el-button></el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="table-card !border-none mt-4">
            <div class="table-toolbar">
                <span>{{ selectedTaskIds.length ? `已选择 ${selectedTaskIds.length} 条任务` : '勾选任务后可批量删除' }}</span>
                <el-button type="danger" plain :disabled="!selectedTaskIds.length" v-perms="['app.ecom_design.generation_video/delete']" @click="handleBatchDelete">批量删除</el-button>
            </div>
            <el-table ref="tableRef" v-loading="pager.loading" :data="pager.lists" row-key="id" @selection-change="handleSelectionChange">
                <el-table-column type="selection" width="48" fixed="left" />
                <el-table-column label="任务" min-width="175"><template #default="{ row }"><div class="task-cell"><strong>{{ row.task_no }}</strong><span>{{ row.skill_code || row.task_type || '未记录 Skill' }}</span></div></template></el-table-column>
                <el-table-column label="场景 / 模型" min-width="175"><template #default="{ row }"><div class="resolution-cell"><b>{{ sceneText(row.scene_code || row.task_type) }}</b><span>{{ row.model_code || '-' }}</span></div></template></el-table-column>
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
                <el-table-column label="平台/规格" min-width="140"><template #default="{ row }"><span>{{ row.platform_code || '通用' }}</span><small class="subtle-line">{{ row.video_style_code || row.ratio || '-' }}</small></template></el-table-column>
                <el-table-column label="数量" prop="generate_count" width="70" align="center" />
                <el-table-column label="状态" width="95"><template #default="{ row }"><el-tag :type="statusType(row.status)" effect="light">{{ statusText(row.status) }}</el-tag></template></el-table-column>
                <el-table-column label="创建时间" prop="create_time" min-width="155" />
                <el-table-column label="操作" width="120" fixed="right"><template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.generation_video/detail']" @click="openDetail(row)">详情</el-button><el-button link type="danger" v-perms="['app.ecom_design.generation_video/delete']" @click="handleDelete(row.id)">删除</el-button></template></el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-drawer v-model="showDetail" title="视频生成任务详情" size="620px">
            <div class="detail-stack">
                <el-alert
                    :title="detail.result_summary || '等待任务执行'"
                    :description="detail.status === 'failed' ? (detail.fail_reason || '任务未记录具体报错，请检查 Worker 运行日志') : ''"
                    :type="detail.status === 'failed' ? 'error' : 'warning'"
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
                    <el-descriptions-item label="Skill">{{ detail.skill_code || '-' }}</el-descriptions-item><el-descriptions-item label="场景">{{ sceneText(detail.scene_code || detail.task_type) }}</el-descriptions-item>
                    <el-descriptions-item label="执行状态">{{ statusText(detail.status) }}</el-descriptions-item><el-descriptions-item label="执行阶段">{{ detail.phase || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="主模型">{{ detail.model_code || '-' }}</el-descriptions-item><el-descriptions-item label="兜底模型">{{ detail.fallback_model_code || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="使用接口">
                        <div class="interface-detail">
                            <span>{{ detail.interface_name || (detail.interface_code ? '未命名接口' : '-') }}</span>
                            <code v-if="detail.interface_code">{{ detail.interface_code }}</code>
                        </div>
                    </el-descriptions-item>
                    <el-descriptions-item label="执行尝试">{{ attempts.length ? `第 ${detail.execution_attempt.attempt_no} 次 / 共 ${attempts.length} 次` : '未创建' }}</el-descriptions-item>
                    <el-descriptions-item label="AiKey 状态" :span="2"><el-tag :type="snapshot.interface && snapshot.interface.configured ? 'success' : 'warning'">{{ snapshot.interface && snapshot.interface.configured ? '已配置' : '待配置' }}</el-tag></el-descriptions-item>
                    <el-descriptions-item v-if="detail.status === 'failed' || detail.fail_reason" label="报错信息" :span="2"><span class="failure-copy">{{ detail.fail_reason || '未记录具体报错' }}</span></el-descriptions-item>
                </el-descriptions>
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
                    <div class="result-panel__head"><strong>视频结果</strong><span>{{ results.length }} 项</span></div>
                    <div v-if="results.length" class="result-list"><div v-for="item in results" :key="item.id" class="result-item"><img v-if="safeFileUrl(item.thumb_url)" :src="safeFileUrl(item.thumb_url)" class="video-cover" alt="FFmpeg 视频封面" /><div v-else class="video-cover cover-placeholder"><span>{{ item.cover_status === 'failed' ? '封面失败' : '封面处理中' }}</span></div><div class="result-meta"><span>{{ item.duration ? item.duration + ' 秒' : (item.result_type || 'video') }}</span><small v-if="item.cover_status === 'failed'">{{ item.cover_error || 'FFmpeg 封面生成失败' }}</small></div><el-tag size="small" :type="item.status === 'succeeded' ? 'success' : 'info'">{{ item.status }}</el-tag><a v-if="safeFileUrl(item.file_url)" :href="safeFileUrl(item.file_url)" target="_blank" rel="noopener noreferrer">查看视频</a></div></div>
                    <el-empty v-else description="暂未写入视频结果" :image-size="72" />
                </div>
            </div>
        </el-drawer>
    </div>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { generationVideoDelete, generationVideoDetail, generationVideoLists } from '../../api/ecom_design'
const formData = reactive({ task_no: '', external_task_id: '', skill_code: '', status: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: generationVideoLists, params: formData })
const tableRef = ref<any>()
const selectedRows = ref<any[]>([])
const selectedTaskIds = computed(() => selectedRows.value.map((row) => Number(row.id)).filter((id) => id > 0))
const showDetail = ref(false)
const detail = ref<any>({})
const sceneText = (code: string) => ({ product_video: '产品短视频', viral_video_remix: '爆款视频复刻' }[code] || code || '未记录场景')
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
const attempts = computed(() => Array.isArray(detail.value.execution_attempts) ? detail.value.execution_attempts : [])
const statusText = (status: string) => ({ queued: '排队中', submitting: '提交中', processing: '处理中', persisting: '保存中', succeeded: '成功', failed: '失败', cancelled: '已取消' }[status] || status || '未知')
const statusType = (status: string) => ({ queued: 'info', submitting: 'warning', processing: 'warning', persisting: 'warning', succeeded: 'success', failed: 'danger', cancelled: 'info' }[status] || 'info')
const copyExternalTaskId = async (value: string) => { try { await navigator.clipboard.writeText(value); feedback.msgSuccess('中转任务 ID 已复制') } catch { feedback.msgError('复制失败，请手动选择任务 ID') } }
const openDetail = async (row: any) => { detail.value = await generationVideoDetail({ id: row.id }); showDetail.value = true }
const clearSelection = () => { selectedRows.value = []; tableRef.value?.clearSelection() }
const handleSelectionChange = (rows: any[]) => { selectedRows.value = rows }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除这条视频生成记录吗？'); await generationVideoDelete({ id: [id] }); feedback.msgSuccess('删除成功'); clearSelection(); getLists() }
const handleBatchDelete = async () => {
    const ids = [...selectedTaskIds.value]
    if (!ids.length) return feedback.msgWarning('请先勾选要删除的视频任务')
    await feedback.confirm(`确定批量删除已选择的 ${ids.length} 条视频任务吗？`)
    await generationVideoDelete({ id: ids })
    feedback.msgSuccess(`已删除 ${ids.length} 条视频任务`)
    clearSelection()
    getLists()
}
onMounted(getLists)
</script>

<style scoped>
.generation-task-page { --task-accent: #d97706; --task-soft: #fff4df; }
.task-intro { display: grid; grid-template-columns: 46px minmax(300px, 1fr) auto; align-items: center; gap: 18px; padding: 22px 24px; border: 1px solid #e7eaf0; border-radius: 10px; background: #fff; }
.task-intro__mark { display: grid; grid-template-columns: repeat(3, 1fr); align-items: end; gap: 4px; width: 42px; height: 42px; padding: 10px; border-radius: 9px; background: var(--task-soft); }.task-intro__mark span { display: block; height: 50%; border-radius: 3px; background: var(--task-accent); }.task-intro__mark span:nth-child(2) { height: 100%; }.task-intro__mark span:nth-child(3) { height: 72%; }
.task-intro__eyebrow { margin: 0 0 2px; color: var(--task-accent); font-size: 11px; font-weight: 700; letter-spacing: .14em; }.task-intro h2 { margin: 0; color: #20242c; font-size: 20px; }.task-intro p:last-child { margin: 6px 0 0; color: #7a8394; font-size: 13px; }
.task-intro__flow { display: flex; align-items: center; gap: 8px; color: #5f6878; font-size: 12px; }.task-intro__flow span { padding: 6px 9px; border-radius: 5px; background: #f6f7f9; }.task-intro__flow i { width: 14px; height: 1px; background: #cdd3dd; }
.filter-card { margin-top: 16px; }.table-card :deep(.el-card__body) { padding-top: 12px; }.table-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; color: #8991a0; font-size: 12px; }.task-cell,.resolution-cell { display: flex; flex-direction: column; gap: 4px; }.task-cell strong { color: #232832; font-weight: 600; }.task-cell span,.resolution-cell span,.subtle-line { color: #8991a0; font-size: 12px; }.resolution-cell b { color: #485163; font-weight: 600; }.subtle-line { display: block; margin-top: 3px; }
.external-task-cell { display: flex; min-width: 0; flex-direction: column; gap: 4px; }.external-task-cell code,.external-task-detail code,.attempt-item__id code,.interface-cell code,.interface-detail code { color: var(--task-accent); font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; word-break: break-all; }.external-task-empty,.external-task-detail span { color: #8991a0; font-size: 12px; }.external-task-detail,.attempt-item__id { display: flex; min-width: 0; align-items: center; gap: 8px; }.interface-cell,.interface-detail { display: flex; min-width: 0; flex-direction: column; gap: 4px; }.interface-cell strong,.interface-detail span { color: #485163; font-size: 13px; font-weight: 600; }.attempt-panel { overflow: hidden; border: 1px solid #e7eaf0; border-radius: 8px; }.attempt-list { padding: 6px 15px; }.attempt-item { display: grid; gap: 6px; padding: 12px 0; border-bottom: 1px solid #eef0f3; }.attempt-item:last-child { border-bottom: 0; }.attempt-item__top { display: flex; align-items: center; justify-content: space-between; gap: 12px; }.attempt-item__top strong { color: #485163; font-size: 13px; }.attempt-item small { color: #8991a0; }.attempt-item p { margin: 0; color: #d92d20; font-size: 12px; line-height: 1.6; word-break: break-word; }
.credit-number { color: #c56e00; font-weight: 700; font-variant-numeric: tabular-nums; }.detail-stack { display: grid; gap: 18px; }.result-panel { border: 1px solid #e7eaf0; border-radius: 8px; overflow: hidden; }.result-panel__head { display: flex; justify-content: space-between; padding: 13px 15px; background: #f8f9fb; }.result-panel__head span { color: #8a92a1; font-size: 12px; }.result-list { padding: 8px 15px; }.result-item { display: flex; align-items: center; gap: 10px; padding: 10px 0; border-bottom: 1px solid #eef0f3; }.result-item:last-child { border-bottom: 0; }.result-item a { margin-left: auto; color: var(--task-accent); }
.failure-copy { color: #d92d20; line-height: 1.65; white-space: pre-wrap; word-break: break-word; }
.video-cover { width: 96px; height: 64px; border-radius: 6px; object-fit: cover; background: #f1f3f6; }.cover-placeholder { display: flex; align-items: center; justify-content: center; color: #8a92a1; font-size: 12px; }.result-meta { display: flex; min-width: 0; flex-direction: column; gap: 4px; }.result-meta small { max-width: 230px; color: #d46b08; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
@media (max-width: 980px) { .task-intro { grid-template-columns: 42px 1fr; }.task-intro__flow { grid-column: 1 / -1; }.task-intro__flow i { flex: 1; } }
</style>
