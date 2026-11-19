<template>
    <div class="analysis-task-page">
        <section class="task-intro">
            <div class="task-intro__mark"><span></span><span></span><span></span></div>
            <div>
                <p class="task-intro__eyebrow">ANALYSIS PIPELINE</p>
                <h2>分析任务记录</h2>
                <p>集中查看视觉分析、评分规则和诊断结果；分析完成后可从详情中核对输入、评分与优化建议。</p>
            </div>
            <div class="task-intro__flow">
                <span>分析 Skill</span><i></i><span>评分规则</span><i></i><span>视觉诊断</span><i></i><span>报告</span>
            </div>
        </section>

        <el-card shadow="never" class="filter-card !border-none">
            <el-form inline>
                <el-form-item label="任务编号"><el-input v-model="formData.task_no" placeholder="输入任务编号" clearable /></el-form-item>
                <el-form-item label="中转任务 ID"><el-input v-model="formData.external_task_id" placeholder="输入真实任务 ID" clearable /></el-form-item>
                <el-form-item label="任务类型">
                    <el-select v-model="formData.task_type" clearable placeholder="请选择任务类型" style="width: 180px">
                        <el-option label="参考仿制" value="reference_clone" />
                        <el-option label="主图预测" value="main_image_predict" />
                        <el-option label="详情页分析" value="detail_page_analyze" />
                        <el-option label="店铺图片分析" value="store_image_analyze" />
                    </el-select>
                </el-form-item>
                <el-form-item label="状态">
                    <el-select v-model="formData.status" clearable placeholder="请选择状态" style="width: 150px">
                        <el-option label="排队中" value="queued" />
                        <el-option label="提交中" value="submitting" />
                        <el-option label="处理中" value="processing" />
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
                <el-button type="danger" plain :disabled="!selectedTaskIds.length" v-perms="['app.ecom_design.analysis_task/delete']" @click="handleBatchDelete">批量删除</el-button>
            </div>
            <el-table ref="tableRef" v-loading="pager.loading" :data="pager.lists" row-key="id" @selection-change="handleSelectionChange">
                <el-table-column type="selection" width="48" fixed="left" />
                <el-table-column label="任务" min-width="190">
                    <template #default="{ row }">
                        <div class="task-cell"><strong>{{ row.task_no || '-' }}</strong><span>{{ taskTypeText(row.task_type) }}</span></div>
                    </template>
                </el-table-column>
                <el-table-column label="分析来源" min-width="140">
                    <template #default="{ row }">
                        <div class="resolution-cell"><b>{{ sourceText(row.source_type) }}</b><span>{{ row.platform_code || '通用平台' }}</span></div>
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
                <el-table-column label="评分规则" prop="score_rule_code" min-width="190">
                    <template #default="{ row }"><span class="rule-code">{{ row.score_rule_code || '未绑定评分规则' }}</span></template>
                </el-table-column>
                <el-table-column label="状态" width="100">
                    <template #default="{ row }"><el-tag :type="statusType(row.status)" effect="light">{{ statusText(row.status) }}</el-tag></template>
                </el-table-column>
                <el-table-column label="失败原因" prop="fail_reason" min-width="190" show-overflow-tooltip>
                    <template #default="{ row }"><span :class="row.fail_reason ? 'failure-copy' : 'muted-copy'">{{ row.fail_reason || '-' }}</span></template>
                </el-table-column>
                <el-table-column label="创建时间" prop="create_time" min-width="155" />
                <el-table-column label="操作" width="220" fixed="right">
                    <template #default="{ row }">
                        <el-button v-if="row.status === 'succeeded'" link type="success" v-perms="['app.ecom_design.analysis_task/detail']" @click="openVisualReport(row)">可视化报告</el-button>
                        <el-button link type="primary" v-perms="['app.ecom_design.analysis_task/detail']" @click="openDetail(row)">技术详情</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.analysis_task/delete']" @click="handleDelete(row.id)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-drawer v-model="showDetail" title="分析任务详情" size="620px">
            <div class="detail-stack">
                <el-alert :title="detail.fail_reason || statusSummary" :type="detail.status === 'failed' ? 'error' : 'info'" :closable="false" show-icon />
                <el-button v-if="detail.status === 'succeeded' && detail.result" type="success" plain @click="showReport = true">查看可视化评分报告</el-button>
                <el-descriptions :column="2" border>
                    <el-descriptions-item label="任务编号" :span="2">{{ detail.task_no || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="中转真实任务 ID" :span="2">
                        <div class="external-task-detail">
                            <code v-if="detail.external_task_id">{{ detail.external_task_id }}</code>
                            <span v-else>尚未取得（任务可能未成功提交或接口同步返回）</span>
                            <el-button v-if="detail.external_task_id" link type="primary" @click="copyExternalTaskId(detail.external_task_id)">复制</el-button>
                        </div>
                    </el-descriptions-item>
                    <el-descriptions-item label="任务类型">{{ taskTypeText(detail.task_type) }}</el-descriptions-item>
                    <el-descriptions-item label="状态">{{ statusText(detail.status) }}</el-descriptions-item>
                    <el-descriptions-item label="来源">{{ sourceText(detail.source_type) }}</el-descriptions-item>
                    <el-descriptions-item label="平台">{{ detail.platform_code || '通用平台' }}</el-descriptions-item>
                    <el-descriptions-item label="评分规则" :span="2">{{ detail.score_rule_code || '未绑定评分规则' }}</el-descriptions-item>
                    <el-descriptions-item label="使用接口">
                        <div class="interface-detail">
                            <span>{{ detail.interface_name || (detail.interface_code ? '未命名接口' : '-') }}</span>
                            <code v-if="detail.interface_code">{{ detail.interface_code }}</code>
                        </div>
                    </el-descriptions-item>
                    <el-descriptions-item label="执行尝试">{{ attempts.length ? `第 ${detail.execution_attempt.attempt_no} 次 / 共 ${attempts.length} 次` : '未创建' }}</el-descriptions-item>
                </el-descriptions>
                <div class="attempt-panel">
                    <div class="attempt-panel__head"><strong>中转执行记录</strong><span>{{ attempts.length }} 次</span></div>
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
                <div class="detail-json">
                    <div class="detail-json__head"><strong>完整任务数据</strong><span>用于排查分析链路</span></div>
                    <pre>{{ detailText }}</pre>
                </div>
            </div>
        </el-drawer>

        <el-dialog v-model="showReport" title="页面分析可视化报告" width="92%" top="4vh" class="analysis-report-dialog" destroy-on-close>
            <div v-loading="reportLoading" class="visual-report">
                <template v-if="reportView.hasReport">
                    <section class="report-overview" :class="{ 'is-untrusted': !reportView.trusted }">
                        <div class="report-score">
                            <strong>{{ reportView.scoreText }}</strong>
                            <span>{{ reportView.trusted ? `/ ${reportView.configuredTotal}` : '未校验' }}</span>
                        </div>
                        <div class="report-overview__copy">
                            <span>{{ reportView.trusted ? 'SERVER-CALCULATED SCORE' : reportView.untrustedEyebrow }}</span>
                            <h2>{{ reportView.trusted ? '任务评分口径已由服务端校准' : reportView.untrustedTitle }}</h2>
                            <p>{{ reportView.notice }}</p>
                            <div><b>{{ detail.task_no || '-' }}</b><i></i><b>{{ detail.score_rule_code || '未记录评分规则' }}</b><i></i><b>{{ sourceText(detail.source_type) }}</b><template v-if="reportView.ruleResolvedAt"><i></i><b>口径锁定于 {{ reportView.ruleResolvedAt }}</b></template></div>
                        </div>
                        <div v-if="reportSourceUrl" class="report-source">
                            <el-image :src="reportSourceUrl" fit="cover" :preview-src-list="[reportSourceUrl]" preview-teleported />
                            <span>分析原图</span>
                        </div>
                    </section>

                    <el-alert v-if="!reportView.trusted" class="report-warning" type="warning" :closable="false" show-icon :title="reportView.warning" />

                    <div class="report-toolbar">
                        <div class="report-switch" role="tablist" aria-label="报告内容分区">
                            <button v-for="item in reportSections" :key="item.value" type="button" :class="{ 'is-active': activeReportSection === item.value }" @click="activeReportSection = item.value">{{ item.label }}</button>
                        </div>
                        <el-button type="primary" plain :loading="exportingReport" @click="saveReportImage">保存报告图片</el-button>
                    </div>

                    <section v-show="activeReportSection === 'evidence'" class="report-section">
                        <div class="report-section__head"><div><span>DIMENSION EVIDENCE</span><h3>评分维度与判断依据</h3></div><b>{{ reportView.dimensions.length }} 个维度</b></div>
                        <div v-if="reportView.dimensions.length" class="dimension-report-grid">
                            <article v-for="item in reportView.dimensions" :key="item.code || item.name">
                                <div><strong>{{ item.name }}</strong><span>{{ reportView.trusted ? `${item.score} / ${item.weight}` : '原始值未校准' }}</span></div>
                                <div v-if="reportView.trusted" class="dimension-score-track"><i :style="{ width: `${dimensionPercent(item)}%` }" /></div>
                                <p v-if="item.judgment">{{ item.judgment }}</p>
                                <small v-if="item.evidence.length">可见依据：{{ item.evidence.join('；') }}</small>
                                <small v-else class="is-missing">未返回可定位证据</small>
                            </article>
                        </div>
                        <el-empty v-else description="报告未返回可用维度" :image-size="72" />
                    </section>

                    <div v-show="activeReportSection === 'structure'" class="report-split">
                        <section class="report-section">
                            <div class="report-section__head"><div><span>PAGE ANATOMY</span><h3>页面结构识别</h3></div><b>{{ reportView.structures.length }} 个节点</b></div>
                            <ol v-if="reportView.structures.length" class="structure-report-list">
                                <li v-for="(item, index) in reportView.structures" :key="`${index}-${item.title}`"><span>{{ String(index + 1).padStart(2, '0') }}</span><div><strong>{{ item.title }}</strong><p v-if="item.evidence">可见：{{ item.evidence }}</p><small v-if="item.assessment">{{ item.assessment }}</small></div></li>
                            </ol>
                            <el-empty v-else description="未识别页面结构" :image-size="64" />
                        </section>
                        <section class="report-section">
                            <div class="report-section__head"><div><span>VISIBLE RISKS</span><h3>风险与观察边界</h3></div><b>{{ reportView.risks.length }} 项</b></div>
                            <ul v-if="reportView.risks.length" class="risk-report-list">
                                <li v-for="(item, index) in reportView.risks" :key="`${index}-${item.issue}`"><i></i><div><strong>{{ item.issue }}</strong><p v-if="item.evidence">依据：{{ item.evidence }}</p></div></li>
                            </ul>
                            <el-empty v-else description="未返回明确风险" :image-size="64" />
                        </section>
                    </div>

                    <section v-show="activeReportSection === 'actions'" class="report-section">
                        <div class="report-section__head"><div><span>EVIDENCE TO ACTION</span><h3>优化行动清单</h3></div><b>{{ reportView.actions.length }} 项</b></div>
                        <div v-if="reportView.actions.length" class="action-report-grid">
                            <article v-for="(item, index) in reportView.actions" :key="`${item.priority}-${index}`">
                                <div class="action-report-card__head"><span>P{{ item.priority || index + 1 }}</span><strong>{{ item.title || '优化动作' }}</strong><el-tag v-if="item.requiresVerification" size="small" type="warning" effect="plain">需要核实</el-tag></div>
                                <dl><template v-if="item.issue"><dt>问题</dt><dd>{{ item.issue }}</dd></template><dt>行动</dt><dd class="is-action">{{ item.action }}</dd><template v-if="item.evidence"><dt>可见依据</dt><dd>{{ item.evidence }}</dd></template><template v-if="item.verification"><dt>{{ item.requiresVerification ? '核实要求' : '完成标准' }}</dt><dd>{{ item.verification }}</dd></template></dl>
                            </article>
                        </div>
                        <el-empty v-else description="报告未返回优化行动" :image-size="72" />
                    </section>
                </template>
                <el-empty v-else description="该任务没有可视化报告数据" :image-size="88" />
            </div>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { analysisTaskDelete, analysisTaskDetail, analysisTaskLists } from '../../api/ecom_design'
import { exportReportImage } from '../../../../pc/src/lib/reportImage'

const formData = reactive({ task_no: '', external_task_id: '', task_type: '', status: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: analysisTaskLists, params: formData })
const tableRef = ref<any>()
const selectedRows = ref<any[]>([])
const selectedTaskIds = computed(() => selectedRows.value.map((row) => Number(row.id)).filter((id) => id > 0))
const showDetail = ref(false)
const showReport = ref(false)
const reportLoading = ref(false)
const exportingReport = ref(false)
const activeReportSection = ref('evidence')
const reportSections = [
    { value: 'evidence', label: '维度证据' },
    { value: 'structure', label: '页面结构与风险' },
    { value: 'actions', label: '行动清单' }
]
const detail = ref<any>({})
const detailText = computed(() => JSON.stringify(detail.value || {}, null, 2))
const attempts = computed(() => Array.isArray(detail.value.execution_attempts) ? detail.value.execution_attempts : [])
const statusSummary = computed(() => detail.value.status === 'succeeded' ? '分析已完成，可核对评分与诊断结果。' : '分析任务正在等待处理或结果回写。')
const taskTypeText = (type: string) => ({ reference_clone: '参考仿制', main_image_predict: '主图预测', detail_page_analyze: '详情页分析', store_image_analyze: '店铺图片分析' }[type] || type || '未记录类型')
const sourceText = (source: string) => ({ upload: '本地上传', image_upload: '图片上传', url: '公开 URL', public_url: '公开 URL', task: '生成任务', manual: '人工提交' }[source] || source || '未记录来源')
const statusText = (status: string) => ({ queued: '排队中', submitting: '提交中', processing: '处理中', persisting: '保存中', succeeded: '成功', failed: '失败', cancelled: '已取消' }[status] || status || '未知')
const statusType = (status: string) => ({ queued: 'info', submitting: 'warning', processing: 'warning', persisting: 'warning', succeeded: 'success', failed: 'danger', cancelled: 'info' }[status] || 'info')
const decodeValue = (value: any) => {
    if (typeof value !== 'string') return value
    const text = value.trim()
    if (!text) return ''
    try { return JSON.parse(text) } catch { return text }
}
const cleanText = (value: any) => {
    if (Array.isArray(value)) return value.map(cleanText).filter(Boolean).join('；')
    if (value && typeof value === 'object') return Object.values(value).map(cleanText).filter(Boolean).join('；')
    const text = String(value ?? '').replace(/^\s*(?:[-*•]|\d+[.)、])\s*/, '').trim()
    return /^(?:\d+|[一二三四五六七八九十]+)[.)、]?$/.test(text) ? '' : text
}
const textList = (value: any) => {
    const decoded = decodeValue(value)
    const values = Array.isArray(decoded) ? decoded : (decoded && typeof decoded === 'object' ? Object.values(decoded) : String(decoded || '').split(/\r?\n|[；;]/))
    return Array.from(new Set(values.map(cleanText).filter(Boolean)))
}
const normalizeDimensions = (value: any) => {
    const decoded = decodeValue(value)
    if (Array.isArray(decoded)) return decoded.map((item: any, index: number) => ({
        code: String(item?.code || `dimension_${index + 1}`),
        name: cleanText(item?.name || item?.label || item?.code || `维度 ${index + 1}`),
        score: Math.max(0, Number(item?.score ?? item?.value ?? 0)),
        weight: Math.max(1, Number(item?.weight ?? item?.max_score ?? 100)),
        judgment: cleanText(item?.judgment || item?.comment || item?.summary || ''),
        evidence: textList(item?.evidence || item?.visible_evidence || item?.observation || [])
    }))
    if (decoded && typeof decoded === 'object') {
        const entries = Object.entries(decoded)
        const tenPoint = entries.length > 0 && entries.every((entry: any) => Number(entry[1]?.score ?? entry[1]) <= 10)
        return entries.map((entry: any, index: number) => {
            const name = entry[0]
            const item = entry[1]
            return { code: String(item?.code || `dimension_${index + 1}`), name: cleanText(item?.name || name), score: Math.max(0, Number(item?.score ?? item ?? 0)), weight: Math.max(1, Number(item?.weight || (tenPoint ? 10 : 100))), judgment: cleanText(item?.judgment || item?.comment || ''), evidence: textList(item?.evidence || []) }
        })
    }
    return []
}
const normalizeStructures = (value: any) => {
    const decoded = decodeValue(value)
    const rows = Array.isArray(decoded) ? decoded : (decoded && typeof decoded === 'object' ? Object.values(decoded) : [decoded])
    return rows.flatMap((item: any, index: number) => {
        if (item && typeof item === 'object') {
            const title = cleanText(item.section || item.title || item.name || '')
            const evidence = cleanText(item.visible_evidence || item.evidence || item.observation || '')
            const assessment = cleanText(item.assessment || item.judgment || item.summary || item.text || '')
            return title || evidence || assessment ? [{ title: title || `页面节点 ${index + 1}`, evidence, assessment }] : []
        }
        const assessment = cleanText(item)
        return assessment ? [{ title: '结构概览', evidence: '', assessment }] : []
    })
}
const unverifiedClaim = (value: string) => /\d+(?:\.\d+)?\s*%|\d+\+?\s*(?:用户|评价|好评|销量)|ISO\s*\d+|(?:成立于|专注)\s*\d+|(?:转化率|点击率|CTR|销量).*(?:提升|增长)|竞品\s*[A-Z0-9]/i.test(value)
const normalizeActions = (value: any) => {
    const decoded = decodeValue(value)
    const rows = Array.isArray(decoded) ? decoded : (decoded && typeof decoded === 'object' ? Object.values(decoded) : textList(decoded))
    return rows.flatMap((item: any, index: number) => {
        if (item && typeof item === 'object') {
            let action = cleanText(item.action || item.suggestion || item.advice || item.recommendation || item.text || '')
            const titleMatch = action.match(/^([^：:\n]{2,16})[：:]\s*(.+)$/)
            const title = cleanText(item.title || item.dimension_name || titleMatch?.[1] || '')
            if (titleMatch) action = titleMatch[2].trim()
            const issue = cleanText(item.issue || item.problem || item.judgment || '')
            const evidence = cleanText(item.visible_evidence || item.evidence || item.observation || '')
            const verification = cleanText(item.verification || item.data_requirement || item.requires_data || '')
            if (!action && !issue && !evidence) return []
            return [{ priority: Number(item.priority || item.order || index + 1), title, issue, evidence, action: action || issue, verification, requiresVerification: Boolean(item.requires_verification) || unverifiedClaim(`${action} ${issue}`) || (verification !== '' && !/^(?:无需|不需要)/.test(verification)) }]
        }
        const action = cleanText(item)
        return action ? [{ priority: index + 1, title: '', issue: '', evidence: '', action, verification: '', requiresVerification: unverifiedClaim(action) }] : []
    })
}
const normalizeRisks = (value: any) => {
    const decoded = decodeValue(value)
    const rows = Array.isArray(decoded) ? decoded : (decoded && typeof decoded === 'object' ? Object.values(decoded) : textList(decoded))
    return rows.flatMap((item: any) => {
        if (item && typeof item === 'object') {
            const issue = cleanText(item.issue || item.risk || item.title || item.summary || item.text || '')
            const evidence = cleanText(item.visible_evidence || item.evidence || item.observation || '')
            return issue || evidence ? [{ issue: issue || evidence, evidence }] : []
        }
        const issue = cleanText(item)
        return issue ? [{ issue, evidence: '' }] : []
    })
}
const reportView = computed(() => {
    const result = detail.value.result || {}
    const dimensions = normalizeDimensions(result.dimension_scores)
    const rawEnvelope = decodeValue(result.raw_result)
    const meta = rawEnvelope && typeof rawEnvelope === 'object' ? (rawEnvelope.normalization || {}) : {}
    const total = Math.max(0, Number(result.total_score || 0))
    const configuredTotal = Math.max(1, Number(meta.configured_total || dimensions.reduce((sum: number, item: any) => sum + Number(item.weight || 0), 0) || 100))
    const calculated = dimensions.reduce((sum: number, item: any) => sum + Number(item.score || 0), 0)
    const weights = dimensions.reduce((sum: number, item: any) => sum + Number(item.weight || 0), 0)
    const trusted = (meta.trusted === true || meta.trusted === 1) && Number(meta.schema_version || 0) >= 2 && Math.abs(total - calculated) < .001 && Math.abs(weights - configuredTotal) < .001
    const status = cleanText(meta.status || '')
    const untrustedTitle = status === 'insufficient_evidence' ? '证据不足，暂不评分' : (status === 'invalid_provider_schema' ? '结果结构未通过评分协议校验' : '旧版评分未按当前规则校验')
    const untrustedEyebrow = status === 'insufficient_evidence' ? 'EVIDENCE INCOMPLETE' : (status === 'invalid_provider_schema' ? 'SCHEMA NOT VERIFIED' : 'LEGACY SCORE · UNVERIFIED')
    const warning = status === 'insufficient_evidence'
        ? '当前素材无法覆盖全部必选维度，暂不展示综合分与排名；请补充对应画面后重新分析。'
        : (status === 'invalid_provider_schema'
            ? '模型结果未完整满足评分协议，综合分与维度排名不展示；运营判断应优先参考可见证据和待核实行动。'
            : '该任务来自旧评分链路，综合分与维度可能不一致；运营判断应优先参考可见证据与行动建议。')
    const legacyTenPoint = total <= 10 && dimensions.length > 0 && dimensions.every((item: any) => Number(item.weight || 0) <= 10)
    return {
        hasReport: Boolean(detail.value.result && Object.keys(detail.value.result).length),
        trusted,
        status,
        untrustedTitle,
        untrustedEyebrow,
        warning,
        configuredTotal,
        rawScale: legacyTenPoint ? 10 : configuredTotal,
        scoreText: trusted ? (Number.isInteger(total) ? String(total) : total.toFixed(1)) : '—',
        notice: cleanText(meta.notice) || (trusted ? '总分由服务端按任务提交时锁定的评分规则重算，结构、权重与算术结果一致。' : '该结果未按当前评分规则完成服务端校验，综合分不作为运营结论。'),
        ruleResolvedAt: cleanText(meta.rule_resolved_at || ''),
        dimensions,
        structures: normalizeStructures(result.structure_summary),
        actions: normalizeActions(result.optimization_advice),
        risks: normalizeRisks(result.risk_summary)
    }
})
const reportSourceUrl = computed(() => {
    const source = Array.isArray(detail.value.sources) ? detail.value.sources[0] : null
    return String(source?.file_url || source?.source_url || '')
})
const saveReportImage = async () => {
    if (!reportView.value.hasReport || exportingReport.value) return
    exportingReport.value = true
    const view = reportView.value
    try {
        await exportReportImage({
            fileName: `页面分析报告-${detail.value.task_no || Date.now()}`,
            title: '页面分析可视化报告',
            trusted: view.trusted,
            scoreText: view.scoreText,
            scoreScale: view.trusted ? `/ ${view.configuredTotal}` : '未校验',
            verdict: view.trusted ? '服务端评分口径已校准' : view.untrustedTitle,
            notice: view.notice,
            taskNo: String(detail.value.task_no || ''),
            source: sourceText(detail.value.source_type),
            ruleName: String(detail.value.score_rule_code || ''),
            ruleResolvedAt: view.ruleResolvedAt,
            dimensions: view.dimensions.map((item: any) => ({ name: item.name, score: item.score, weight: item.weight, judgment: item.judgment, evidence: item.evidence })),
            structures: view.structures,
            risks: view.risks,
            actions: view.actions.map((item: any, index: number) => ({ priority: `P${item.priority || index + 1}`, title: item.title, issue: item.issue, action: item.action, evidence: item.evidence, verification: item.verification, requiresVerification: item.requiresVerification }))
        })
        feedback.msgSuccess('完整报告图片已保存')
    } catch (error: any) {
        feedback.msgError(error?.message || '报告图片导出失败')
    } finally {
        exportingReport.value = false
    }
}
const dimensionPercent = (item: any) => Math.max(0, Math.min(100, Math.round((Number(item.score || 0) / Math.max(1, Number(item.weight || 1))) * 100)))
const copyExternalTaskId = async (value: string) => { try { await navigator.clipboard.writeText(value); feedback.msgSuccess('中转任务 ID 已复制') } catch { feedback.msgError('复制失败，请手动选择任务 ID') } }
const openDetail = async (row: any) => { detail.value = await analysisTaskDetail({ id: row.id }); showDetail.value = true }
const openVisualReport = async (row: any) => { reportLoading.value = true; activeReportSection.value = 'evidence'; try { detail.value = await analysisTaskDetail({ id: row.id }); showReport.value = true } finally { reportLoading.value = false } }
const clearSelection = () => { selectedRows.value = []; tableRef.value?.clearSelection() }
const handleSelectionChange = (rows: any[]) => { selectedRows.value = rows }
const handleDelete = async (id: number) => { await feedback.confirm('确定要删除该分析任务吗？'); await analysisTaskDelete({ id: [id] }); feedback.msgSuccess('删除成功'); clearSelection(); getLists() }
const handleBatchDelete = async () => {
    const ids = [...selectedTaskIds.value]
    if (!ids.length) return feedback.msgWarning('请先勾选要删除的分析任务')
    await feedback.confirm(`确定批量删除已选择的 ${ids.length} 条分析任务吗？`)
    await analysisTaskDelete({ id: ids })
    feedback.msgSuccess(`已删除 ${ids.length} 条分析任务`)
    clearSelection()
    getLists()
}
onMounted(getLists)
</script>

<style scoped>
.analysis-task-page { --task-accent: #0f8f83; --task-soft: #e9f8f5; }
.task-intro { display: grid; grid-template-columns: 46px minmax(300px, 1fr) auto; align-items: center; gap: 18px; padding: 22px 24px; border: 1px solid #e7eaf0; border-radius: 10px; background: #fff; }
.task-intro__mark { position: relative; display: flex; align-items: flex-end; gap: 3px; width: 42px; height: 42px; padding: 10px; border-radius: 9px; background: var(--task-soft); }
.task-intro__mark::after { position: absolute; right: 9px; bottom: 9px; left: 9px; height: 1px; content: ''; background: #a6ddd7; }
.task-intro__mark span { z-index: 1; display: block; width: 5px; border-radius: 3px 3px 0 0; background: var(--task-accent); }
.task-intro__mark span:nth-child(1) { height: 8px; }.task-intro__mark span:nth-child(2) { height: 14px; }.task-intro__mark span:nth-child(3) { height: 21px; }
.task-intro__eyebrow { margin: 0 0 2px; color: var(--task-accent); font-size: 11px; font-weight: 700; letter-spacing: .14em; }
.task-intro h2 { margin: 0; color: #20242c; font-size: 20px; }.task-intro p:last-child { margin: 6px 0 0; color: #7a8394; font-size: 13px; }
.task-intro__flow { display: flex; align-items: center; gap: 8px; color: #5f6878; font-size: 12px; }.task-intro__flow span { padding: 6px 9px; border-radius: 5px; background: #f6f7f9; }.task-intro__flow i { width: 14px; height: 1px; background: #cdd3dd; }
.filter-card { margin-top: 16px; }.table-card :deep(.el-card__body) { padding-top: 12px; }.table-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 12px; color: #8991a0; font-size: 12px; }.task-cell,.resolution-cell { display: flex; flex-direction: column; gap: 4px; }.task-cell strong { color: #232832; font-weight: 600; }.task-cell span,.resolution-cell span,.muted-copy { color: #8991a0; font-size: 12px; }.resolution-cell b { color: #485163; font-weight: 600; }.rule-code { color: #3d6e68; font-size: 13px; }.failure-copy { color: #d04b4b; }.detail-stack { display: grid; gap: 18px; }
.external-task-cell { display: flex; min-width: 0; flex-direction: column; gap: 4px; }.external-task-cell code,.external-task-detail code,.attempt-item__id code,.interface-cell code,.interface-detail code { color: var(--task-accent); font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; word-break: break-all; }.external-task-empty,.external-task-detail span { color: #8991a0; font-size: 12px; }.external-task-detail,.attempt-item__id { display: flex; min-width: 0; align-items: center; gap: 8px; }.interface-cell,.interface-detail { display: flex; min-width: 0; flex-direction: column; gap: 4px; }.interface-cell strong,.interface-detail span { color: #485163; font-size: 13px; font-weight: 600; }.attempt-panel { overflow: hidden; border: 1px solid #e7eaf0; border-radius: 8px; }.attempt-panel__head { display: flex; justify-content: space-between; padding: 13px 15px; background: #f8f9fb; }.attempt-panel__head span { color: #8a92a1; font-size: 12px; }.attempt-list { padding: 6px 15px; }.attempt-item { display: grid; gap: 6px; padding: 12px 0; border-bottom: 1px solid #eef0f3; }.attempt-item:last-child { border-bottom: 0; }.attempt-item__top { display: flex; align-items: center; justify-content: space-between; gap: 12px; }.attempt-item__top strong { color: #485163; font-size: 13px; }.attempt-item small { color: #8991a0; }.attempt-item p { margin: 0; color: #d92d20; font-size: 12px; line-height: 1.6; word-break: break-word; }
.detail-json { overflow: hidden; border: 1px solid #e7eaf0; border-radius: 8px; }.detail-json__head { display: flex; justify-content: space-between; padding: 13px 15px; background: #f8f9fb; }.detail-json__head span { color: #8a92a1; font-size: 12px; }.detail-json pre { max-height: 420px; margin: 0; padding: 16px; overflow: auto; color: #4c5565; font-size: 12px; line-height: 1.7; white-space: pre-wrap; word-break: break-all; }
:global(.analysis-report-dialog) { max-width: 1180px; border-radius: 14px; }
:global(.analysis-report-dialog .el-dialog__body) { max-height: 82vh; padding: 0 22px 24px; overflow: auto; }
.visual-report { --report-ink: #18231f; --report-green: #087a62; display: grid; gap: 16px; min-height: 260px; }
.report-overview { display: grid; grid-template-columns: 142px minmax(0, 1fr) 150px; align-items: center; gap: 20px; overflow: hidden; border-radius: 16px; padding: 22px; color: #fff; background: radial-gradient(circle at 85% 0, rgba(34, 197, 144, .18), transparent 30%), #13211c; }
.report-overview.is-untrusted { background: radial-gradient(circle at 85% 0, rgba(245, 158, 11, .18), transparent 30%), #222019; }
.report-score { display: grid; place-items: center; min-height: 118px; border: 1px solid rgba(255, 255, 255, .14); border-radius: 50%; background: rgba(255, 255, 255, .05); text-align: center; }
.report-score strong { font-size: 38px; line-height: 1; letter-spacing: -.04em; }.report-score span { color: rgba(255, 255, 255, .48); font-size: 10px; }
.report-overview__copy > span { color: #6ee7bd; font-size: 10px; font-weight: 700; letter-spacing: .16em; }.report-overview.is-untrusted .report-overview__copy > span { color: #fbbf24; }
.report-overview__copy h2 { margin: 7px 0 8px; font-size: 21px; }.report-overview__copy p { max-width: 650px; margin: 0; color: rgba(255, 255, 255, .58); font-size: 12px; line-height: 1.7; }
.report-overview__copy > div { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 15px; color: rgba(255, 255, 255, .52); font-size: 10px; }.report-overview__copy i { width: 3px; height: 3px; border-radius: 50%; background: rgba(255, 255, 255, .3); }
.report-source { position: relative; overflow: hidden; height: 118px; border: 1px solid rgba(255, 255, 255, .12); border-radius: 12px; background: #24342e; }.report-source :deep(.el-image) { width: 100%; height: 100%; }.report-source span { position: absolute; right: 8px; bottom: 8px; border-radius: 999px; padding: 4px 7px; background: rgba(0, 0, 0, .68); color: white; font-size: 9px; }
.report-warning { border-radius: 10px; }
.report-toolbar { position: sticky; z-index: 3; top: -1px; display: flex; align-items: center; justify-content: space-between; gap: 14px; border: 1px solid #e5ebe8; border-radius: 12px; padding: 7px; background: rgba(255, 255, 255, .96); box-shadow: 0 8px 24px rgba(28, 48, 40, .06); backdrop-filter: blur(12px); }
.report-switch { display: flex; min-width: 0; gap: 4px; overflow-x: auto; }.report-switch button { flex: 0 0 auto; border: 0; border-radius: 8px; padding: 9px 13px; color: #6f7b77; background: transparent; font-size: 12px; cursor: pointer; transition: .2s ease; }.report-switch button:hover { color: #19382f; background: #f1f6f4; }.report-switch button.is-active { color: #fff; background: #173d33; box-shadow: 0 5px 14px rgba(23, 61, 51, .18); }
.report-section { border: 1px solid #e5ebe8; border-radius: 14px; padding: 18px; background: #fff; }
.report-section__head { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; margin-bottom: 16px; }.report-section__head span { color: var(--report-green); font-size: 9px; font-weight: 700; letter-spacing: .15em; }.report-section__head h3 { margin: 4px 0 0; color: var(--report-ink); font-size: 15px; }.report-section__head > b { border-radius: 999px; padding: 5px 9px; background: #f1f5f3; color: #75827d; font-size: 10px; font-weight: 600; }
.dimension-report-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }.dimension-report-grid article { border: 1px solid #edf1ef; border-radius: 11px; padding: 13px; background: #fbfdfc; }.dimension-report-grid article > div:first-child { display: flex; justify-content: space-between; gap: 10px; }.dimension-report-grid strong { color: #2f3e38; font-size: 12px; }.dimension-report-grid article > div:first-child span { color: var(--report-green); font-size: 11px; font-weight: 700; }.dimension-score-track { height: 5px; margin-top: 9px; overflow: hidden; border-radius: 999px; background: #e8eeeb; }.dimension-score-track i { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #18a37e, #087a62); }.dimension-report-grid p { margin: 9px 0 0; color: #66746e; font-size: 11px; line-height: 1.6; }.dimension-report-grid small { display: block; margin-top: 7px; color: #8a9691; font-size: 10px; line-height: 1.55; }.dimension-report-grid small.is-missing { color: #d97706; }
.report-split { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }.structure-report-list,.risk-report-list { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }.structure-report-list li { display: grid; grid-template-columns: 30px 1fr; gap: 10px; border-bottom: 1px solid #edf1ef; padding: 9px 0; }.structure-report-list li > span { display: grid; width: 28px; height: 28px; place-items: center; border-radius: 8px; background: #edf8f4; color: var(--report-green); font-size: 9px; font-weight: 700; }.structure-report-list strong,.risk-report-list strong { color: #35433d; font-size: 12px; }.structure-report-list p,.risk-report-list p { margin: 4px 0 0; color: #8a9691; font-size: 10px; line-height: 1.55; }.structure-report-list small { display: block; margin-top: 4px; color: #66746e; font-size: 10px; line-height: 1.6; }
.risk-report-list li { display: grid; grid-template-columns: 7px 1fr; gap: 9px; border-radius: 9px; padding: 11px; background: #fff8ef; }.risk-report-list i { width: 6px; height: 6px; margin-top: 5px; border-radius: 50%; background: #f59e0b; }
.action-report-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; }.action-report-grid article { border: 1px solid #e7ebe9; border-radius: 12px; padding: 14px; }.action-report-card__head { display: flex; align-items: center; gap: 8px; }.action-report-card__head > span { border-radius: 7px; padding: 5px 7px; background: #17231f; color: white; font-size: 9px; font-weight: 700; }.action-report-card__head strong { flex: 1; color: #35433d; font-size: 12px; }.action-report-grid dl { display: grid; grid-template-columns: 62px 1fr; gap: 7px 10px; margin: 13px 0 0; }.action-report-grid dt { color: #97a19d; font-size: 10px; }.action-report-grid dd { margin: 0; color: #66746e; font-size: 11px; line-height: 1.6; }.action-report-grid dd.is-action { color: #27342f; font-weight: 500; }
@media (max-width: 980px) { .task-intro { grid-template-columns: 42px 1fr; }.task-intro__flow { grid-column: 1 / -1; }.task-intro__flow i { flex: 1; } }
@media (max-width: 820px) { .report-overview { grid-template-columns: 100px 1fr; }.report-source { display: none; }.dimension-report-grid { grid-template-columns: 1fr 1fr; }.report-split,.action-report-grid { grid-template-columns: 1fr; }.report-toolbar { position: static; align-items: stretch; flex-direction: column; }.report-switch { width: 100%; }.report-switch button { flex: 1; } }
</style>
