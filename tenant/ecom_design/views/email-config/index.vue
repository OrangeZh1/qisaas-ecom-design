<template>
    <div class="ecom-config-page ecom-email-config">
        <section class="ecom-config-hero">
            <div class="ecom-config-hero__copy">
                <span class="ecom-config-hero__eyebrow">ACCOUNT RECOVERY &amp; EMAIL</span>
                <h1>账号找回与邮箱配置</h1>
                <p>独立控制前台找回密码能力，并配置当前租户的 SMTP 发件服务。</p>
            </div>
            <div class="ecom-config-hero__impact">
                <span>账号找回</span>
                <strong>{{ form.password_recovery_enabled ? '管理员已允许' : '已关闭' }}</strong>
            </div>
        </section>

        <el-card shadow="never" class="!border-none" v-loading="loading">
            <div class="recovery-status-row">
                <div>
                    <strong>允许找回密码</strong>
                    <p>这是独立总开关。前台只会显示已完成配置的邮箱或短信通道。</p>
                </div>
                <el-switch v-model="form.password_recovery_enabled" :active-value="1" :inactive-value="0" />
            </div>

            <div class="recovery-channel-grid">
                <div class="recovery-channel">
                    <div>
                        <strong>邮箱找回</strong>
                        <p>需开启邮箱登录/注册并配置可用 SMTP。</p>
                    </div>
                    <el-tag :type="form.email_recovery_ready ? 'success' : 'info'" effect="light">
                        {{ form.email_recovery_ready ? '已配置' : '未配置' }}
                    </el-tag>
                </div>
                <div class="recovery-channel">
                    <div>
                        <strong>短信找回</strong>
                        <p>需短信驱动和“找回登录密码”通知模板同时可用。</p>
                    </div>
                    <el-tag :type="form.sms_recovery_ready ? 'success' : 'info'" effect="light">
                        {{ form.sms_recovery_ready ? '已配置' : '未配置' }}
                    </el-tag>
                </div>
            </div>

            <el-alert
                v-if="form.password_recovery_enabled && !form.email_recovery_ready && !form.sms_recovery_ready"
                class="recovery-warning"
                type="warning"
                :closable="false"
                show-icon
                title="总开关已开启，但尚无可用通道，前台不会显示找回密码入口。"
            />

            <el-divider />

            <div class="email-status-row">
                <div>
                    <strong>SMTP 邮件服务</strong>
                    <p>配置只对当前租户生效；关闭时保留已填写参数，不执行邮件发送。</p>
                </div>
                <el-switch v-model="form.enabled" :active-value="1" :inactive-value="0" />
            </div>

            <el-divider />

            <el-form ref="formRef" :model="form" :rules="rules" label-width="118px" class="email-form">
                <div class="email-section-title">
                    <strong>服务器连接</strong>
                    <span>填写邮箱服务商提供的 SMTP 参数</span>
                </div>
                <div class="email-grid">
                    <el-form-item label="SMTP 服务器" prop="host">
                        <el-input v-model="form.host" placeholder="例如 smtp.qq.com" clearable />
                    </el-form-item>
                    <el-form-item label="端口" prop="port">
                        <el-input-number v-model="form.port" :min="1" :max="65535" controls-position="right" class="w-full" />
                    </el-form-item>
                    <el-form-item label="加密方式" prop="encryption">
                        <el-select v-model="form.encryption" class="w-full">
                            <el-option label="SSL" value="ssl" />
                            <el-option label="TLS / STARTTLS" value="tls" />
                        </el-select>
                    </el-form-item>
                    <el-form-item label="SMTP 账号" prop="username">
                        <el-input v-model="form.username" placeholder="通常为完整邮箱地址" clearable autocomplete="off" />
                    </el-form-item>
                    <el-form-item label="密码 / 授权码" prop="password" class="email-grid__wide">
                        <el-input
                            v-model="form.password"
                            :type="passwordRevealed ? 'text' : 'password'"
                            placeholder="填写邮箱密码或服务商生成的授权码"
                            autocomplete="new-password"
                        >
                            <template #append>
                                <el-button
                                    v-perms="['app.ecom_design.email_config/save', 'app.ecom_design.email_config/view_secret']"
                                    :loading="revealing"
                                    @click="handleRevealPassword"
                                >
                                    {{ passwordRevealed ? '隐藏' : '查看已保存密码' }}
                                </el-button>
                            </template>
                        </el-input>
                    </el-form-item>
                </div>

                <div class="email-section-title email-section-title--second">
                    <strong>发件人信息</strong>
                    <span>收件人将在邮件头中看到以下身份</span>
                </div>
                <div class="email-grid">
                    <el-form-item label="发件邮箱" prop="from_address">
                        <el-input v-model="form.from_address" placeholder="notice@example.com" clearable />
                    </el-form-item>
                    <el-form-item label="发件人名称" prop="from_name">
                        <el-input v-model="form.from_name" placeholder="AI电商设计" clearable />
                    </el-form-item>
                </div>
            </el-form>

            <div class="email-actions">
                <el-button @click="loadConfig">恢复已保存配置</el-button>
                <el-button type="primary" :loading="saving" v-perms="['app.ecom_design.email_config/save']" @click="handleSave">保存配置</el-button>
            </div>
        </el-card>
    </div>
</template>

<script lang="ts" setup>
import { onMounted, reactive, ref } from 'vue'
import feedback from '@/utils/feedback'
import { emailConfigDetail, emailConfigSave, emailConfigViewSecret } from '../../api/ecom_design'

const formRef = ref<any>()
const loading = ref(false)
const saving = ref(false)
const revealing = ref(false)
const passwordRevealed = ref(false)
const defaults = {
    password_recovery_enabled: 0,
    email_recovery_ready: 0,
    sms_recovery_ready: 0,
    enabled: 0,
    host: '',
    port: 465,
    encryption: 'ssl',
    username: '',
    password: '',
    from_address: '',
    from_name: 'AI电商设计',
    has_password: 0
}
const form = reactive<any>({ ...defaults })
const isCredentialMask = (value: any) => /^[*•●]{3,}$/u.test(String(value || '').trim())
const rules = {
    host: [{ validator: (_rule: any, value: string, callback: any) => form.enabled && !String(value || '').trim() ? callback(new Error('请输入 SMTP 服务器')) : callback(), trigger: 'blur' }],
    port: [{ required: true, message: '请输入 SMTP 端口', trigger: 'change' }],
    encryption: [{ required: true, message: '请选择加密方式', trigger: 'change' }],
    username: [{ validator: (_rule: any, value: string, callback: any) => form.enabled && !String(value || '').trim() ? callback(new Error('请输入 SMTP 账号')) : callback(), trigger: 'blur' }],
    password: [{ validator: (_rule: any, value: string, callback: any) => form.enabled && !String(value || '') ? callback(new Error('请输入 SMTP 密码或授权码')) : callback(), trigger: 'blur' }],
    from_address: [
        { validator: (_rule: any, value: string, callback: any) => {
            const text = String(value || '').trim()
            if (form.enabled && !text) return callback(new Error('请输入发件邮箱'))
            if (text && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(text)) return callback(new Error('请输入有效的邮箱地址'))
            callback()
        }, trigger: 'blur' }
    ]
}

const loadConfig = async () => {
    loading.value = true
    try {
        const data = await emailConfigDetail()
        Object.assign(form, defaults, data || {})
        form.password_recovery_enabled = Number(form.password_recovery_enabled || 0)
        form.email_recovery_ready = Number(form.email_recovery_ready || 0)
        form.sms_recovery_ready = Number(form.sms_recovery_ready || 0)
        form.enabled = Number(form.enabled || 0)
        form.port = Number(form.port || 465)
        form.has_password = Number(form.has_password || 0)
        passwordRevealed.value = false
        formRef.value?.clearValidate()
    } finally {
        loading.value = false
    }
}

const handleRevealPassword = async () => {
    if (passwordRevealed.value) {
        form.password = form.has_password ? '********' : ''
        passwordRevealed.value = false
        return
    }
    revealing.value = true
    try {
        const response: any = await emailConfigViewSecret()
        const data = response?.data && typeof response.data === 'object' ? response.data : response
        form.password = String(data?.password || '')
        form.has_password = Number(data?.has_password || 0)
        passwordRevealed.value = true
    } finally {
        revealing.value = false
    }
}

const handleSave = async () => {
    try {
        await formRef.value?.validate()
    } catch (_error) {
        return
    }
    saving.value = true
    try {
        const payload: any = {
            ...form,
            host: String(form.host || '').trim(),
            username: String(form.username || '').trim(),
            from_address: String(form.from_address || '').trim().toLowerCase(),
            from_name: String(form.from_name || '').trim()
        }
        delete payload.has_password
        delete payload.email_recovery_ready
        delete payload.sms_recovery_ready
        if (isCredentialMask(payload.password)) delete payload.password
        await emailConfigSave(payload)
        feedback.msgSuccess('账号找回与邮箱配置已保存')
        await loadConfig()
    } finally {
        saving.value = false
    }
}

onMounted(loadConfig)
</script>

<style scoped>
.recovery-status-row,
.email-status-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
}

.recovery-status-row strong,
.email-status-row strong,
.email-section-title strong {
    color: var(--el-text-color-primary);
    font-size: 15px;
}

.recovery-status-row p,
.email-status-row p,
.recovery-channel p {
    margin: 6px 0 0;
    color: var(--el-text-color-secondary);
    font-size: 13px;
}

.recovery-channel-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-top: 18px;
}

.recovery-channel {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    min-width: 0;
    padding: 14px 16px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 10px;
    background: var(--el-fill-color-lighter);
}

.recovery-channel strong {
    color: var(--el-text-color-primary);
    font-size: 14px;
}

.recovery-channel .el-tag {
    flex: none;
}

.recovery-warning {
    margin-top: 14px;
}

.email-form {
    max-width: 920px;
}

.email-section-title {
    display: grid;
    gap: 4px;
    margin: 4px 0 18px;
    padding-left: 118px;
}

.email-section-title span {
    color: var(--el-text-color-secondary);
    font-size: 12px;
}

.email-section-title--second {
    margin-top: 14px;
}

.email-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 22px;
}

.email-grid__wide {
    grid-column: 1 / -1;
}

.email-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    border-top: 1px solid var(--el-border-color-lighter);
    margin-top: 6px;
    padding-top: 20px;
}

@media (max-width: 860px) {
    .recovery-channel-grid,
    .email-grid {
        grid-template-columns: 1fr;
    }

    .email-grid__wide {
        grid-column: auto;
    }
}

@media (max-width: 560px) {
    .recovery-status-row,
    .email-status-row {
        align-items: flex-start;
    }

    .recovery-channel {
        align-items: flex-start;
    }

    .email-form :deep(.el-form-item) {
        display: block;
    }

    .email-form :deep(.el-form-item__label) {
        display: block;
        width: auto !important;
        margin-bottom: 6px;
        text-align: left;
    }

    .email-form :deep(.el-form-item__content) {
        margin-left: 0 !important;
    }

    .email-section-title {
        padding-left: 0;
    }
}
</style>
