<template>
    <div>
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词">
                    <el-input v-model="formData.keyword" placeholder="订单号/用户/方案" clearable @keyup.enter="resetPage" />
                </el-form-item>
                <el-form-item label="支付状态">
                    <el-select v-model="formData.pay_status" clearable placeholder="请选择状态" style="width: 132px">
                        <el-option label="待支付" :value="0" />
                        <el-option label="已支付" :value="1" />
                        <el-option label="已退款" :value="2" />
                        <el-option label="已关闭" :value="3" />
                    </el-select>
                </el-form-item>
                <el-form-item label="支付方式">
                    <el-select v-model="formData.pay_way" clearable placeholder="请选择方式" style="width: 140px">
                        <el-option label="余额" value="balance" />
                        <el-option label="微信支付" value="wechat" />
                        <el-option label="支付宝" value="alipay" />
                        <el-option label="后台录入" value="manual" />
                        <el-option label="卡密兑换" value="card" />
                    </el-select>
                </el-form-item>
                <el-form-item label="开始日期"><el-date-picker v-model="formData.start_time" type="date" value-format="YYYY-MM-DD" style="width: 150px" /></el-form-item>
                <el-form-item label="结束日期"><el-date-picker v-model="formData.end_time" type="date" value-format="YYYY-MM-DD" style="width: 150px" /></el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <el-table v-loading="pager.loading" :data="pager.lists" empty-text="暂无方案订单">
                <el-table-column label="订单号" prop="order_no" min-width="190" show-overflow-tooltip />
                <el-table-column label="用户" min-width="180">
                    <template #default="{ row }">
                        <div class="ecom-order-user">
                            <strong>{{ row.nickname || row.account || `用户 ${row.user_id}` }}</strong>
                            <small>{{ row.mobile || row.sn || '-' }}</small>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="方案" min-width="180">
                    <template #default="{ row }">
                        <div class="ecom-order-user">
                            <strong>{{ row.package_name || '-' }}</strong>
                            <small>{{ row.product_type === 'credit' ? `积分 · ${Number(row.credit_amount || 0).toLocaleString()} 点` : '套餐' }} · {{ row.package_code || '-' }}</small>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="订单金额" width="110" align="right">
                    <template #default="{ row }">￥{{ Number(row.order_amount || 0).toFixed(2) }}</template>
                </el-table-column>
                <el-table-column label="实付金额" width="110" align="right">
                    <template #default="{ row }">￥{{ Number(row.pay_amount || 0).toFixed(2) }}</template>
                </el-table-column>
                <el-table-column label="支付方式" prop="pay_way_text" width="110" />
                <el-table-column label="支付状态" width="100">
                    <template #default="{ row }"><el-tag :type="payStatusTag(row.pay_status)" effect="plain">{{ row.pay_status_text }}</el-tag></template>
                </el-table-column>
                <el-table-column label="创建时间" prop="create_time" min-width="170" />
                <el-table-column label="操作" width="90" fixed="right">
                    <template #default="{ row }"><el-button link type="primary" v-perms="['app.ecom_design.package_order/detail']" @click="openDetail(row)">详情</el-button></template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <el-drawer v-model="showDetail" title="方案订单详情" size="560px">
            <div v-loading="detailLoading">
                <el-descriptions :column="1" border>
                    <el-descriptions-item label="订单号">{{ detail.order_no || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="用户">{{ detail.nickname || detail.account || `用户 ${detail.user_id || '-'}` }}</el-descriptions-item>
                    <el-descriptions-item label="方案">{{ detail.package_name || '-' }}（{{ detail.product_type === 'credit' ? `${Number(detail.credit_amount || 0).toLocaleString()} 积分` : '套餐' }}）</el-descriptions-item>
                    <el-descriptions-item label="订单金额">￥{{ Number(detail.order_amount || 0).toFixed(2) }}</el-descriptions-item>
                    <el-descriptions-item label="实付金额">￥{{ Number(detail.pay_amount || 0).toFixed(2) }}</el-descriptions-item>
                    <el-descriptions-item label="支付方式">{{ detail.pay_way_text || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="支付状态">{{ detail.pay_status_text || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="支付时间">{{ detail.pay_time || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="退款时间">{{ detail.refund_time || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="来源">{{ detail.source || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="备注">{{ detail.remark || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="创建时间">{{ detail.create_time || '-' }}</el-descriptions-item>
                </el-descriptions>
            </div>
        </el-drawer>
    </div>
</template>

<script lang="ts" setup>
import { onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import { packageOrderLists, packageOrderDetail } from '../../api/ecom_design'

const formData = reactive({ keyword: '', pay_status: null, pay_way: '', start_time: '', end_time: '' })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: packageOrderLists, params: formData })
const showDetail = ref(false)
const detailLoading = ref(false)
const detail = reactive<any>({})
const payStatusTag = (status: number) => {
    if (status === 1) return 'success'
    if (status === 2 || status === 3) return 'info'
    return 'warning'
}
const openDetail = async (row: any) => {
    showDetail.value = true
    detailLoading.value = true
    try {
        Object.assign(detail, await packageOrderDetail({ id: row.id }) || {})
    } finally {
        detailLoading.value = false
    }
}
onMounted(getLists)
</script>

<style scoped>
.ecom-order-user {
    display: grid;
    gap: 3px;
    min-width: 0;
}

.ecom-order-user strong,
.ecom-order-user small {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.ecom-order-user strong {
    color: var(--el-text-color-primary, #1f2937);
    font-weight: 600;
}

.ecom-order-user small {
    color: var(--el-text-color-secondary, #7a8499);
}
</style>
