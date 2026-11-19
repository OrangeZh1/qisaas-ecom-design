<template>
    <div class="ecom-credit-log-page">
        <el-card shadow="never" class="!border-none">
            <div class="ecom-credit-log-heading">
                <div>
                    <h2>积分明细</h2>
                    <p>记录套餐发放、任务消耗、退款和后台调整，金额余额不计入积分。</p>
                </div>
                <div class="ecom-credit-log-legend">
                    <span><i class="is-inc"></i>获得积分</span>
                    <span><i class="is-dec"></i>消耗积分</span>
                </div>
            </div>
            <el-form inline class="mt-4">
                <el-form-item label="关键词">
                    <el-input v-model="formData.keyword" placeholder="用户/流水号/来源单号" clearable class="w-[230px]" />
                </el-form-item>
                <el-form-item label="变动方向">
                    <el-select v-model="formData.action" clearable placeholder="请选择方向" class="w-[120px]" style="width: 132px">
                        <el-option label="增加" value="inc" />
                        <el-option label="扣减" value="dec" />
                    </el-select>
                </el-form-item>
                <el-form-item label="开始日期">
                    <el-date-picker v-model="formData.start_time" type="date" value-format="YYYY-MM-DD" class="w-[150px]" />
                </el-form-item>
                <el-form-item label="结束日期">
                    <el-date-picker v-model="formData.end_time" type="date" value-format="YYYY-MM-DD" class="w-[150px]" />
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无积分流水">
                <el-table-column label="用户" min-width="210">
                    <template #default="{ row }">
                        <div class="ecom-credit-user">
                            <el-avatar :src="row.avatar" :size="34">{{ row.nickname || row.account || row.user_id }}</el-avatar>
                            <div>
                                <strong>{{ row.nickname || row.account || `用户 ${row.user_id}` }}</strong>
                                <small>{{ row.mobile || row.sn || '未绑定手机号' }}</small>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="类型" min-width="120">
                    <template #default="{ row }">
                        <el-tag :type="row.action === 'inc' ? 'success' : 'warning'" effect="plain">{{ row.change_type_text }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="积分变动" width="120" align="right">
                    <template #default="{ row }">
                        <strong :class="['ecom-credit-amount', row.action === 'inc' ? 'is-inc' : 'is-dec']">{{ row.signed_amount }}</strong>
                    </template>
                </el-table-column>
                <el-table-column label="变动前" prop="before_credits" width="100" align="right" />
                <el-table-column label="变动后" prop="after_credits" width="100" align="right" />
                <el-table-column label="业务场景" min-width="150">
                    <template #default="{ row }">{{ row.scene_code || '-' }}</template>
                </el-table-column>
                <el-table-column label="来源单号" min-width="180">
                    <template #default="{ row }">
                        <div class="ecom-credit-source">
                            <span>{{ row.source_no || '-' }}</span>
                            <small>{{ row.source_type || row.log_no || '' }}</small>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="备注" prop="remark" min-width="180" show-overflow-tooltip />
                <el-table-column label="时间" prop="create_time" min-width="170" />
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>
    </div>
</template>

<script lang="ts" setup>
import { onMounted, reactive } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import { creditLogLists } from '../../api/ecom_design'

const formData = reactive({
    keyword: '',
    action: '',
    start_time: '',
    end_time: ''
})
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: creditLogLists, params: formData })

onMounted(getLists)
</script>

<style scoped>
.ecom-credit-log-page {
    display: grid;
    gap: 16px;
}

.ecom-credit-log-heading {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 24px;
}

.ecom-credit-log-heading h2 {
    margin: 0;
    color: var(--el-text-color-primary, #1f2937);
    font-size: 18px;
    font-weight: 650;
}

.ecom-credit-log-heading p {
    margin: 7px 0 0;
    color: var(--el-text-color-secondary, #7a8499);
    font-size: 13px;
}

.ecom-credit-log-legend {
    display: flex;
    gap: 16px;
    color: var(--el-text-color-secondary, #64748b);
    font-size: 13px;
    white-space: nowrap;
}

.ecom-credit-log-legend span {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

.ecom-credit-log-legend i {
    width: 8px;
    height: 8px;
    border-radius: 50%;
}

.ecom-credit-log-legend i.is-inc { background: #16a34a; }
.ecom-credit-log-legend i.is-dec { background: #d97706; }

.ecom-credit-user {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.ecom-credit-user div,
.ecom-credit-source {
    display: grid;
    gap: 3px;
    min-width: 0;
}

.ecom-credit-user strong,
.ecom-credit-source span {
    overflow: hidden;
    color: var(--el-text-color-primary, #1f2937);
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.ecom-credit-user small,
.ecom-credit-source small {
    overflow: hidden;
    color: var(--el-text-color-secondary, #8a94a6);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.ecom-credit-amount {
    font-variant-numeric: tabular-nums;
}

.ecom-credit-amount.is-inc { color: #15803d; }
.ecom-credit-amount.is-dec { color: #b45309; }

@media (max-width: 900px) {
    .ecom-credit-log-heading {
        display: grid;
    }
}
</style>
