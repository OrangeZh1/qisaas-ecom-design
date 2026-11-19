<template>
    <div class="ecom-user-page">
        <el-card shadow="never" class="!border-none">
            <el-form inline>
                <el-form-item label="关键词">
                    <el-input v-model="formData.keyword" placeholder="账号/昵称/手机号/邮箱" clearable />
                </el-form-item>
                <el-form-item label="套餐">
                    <el-select v-model="formData.package_code" clearable placeholder="请选择套餐" class="w-[170px]" style="width: 180px">
                        <el-option v-for="item in packageOptionsList" :key="item.code" :label="item.name" :value="item.code" />
                    </el-select>
                </el-form-item>
                <el-form-item label="账号状态">
                    <el-select v-model="formData.account_status" clearable placeholder="请选择状态" class="w-[132px]" style="width: 132px">
                        <el-option label="正常" :value="0" />
                        <el-option label="禁用" :value="1" />
                    </el-select>
                </el-form-item>
                <el-form-item>
                    <el-button type="primary" @click="resetPage">查询</el-button>
                    <el-button @click="resetParams">重置</el-button>
                </el-form-item>
            </el-form>
        </el-card>

        <el-card shadow="never" class="!border-none mt-4">
            <el-button type="primary" v-perms="['app.ecom_design.user/add']" @click="openEdit()">
                <template #icon><icon name="el-icon-Plus" /></template>
                新增
            </el-button>
            <el-table v-loading="pager.loading" :data="pager.lists" size="large" class="mt-4">
                <el-table-column label="用户" min-width="220">
                    <template #default="{ row }">
                        <div class="ecom-user-cell">
                            <el-avatar :src="row.avatar" :size="36">{{ row.nickname || row.account || row.id }}</el-avatar>
                            <div>
                                <strong>{{ row.nickname || '-' }}</strong>
                                <small>{{ row.account || '-' }} / {{ row.mobile || row.email || '未绑定联系方式' }}</small>
                            </div>
                        </div>
                    </template>
                </el-table-column>
                <el-table-column label="套餐" min-width="150">
                    <template #default="{ row }">
                        <el-tag :type="row.package_code ? 'success' : 'info'" effect="plain">{{ row.package_name }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="账户余额" min-width="120" align="right">
                    <template #default="{ row }">
                        <strong class="ecom-money-balance">¥{{ Number(row.user_money || 0).toFixed(2) }}</strong>
                    </template>
                </el-table-column>
                <el-table-column label="积分余额" min-width="110" align="right">
                    <template #default="{ row }">
                        <strong class="ecom-credit-balance">{{ Number(row.credit_balance || 0).toLocaleString() }}</strong>
                    </template>
                </el-table-column>
                <el-table-column label="生成额度" min-width="150">
                    <template #default="{ row }">{{ row.generation_used }} / {{ row.generation_quota }}</template>
                </el-table-column>
                <el-table-column label="分析额度" min-width="150">
                    <template #default="{ row }">{{ row.analysis_used }} / {{ row.analysis_quota }}</template>
                </el-table-column>
                <el-table-column label="视频额度" min-width="130">
                    <template #default="{ row }">{{ row.video_used }} / {{ row.video_quota }}</template>
                </el-table-column>
                <el-table-column label="任务" min-width="150">
                    <template #default="{ row }">生成 {{ row.generation_tasks }} / 分析 {{ row.analysis_tasks }}</template>
                </el-table-column>
                <el-table-column label="最近任务" prop="last_task_time" min-width="170" />
                <el-table-column label="账号状态" width="100">
                    <template #default="{ row }">
                        <el-tag :type="row.is_disable === 0 ? 'success' : 'danger'" effect="plain">{{ row.is_disable === 0 ? '正常' : '禁用' }}</el-tag>
                    </template>
                </el-table-column>
                <el-table-column label="操作" width="455" fixed="right">
                    <template #default="{ row }">
                        <el-button link type="primary" v-perms="['app.ecom_design.user/detail']" @click="openDetail(row)">详情</el-button>
                        <el-button link type="primary" v-perms="['app.ecom_design.user/edit']" @click="openEdit(row)">编辑</el-button>
                        <el-button link type="primary" v-perms="['app.ecom_design.user/save_package']" @click="openPackage(row)">套餐</el-button>
                        <el-button link type="warning" v-perms="['app.ecom_design.user/grant_credit']" @click="openCredit(row)">方案积分</el-button>
                        <el-button link type="warning" v-perms="['app.ecom_design.user/adjust_credit']" @click="openCreditAdjust(row)">调积分</el-button>
                        <el-button link type="primary" v-perms="['app.ecom_design.user/save_balance']" @click="openBalance(row)">余额</el-button>
                        <el-button link type="primary" v-perms="['app.ecom_design.user/save_quota']" @click="openQuota(row)">额度</el-button>
                        <el-button link type="danger" v-perms="['app.ecom_design.user/delete']" @click="handleDelete(row)">删除</el-button>
                    </template>
                </el-table-column>
            </el-table>
            <div class="mt-4"><pagination v-model="pager" @change="getLists" /></div>
        </el-card>

        <popup
            ref="editPopupRef"
            :title="editDialogTitle"
            :async="true"
            width="550px"
            @confirm="handleSaveUser"
            @close="handleEditClose"
        >
            <div v-loading="editLoading">
                <el-form ref="userFormRef" :model="userForm" :rules="userFormRules" label-width="84px">
                    <el-form-item label="账号" prop="account">
                        <el-input v-model="userForm.account" maxlength="32" placeholder="请输入账号" clearable />
                    </el-form-item>
                    <el-form-item label="昵称" prop="nickname">
                        <el-input v-model="userForm.nickname" maxlength="32" placeholder="请输入昵称" clearable />
                    </el-form-item>
                    <el-form-item label="真实姓名" prop="real_name">
                        <el-input v-model="userForm.real_name" maxlength="32" placeholder="请输入真实姓名" clearable />
                    </el-form-item>
                    <el-form-item label="手机号" prop="mobile">
                        <el-input v-model="userForm.mobile" maxlength="11" placeholder="请输入手机号" clearable />
                    </el-form-item>
                    <el-form-item label="邮箱" prop="email">
                        <el-input v-model="userForm.email" maxlength="255" placeholder="请输入邮箱" clearable />
                    </el-form-item>
                    <el-form-item label="性别" prop="sex">
                        <el-radio-group v-model="userForm.sex">
                            <el-radio :value="0">未知</el-radio>
                            <el-radio :value="1">男</el-radio>
                            <el-radio :value="2">女</el-radio>
                        </el-radio-group>
                    </el-form-item>
                    <el-form-item label="密码" prop="password">
                        <div class="w-full">
                            <el-input
                                v-model="userForm.password"
                                type="password"
                                show-password
                                clearable
                                autocomplete="new-password"
                                maxlength="20"
                                :placeholder="userForm.id ? '留空则不修改' : '请输入密码'"
                            />
                            <div class="form-tips">6-20位，不能是纯数字或纯字母</div>
                        </div>
                    </el-form-item>
                    <el-form-item label="确认密码" prop="password_confirm">
                        <el-input
                            v-model="userForm.password_confirm"
                            type="password"
                            show-password
                            clearable
                            autocomplete="new-password"
                            maxlength="20"
                            placeholder="请输入确认密码"
                        />
                    </el-form-item>
                    <el-form-item label="用户状态">
                        <el-switch v-model="userForm.is_disable" :active-value="0" :inactive-value="1" />
                    </el-form-item>
                </el-form>
            </div>
        </popup>

        <el-drawer v-model="showDetail" title="用户详细信息" size="600px">
            <div v-loading="detailLoading" class="ecom-user-detail">
                <el-descriptions :column="1" border>
                    <el-descriptions-item label="用户">{{ detail.nickname || detail.account || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="用户编号">{{ detail.sn || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="登录账号">{{ detail.account || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="真实姓名">{{ detail.real_name || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="手机号码">{{ detail.mobile || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="邮箱">{{ detail.email || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="性别">{{ detail.sex_text || '未知' }}</el-descriptions-item>
                    <el-descriptions-item label="注册来源">{{ detail.channel_text || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="账号状态">
                        <el-tag :type="detail.is_disable === 0 ? 'success' : 'danger'" effect="plain">{{ detail.is_disable === 0 ? '正常' : '禁用' }}</el-tag>
                    </el-descriptions-item>
                    <el-descriptions-item label="创建时间">{{ detail.create_time || '-' }}</el-descriptions-item>
                    <el-descriptions-item label="最近登录">{{ detail.login_time || '从未登录' }}</el-descriptions-item>
                    <el-descriptions-item label="账户余额">{{ detail.user_money || '0.00' }}</el-descriptions-item>
                    <el-descriptions-item label="积分余额">{{ Number(detail.credit_account?.balance || 0).toLocaleString() }}</el-descriptions-item>
                    <el-descriptions-item label="当前套餐">{{ detail.package_detail?.name || '未分配' }}</el-descriptions-item>
                    <el-descriptions-item label="套餐备注">{{ detail.package?.remark || '-' }}</el-descriptions-item>
                </el-descriptions>
                <div class="ecom-user-detail__stats">
                    <div><strong>{{ Math.max(0, Number(detail.package?.generation_quota || 0) - Number(detail.package?.generation_used || 0)).toLocaleString() }}</strong><span>剩余生成额度</span></div>
                    <div><strong>{{ Math.max(0, Number(detail.package?.analysis_quota || 0) - Number(detail.package?.analysis_used || 0)).toLocaleString() }}</strong><span>剩余分析额度</span></div>
                    <div><strong>{{ Number(detail.credit_account?.total_granted || 0).toLocaleString() }}</strong><span>累计获得积分</span></div>
                    <div><strong>{{ Number(detail.credit_account?.total_consumed || 0).toLocaleString() }}</strong><span>累计消耗积分</span></div>
                    <div><strong>{{ detail.stats?.generation?.total || 0 }}</strong><span>生成任务</span></div>
                    <div><strong>{{ detail.stats?.analysis?.total || 0 }}</strong><span>分析任务</span></div>
                </div>
            </div>
        </el-drawer>

        <el-dialog v-model="showBalance" title="调整账户余额" width="520px" align-center>
            <el-alert
                title="余额变动会写入账户流水"
                description="采用增加或扣减方式调整，避免覆盖客户刚完成支付后的最新余额。"
                type="info"
                :closable="false"
                show-icon
                class="mb-4"
            />
            <el-form label-width="96px">
                <el-form-item label="用户">
                    <el-input :model-value="activeUserText" disabled />
                </el-form-item>
                <el-form-item label="当前余额">
                    <el-input :model-value="`¥${Number(activeUser.user_money || 0).toFixed(2)}`" disabled />
                </el-form-item>
                <el-form-item label="调整方式">
                    <el-radio-group v-model="balanceForm.action">
                        <el-radio-button :value="1">增加余额</el-radio-button>
                        <el-radio-button :value="2">扣减余额</el-radio-button>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="调整金额">
                    <el-input-number
                        v-model="balanceForm.num"
                        :min="0.01"
                        :max="99999999.99"
                        :precision="2"
                        :step="10"
                        class="w-full"
                    />
                </el-form-item>
                <el-form-item label="调整后余额">
                    <el-input :model-value="`¥${balanceAfter.toFixed(2)}`" disabled />
                </el-form-item>
                <el-form-item label="调整备注" required>
                    <el-input v-model="balanceForm.remark" type="textarea" :rows="3" maxlength="128" show-word-limit placeholder="例如：活动赠送、线下补款或人工退款" />
                </el-form-item>
                <el-alert v-if="balanceError" :title="balanceError" type="error" :closable="false" show-icon />
            </el-form>
            <template #footer>
                <el-button :disabled="balanceSaving" @click="showBalance = false">取消</el-button>
                <el-button type="primary" :loading="balanceSaving" :disabled="Boolean(balanceError)" @click="handleSaveBalance">确认调整</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="showCredit" title="发放积分" width="560px" align-center>
            <el-alert
                title="积分方案只增加积分，不会更换用户的额度套餐"
                description="实际到账数量由当前启用的积分方案决定；每次发放都会写入积分流水，同一次请求重复提交不会重复到账。"
                type="warning"
                :closable="false"
                show-icon
                class="mb-4"
            />
            <el-form label-width="100px">
                <el-form-item label="用户">
                    <el-input :model-value="activeUserText" disabled />
                </el-form-item>
                <el-form-item label="当前积分">
                    <el-input :model-value="Number(activeUser.credit_balance || 0).toLocaleString()" disabled />
                </el-form-item>
                <el-form-item label="积分方案" required>
                    <el-select v-model="creditGrantForm.package_code" class="w-full" placeholder="请选择启用的积分方案">
                        <el-option
                            v-for="item in creditPackageOptionsList"
                            :key="item.code"
                            :label="`${item.name}（+${Number(item.credit_amount || 0).toLocaleString()} 积分）`"
                            :value="item.code"
                        />
                    </el-select>
                    <div v-if="!creditPackageOptionsList.length" class="form-tips text-red-500">暂无启用的积分方案，请先到套餐管理创建并启用“积分”类型方案。</div>
                </el-form-item>
                <el-form-item label="本次增加">
                    <el-input :model-value="`${creditGrantAmount.toLocaleString()} 积分`" disabled />
                </el-form-item>
                <el-form-item label="发放后积分">
                    <el-input :model-value="creditAfter.toLocaleString()" disabled />
                </el-form-item>
                <el-form-item label="发放备注" required>
                    <el-input v-model="creditGrantForm.remark" type="textarea" :rows="3" maxlength="128" show-word-limit placeholder="例如：活动赠送、售后补偿或线下购买" />
                </el-form-item>
                <el-alert v-if="creditGrantError" :title="creditGrantError" type="error" :closable="false" show-icon />
            </el-form>
            <template #footer>
                <el-button :disabled="creditSaving" @click="showCredit = false">取消</el-button>
                <el-button type="primary" :loading="creditSaving" :disabled="Boolean(creditGrantError)" @click="handleGrantCredit">确认发放</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="showCreditAdjust" title="自定义调整积分" width="540px" align-center>
            <el-alert
                title="自定义积分调整会写入独立流水"
                description="增加与扣减均按差额原子执行；重复提交同一次请求不会重复变动，扣减不能超过客户当前积分。"
                type="warning"
                :closable="false"
                show-icon
                class="mb-4"
            />
            <el-form label-width="100px">
                <el-form-item label="用户">
                    <el-input :model-value="activeUserText" disabled />
                </el-form-item>
                <el-form-item label="当前积分">
                    <el-input :model-value="Number(activeUser.credit_balance || 0).toLocaleString()" disabled />
                </el-form-item>
                <el-form-item label="调整方式">
                    <el-radio-group v-model="creditAdjustForm.action">
                        <el-radio-button :value="1">增加积分</el-radio-button>
                        <el-radio-button :value="2">扣减积分</el-radio-button>
                    </el-radio-group>
                </el-form-item>
                <el-form-item label="调整数量" required>
                    <el-input-number
                        v-model="creditAdjustForm.credit_amount"
                        :min="1"
                        :max="1000000000"
                        :precision="0"
                        :step="100"
                        class="w-full"
                    />
                </el-form-item>
                <el-form-item label="调整后积分">
                    <el-input :model-value="creditAdjustAfter.toLocaleString()" disabled />
                </el-form-item>
                <el-form-item label="调整备注" required>
                    <el-input v-model="creditAdjustForm.remark" type="textarea" :rows="3" maxlength="128" show-word-limit placeholder="例如：活动补偿、违规扣回或人工账务修正" />
                </el-form-item>
                <el-alert v-if="creditAdjustError" :title="creditAdjustError" type="error" :closable="false" show-icon />
            </el-form>
            <template #footer>
                <el-button :disabled="creditAdjustSaving" @click="showCreditAdjust = false">取消</el-button>
                <el-button type="primary" :loading="creditAdjustSaving" :disabled="Boolean(creditAdjustError)" @click="handleAdjustCredit">确认调整</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="showPackage" title="调整用户套餐" width="760px" align-center>
            <el-form label-width="120px">
                <el-form-item label="用户">
                    <el-input :model-value="activeUserText" disabled />
                </el-form-item>
                <el-form-item label="套餐">
                    <el-select v-model="packageForm.package_code" class="w-full" @change="applyPackageDefaults">
                        <el-option v-for="item in packageOptionsList" :key="item.code" :label="item.name" :value="item.code" />
                    </el-select>
                </el-form-item>
                <div class="ecom-quota-grid">
                    <el-form-item label="开始日期">
                        <el-date-picker v-model="packageForm.start_time" type="date" value-format="YYYY-MM-DD" class="w-full" />
                    </el-form-item>
                    <el-form-item label="到期日期">
                        <el-date-picker v-model="packageForm.end_time" type="date" value-format="YYYY-MM-DD" class="w-full" />
                    </el-form-item>
                    <el-form-item label="生成额度">
                        <el-input-number v-model="packageForm.generation_quota" :min="0" class="w-full" />
                    </el-form-item>
                    <el-form-item label="已用生成">
                        <el-input-number v-model="packageForm.generation_used" :min="0" class="w-full" />
                    </el-form-item>
                    <el-form-item label="分析额度">
                        <el-input-number v-model="packageForm.analysis_quota" :min="0" class="w-full" />
                    </el-form-item>
                    <el-form-item label="已用分析">
                        <el-input-number v-model="packageForm.analysis_used" :min="0" class="w-full" />
                    </el-form-item>
                    <el-form-item label="视频额度">
                        <el-input-number v-model="packageForm.video_quota" :min="0" class="w-full" />
                    </el-form-item>
                    <el-form-item label="已用视频">
                        <el-input-number v-model="packageForm.video_used" :min="0" class="w-full" />
                    </el-form-item>
                    <el-form-item label="并发数">
                        <el-input-number v-model="packageForm.concurrent_limit" :min="1" class="w-full" />
                    </el-form-item>
                    <el-form-item label="状态">
                        <el-switch v-model="packageForm.status" :active-value="1" :inactive-value="0" />
                    </el-form-item>
                </div>
                <el-form-item label="备注">
                    <el-input v-model="packageForm.remark" type="textarea" :rows="3" placeholder="内部运营备注" />
                </el-form-item>
            </el-form>
            <template #footer>
                <el-button @click="showPackage = false">取消</el-button>
                <el-button type="primary" @click="handleSavePackage">保存</el-button>
            </template>
        </el-dialog>

        <el-dialog v-model="showQuota" title="单独设置客户额度" width="620px" align-center>
            <el-alert
                title="独立额度不会强制更换套餐"
                description="已有套餐时只更新该客户的生成额度；未分配套餐时会自动建立“自定义额度”账户。已用量和积分保持不变。"
                type="info"
                :closable="false"
                show-icon
                class="mb-4"
            />
            <el-form label-width="110px">
                <el-form-item label="用户">
                    <el-input :model-value="activeUserText" disabled />
                </el-form-item>
                <div class="ecom-quota-grid">
                    <el-form-item label="图片总额度">
                        <div class="w-full">
                            <el-input-number v-model="quotaForm.generation_quota" :min="0" class="w-full" />
                            <div class="form-tips">当前已用 {{ Number(activeUser.generation_used || 0).toLocaleString() }} 张</div>
                        </div>
                    </el-form-item>
                    <el-form-item label="分析总额度">
                        <div class="w-full">
                            <el-input-number v-model="quotaForm.analysis_quota" :min="0" class="w-full" />
                            <div class="form-tips">当前已用 {{ Number(activeUser.analysis_used || 0).toLocaleString() }} 次</div>
                        </div>
                    </el-form-item>
                    <el-form-item label="视频总额度">
                        <div class="w-full">
                            <el-input-number v-model="quotaForm.video_quota" :min="0" class="w-full" />
                            <div class="form-tips">当前已用 {{ Number(activeUser.video_used || 0).toLocaleString() }} 条</div>
                        </div>
                    </el-form-item>
                    <el-form-item label="任务并发数">
                        <el-input-number v-model="quotaForm.concurrent_limit" :min="1" class="w-full" />
                    </el-form-item>
                </div>
            </el-form>
            <template #footer>
                <el-button @click="showQuota = false">取消</el-button>
                <el-button type="primary" @click="handleSaveQuota">保存额度</el-button>
            </template>
        </el-dialog>
    </div>
</template>

<script lang="ts" setup>
import { computed, nextTick, onMounted, reactive, ref } from 'vue'
import { usePaging } from '@/hooks/usePaging'
import feedback from '@/utils/feedback'
import { userLists, userDetail, userAdd, userEdit, userDelete, userSavePackage, userSaveQuota, userGrantCredit, userAdjustCredit, userSaveBalance, packageOptions } from '../../api/ecom_design'

const formData = reactive({ keyword: '', package_code: '', account_status: null })
const { pager, getLists, resetParams, resetPage } = usePaging({ fetchFun: userLists, params: formData })
const packageOptionsList = ref<any[]>([])
const creditPackageOptionsList = ref<any[]>([])
const showDetail = ref(false)
const showPackage = ref(false)
const showQuota = ref(false)
const showBalance = ref(false)
const showCredit = ref(false)
const showCreditAdjust = ref(false)
const detailLoading = ref(false)
const editLoading = ref(false)
const userSaving = ref(false)
const balanceSaving = ref(false)
const creditSaving = ref(false)
const creditAdjustSaving = ref(false)
const editPopupRef = ref<any>()
const userFormRef = ref<any>()
const detail = reactive<any>({})
const activeUser = reactive<any>({})
const defaultUserForm = {
    id: 0,
    account: '',
    nickname: '',
    real_name: '',
    mobile: '',
    email: '',
    sex: 0,
    password: '',
    password_confirm: '',
    is_disable: 0
}
const userForm = reactive<any>({ ...defaultUserForm })
const passwordValidator = (_rule: any, value: string, callback: any) => {
    if (!userForm.id && !value) return callback(new Error('请输入密码'))
    if (value && (value.length < 6 || value.length > 20 || /^[0-9]+$/.test(value) || /^[A-Za-z]+$/.test(value))) {
        return callback(new Error('密码须为6-20位，不能是纯数字或纯字母'))
    }
    callback()
}
const passwordConfirmValidator = (_rule: any, value: string, callback: any) => {
    if ((!userForm.id || userForm.password) && !value) return callback(new Error('请输入确认密码'))
    if (userForm.password && value !== userForm.password) return callback(new Error('两次输入密码不一致'))
    callback()
}
const userFormRules = reactive({
    account: [
        { required: true, message: '请输入账号', trigger: ['blur', 'change'] },
        { pattern: /^[A-Za-z][A-Za-z0-9_]{2,31}$/, message: '账号须以字母开头，长度3-32位，只能包含字母、数字和下划线', trigger: 'blur' }
    ],
    nickname: [{ required: true, message: '请输入昵称', trigger: ['blur', 'change'] }],
    mobile: [{ pattern: /^$|^1\d{10}$/, message: '请输入正确的11位手机号', trigger: 'blur' }],
    email: [{ type: 'email', message: '请输入正确的邮箱地址', trigger: 'blur' }],
    password: [{ validator: passwordValidator, trigger: ['blur', 'change'] }],
    password_confirm: [{ validator: passwordConfirmValidator, trigger: ['blur', 'change'] }]
})
const packageForm = reactive<any>({
    user_id: 0,
    package_code: '',
    start_time: '',
    end_time: '',
    generation_quota: 0,
    generation_used: 0,
    original_generation_used: 0,
    analysis_quota: 0,
    analysis_used: 0,
    original_analysis_used: 0,
    video_quota: 0,
    video_used: 0,
    original_video_used: 0,
    concurrent_limit: 1,
    status: 1,
    remark: ''
})
const quotaForm = reactive<any>({
    user_id: 0,
    generation_quota: 0,
    analysis_quota: 0,
    video_quota: 0,
    concurrent_limit: 1
})
const creditGrantForm = reactive<any>({
    user_id: 0,
    package_code: '',
    remark: '',
    request_key: ''
})
const creditAdjustForm = reactive<any>({
    user_id: 0,
    action: 1,
    credit_amount: 100,
    remark: '',
    request_key: ''
})
const balanceForm = reactive<any>({
    user_id: 0,
    action: 1,
    num: 0.01,
    remark: '',
    request_key: ''
})

const editDialogTitle = computed(() => userForm.id ? '编辑用户' : '创建用户')
const activeUserText = computed(() => activeUser.nickname || activeUser.account || activeUser.mobile || activeUser.email || '-')
const balanceAfter = computed(() => {
    const current = Number(activeUser.user_money || 0)
    const amount = Number(balanceForm.num || 0)
    return balanceForm.action === 1 ? current + amount : Math.max(0, current - amount)
})
const balanceError = computed(() => {
    const amount = Number(balanceForm.num || 0)
    const current = Number(activeUser.user_money || 0)
    if (!Number.isFinite(amount) || amount <= 0) return '请输入大于 0 的调整金额'
    if (amount > 99999999.99) return '单次调整金额不能超过 ¥99,999,999.99'
    if (balanceForm.action === 2 && amount > current) return `扣减金额不能超过当前余额 ¥${current.toFixed(2)}`
    if (!String(balanceForm.remark || '').trim()) return '请填写余额调整备注'
    return ''
})
const selectedCreditPackage = computed(() => creditPackageOptionsList.value.find((item: any) => item.code === creditGrantForm.package_code))
const creditGrantAmount = computed(() => Math.max(0, Number(selectedCreditPackage.value?.credit_amount || 0)))
const creditAfter = computed(() => Math.max(0, Number(activeUser.credit_balance || 0)) + creditGrantAmount.value)
const creditGrantError = computed(() => {
    if (!creditGrantForm.package_code || !selectedCreditPackage.value) return '请选择有效的积分方案'
    if (!Number.isSafeInteger(creditGrantAmount.value) || creditGrantAmount.value <= 0) return '所选积分方案的到账积分无效'
    if (!String(creditGrantForm.remark || '').trim()) return '请填写积分发放备注'
    return ''
})
const creditAdjustAfter = computed(() => {
    const current = Math.max(0, Number(activeUser.credit_balance || 0))
    const amount = Math.max(0, Number(creditAdjustForm.credit_amount || 0))
    return creditAdjustForm.action === 1 ? current + amount : Math.max(0, current - amount)
})
const creditAdjustError = computed(() => {
    const amount = Number(creditAdjustForm.credit_amount || 0)
    const current = Math.max(0, Number(activeUser.credit_balance || 0))
    if (!Number.isSafeInteger(amount) || amount <= 0) return '请输入大于 0 的整数积分'
    if (amount > 1000000000) return '单次调整积分不能超过 1,000,000,000'
    if (creditAdjustForm.action === 2 && amount > current) return `扣减积分不能超过当前余额 ${current.toLocaleString()}`
    if (!String(creditAdjustForm.remark || '').trim()) return '请填写积分调整备注'
    return ''
})
const normalizeResult = (result: any) => Array.isArray(result) ? result : (Array.isArray(result?.data) ? result.data : [])
const formatDate = (value: any) => {
    const timestamp = Number(value || 0)
    if (!timestamp) return ''
    const date = new Date(timestamp * 1000)
    const year = date.getFullYear()
    const month = String(date.getMonth() + 1).padStart(2, '0')
    const day = String(date.getDate()).padStart(2, '0')
    return `${year}-${month}-${day}`
}
const loadPackageOptions = async () => {
    const [packages, creditPackages] = await Promise.all([
        packageOptions({ status: 1, product_type: 'package' }),
        packageOptions({ status: 1, product_type: 'credit' })
    ])
    packageOptionsList.value = normalizeResult(packages)
    creditPackageOptionsList.value = normalizeResult(creditPackages)
}
const openDetail = async (row: any) => {
    showDetail.value = true
    detailLoading.value = true
    try {
        const data = await userDetail({ id: row.id })
        Object.assign(detail, data || {})
    } finally {
        detailLoading.value = false
    }
}
const openEdit = async (row?: any) => {
    Object.assign(userForm, defaultUserForm, { id: Number(row?.id || 0) })
    editPopupRef.value?.open()
    await nextTick()
    userFormRef.value?.clearValidate()
    if (!row?.id) return
    editLoading.value = true
    try {
        const data = await userDetail({ id: row.id })
        Object.assign(userForm, defaultUserForm, {
            id: Number(data?.id || row.id),
            account: data?.account || '',
            nickname: data?.nickname || '',
            real_name: data?.real_name || '',
            mobile: data?.mobile || '',
            email: data?.email || '',
            sex: Number(data?.sex || 0),
            is_disable: Number(data?.is_disable || 0)
        })
    } finally {
        editLoading.value = false
    }
}
const normalizeUserForm = () => {
    userForm.account = String(userForm.account || '').trim()
    userForm.nickname = String(userForm.nickname || '').trim()
    userForm.real_name = String(userForm.real_name || '').trim()
    userForm.mobile = String(userForm.mobile || '').trim()
    userForm.email = String(userForm.email || '').trim().toLowerCase()
}
const handleSaveUser = async () => {
    if (userSaving.value) return
    normalizeUserForm()
    try {
        await userFormRef.value?.validate()
    } catch (_error) {
        return
    }
    userSaving.value = true
    try {
        userForm.id ? await userEdit(userForm) : await userAdd(userForm)
        feedback.msgSuccess(userForm.id ? '用户资料已更新' : '用户创建成功')
        editPopupRef.value?.close()
        getLists()
    } finally {
        userSaving.value = false
    }
}
const handleEditClose = () => {
    userFormRef.value?.resetFields()
    Object.assign(userForm, defaultUserForm)
}
const handleDelete = async (row: any) => {
    await feedback.confirm(`确定删除用户“${row.nickname || row.account}”吗？删除后账号不能登录，历史任务记录会保留。`)
    await userDelete({ id: row.id })
    feedback.msgSuccess('删除成功')
    getLists()
}
const newBalanceRequestKey = () => {
    const id = typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : `${Date.now()}-${Math.random().toString(16).slice(2)}`
    return `tenant:${id}`.slice(0, 64)
}
const openCredit = (row: any) => {
    Object.assign(activeUser, row)
    Object.assign(creditGrantForm, {
        user_id: Number(row.id || 0),
        package_code: creditPackageOptionsList.value[0]?.code || '',
        remark: '',
        request_key: newBalanceRequestKey()
    })
    showCredit.value = true
}
const handleGrantCredit = async () => {
    if (creditSaving.value || creditGrantError.value) {
        if (creditGrantError.value) feedback.msgError(creditGrantError.value)
        return
    }
    creditSaving.value = true
    try {
        await userGrantCredit({
            user_id: creditGrantForm.user_id,
            package_code: creditGrantForm.package_code,
            remark: String(creditGrantForm.remark || '').trim(),
            request_key: creditGrantForm.request_key
        })
        feedback.msgSuccess(`已增加 ${creditGrantAmount.value.toLocaleString()} 积分`)
        showCredit.value = false
        getLists()
    } finally {
        creditSaving.value = false
    }
}
const openCreditAdjust = (row: any) => {
    Object.assign(activeUser, row)
    Object.assign(creditAdjustForm, {
        user_id: Number(row.id || 0),
        action: 1,
        credit_amount: 100,
        remark: '',
        request_key: newBalanceRequestKey()
    })
    showCreditAdjust.value = true
}
const handleAdjustCredit = async () => {
    if (creditAdjustSaving.value || creditAdjustError.value) {
        if (creditAdjustError.value) feedback.msgError(creditAdjustError.value)
        return
    }
    creditAdjustSaving.value = true
    try {
        await userAdjustCredit({
            user_id: creditAdjustForm.user_id,
            action: creditAdjustForm.action,
            credit_amount: Number(creditAdjustForm.credit_amount),
            remark: String(creditAdjustForm.remark || '').trim(),
            request_key: creditAdjustForm.request_key
        })
        feedback.msgSuccess(creditAdjustForm.action === 1 ? '积分已增加' : '积分已扣减')
        showCreditAdjust.value = false
        getLists()
    } finally {
        creditAdjustSaving.value = false
    }
}
const openBalance = (row: any) => {
    Object.assign(activeUser, row)
    Object.assign(balanceForm, {
        user_id: Number(row.id || 0),
        action: 1,
        num: 0.01,
        remark: '',
        request_key: newBalanceRequestKey()
    })
    showBalance.value = true
}
const handleSaveBalance = async () => {
    if (balanceSaving.value || balanceError.value) {
        if (balanceError.value) feedback.msgError(balanceError.value)
        return
    }
    balanceSaving.value = true
    try {
        await userSaveBalance({
            user_id: balanceForm.user_id,
            action: balanceForm.action,
            num: Number(balanceForm.num).toFixed(2),
            remark: String(balanceForm.remark || '').trim(),
            request_key: balanceForm.request_key
        })
        feedback.msgSuccess(balanceForm.action === 1 ? '账户余额已增加' : '账户余额已扣减')
        showBalance.value = false
        getLists()
    } finally {
        balanceSaving.value = false
    }
}
const openPackage = (row: any) => {
    Object.assign(activeUser, row)
    Object.assign(packageForm, {
        user_id: row.id,
        package_code: row.package_code || packageOptionsList.value[0]?.code || '',
        start_time: formatDate(row.package_start_time) || formatDate(Math.floor(Date.now() / 1000)),
        end_time: formatDate(row.package_end_time),
        generation_quota: Number(row.generation_quota || 0),
        generation_used: Number(row.generation_used || 0),
        original_generation_used: Number(row.generation_used || 0),
        analysis_quota: Number(row.analysis_quota || 0),
        analysis_used: Number(row.analysis_used || 0),
        original_analysis_used: Number(row.analysis_used || 0),
        video_quota: Number(row.video_quota || 0),
        video_used: Number(row.video_used || 0),
        original_video_used: Number(row.video_used || 0),
        concurrent_limit: Number(row.concurrent_limit || 1),
        status: Number(row.package_status ?? 1),
        remark: row.remark || ''
    })
    if (!row.package_code) applyPackageDefaults()
    showPackage.value = true
}
const applyPackageDefaults = () => {
    const pack = packageOptionsList.value.find((item: any) => item.code === packageForm.package_code)
    if (!pack) return
    packageForm.generation_quota = Number(pack.generation_quota || 0)
    packageForm.analysis_quota = Number(pack.analysis_quota || 0)
    packageForm.video_quota = Number(pack.video_quota || 0)
    packageForm.concurrent_limit = Number(pack.concurrent_limit || 1)
}
const handleSavePackage = async () => {
    await userSavePackage(packageForm)
    feedback.msgSuccess('保存成功')
    showPackage.value = false
    getLists()
}
const openQuota = (row: any) => {
    Object.assign(activeUser, row)
    Object.assign(quotaForm, {
        user_id: row.id,
        generation_quota: Number(row.generation_quota || 0),
        analysis_quota: Number(row.analysis_quota || 0),
        video_quota: Number(row.video_quota || 0),
        concurrent_limit: Number(row.concurrent_limit || 1)
    })
    showQuota.value = true
}
const handleSaveQuota = async () => {
    await userSaveQuota(quotaForm)
    feedback.msgSuccess('客户额度已更新')
    showQuota.value = false
    getLists()
}

onMounted(() => {
    getLists()
    loadPackageOptions()
})
</script>

<style scoped>
.ecom-user-page {
    display: grid;
    gap: 16px;
}

.ecom-user-cell {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.ecom-user-cell div {
    display: grid;
    gap: 3px;
    min-width: 0;
}

.ecom-user-cell strong {
    overflow: hidden;
    color: var(--el-text-color-primary, #1f2937);
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.ecom-user-cell small {
    overflow: hidden;
    color: var(--el-text-color-secondary, #7a8499);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.ecom-credit-balance {
    color: #d97706;
    font-variant-numeric: tabular-nums;
}

.ecom-money-balance {
    color: #059669;
    font-variant-numeric: tabular-nums;
}

.ecom-quota-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 14px;
}

.ecom-user-detail {
    display: grid;
    gap: 16px;
}

.ecom-user-detail__stats {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px;
}

.ecom-user-detail__stats div {
    display: grid;
    gap: 6px;
    border: 1px solid var(--el-border-color-light, #edf0f5);
    border-radius: 8px;
    padding: 12px;
}

.ecom-user-detail__stats strong {
    color: var(--el-text-color-primary, #1f2937);
    font-size: 22px;
    line-height: 1;
}

.ecom-user-detail__stats span {
    color: var(--el-text-color-secondary, #7a8499);
    font-size: 13px;
}

@media (max-width: 760px) {
    .ecom-quota-grid,
    .ecom-user-detail__stats {
        grid-template-columns: 1fr;
    }
}
</style>
