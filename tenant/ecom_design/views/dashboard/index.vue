<template>
    <main class="ecom-dashboard" v-loading="loading" :aria-busy="loading">
        <section class="ecom-dashboard__hero" aria-labelledby="ecom-dashboard-title">
            <div class="ecom-dashboard__hero-grid" aria-hidden="true"></div>
            <div class="ecom-dashboard__hero-glow" aria-hidden="true"></div>

            <div class="ecom-dashboard__hero-copy">
                <div class="ecom-dashboard__eyebrow"><i></i><span>电商工作台 · 今日运营</span></div>
                <h1 id="ecom-dashboard-title"><strong>AI 电商设计工作台</strong></h1>
                <p>集中查看内容配置、AI 能力、创作任务和套餐运行状态，优先处理需要关注的事项。</p>
                <div class="ecom-dashboard__hero-meta" aria-label="当前关键状态">
                    <span><i class="is-ready"></i><b>{{ summary.headline.config_ready }}/{{ summary.headline.config_total }}</b> 配置就绪</span>
                    <span><i class="is-running"></i><b>{{ summary.headline.running_tasks }}</b> 任务运行中</span>
                    <span><i :class="failedTotal > 0 ? 'is-danger' : 'is-ready'"></i><b>{{ failedTotal }}</b> 异常待处理</span>
                </div>
                <button type="button" class="ecom-dashboard__hero-revenue" @click="openPath('ecom-design-package-management/ecom-design-package-order')">
                    <span><small>总收益 · 已支付实收</small><strong>{{ formatMoney(summary.revenue.total) }}</strong></span>
                    <span><small>今日收益</small><b>{{ formatMoney(summary.revenue.today) }}</b></span>
                    <span><small>本月收益</small><b>{{ formatMoney(summary.revenue.month) }}</b></span>
                    <span><small>待支付金额</small><b>{{ formatMoney(summary.revenue.pending_amount) }}</b></span>
                    <icon name="el-icon-ArrowRight" :size="16" />
                </button>
            </div>

            <aside class="ecom-dashboard__command" aria-label="今日运行状态">
                <div class="ecom-dashboard__command-head">
                    <span>实时状态</span>
                </div>
                <div class="ecom-dashboard__score-row">
                    <div class="ecom-dashboard__score" :style="{ '--config-percent': configPercent + '%' }">
                        <div><strong>{{ configPercent }}</strong><span>%</span><small>系统就绪度</small></div>
                    </div>
                    <div class="ecom-dashboard__command-copy">
                        <span>配置状态</span>
                        <strong>{{ configPercent === 100 ? '创作链路已就绪' : '还有配置需要补齐' }}</strong>
                        <small>{{ summary.headline.config_ready }} 项已启用 · {{ Math.max(0, summary.headline.config_total - summary.headline.config_ready) }} 项待完善</small>
                    </div>
                </div>
                <div class="ecom-dashboard__command-stats">
                    <button type="button" @click="openPath(pendingTaskPath)"><span>排队任务</span><strong>{{ summary.headline.pending_tasks }}</strong></button>
                    <button type="button" @click="openPath('ecom-design-package-management/ecom-design-package-order')"><span>待支付订单</span><strong>{{ summary.headline.pending_orders }}</strong></button>
                    <button type="button" @click="openPath(failedTaskPath)"><span>异常任务</span><strong :class="{ 'is-danger': failedTotal > 0 }">{{ failedTotal }}</strong></button>
                </div>
            </aside>
        </section>

        <section class="ecom-dashboard__pulse" aria-labelledby="business-pulse-title">
            <div class="ecom-dashboard__block-head">
                <div><span>数据总览</span><h2 id="business-pulse-title">业务概览</h2></div>
                <p>从用户到交付，一眼看清电商设计的真实运行量。</p>
            </div>
            <div class="ecom-dashboard__cards">
                <button
                    v-for="card in summary.cards"
                    :key="card.label"
                    type="button"
                    class="ecom-dashboard__metric"
                    :class="'is-' + (card.tone || 'blue')"
                    @click="openPath(card.path)"
                >
                    <span class="ecom-dashboard__metric-icon"><icon :name="metricIcon(card.label)" :size="20" /></span>
                    <span class="ecom-dashboard__metric-label">{{ card.label }}</span>
                    <strong>{{ card.value }}</strong>
                    <small>{{ card.desc }}</small>
                    <span class="ecom-dashboard__metric-link">查看详情 <icon name="el-icon-ArrowRight" :size="14" /></span>
                </button>
            </div>
        </section>

        <section class="ecom-dashboard__main">
            <el-card shadow="never" class="ecom-dashboard__panel ecom-dashboard__task-card">
                <template #header>
                    <div class="ecom-dashboard__section-head">
                        <div><span>任务中心</span><strong>创作任务流</strong><small>图片、视频与分析任务概览</small></div>
                        <el-button link type="primary" @click="openPath('ecom-design-operations/ecom-design-generation-image')">全部图片任务 <icon name="el-icon-ArrowRight" /></el-button>
                    </div>
                </template>
                <div class="ecom-dashboard__task-stats">
                    <button type="button" @click="openPath('ecom-design-operations/ecom-design-generation-image')">
                        <span class="ecom-dashboard__task-icon is-image"><icon name="el-icon-Picture" /></span><span>图片任务</span><strong>{{ summary.tasks.image.total }}</strong><small>待处理 {{ summary.tasks.image.pending }} · 处理中 {{ summary.tasks.image.running }}</small>
                    </button>
                    <button type="button" @click="openPath('ecom-design-operations/ecom-design-generation-video')">
                        <span class="ecom-dashboard__task-icon is-video"><icon name="el-icon-VideoCamera" /></span><span>视频任务</span><strong>{{ summary.tasks.video.total }}</strong><small>待处理 {{ summary.tasks.video.pending }} · 处理中 {{ summary.tasks.video.running }}</small>
                    </button>
                    <button type="button" @click="openPath('ecom-design-operations/ecom-design-analysis-task')">
                        <span class="ecom-dashboard__task-icon is-analysis"><icon name="el-icon-DataAnalysis" /></span><span>分析任务</span><strong>{{ summary.tasks.analysis.total }}</strong><small>待处理 {{ summary.tasks.analysis.pending }} · 异常 {{ summary.tasks.analysis.failed }}</small>
                    </button>
                </div>
                <div class="ecom-dashboard__task-health">
                    <div><span>任务状态</span><small>全部创作任务汇总</small></div>
                    <span v-for="item in taskHealthItems" :key="item.label" :class="'is-' + item.tone"><small>{{ item.label }}</small><strong>{{ item.value }}</strong></span>
                </div>
            </el-card>

            <section class="ecom-dashboard__revenue" aria-labelledby="revenue-title">
                <div class="ecom-dashboard__revenue-head">
                    <div><span>经营数据</span><h2 id="revenue-title">收入概览</h2></div>
                    <el-button link type="primary" @click="openPath('ecom-design-package-management/ecom-design-package-order')">套餐订单 <icon name="el-icon-ArrowRight" /></el-button>
                </div>
                <div class="ecom-dashboard__revenue-primary">
                    <span>本月收益</span>
                    <strong>{{ formatMoney(summary.revenue.month) }}</strong>
                    <small>{{ summary.revenue.paid_orders }} 笔已支付订单</small>
                </div>
                <div class="ecom-dashboard__trend-head"><span>近 7 日收入</span><small>按实付时间统计</small></div>
                <div class="ecom-dashboard__trend" role="img" aria-label="近七日收入趋势">
                    <span v-for="day in summary.revenue.seven_days" :key="day.date" :title="`${day.date}：${formatMoney(day.amount)}`">
                        <i><b :style="{ height: revenueBarHeight(day.amount) + '%' }"></b></i><small>{{ day.label }}</small>
                    </span>
                </div>
            </section>
        </section>

        <aside class="ecom-dashboard__focus-panel is-wide">
            <div class="ecom-dashboard__focus-head">
                <div><span>待办事项</span><h2>今日关注</h2><p>优先处理会阻断用户创作的事项。</p></div>
                <span class="ecom-dashboard__focus-date">今天</span>
            </div>
            <div class="ecom-dashboard__focus-list">
                <button v-for="item in focusItems" :key="item.title" type="button" :class="'is-' + item.level" @click="openPath(item.path)">
                    <span class="ecom-dashboard__focus-icon"><icon :name="focusIcon(item.level)" /></span>
                    <span><b>{{ item.title }}</b><small>{{ item.desc }}</small></span>
                    <em>{{ item.value }}</em>
                    <icon class="ecom-dashboard__focus-arrow" name="el-icon-ArrowRight" :size="14" />
                </button>
            </div>
        </aside>

        <section class="ecom-dashboard__quick" aria-labelledby="quick-entry-title">
            <div class="ecom-dashboard__block-head is-compact">
                <div><span>高频操作</span><h2 id="quick-entry-title">常用入口</h2></div>
                <p>把高频运营动作放在手边。</p>
            </div>
            <div class="ecom-dashboard__quick-grid">
                <button v-for="item in quickActions" :key="item.label" type="button" @click="openPath(item.path)">
                    <span class="ecom-dashboard__quick-icon"><icon :name="item.icon" :size="20" /></span>
                    <span><b>{{ item.label }}</b><small>{{ item.desc }}</small></span>
                    <icon class="ecom-dashboard__quick-arrow" name="el-icon-ArrowRight" :size="15" />
                </button>
            </div>
        </section>

    </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, reactive, ref } from 'vue'
import feedback from '@/utils/feedback'
import { dashboardSummary } from '../../api/ecom_design'

const loading = ref(false)
const summary = reactive<any>({
    cards: [],
    headline: { config_ready: 0, config_total: 0, pending_tasks: 0, running_tasks: 0, pending_orders: 0 },
    revenue: { today: 0, month: 0, total: 0, paid_orders: 0, pending_amount: 0, seven_days: [] },
    readiness: [],
    tasks: {
        analysis: { total: 0, pending: 0, running: 0, succeeded: 0, failed: 0 },
        generation: { total: 0, pending: 0, running: 0, succeeded: 0, failed: 0 },
        image: { total: 0, pending: 0, running: 0, succeeded: 0, failed: 0 },
        video: { total: 0, pending: 0, running: 0, succeeded: 0, failed: 0 },
        recent: []
    }
})

const quickActions = [
    { label: 'PC 端入口', desc: '查看并打开 PC 访问地址', icon: 'el-icon-Monitor', path: 'channel/pc?app_code=ecom_design' },
    { label: '内容运营', desc: '维护类目导航与精选案例', icon: 'el-icon-Collection', path: 'ecom-design-content/ecom-design-pc-category' },
    { label: 'AI 接口', desc: '维护服务商与接口密钥', icon: 'el-icon-Connection', path: 'ecom-design-ai-config/ecom-design-ai-interface' },
    { label: 'Skill 管理', desc: '维护全局生图能力', icon: 'el-icon-MagicStick', path: 'ecom-design-skill-rules/ecom-design-skill' },
    { label: '场景与模型', desc: '选择主模型和兜底模型', icon: 'el-icon-SetUp', path: 'ecom-design-ai-config/ecom-design-ai-scene-assignment' },
    { label: '套餐管理', desc: '维护套餐、订单与卡密', icon: 'el-icon-Box', path: 'ecom-design-package-management/ecom-design-package' }
]
const metricIcon = (label: string) => ({
    '创作用户': 'el-icon-User',
    '有效套餐': 'el-icon-ShoppingBag',
    '图片任务': 'el-icon-Picture',
    '视频任务': 'el-icon-VideoCamera',
    '分析任务': 'el-icon-DataAnalysis',
    '异常任务': 'el-icon-Warning'
}[label] || 'el-icon-DataLine')
const focusIcon = (level: string) => {
    if (level === 'danger') return 'el-icon-WarningFilled'
    if (level === 'warning') return 'el-icon-Clock'
    if (level === 'ready') return 'el-icon-CircleCheckFilled'
    return 'el-icon-Setting'
}
const configPercent = computed(() => {
    const total = Number(summary.headline?.config_total || 0)
    return total ? Math.min(100, Math.round((Number(summary.headline?.config_ready || 0) / total) * 100)) : 0
})
const failedTotal = computed(() => Number(summary.tasks?.analysis?.failed || 0) + Number(summary.tasks?.generation?.failed || 0))
const taskHealthItems = computed(() => [
    { label: '待处理', value: Number(summary.tasks?.analysis?.pending || 0) + Number(summary.tasks?.generation?.pending || 0), tone: 'pending' },
    { label: '运行中', value: Number(summary.tasks?.analysis?.running || 0) + Number(summary.tasks?.generation?.running || 0), tone: 'running' },
    { label: '已完成', value: Number(summary.tasks?.analysis?.succeeded || 0) + Number(summary.tasks?.generation?.succeeded || 0), tone: 'success' },
    { label: '异常', value: failedTotal.value, tone: failedTotal.value > 0 ? 'danger' : 'success' }
])
const revenueMax = computed(() => Math.max(0, ...(summary.revenue?.seven_days || []).map((day: any) => Number(day?.amount || 0))))
const formatMoney = (value: number) => `¥${Number(value || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
const revenueBarHeight = (value: number) => revenueMax.value > 0 ? Math.max(6, Math.round((Number(value || 0) / revenueMax.value) * 100)) : 4
const pendingTaskPath = computed(() => {
    if (Number(summary.tasks?.image?.pending || 0) > 0) return 'ecom-design-operations/ecom-design-generation-image'
    if (Number(summary.tasks?.video?.pending || 0) > 0) return 'ecom-design-operations/ecom-design-generation-video'
    return 'ecom-design-operations/ecom-design-analysis-task'
})
const failedTaskPath = computed(() => {
    if (Number(summary.tasks?.image?.failed || 0) > 0) return 'ecom-design-operations/ecom-design-generation-image'
    if (Number(summary.tasks?.video?.failed || 0) > 0) return 'ecom-design-operations/ecom-design-generation-video'
    return 'ecom-design-operations/ecom-design-analysis-task'
})
const firstMissingConfigPath = computed(() => {
    for (const group of summary.readiness || []) {
        const target = (group?.items || []).find((item: any) => Number(item?.enabled || 0) <= 0 && item?.path)
        if (target?.path) return target.path
    }
    return 'ecom-design-content/ecom-design-pc-category'
})
const focusItems = computed(() => [
    {
        title: '待处理任务', value: Number(summary.headline?.pending_tasks || 0),
        desc: Number(summary.headline?.pending_tasks || 0) > 0 ? '有创作任务正在排队' : '当前没有排队任务',
        level: Number(summary.headline?.pending_tasks || 0) > 0 ? 'warning' : 'ready',
        path: pendingTaskPath.value
    },
    {
        title: '异常任务', value: failedTotal.value,
        desc: failedTotal.value > 0 ? '请查看失败原因并处理' : '当前任务运行正常',
        level: failedTotal.value > 0 ? 'danger' : 'ready',
        path: failedTaskPath.value
    },
    {
        title: '待支付订单', value: Number(summary.headline?.pending_orders || 0),
        desc: Number(summary.headline?.pending_orders || 0) > 0 ? '套餐订单等待支付或关闭' : '暂无待处理套餐订单',
        level: Number(summary.headline?.pending_orders || 0) > 0 ? 'warning' : 'ready',
        path: 'ecom-design-package-management/ecom-design-package-order'
    },
    {
        title: '配置缺口', value: Math.max(0, Number(summary.headline?.config_total || 0) - Number(summary.headline?.config_ready || 0)),
        desc: configPercent.value === 100 ? '当前后台运营配置已就绪' : '点击补齐当前可见配置',
        level: configPercent.value === 100 ? 'ready' : 'muted',
        path: firstMissingConfigPath.value
    }
])
const openPath = (path: string) => {
    if (path) window.location.href = `/tenant/${String(path).replace(/^\/+/, '')}`
}
const refresh = async () => {
    loading.value = true
    try {
        Object.assign(summary, (await dashboardSummary()) || {})
    } catch (_error) {
        feedback.msgError('工作台数据加载失败，请稍后重试')
    } finally {
        loading.value = false
    }
}

onMounted(refresh)
</script>

<style scoped>
.ecom-dashboard {
    --dash-ink: var(--el-text-color-primary, #10203e);
    --dash-muted: var(--el-text-color-secondary, #68758b);
    --dash-line: var(--el-border-color-lighter, #e7ebf2);
    display: grid;
    gap: 16px;
}

.ecom-dashboard button { font: inherit; }

.ecom-dashboard__hero {
    position: relative;
    display: flex;
    min-height: 190px;
    overflow: hidden;
    align-items: flex-start;
    justify-content: space-between;
    gap: 32px;
    border-radius: 16px;
    padding: 32px 36px 38px;
    color: #fff;
    background:
        linear-gradient(120deg, rgba(10, 24, 55, .98), rgba(19, 59, 113, .96)),
        radial-gradient(circle at 80% 0%, #2dd4bf, transparent 44%);
    box-shadow: 0 14px 32px rgba(16, 32, 62, .16);
}

.ecom-dashboard__hero::after {
    position: absolute;
    right: -48px;
    bottom: -86px;
    width: 310px;
    height: 230px;
    border: 1px solid rgba(255, 255, 255, .16);
    border-radius: 50%;
    content: '';
    box-shadow: 0 0 0 34px rgba(255, 255, 255, .04), 0 0 0 70px rgba(255, 255, 255, .025);
}

.ecom-dashboard__hero-copy { position: relative; z-index: 1; max-width: 780px; }
.ecom-dashboard__eyebrow { display: block; margin-bottom: 10px; color: #80e7dc; font-size: 12px; font-weight: 700; letter-spacing: .14em; }
.ecom-dashboard__hero h1 { margin: 0; font-size: 30px; line-height: 1.25; }
.ecom-dashboard__hero p { max-width: 680px; margin: 12px 0 0; color: rgba(255, 255, 255, .74); font-size: 14px; line-height: 1.7; }
.ecom-dashboard__hero-meta { display: flex; flex-wrap: wrap; gap: 10px 22px; margin-top: 20px; color: rgba(255, 255, 255, .76); font-size: 13px; }
.ecom-dashboard__hero-meta b { color: #fff; font-size: 16px; }
.ecom-dashboard__hero-progress { position: absolute; right: 36px; bottom: 18px; left: 36px; height: 4px; overflow: hidden; border-radius: 99px; background: rgba(255,255,255,.12); }
.ecom-dashboard__hero-progress i { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, #2dd4bf, #60a5fa); transition: width .25s ease-out; }

.ecom-dashboard__cards { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 12px; }
.ecom-dashboard__metric {
    position: relative;
    display: grid;
    min-width: 0;
    min-height: 142px;
    gap: 7px;
    border: 1px solid var(--dash-line);
    border-radius: 12px;
    padding: 18px;
    color: var(--dash-ink);
    text-align: left;
    background: var(--el-bg-color);
    cursor: pointer;
    transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease;
}
.ecom-dashboard__metric::before { position: absolute; top: 0; right: 18px; left: 18px; height: 3px; border-radius: 0 0 3px 3px; background: var(--metric-color, #3b82f6); content: ''; }
.ecom-dashboard__metric:hover, .ecom-dashboard__metric:focus-visible { border-color: color-mix(in srgb, var(--metric-color, #3b82f6) 42%, var(--el-bg-color)); box-shadow: 0 10px 24px rgba(0,0,0,.12); transform: translateY(-2px); outline: none; }
.ecom-dashboard__metric-label { color: var(--dash-muted); font-size: 13px; }
.ecom-dashboard__metric strong { font-size: 28px; font-variant-numeric: tabular-nums; line-height: 1.15; }
.ecom-dashboard__metric small { overflow: hidden; color: var(--dash-muted); font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__metric em { margin-top: auto; color: var(--metric-color, #3b82f6); font-size: 12px; font-style: normal; font-weight: 600; }
.ecom-dashboard__metric.is-teal { --metric-color: #0f9f8f; }
.ecom-dashboard__metric.is-indigo { --metric-color: #4f63d8; }
.ecom-dashboard__metric.is-amber { --metric-color: #d88a12; }
.ecom-dashboard__metric.is-violet { --metric-color: #7656c9; }
.ecom-dashboard__metric.is-red { --metric-color: #d84747; }
.ecom-dashboard__metric.is-slate { --metric-color: #64748b; }

.ecom-dashboard__main { display: grid; grid-template-columns: minmax(0, 2fr) minmax(310px, .8fr); gap: 16px; align-items: start; }
.ecom-dashboard__side { display: grid; gap: 16px; }
.ecom-dashboard__section-head { display: flex; align-items: center; justify-content: space-between; gap: 16px; }
.ecom-dashboard__section-head > div { display: grid; gap: 4px; }
.ecom-dashboard__section-head strong { color: var(--dash-ink); font-size: 16px; }
.ecom-dashboard__section-head small { color: var(--dash-muted); font-size: 12px; font-weight: 400; }
.ecom-dashboard__task-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
.ecom-dashboard__task-stats button { display: grid; gap: 6px; border: 1px solid var(--dash-line); border-radius: 10px; padding: 14px; color: var(--dash-ink); text-align: left; background: var(--el-fill-color-light); cursor: pointer; transition: border-color .2s, background .2s; }
.ecom-dashboard__task-stats button:hover,
.ecom-dashboard__task-stats button:focus-visible { border-color: var(--el-color-primary-light-5); background: var(--el-bg-color); outline: 2px solid var(--el-color-primary-light-7); outline-offset: 2px; }
.ecom-dashboard__task-stats strong { font-size: 23px; font-variant-numeric: tabular-nums; }
.ecom-dashboard__task-stats small { color: var(--dash-muted); font-size: 12px; }

.ecom-dashboard__focus-list { display: grid; gap: 8px; }
.ecom-dashboard__focus-list button { display: grid; grid-template-columns: 8px minmax(0, 1fr) auto; align-items: center; gap: 10px; border: 0; border-radius: 9px; padding: 11px 12px; color: var(--dash-ink); text-align: left; background: var(--el-fill-color-light); cursor: pointer; }
.ecom-dashboard__focus-list button:hover,
.ecom-dashboard__focus-list button:focus-visible { background: var(--el-fill-color); outline: 2px solid var(--el-color-primary-light-7); outline-offset: 2px; }
.ecom-dashboard__focus-list i { width: 8px; height: 8px; border-radius: 50%; background: #94a3b8; }
.ecom-dashboard__focus-list span { display: grid; gap: 3px; min-width: 0; }
.ecom-dashboard__focus-list b { font-size: 13px; }
.ecom-dashboard__focus-list small { overflow: hidden; color: var(--dash-muted); font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__focus-list em { color: var(--dash-muted); font-size: 16px; font-style: normal; font-weight: 700; font-variant-numeric: tabular-nums; }
.ecom-dashboard__focus-list .is-ready i { background: #16a175; }
.ecom-dashboard__focus-list .is-warning i { background: #d88a12; }
.ecom-dashboard__focus-list .is-danger i { background: #d84747; }

.ecom-dashboard__quick-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.ecom-dashboard__quick-grid button { display: grid; min-height: 68px; gap: 4px; border: 1px solid var(--dash-line); border-radius: 9px; padding: 12px; color: var(--dash-ink); text-align: left; background: var(--el-bg-color); cursor: pointer; transition: border-color .2s, background .2s; }
.ecom-dashboard__quick-grid button:hover,
.ecom-dashboard__quick-grid button:focus-visible { border-color: var(--el-color-primary-light-5); background: var(--el-fill-color-light); outline: 2px solid var(--el-color-primary-light-7); outline-offset: 2px; }
.ecom-dashboard__quick-grid span { font-size: 13px; font-weight: 600; }
.ecom-dashboard__quick-grid small { color: var(--dash-muted); font-size: 12px; line-height: 1.5; }

.ecom-dashboard__completion { color: var(--el-color-primary); font-size: 20px; font-weight: 700; font-variant-numeric: tabular-nums; }
.ecom-dashboard__readiness-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.ecom-dashboard__readiness-item { display: grid; min-width: 0; gap: 9px; border: 1px solid var(--dash-line); border-radius: 10px; padding: 14px; color: var(--dash-ink); text-align: left; background: var(--el-bg-color); cursor: pointer; transition: border-color .2s, box-shadow .2s; }
.ecom-dashboard__readiness-item:hover,
.ecom-dashboard__readiness-item:focus-visible { border-color: var(--el-color-primary-light-5); box-shadow: 0 6px 16px rgba(0,0,0,.1); outline: 2px solid var(--el-color-primary-light-7); outline-offset: 2px; }
.ecom-dashboard__readiness-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
.ecom-dashboard__readiness-head span { overflow: hidden; font-weight: 600; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__readiness-head em { flex-shrink: 0; color: var(--el-color-primary); font-style: normal; font-weight: 700; }
.ecom-dashboard__progress { height: 6px; overflow: hidden; border-radius: 99px; background: var(--el-fill-color); }
.ecom-dashboard__progress i { display: block; height: 100%; min-width: 4px; border-radius: inherit; background: linear-gradient(90deg, #3f69dc, #17a889); transition: width .25s ease-out; }
.ecom-dashboard__readiness-item small { overflow: hidden; color: var(--dash-muted); font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }

@media (prefers-reduced-motion: reduce) {
    .ecom-dashboard__metric, .ecom-dashboard__hero-progress i, .ecom-dashboard__progress i { transition: none; }
}
@media (max-width: 1440px) { .ecom-dashboard__cards { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
@media (max-width: 1080px) {
    .ecom-dashboard__hero { flex-direction: column; }
    .ecom-dashboard__main { grid-template-columns: 1fr; }
    .ecom-dashboard__readiness-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 720px) {
    .ecom-dashboard__hero { padding: 24px 20px 32px; }
    .ecom-dashboard__hero h1 { font-size: 25px; }
    .ecom-dashboard__hero-progress { right: 20px; left: 20px; }
    .ecom-dashboard__cards, .ecom-dashboard__task-stats, .ecom-dashboard__readiness-grid { grid-template-columns: 1fr; }
    .ecom-dashboard__metric { min-height: 126px; }
}

/* 2026 创作运营台视觉系统：以深墨运行面板、编辑部式排版和高可读状态色重建层级。 */
.ecom-dashboard {
    --dash-ink: var(--el-text-color-primary, #17201c);
    --dash-muted: var(--el-text-color-secondary, #69736e);
    --dash-line: var(--el-border-color-lighter, #e5e8e4);
    --dash-surface: var(--el-bg-color, #fff);
    --dash-soft: var(--el-fill-color-lighter, #f5f7f5);
    --dash-night: #0d1512;
    --dash-night-soft: #15201b;
    --dash-lime: #b8f34a;
    --dash-mint: #47d7ac;
    --dash-orange: #ff8b4a;
    gap: 24px;
    color: var(--dash-ink);
    font-family: "Avenir Next", "HarmonyOS Sans SC", "MiSans", "PingFang SC", sans-serif;
}

.ecom-dashboard *, .ecom-dashboard *::before, .ecom-dashboard *::after { box-sizing: border-box; }
.ecom-dashboard__hero::after { display: none; }

.ecom-dashboard__hero {
    position: relative;
    display: grid;
    min-height: 292px;
    overflow: hidden;
    grid-template-columns: minmax(0, 1.5fr) minmax(330px, .78fr);
    align-items: stretch;
    gap: 40px;
    border: 1px solid rgba(255,255,255,.07);
    border-radius: 22px;
    padding: 38px 40px;
    color: #f7faf8;
    background: var(--dash-night);
    box-shadow: 0 24px 60px rgba(12, 23, 18, .16);
}

.ecom-dashboard__hero-grid {
    position: absolute;
    inset: 0;
    opacity: .3;
    background-image: linear-gradient(rgba(255,255,255,.045) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.045) 1px, transparent 1px);
    background-size: 42px 42px;
    mask-image: linear-gradient(90deg, #000, transparent 75%);
}

.ecom-dashboard__hero-glow {
    position: absolute;
    top: -180px;
    right: 13%;
    width: 460px;
    height: 460px;
    border-radius: 50%;
    opacity: .38;
    background: radial-gradient(circle, rgba(71,215,172,.42), rgba(184,243,74,.08) 40%, transparent 68%);
    filter: blur(6px);
}

.ecom-dashboard__hero-copy { position: relative; z-index: 1; display: flex; max-width: 790px; flex-direction: column; justify-content: center; }
.ecom-dashboard__eyebrow { display: flex; align-items: center; gap: 9px; margin: 0 0 18px; color: rgba(236,247,241,.64); font-size: 10px; font-weight: 700; letter-spacing: .18em; }
.ecom-dashboard__eyebrow i { width: 7px; height: 7px; border-radius: 50%; background: var(--dash-lime); box-shadow: 0 0 0 5px rgba(184,243,74,.1); }
.ecom-dashboard__hero h1 { display: flex; flex-wrap: wrap; gap: 4px 14px; margin: 0; color: #f7faf8; font-size: clamp(34px, 3vw, 48px); font-weight: 700; letter-spacing: -.045em; line-height: 1.08; }
.ecom-dashboard__hero h1 span { color: rgba(247,250,248,.72); font-weight: 400; }
.ecom-dashboard__hero h1 strong { position: relative; color: #fff; font-weight: 760; }
.ecom-dashboard__hero h1 strong::after { position: absolute; right: 0; bottom: -5px; left: 2px; height: 3px; border-radius: 4px; background: linear-gradient(90deg, var(--dash-lime), var(--dash-mint)); content: ''; transform: rotate(-1deg); }
.ecom-dashboard__hero p { max-width: 620px; margin: 20px 0 0; color: rgba(230,239,234,.68); font-size: 14px; line-height: 1.85; }

.ecom-dashboard__hero-meta { display: flex; flex-wrap: wrap; gap: 10px 20px; margin-top: 24px; color: rgba(230,239,234,.6); font-size: 11px; }
.ecom-dashboard__hero-meta span { display: inline-flex; align-items: center; gap: 7px; }
.ecom-dashboard__hero-meta span > i { width: 6px; height: 6px; border-radius: 50%; background: #7d8b84; }
.ecom-dashboard__hero-meta span > i.is-ready { background: var(--dash-mint); }
.ecom-dashboard__hero-meta span > i.is-running { background: #71a8ff; box-shadow: 0 0 0 4px rgba(113,168,255,.1); }
.ecom-dashboard__hero-meta span > i.is-danger { background: #ff756c; }
.ecom-dashboard__hero-meta b { color: #fff; font-size: 12px; font-variant-numeric: tabular-nums; }

.ecom-dashboard__command { position: relative; z-index: 1; display: grid; min-width: 0; align-content: space-between; gap: 18px; border: 1px solid rgba(255,255,255,.1); border-radius: 18px; padding: 20px; background: linear-gradient(145deg, rgba(255,255,255,.09), rgba(255,255,255,.025)); box-shadow: inset 0 1px 0 rgba(255,255,255,.07); backdrop-filter: blur(14px); }
.ecom-dashboard__command-head { display: flex; align-items: center; justify-content: space-between; color: rgba(225,237,230,.5); font-size: 9px; font-weight: 700; letter-spacing: .18em; }
.ecom-dashboard__score-row { display: grid; grid-template-columns: 112px minmax(0, 1fr); align-items: center; gap: 18px; }
.ecom-dashboard__score { position: relative; width: 112px; height: 112px; border-radius: 50%; background: conic-gradient(var(--dash-lime) var(--config-percent), rgba(255,255,255,.1) 0); box-shadow: 0 0 34px rgba(184,243,74,.08); }
.ecom-dashboard__score::before { position: absolute; inset: 7px; border: 1px solid rgba(255,255,255,.08); border-radius: inherit; background: #15201b; content: ''; }
.ecom-dashboard__score > div { position: absolute; inset: 10px; z-index: 1; display: flex; align-items: baseline; justify-content: center; border-radius: 50%; color: #fff; }
.ecom-dashboard__score strong { margin-top: 26px; font-size: 31px; font-variant-numeric: tabular-nums; line-height: 1; }
.ecom-dashboard__score span { color: var(--dash-lime); font-size: 12px; font-weight: 700; }
.ecom-dashboard__score small { position: absolute; right: 0; bottom: 23px; left: 0; color: rgba(230,239,234,.52); font-size: 9px; text-align: center; }
.ecom-dashboard__command-copy { display: grid; min-width: 0; gap: 6px; }
.ecom-dashboard__command-copy > span { color: var(--dash-lime); font-size: 10px; font-weight: 700; letter-spacing: .12em; }
.ecom-dashboard__command-copy > strong { color: #fff; font-size: 15px; line-height: 1.45; }
.ecom-dashboard__command-copy > small { color: rgba(230,239,234,.5); font-size: 10px; line-height: 1.6; }
.ecom-dashboard__command-stats { display: grid; grid-template-columns: repeat(3, 1fr); gap: 1px; overflow: hidden; border: 1px solid rgba(255,255,255,.08); border-radius: 12px; background: rgba(255,255,255,.08); }
.ecom-dashboard__command-stats button { display: grid; min-width: 0; gap: 7px; border: 0; padding: 12px 10px; color: rgba(230,239,234,.54); text-align: left; background: rgba(12,22,17,.74); cursor: pointer; transition: background .2s ease; }
.ecom-dashboard__command-stats button:hover,
.ecom-dashboard__command-stats button:focus-visible { background: rgba(255,255,255,.07); outline: 2px solid rgba(184,243,74,.32); outline-offset: -2px; }
.ecom-dashboard__command-stats span { overflow: hidden; font-size: 9px; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__command-stats strong { color: #fff; font-size: 20px; font-variant-numeric: tabular-nums; }
.ecom-dashboard__command-stats strong.is-danger { color: #ff8078; }

.ecom-dashboard__pulse, .ecom-dashboard__quick { display: grid; gap: 14px; }
.ecom-dashboard__block-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 28px; padding: 0 2px; }
.ecom-dashboard__block-head > div { display: grid; gap: 3px; }
.ecom-dashboard__block-head span, .ecom-dashboard__section-head > div > span { color: #2a9e7e; font-size: 9px; font-weight: 750; letter-spacing: .16em; }
.ecom-dashboard__block-head h2 { margin: 0; color: var(--dash-ink); font-size: 21px; letter-spacing: -.025em; }
.ecom-dashboard__block-head p { max-width: 520px; margin: 0; color: var(--dash-muted); font-size: 12px; line-height: 1.6; }
.ecom-dashboard__block-head.is-compact { align-items: center; }

.ecom-dashboard__cards { display: grid; grid-template-columns: repeat(12, minmax(0, 1fr)); gap: 12px; }
.ecom-dashboard__metric { --metric-color: #4b7bec; --metric-soft: color-mix(in srgb, var(--metric-color) 9%, var(--dash-surface)); position: relative; display: grid; min-width: 0; min-height: 150px; grid-column: span 3; grid-template-columns: auto 1fr auto; grid-template-rows: auto auto 1fr auto; align-items: center; gap: 8px 12px; overflow: hidden; border: 1px solid var(--dash-line); border-radius: 15px; padding: 18px; color: var(--dash-ink); text-align: left; background: linear-gradient(155deg, var(--dash-surface), var(--metric-soft)); cursor: pointer; box-shadow: 0 4px 18px rgba(20, 31, 25, .035); transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease; }
.ecom-dashboard__metric:nth-child(n+5) { grid-column: span 6; grid-template-columns: auto minmax(120px, .6fr) auto minmax(160px, 1fr); grid-template-rows: auto auto; min-height: 118px; }
.ecom-dashboard__metric::before { top: 0; right: auto; bottom: 0; left: 0; width: 3px; height: auto; border-radius: 0; background: var(--metric-color); }
.ecom-dashboard__metric::after { position: absolute; right: -52px; bottom: -62px; width: 140px; height: 140px; border: 1px solid color-mix(in srgb, var(--metric-color) 20%, transparent); border-radius: 50%; content: ''; }
.ecom-dashboard__metric:hover,
.ecom-dashboard__metric:focus-visible { border-color: color-mix(in srgb, var(--metric-color) 42%, var(--dash-line)); box-shadow: 0 14px 30px rgba(20,31,25,.1); transform: translateY(-2px); outline: 3px solid color-mix(in srgb, var(--metric-color) 16%, transparent); outline-offset: 2px; }
.ecom-dashboard__metric-icon { display: inline-flex; width: 36px; height: 36px; grid-row: 1 / span 2; align-items: center; justify-content: center; border-radius: 10px; color: var(--metric-color); background: color-mix(in srgb, var(--metric-color) 12%, var(--dash-surface)); }
.ecom-dashboard__metric-label { color: var(--dash-muted); font-size: 11px; font-weight: 600; }
.ecom-dashboard__metric strong { grid-column: 2 / 4; color: var(--dash-ink); font-size: 30px; font-variant-numeric: tabular-nums; letter-spacing: -.04em; line-height: 1; }
.ecom-dashboard__metric small { grid-column: 1 / 4; align-self: end; overflow: hidden; color: var(--dash-muted); font-size: 11px; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__metric-link { display: inline-flex; grid-column: 1 / 4; align-items: center; gap: 4px; color: var(--metric-color); font-size: 10px; font-weight: 700; }
.ecom-dashboard__metric:nth-child(n+5) .ecom-dashboard__metric-icon { grid-row: 1 / 3; }
.ecom-dashboard__metric:nth-child(n+5) strong { grid-column: 3; grid-row: 1 / 3; font-size: 36px; text-align: right; }
.ecom-dashboard__metric:nth-child(n+5) small { grid-column: 4; grid-row: 1; align-self: end; }
.ecom-dashboard__metric:nth-child(n+5) .ecom-dashboard__metric-link { grid-column: 4; grid-row: 2; align-self: start; }
.ecom-dashboard__metric.is-blue { --metric-color: #3978d6; }
.ecom-dashboard__metric.is-teal { --metric-color: #14977b; }
.ecom-dashboard__metric.is-indigo { --metric-color: #5367d7; }
.ecom-dashboard__metric.is-amber { --metric-color: #d38219; }
.ecom-dashboard__metric.is-violet { --metric-color: #7b5ac8; }
.ecom-dashboard__metric.is-red { --metric-color: #d95050; }
.ecom-dashboard__metric.is-slate { --metric-color: #68766f; }

.ecom-dashboard__main { display: grid; grid-template-columns: minmax(0, 2.05fr) minmax(300px, .78fr); align-items: stretch; gap: 16px; }
.ecom-dashboard__side-column { display: grid; min-width: 0; align-content: start; gap: 16px; }
.ecom-dashboard__panel { overflow: hidden; border: 1px solid var(--dash-line) !important; border-radius: 17px; background: var(--dash-surface); box-shadow: 0 8px 28px rgba(20,31,25,.045); }
.ecom-dashboard__panel > .el-card__header { border-bottom: 1px solid var(--dash-line); padding: 19px 20px 16px; }
.ecom-dashboard__panel > .el-card__body { padding: 18px 20px 20px; }
.ecom-dashboard__section-head { align-items: flex-end; }
.ecom-dashboard__section-head > div { gap: 2px; }
.ecom-dashboard__section-head strong { color: var(--dash-ink); font-size: 18px; letter-spacing: -.02em; }
.ecom-dashboard__section-head small { margin-top: 2px; color: var(--dash-muted); font-size: 11px; }
.ecom-dashboard__section-head .el-button { min-height: 40px; }

.ecom-dashboard__task-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; }
.ecom-dashboard__task-stats button { display: grid; min-width: 0; grid-template-columns: 34px 1fr auto; grid-template-rows: auto auto; align-items: center; gap: 4px 9px; border: 1px solid var(--dash-line); border-radius: 12px; padding: 12px; color: var(--dash-ink); text-align: left; background: var(--dash-soft); cursor: pointer; transition: border-color .2s ease, background .2s ease, box-shadow .2s ease; }
.ecom-dashboard__task-stats button:hover,
.ecom-dashboard__task-stats button:focus-visible { border-color: color-mix(in srgb, var(--el-color-primary) 35%, var(--dash-line)); background: var(--dash-surface); box-shadow: 0 7px 18px rgba(20,31,25,.07); outline: 3px solid color-mix(in srgb, var(--el-color-primary) 13%, transparent); outline-offset: 2px; }
.ecom-dashboard__task-icon { display: inline-flex; width: 34px; height: 34px; grid-row: 1 / 3; align-items: center; justify-content: center; border-radius: 9px; color: #4476cf; background: color-mix(in srgb, #4476cf 11%, var(--dash-surface)); }
.ecom-dashboard__task-icon.is-video { color: #d17d1b; background: color-mix(in srgb, #d17d1b 11%, var(--dash-surface)); }
.ecom-dashboard__task-icon.is-analysis { color: #7656c9; background: color-mix(in srgb, #7656c9 11%, var(--dash-surface)); }
.ecom-dashboard__task-stats span:not(.ecom-dashboard__task-icon) { color: var(--dash-muted); font-size: 10px; font-weight: 600; }
.ecom-dashboard__task-stats strong { grid-column: 3; grid-row: 1; font-size: 24px; font-variant-numeric: tabular-nums; letter-spacing: -.04em; }
.ecom-dashboard__task-stats small { grid-column: 2 / 4; overflow: hidden; color: var(--dash-muted); font-size: 10px; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__task-health { display: grid; grid-template-columns: minmax(150px, 1.2fr) repeat(4, minmax(78px, .7fr)); align-items: center; gap: 8px; margin-top: 12px; border: 1px solid var(--dash-line); border-radius: 11px; padding: 9px 10px; background: color-mix(in srgb, var(--dash-soft) 78%, transparent); }
.ecom-dashboard__task-health > div { display: grid; gap: 2px; padding: 0 5px; }
.ecom-dashboard__task-health > div span { color: var(--dash-ink); font-size: 11px; font-weight: 650; }
.ecom-dashboard__task-health small { color: var(--dash-muted); font-size: 9px; }
.ecom-dashboard__task-health > span { display: flex; min-width: 0; align-items: center; justify-content: space-between; gap: 8px; border-left: 1px solid var(--dash-line); padding: 4px 8px 4px 12px; }
.ecom-dashboard__task-health > span strong { color: var(--dash-ink); font-size: 16px; font-variant-numeric: tabular-nums; }
.ecom-dashboard__task-health > span.is-running strong { color: var(--el-color-primary); }
.ecom-dashboard__task-health > span.is-success strong { color: #168467; }
.ecom-dashboard__task-health > span.is-danger strong { color: var(--el-color-danger); }
.ecom-dashboard__revenue { display: grid; min-width: 0; gap: 14px; overflow: hidden; border: 1px solid var(--dash-line); border-radius: 17px; padding: 19px 20px 18px; background: var(--dash-surface); box-shadow: 0 8px 28px rgba(20,31,25,.045); }
.ecom-dashboard__revenue-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.ecom-dashboard__revenue-head > div { display: grid; gap: 3px; }
.ecom-dashboard__revenue-head span { color: var(--el-color-primary); font-size: 9px; font-weight: 750; letter-spacing: .08em; }
.ecom-dashboard__revenue-head h2 { margin: 0; color: var(--dash-ink); font-size: 20px; letter-spacing: -.025em; }
.ecom-dashboard__revenue-primary { position: relative; display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: end; gap: 3px 12px; overflow: hidden; border-radius: 11px; padding: 11px 13px; background: linear-gradient(125deg, color-mix(in srgb, #20a887 8%, var(--dash-surface)), color-mix(in srgb, var(--el-color-primary) 4%, var(--dash-surface))); }
.ecom-dashboard__revenue-primary::after { position: absolute; top: -34px; right: -24px; width: 106px; height: 106px; border: 1px solid color-mix(in srgb, #20a887 18%, transparent); border-radius: 50%; content: ''; }
.ecom-dashboard__revenue-primary span { color: var(--dash-muted); font-size: 10px; font-weight: 650; }
.ecom-dashboard__revenue-primary strong { position: relative; z-index: 1; grid-column: 1; overflow: hidden; color: #168467; font-size: 25px; font-variant-numeric: tabular-nums; letter-spacing: -.045em; line-height: 1.05; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__revenue-primary small { grid-column: 2; grid-row: 1 / 3; align-self: center; color: var(--dash-muted); font-size: 9px; white-space: nowrap; }
.ecom-dashboard__trend-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; }
.ecom-dashboard__trend-head span { color: var(--dash-ink); font-size: 11px; font-weight: 650; }
.ecom-dashboard__trend-head small { color: var(--dash-muted); font-size: 9px; }
.ecom-dashboard__trend { display: grid; height: 72px; grid-template-columns: repeat(7, minmax(0, 1fr)); align-items: end; gap: 6px; }
.ecom-dashboard__trend > span { display: grid; min-width: 0; height: 100%; grid-template-rows: 1fr auto; gap: 5px; }
.ecom-dashboard__trend i { display: flex; min-height: 45px; align-items: flex-end; justify-content: center; overflow: hidden; border-radius: 5px; background: color-mix(in srgb, var(--el-color-primary) 4%, var(--dash-soft)); }
.ecom-dashboard__trend b { width: 100%; min-height: 2px; border-radius: 5px 5px 2px 2px; background: linear-gradient(180deg, var(--el-color-primary-light-3), var(--el-color-primary)); transition: height .25s ease; }
.ecom-dashboard__trend small { overflow: hidden; color: var(--dash-muted); font-size: 8px; text-align: center; text-overflow: clip; white-space: nowrap; }

.ecom-dashboard__focus-panel { position: relative; display: grid; min-width: 0; align-content: start; gap: 19px; overflow: hidden; border: 1px solid rgba(255,255,255,.06); border-radius: 17px; padding: 20px; color: #f6faf7; background: linear-gradient(160deg, #17231e, #0f1714); box-shadow: 0 12px 32px rgba(12,23,18,.12); }
.ecom-dashboard__focus-panel.is-wide { grid-template-columns: minmax(190px, .48fr) minmax(0, 2fr); align-items: center; }
.ecom-dashboard__focus-panel.is-wide .ecom-dashboard__focus-list { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.ecom-dashboard__focus-panel::after { position: absolute; right: -80px; bottom: -110px; width: 260px; height: 260px; border: 1px solid rgba(184,243,74,.11); border-radius: 50%; content: ''; box-shadow: 0 0 0 36px rgba(184,243,74,.025), 0 0 0 72px rgba(184,243,74,.018); }
.ecom-dashboard__focus-head { position: relative; z-index: 1; display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
.ecom-dashboard__focus-head > div { display: grid; gap: 3px; }
.ecom-dashboard__focus-head span:first-child { color: var(--dash-lime); font-size: 9px; font-weight: 750; letter-spacing: .17em; }
.ecom-dashboard__focus-head h2 { margin: 0; color: #fff; font-size: 20px; letter-spacing: -.025em; }
.ecom-dashboard__focus-head p { margin: 3px 0 0; color: rgba(230,239,234,.5); font-size: 11px; line-height: 1.55; }
.ecom-dashboard__focus-date { border: 1px solid rgba(255,255,255,.1); border-radius: 999px; padding: 5px 8px; color: rgba(255,255,255,.55) !important; font-size: 9px !important; letter-spacing: .1em !important; }
.ecom-dashboard__focus-list { position: relative; z-index: 1; display: grid; gap: 8px; }
.ecom-dashboard__focus-list button { display: grid; min-height: 62px; grid-template-columns: 34px minmax(0, 1fr) auto 14px; align-items: center; gap: 10px; border: 1px solid rgba(255,255,255,.075); border-radius: 11px; padding: 10px 11px; color: #f6faf7; text-align: left; background: rgba(255,255,255,.035); cursor: pointer; transition: border-color .2s ease, background .2s ease; }
.ecom-dashboard__focus-list button:hover,
.ecom-dashboard__focus-list button:focus-visible { border-color: rgba(184,243,74,.25); background: rgba(255,255,255,.075); outline: 3px solid rgba(184,243,74,.08); outline-offset: 2px; }
.ecom-dashboard__focus-icon { display: inline-flex; width: 34px; height: 34px; align-items: center; justify-content: center; border-radius: 9px; color: #95a39c; background: rgba(255,255,255,.06); }
.ecom-dashboard__focus-list .is-ready .ecom-dashboard__focus-icon { color: var(--dash-mint); background: rgba(71,215,172,.09); }
.ecom-dashboard__focus-list .is-warning .ecom-dashboard__focus-icon { color: #ffc261; background: rgba(255,194,97,.09); }
.ecom-dashboard__focus-list .is-danger .ecom-dashboard__focus-icon { color: #ff8078; background: rgba(255,128,120,.09); }
.ecom-dashboard__focus-list button > span:nth-child(2) { display: grid; min-width: 0; gap: 3px; }
.ecom-dashboard__focus-list b { font-size: 12px; }
.ecom-dashboard__focus-list small { overflow: hidden; color: rgba(230,239,234,.48); font-size: 10px; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__focus-list em { color: #fff; font-size: 20px; font-style: normal; font-weight: 700; font-variant-numeric: tabular-nums; }
.ecom-dashboard__focus-arrow { color: rgba(255,255,255,.28); }

.ecom-dashboard__quick { border: 1px solid var(--dash-line); border-radius: 17px; padding: 19px 20px 20px; background: var(--dash-surface); box-shadow: 0 8px 28px rgba(20,31,25,.035); }
.ecom-dashboard__quick-grid { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 8px; }
.ecom-dashboard__quick-grid button { display: grid; min-width: 0; min-height: 82px; grid-template-columns: 34px minmax(0, 1fr) 14px; align-items: center; gap: 9px; border: 1px solid transparent; border-radius: 12px; padding: 12px; color: var(--dash-ink); text-align: left; background: var(--dash-soft); cursor: pointer; transition: border-color .2s ease, background .2s ease, transform .2s ease; }
.ecom-dashboard__quick-grid button:hover,
.ecom-dashboard__quick-grid button:focus-visible { border-color: var(--dash-line); background: var(--dash-surface); transform: translateY(-1px); outline: 3px solid color-mix(in srgb, var(--el-color-primary) 12%, transparent); outline-offset: 2px; }
.ecom-dashboard__quick-icon { display: inline-flex; width: 34px; height: 34px; align-items: center; justify-content: center; border-radius: 9px; color: #258f73; background: color-mix(in srgb, #258f73 10%, var(--dash-surface)); }
.ecom-dashboard__quick-grid button > span:nth-child(2) { display: grid; min-width: 0; gap: 3px; }
.ecom-dashboard__quick-grid b { font-size: 11px; }
.ecom-dashboard__quick-grid small { display: -webkit-box; overflow: hidden; color: var(--dash-muted); font-size: 9px; line-height: 1.45; -webkit-box-orient: vertical; -webkit-line-clamp: 2; }
.ecom-dashboard__quick-arrow { color: var(--dash-muted); opacity: .55; }

.ecom-dashboard__readiness { display: grid; grid-template-columns: minmax(230px, .58fr) minmax(0, 2fr); gap: 22px; overflow: hidden; border: 1px solid var(--dash-line); border-radius: 18px; padding: 22px; background: linear-gradient(130deg, color-mix(in srgb, #e9f2ec 60%, var(--dash-surface)), var(--dash-surface) 52%); box-shadow: 0 8px 28px rgba(20,31,25,.035); }
.ecom-dashboard__readiness-summary { display: grid; align-content: start; padding: 4px 8px; }
.ecom-dashboard__readiness-summary > span { color: #258f73; font-size: 9px; font-weight: 750; letter-spacing: .17em; }
.ecom-dashboard__readiness-summary h2 { margin: 5px 0 0; color: var(--dash-ink); font-size: 20px; letter-spacing: -.025em; }
.ecom-dashboard__readiness-summary p { max-width: 330px; margin: 10px 0 0; color: var(--dash-muted); font-size: 11px; line-height: 1.65; }
.ecom-dashboard__readiness-summary > strong { margin-top: 20px; color: #17241f; font-size: 46px; font-variant-numeric: tabular-nums; letter-spacing: -.055em; line-height: 1; }
.ecom-dashboard__readiness-summary > strong em { color: #258f73; font-size: 17px; font-style: normal; }
.ecom-dashboard__readiness-summary > small { margin-top: 5px; color: var(--dash-muted); font-size: 10px; }
.ecom-dashboard__readiness-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 10px; }
.ecom-dashboard__readiness-item { display: grid; min-width: 0; align-content: start; gap: 12px; border: 1px solid var(--dash-line); border-radius: 13px; padding: 15px; color: var(--dash-ink); text-align: left; background: color-mix(in srgb, var(--dash-surface) 94%, transparent); cursor: pointer; box-shadow: 0 4px 14px rgba(20,31,25,.025); transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease; }
.ecom-dashboard__readiness-item:hover,
.ecom-dashboard__readiness-item:focus-visible { border-color: color-mix(in srgb, #258f73 38%, var(--dash-line)); box-shadow: 0 9px 22px rgba(20,31,25,.08); transform: translateY(-2px); outline: 3px solid color-mix(in srgb, #258f73 12%, transparent); outline-offset: 2px; }
.ecom-dashboard__readiness-head span { font-size: 12px; }
.ecom-dashboard__readiness-head em { color: #258f73; font-size: 12px; }
.ecom-dashboard__progress { height: 5px; background: color-mix(in srgb, var(--dash-line) 70%, transparent); }
.ecom-dashboard__progress i { min-width: 0; background: linear-gradient(90deg, #258f73, var(--dash-lime)); }
.ecom-dashboard__readiness-item > small { min-height: 34px; overflow: hidden; color: var(--dash-muted); font-size: 10px; line-height: 1.55; text-overflow: initial; white-space: normal; }
.ecom-dashboard__readiness-link { display: inline-flex; align-items: center; gap: 3px; color: #258f73; font-size: 10px; font-weight: 700; }

@media (prefers-color-scheme: dark) {
    .ecom-dashboard__readiness-summary > strong { color: var(--dash-ink); }
    .ecom-dashboard__hero { box-shadow: 0 24px 60px rgba(0,0,0,.3); }
    .ecom-dashboard__metric, .ecom-dashboard__panel, .ecom-dashboard__quick, .ecom-dashboard__readiness { box-shadow: none; }
}

@media (prefers-reduced-motion: reduce) {
    .ecom-dashboard__metric,
    .ecom-dashboard__task-stats button,
    .ecom-dashboard__focus-list button,
    .ecom-dashboard__quick-grid button,
    .ecom-dashboard__readiness-item,
    .ecom-dashboard__progress i,
    .ecom-dashboard__trend b,
    .ecom-dashboard__hero-revenue { transition: none; }
    .ecom-dashboard__metric:hover,
    .ecom-dashboard__quick-grid button:hover,
    .ecom-dashboard__readiness-item:hover { transform: none; }
}

@media (max-width: 1500px) {
    .ecom-dashboard__metric, .ecom-dashboard__metric:nth-child(n+5) { min-height: 138px; grid-column: span 4; grid-template-columns: auto 1fr auto; grid-template-rows: auto auto 1fr auto; }
    .ecom-dashboard__metric:nth-child(n+5) .ecom-dashboard__metric-icon { grid-row: 1 / span 2; }
    .ecom-dashboard__metric:nth-child(n+5) strong { grid-column: 2 / 4; grid-row: 2; font-size: 30px; text-align: left; }
    .ecom-dashboard__metric:nth-child(n+5) small { grid-column: 1 / 4; grid-row: 3; align-self: end; }
    .ecom-dashboard__metric:nth-child(n+5) .ecom-dashboard__metric-link { grid-column: 1 / 4; grid-row: 4; }
    .ecom-dashboard__quick-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}

@media (max-width: 1180px) {
    .ecom-dashboard__hero { grid-template-columns: minmax(0, 1fr) 320px; gap: 24px; padding: 32px; }
    .ecom-dashboard__hero h1 { font-size: 36px; }
    .ecom-dashboard__score-row { grid-template-columns: 96px minmax(0, 1fr); gap: 13px; }
    .ecom-dashboard__score { width: 96px; height: 96px; }
    .ecom-dashboard__score strong { margin-top: 22px; font-size: 27px; }
    .ecom-dashboard__score small { bottom: 19px; }
    .ecom-dashboard__main { grid-template-columns: 1fr; }
    .ecom-dashboard__side-column { grid-template-columns: minmax(0, .9fr) minmax(0, 1.1fr); align-items: start; }
    .ecom-dashboard__focus-panel.is-wide { grid-template-columns: 1fr; }
    .ecom-dashboard__focus-list,
    .ecom-dashboard__focus-panel.is-wide .ecom-dashboard__focus-list { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .ecom-dashboard__readiness { grid-template-columns: 1fr; }
    .ecom-dashboard__readiness-summary { grid-template-columns: 1fr auto; align-items: end; column-gap: 24px; }
    .ecom-dashboard__readiness-summary > span, .ecom-dashboard__readiness-summary h2, .ecom-dashboard__readiness-summary p { grid-column: 1; }
    .ecom-dashboard__readiness-summary > strong { grid-column: 2; grid-row: 1 / 4; margin: 0; }
    .ecom-dashboard__readiness-summary > small { grid-column: 2; text-align: right; }
}

@media (max-width: 900px) {
    .ecom-dashboard { gap: 18px; }
    .ecom-dashboard__hero { grid-template-columns: 1fr; }
    .ecom-dashboard__command { grid-template-columns: 1fr 1.1fr; }
    .ecom-dashboard__command-head, .ecom-dashboard__command-stats { grid-column: 1 / 3; }
    .ecom-dashboard__score-row { grid-column: 1 / 3; grid-template-columns: 96px 1fr; }
    .ecom-dashboard__metric, .ecom-dashboard__metric:nth-child(n+5) { grid-column: span 6; }
    .ecom-dashboard__task-stats { grid-template-columns: 1fr; }
    .ecom-dashboard__side-column { grid-template-columns: 1fr; }
    .ecom-dashboard__focus-list { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .ecom-dashboard__readiness-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

@media (max-width: 640px) {
    .ecom-dashboard__hero { min-height: 0; border-radius: 17px; padding: 26px 20px; }
    .ecom-dashboard__hero h1 { display: grid; gap: 5px; font-size: 31px; }
    .ecom-dashboard__hero p { font-size: 13px; }
    .ecom-dashboard__command { display: grid; padding: 16px; }
    .ecom-dashboard__command-stats { grid-template-columns: 1fr; }
    .ecom-dashboard__block-head { align-items: flex-start; flex-direction: column; gap: 7px; }
    .ecom-dashboard__metric, .ecom-dashboard__metric:nth-child(n+5) { grid-column: span 12; }
    .ecom-dashboard__focus-list, .ecom-dashboard__focus-panel.is-wide .ecom-dashboard__focus-list, .ecom-dashboard__quick-grid, .ecom-dashboard__readiness-grid { grid-template-columns: 1fr; }
    .ecom-dashboard__panel > .el-card__header, .ecom-dashboard__panel > .el-card__body, .ecom-dashboard__revenue, .ecom-dashboard__focus-panel, .ecom-dashboard__quick, .ecom-dashboard__readiness { padding: 16px; }
    .ecom-dashboard__section-head { align-items: flex-start; flex-direction: column; }
    .ecom-dashboard__section-head .el-button { align-self: flex-start; }
    .ecom-dashboard__readiness-summary { display: grid; grid-template-columns: 1fr; }
    .ecom-dashboard__readiness-summary > span,
    .ecom-dashboard__readiness-summary h2,
    .ecom-dashboard__readiness-summary p,
    .ecom-dashboard__readiness-summary > strong,
    .ecom-dashboard__readiness-summary > small { grid-column: 1; grid-row: auto; text-align: left; }
    .ecom-dashboard__readiness-summary > strong { margin-top: 15px; }
}

/* 框架融合修正：收回营销页式黑绿视觉，保持租户后台的浅色、蓝色和紧凑尺度。 */
.ecom-dashboard__hero {
    min-height: 248px;
    grid-template-columns: minmax(0, 1.48fr) minmax(330px, .72fr);
    gap: 30px;
    border-color: var(--dash-line);
    border-radius: 16px;
    padding: 30px 32px;
    color: var(--dash-ink);
    background:
        radial-gradient(circle at 73% 5%, color-mix(in srgb, var(--el-color-primary) 10%, transparent), transparent 31%),
        linear-gradient(135deg, color-mix(in srgb, var(--el-color-primary) 5%, var(--dash-surface)), var(--dash-surface) 48%, color-mix(in srgb, #20a887 5%, var(--dash-surface)));
    box-shadow: 0 8px 26px rgba(31, 45, 38, .06);
}

.ecom-dashboard__hero-grid {
    opacity: .3;
    background-image: linear-gradient(color-mix(in srgb, var(--el-color-primary) 8%, transparent) 1px, transparent 1px), linear-gradient(90deg, color-mix(in srgb, var(--el-color-primary) 8%, transparent) 1px, transparent 1px);
    mask-image: linear-gradient(90deg, #000, transparent 68%);
}

.ecom-dashboard__hero-glow {
    top: -220px;
    right: 18%;
    opacity: .55;
    background: radial-gradient(circle, color-mix(in srgb, var(--el-color-primary) 11%, transparent), transparent 68%);
    filter: none;
}

.ecom-dashboard__eyebrow { margin-bottom: 14px; color: var(--el-color-primary); font-size: 11px; letter-spacing: .08em; }
.ecom-dashboard__eyebrow i { background: var(--el-color-primary); box-shadow: 0 0 0 4px color-mix(in srgb, var(--el-color-primary) 10%, transparent); }
.ecom-dashboard__hero h1 { color: var(--dash-ink); font-size: clamp(28px, 2.3vw, 36px); font-weight: 680; letter-spacing: -.035em; line-height: 1.18; }
.ecom-dashboard__hero h1 strong { color: var(--dash-ink); font-weight: 680; }
.ecom-dashboard__hero h1 strong::after { display: none; }
.ecom-dashboard__hero p { max-width: 610px; margin-top: 14px; color: var(--dash-muted); font-size: 13px; line-height: 1.75; }

.ecom-dashboard__hero-meta { margin-top: 18px; color: var(--dash-muted); }
.ecom-dashboard__hero-meta b { color: var(--dash-ink); }
.ecom-dashboard__hero-meta span > i.is-ready { background: #20a887; }
.ecom-dashboard__hero-meta span > i.is-running { background: var(--el-color-primary); box-shadow: 0 0 0 4px color-mix(in srgb, var(--el-color-primary) 8%, transparent); }
.ecom-dashboard__hero-revenue { position: relative; z-index: 1; display: grid; width: min(760px, 100%); min-width: 0; grid-template-columns: minmax(160px, 1.35fr) repeat(3, minmax(92px, .7fr)) auto; align-items: center; gap: 10px 16px; margin-top: 21px; border: 1px solid var(--dash-line); border-radius: 12px; padding: 11px 13px 11px 16px; color: var(--dash-ink); text-align: left; background: color-mix(in srgb, var(--dash-surface) 88%, transparent); box-shadow: 0 5px 18px rgba(31,45,38,.035); cursor: pointer; transition: border-color .2s ease, box-shadow .2s ease, transform .2s ease; }
.ecom-dashboard__hero-revenue:hover,
.ecom-dashboard__hero-revenue:focus-visible { border-color: color-mix(in srgb, #20a887 36%, var(--dash-line)); box-shadow: 0 10px 24px rgba(31,45,38,.08); transform: translateY(-1px); outline: 3px solid color-mix(in srgb, #20a887 11%, transparent); outline-offset: 2px; }
.ecom-dashboard__hero-revenue > span { display: grid; min-width: 0; gap: 3px; }
.ecom-dashboard__hero-revenue small { overflow: hidden; color: var(--dash-muted); font-size: 9px; font-weight: 550; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__hero-revenue strong { overflow: hidden; color: #168467; font-size: 23px; font-variant-numeric: tabular-nums; letter-spacing: -.04em; line-height: 1.05; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__hero-revenue b { overflow: hidden; color: var(--dash-ink); font-size: 12px; font-variant-numeric: tabular-nums; text-overflow: ellipsis; white-space: nowrap; }
.ecom-dashboard__hero-revenue > .el-icon { color: var(--el-color-primary); }

.ecom-dashboard__command {
    gap: 14px;
    border-color: var(--dash-line);
    border-radius: 13px;
    padding: 18px;
    color: var(--dash-ink);
    background: color-mix(in srgb, var(--el-color-primary) 3%, var(--dash-surface));
    box-shadow: none;
    backdrop-filter: none;
}

.ecom-dashboard__command-head { color: var(--dash-muted); font-size: 10px; letter-spacing: .08em; }
.ecom-dashboard__score { background: conic-gradient(var(--el-color-primary) var(--config-percent), color-mix(in srgb, var(--dash-line) 72%, transparent) 0); box-shadow: none; }
.ecom-dashboard__score::before { border-color: var(--dash-line); background: var(--dash-surface); }
.ecom-dashboard__score strong { color: var(--dash-ink); }
.ecom-dashboard__score span { color: var(--el-color-primary); }
.ecom-dashboard__score small { color: var(--dash-muted); }
.ecom-dashboard__command-copy > span { color: var(--el-color-primary); letter-spacing: .06em; }
.ecom-dashboard__command-copy > strong { color: var(--dash-ink); }
.ecom-dashboard__command-copy > small { color: var(--dash-muted); }
.ecom-dashboard__command-stats { border-color: var(--dash-line); background: var(--dash-line); }
.ecom-dashboard__command-stats button { color: var(--dash-muted); background: var(--dash-surface); }
.ecom-dashboard__command-stats button:hover,
.ecom-dashboard__command-stats button:focus-visible { background: var(--dash-soft); outline-color: color-mix(in srgb, var(--el-color-primary) 22%, transparent); }
.ecom-dashboard__command-stats strong { color: var(--dash-ink); }

.ecom-dashboard__block-head span,
.ecom-dashboard__section-head > div > span,
.ecom-dashboard__focus-head span:first-child,
.ecom-dashboard__readiness-summary > span { color: var(--el-color-primary); letter-spacing: .08em; }

.ecom-dashboard__focus-panel {
    border-color: var(--dash-line);
    color: var(--dash-ink);
    background: var(--dash-surface);
    box-shadow: 0 8px 28px rgba(20,31,25,.045);
}
.ecom-dashboard__focus-panel::after { display: none; }
.ecom-dashboard__focus-head h2 { color: var(--dash-ink); }
.ecom-dashboard__focus-head p { color: var(--dash-muted); }
.ecom-dashboard__focus-date { border-color: var(--dash-line); color: var(--dash-muted) !important; background: var(--dash-soft); }
.ecom-dashboard__focus-list button { border-color: var(--dash-line); color: var(--dash-ink); background: var(--dash-soft); }
.ecom-dashboard__focus-list button:hover,
.ecom-dashboard__focus-list button:focus-visible { border-color: var(--el-color-primary-light-5); background: color-mix(in srgb, var(--el-color-primary) 4%, var(--dash-surface)); outline-color: color-mix(in srgb, var(--el-color-primary) 10%, transparent); }
.ecom-dashboard__focus-icon { color: var(--dash-muted); background: var(--dash-surface); }
.ecom-dashboard__focus-list small { color: var(--dash-muted); }
.ecom-dashboard__focus-list em { color: var(--dash-ink); }
.ecom-dashboard__focus-arrow { color: var(--dash-muted); }
.ecom-dashboard__main { align-items: stretch; }
.ecom-dashboard__revenue,
.ecom-dashboard__focus-panel { width: 100%; align-self: stretch; }

.ecom-dashboard__readiness { background: linear-gradient(130deg, color-mix(in srgb, var(--el-color-primary) 3%, var(--dash-surface)), var(--dash-surface) 52%); }
.ecom-dashboard__readiness-summary > strong { color: var(--dash-ink); }
.ecom-dashboard__readiness-summary > strong em,
.ecom-dashboard__readiness-head em,
.ecom-dashboard__readiness-link { color: var(--el-color-primary); }
.ecom-dashboard__progress i { background: linear-gradient(90deg, var(--el-color-primary), #20a887); }

@media (max-width: 1180px) {
    .ecom-dashboard__hero { grid-template-columns: minmax(0, 1fr) 320px; padding: 28px; }
}

@media (max-width: 900px) {
    .ecom-dashboard__hero { grid-template-columns: 1fr; }
}

@media (max-width: 640px) {
    .ecom-dashboard__hero { padding: 22px 18px; }
    .ecom-dashboard__hero h1 { font-size: 27px; }
    .ecom-dashboard__hero-revenue { grid-template-columns: repeat(2, minmax(0, 1fr)); padding: 13px 14px; }
    .ecom-dashboard__hero-revenue > span:first-child { grid-column: 1 / 3; }
    .ecom-dashboard__hero-revenue > .el-icon { position: absolute; top: 18px; right: 14px; }
    .ecom-dashboard__task-health { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .ecom-dashboard__task-health > div { grid-column: 1 / 3; }
    .ecom-dashboard__task-health > span { border-top: 1px solid var(--dash-line); border-left: 0; padding: 8px 6px 3px; }
}
</style>
