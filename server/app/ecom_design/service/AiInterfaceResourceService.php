<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;

class AiInterfaceResourceService
{
    public const REGION_DOMESTIC = 'domestic';
    public const REGION_FOREIGN = 'foreign';
    public const KOUKOUTU_TEMPLATE_CODE = 'koukoutu_background_removal';
    public const KOUKOUTU_INTERFACE_CODE = 'background_remove_api';
    public const TURNKEY_STATUS_READY = 'ready';
    public const TURNKEY_STATUS_BLOCKED = 'blocked';
    public const TURNKEY_STATUS_NOT_APPLICABLE = 'not_applicable';
    public const DOCUMENTATION_STATUS_VERIFIED = 'verified';
    public const DOCUMENTATION_STATUS_PENDING = 'pending';
    public const DOCUMENTATION_STATUS_USER_SUPPLIED = 'user_supplied';
    public const DOCUMENTATION_PENDING_NOTICE = '待官方文档核验';
    private const CONFIG_TYPE = 'ecom_design_ai';
    private const CONFIG_NAME = 'provider_operation_region';
    public const CREDENTIAL_MASK = '********';

    public static function regionOptions(): array
    {
        return [
            ['label' => '国内运营', 'value' => self::REGION_DOMESTIC],
            ['label' => '国外运营', 'value' => self::REGION_FOREIGN],
        ];
    }

    public static function currentRegion(int $tenantId): string
    {
        if ($tenantId <= 0) {
            return self::REGION_DOMESTIC;
        }
        $value = Db::name('tenant_config')
            ->where('tenant_id', $tenantId)
            ->where('type', self::CONFIG_TYPE)
            ->where('name', self::CONFIG_NAME)
            ->value('value');
        return self::normalizeRegion($value) ?: self::REGION_DOMESTIC;
    }

    public static function saveRegion(int $tenantId, string $region): bool
    {
        $region = self::normalizeRegion($region);
        if ($tenantId <= 0 || $region === '') {
            return false;
        }
        return self::withConfigurationLock($tenantId, function () use ($tenantId, $region): bool {
            if (self::hasActiveAttempts($tenantId)) {
                throw new RuntimeException('当前仍有 AI 任务执行中，请等待任务结束后再切换运营模式');
            }
            $where = ['tenant_id' => $tenantId, 'type' => self::CONFIG_TYPE, 'name' => self::CONFIG_NAME];
            $exists = Db::name('tenant_config')->where($where)->find();
            if ($exists) {
                Db::name('tenant_config')->where('id', intval($exists['id']))->update([
                    'value' => $region,
                    'update_time' => time(),
                ]);
            } else {
                Db::name('tenant_config')->insert(array_merge($where, [
                    'value' => $region,
                    'create_time' => time(),
                    'update_time' => time(),
                ]));
            }
            return true;
        });
    }

    /**
     * enqueue 与租户后台配置写入共享同一命名锁，避免“检查无活动任务”后立刻插入 attempt 的竞态。
     */
    public static function withConfigurationLock(int $tenantId, callable $callback)
    {
        if ($tenantId <= 0) {
            throw new RuntimeException('AI 配置缺少有效租户');
        }
        $lockName = 'ed_ai_config_' . substr(hash('sha256', (string)$tenantId), 0, 40);
        $rows = Db::query('SELECT GET_LOCK(?, 5) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('AI 配置正在处理其他请求，请稍后再试');
        }
        try {
            return $callback();
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // 当前连接关闭时 MySQL 会自动释放命名锁。
            }
        }
    }

    public static function hasActiveAttempts(int $tenantId, array $modelCodes = [], array $interfaceCodes = []): bool
    {
        if ($tenantId <= 0) return false;
        $query = Db::name('ed_ai_execution_attempt')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['queued', 'submitting', 'processing', 'persisting']);
        $modelCodes = array_values(array_unique(array_filter(array_map('strval', $modelCodes))));
        $interfaceCodes = array_values(array_unique(array_filter(array_map('strval', $interfaceCodes))));
        if ($modelCodes) $query->whereIn('model_code', $modelCodes);
        if ($interfaceCodes) $query->whereIn('interface_code', $interfaceCodes);
        return intval($query->count()) > 0;
    }

    private static function cancelIncompatibleQueuedTasks(int $tenantId, string $region): void
    {
        if ($region !== self::REGION_DOMESTIC) {
            return;
        }
        $attempts = Db::name('ed_ai_execution_attempt')
            ->where('tenant_id', $tenantId)
            ->where('status', 'queued')
            ->where('operation_region', self::REGION_FOREIGN)
            ->select()->toArray();
        $now = time();
        foreach ($attempts as $attempt) {
            $taskKind = (string)$attempt['task_kind'] === 'analysis' ? 'analysis' : 'generation';
            $cancelled = AiExecutionService::cancel($tenantId, 0, [
                'type' => $taskKind,
                'id' => intval($attempt['task_id']),
            ], true);
            if (!$cancelled) {
                continue;
            }
            Db::name('ed_ai_execution_attempt')->where('id', intval($attempt['id']))->update([
                'status' => 'cancelled',
                'error_code' => 'operation_region_changed',
                'error_message' => '运营模式已切换为国内，未提交的国外接口任务已取消',
                'finish_time' => $now,
                'update_time' => $now,
            ]);
            $table = $taskKind === 'analysis' ? 'ed_analysis_task' : 'ed_generation_task';
            Db::name($table)->where('tenant_id', $tenantId)->where('id', intval($attempt['task_id']))->where('status', 'cancelled')->update([
                'phase' => 'operation_region_changed',
                'fail_reason' => '运营模式切换，未提交任务已取消',
                'result_summary' => '运营模式切换，任务未提交供应商且未产生调用费用。',
                'update_time' => $now,
            ]);
        }
    }

    public static function templates(string $region = ''): array
    {
        $region = self::normalizeRegion($region) ?: self::REGION_DOMESTIC;
        $templates = self::allTemplates();
        if ($region === self::REGION_FOREIGN) {
            return $templates;
        }
        return array_values(array_filter($templates, fn($item) => in_array(self::REGION_DOMESTIC, $item['operation_regions'], true)));
    }

    public static function templatesForConfig(string $region): array
    {
        $region = self::normalizeRegion($region) ?: self::REGION_DOMESTIC;
        return array_map(function ($template) use ($region) {
            $template['current_available'] = $template['operation_region'] === '' || self::regionAvailable($template['operation_region'], $region);
            $template['model_capabilities'] = self::templateModelCapabilities($template);
            return $template;
        }, self::allTemplates());
    }

    private static function templateModelCapabilities(array $template): array
    {
        $profiles = [];
        foreach ((array)($template['model_options'] ?? []) as $option) {
            $modelName = trim((string)($option['value'] ?? ''));
            if ($modelName === '') continue;
            $profile = AiModelCapabilityService::verifiedProfile((string)($template['code'] ?? ''), $modelName);
            if ($profile) $profiles[$modelName] = $profile;
        }
        return $profiles;
    }

    public static function template(string $code): array
    {
        foreach (self::allTemplates() as $template) {
            if ($template['code'] === $code) {
                return $template;
            }
        }
        return [];
    }

    /**
     * 已配置的服务商凭据可以在同一服务商连接组内复用。接口仍保留各自模板和
     * 请求地址，运行时不需要跨表追踪密钥；保存时会复制密钥快照，源连接更新
     * 后再同步到引用它的接口。
     */
    public static function reusableCredentialSources(int $tenantId): array
    {
        if ($tenantId <= 0) return [];
        $rows = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order(['sort' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $result = [];
        foreach ($rows as $row) {
            if (!self::isConfigured($row, $tenantId)) continue;
            $extra = self::decodeObject($row['extra_config'] ?? []);
            // 只把直接保存密钥的连接作为源，避免形成多级或循环引用。
            if (trim((string)($extra['auth_source_code'] ?? '')) !== '') continue;
            $template = self::template((string)($row['template_code'] ?? ''));
            $group = trim((string)($template['credential_group'] ?? ''));
            if ($group === '') continue;
            $result[] = [
                'id' => intval($row['id'] ?? 0),
                'code' => (string)($row['code'] ?? ''),
                'name' => (string)($row['name'] ?? ''),
                'template_code' => (string)($row['template_code'] ?? ''),
                'template_name' => (string)($template['name'] ?? ''),
                'credential_group' => $group,
                'operation_region' => (string)($row['operation_region'] ?? ''),
            ];
        }
        return $result;
    }

    public static function normalizeForSave(array $input, int $tenantId, array $current = []): array
    {
        $templateCode = trim((string)($input['template_code'] ?? $current['template_code'] ?? ''));
        $template = self::template($templateCode);
        if (!$template) {
            throw new RuntimeException('请选择支持的 AI 接口模板');
        }
        $region = self::normalizeRegion($input['operation_region'] ?? $current['operation_region'] ?? '');
        if ($template['operation_region'] !== '') {
            $region = $template['operation_region'];
        }
        if ($region === '' || !in_array($region, $template['operation_regions'], true)) {
            throw new RuntimeException('当前模板不支持选择的运营区域');
        }
        if (!self::regionAvailable($region, self::currentRegion($tenantId))) {
            throw new RuntimeException('国内运营模式只能配置国内接口');
        }

        $capabilitySource = array_key_exists('capabilities', $input)
            ? $input['capabilities']
            : ($current['capabilities'] ?? $template['capabilities']);
        $selectedCapabilities = array_map(
            static fn($item) => strtolower(trim((string)$item)),
            self::decodeStringList($capabilitySource)
        );
        $capabilities = array_values(array_intersect(
            ['text', 'image', 'vision', 'video', 'multimodal'],
            array_values(array_unique(array_filter($selectedCapabilities)))
        ));
        if (!$capabilities) {
            throw new RuntimeException('请至少选择一项接口能力');
        }

        $extra = self::decodeObject($current['extra_config'] ?? []);
        $rawIncomingExtra = self::decodeObject($input['extra_config'] ?? []);
        $incomingExtra = self::restoreMaskedValues(
            $rawIncomingExtra,
            $extra
        );
        $incomingExtra = self::restoreMaskedEndpointUrls($incomingExtra, $extra, !empty($template['custom']));
        $customQueryUrl = trim((string)($incomingExtra['query_api_url'] ?? $extra['query_api_url'] ?? ''));
        $customEditUrl = trim((string)($incomingExtra['edit_api_url'] ?? $extra['edit_api_url'] ?? ''));
        $customCancelUrl = trim((string)($incomingExtra['cancel_api_url'] ?? $extra['cancel_api_url'] ?? ''));
        $customSubmitMode = $customQueryUrl !== '' ? 'async' : 'sync';
        $extra = array_merge($extra, $incomingExtra, [
            'protocol' => $template['protocol'],
            'submit_mode' => $template['custom'] ? $customSubmitMode : $template['submit_mode'],
            'edit_api_url' => $template['custom'] ? $customEditUrl : $template['edit_api_url'],
            'query_api_url' => $template['custom'] ? $customQueryUrl : $template['query_api_url'],
            // 内置模板没有声明取消端点时必须显式清空，绝不继承历史/请求 JSON；
            // 否则 cancel() 会把真实 Authorization 带到攻击者控制的地址。
            'cancel_api_url' => $template['custom'] ? $customCancelUrl : ($template['cancel_api_url'] ?? ''),
            'callback_strategy' => trim((string)($incomingExtra['callback_strategy'] ?? 'notify_then_query')) ?: 'notify_then_query',
            'task_timeout' => max(60, intval($incomingExtra['task_timeout'] ?? $template['task_timeout'])),
            'model_options' => $template['model_options'],
        ]);
        $authSourceCode = array_key_exists('auth_source_code', $input)
            ? trim((string)$input['auth_source_code'])
            : trim((string)($extra['auth_source_code'] ?? ''));
        if ($authSourceCode !== '') {
            self::assertReusableCredentialSource(
                $tenantId,
                $authSourceCode,
                (string)($input['code'] ?? $current['code'] ?? ''),
                $template
            );
            $extra['auth_source_code'] = $authSourceCode;
        } else {
            unset($extra['auth_source_code']);
        }
        if (empty($template['custom'])) {
            foreach (array_keys($extra) as $key) {
                if (self::isEndpointKey((string)$key)
                    && !in_array((string)$key, ['edit_api_url', 'query_api_url', 'cancel_api_url'], true)) {
                    unset($extra[$key]);
                }
            }
            // 内置适配器的必要请求头由代码生成；后台 JSON 不得给内置模板追加或覆盖头部。
            $extra['headers'] = [];
        }
        unset($extra['allow_insecure_http']);
        $baseUrl = $template['custom']
            ? self::restoreMaskedUrlQuery(
                trim((string)($input['base_url'] ?? $current['base_url'] ?? '')),
                trim((string)($current['base_url'] ?? '')),
                true
            )
            : $template['api_url'];
        if ($template['custom'] && $baseUrl === '') {
            throw new RuntimeException('请填写自定义 OpenAI 兼容接口地址');
        }
        $normalizedTarget = [
            'template_code' => $templateCode,
            'provider' => $template['provider_type'],
            'base_url' => $baseUrl,
            'extra_config' => $extra,
        ];
        if (self::executionTargetChanged($current, $normalizedTarget)) {
            $extra = self::resetInheritedSensitiveConfig($extra, $rawIncomingExtra);
            $normalizedTarget['extra_config'] = $extra;
        }
        self::assertSafeEndpoints(
            $baseUrl,
            $extra,
            $template['custom'] ? '自定义 AI 接口' : '内置 AI 接口'
        );
        self::assertSafeHeaders($extra['headers'] ?? []);
        return [
            'template_code' => $templateCode,
            'operation_region' => $region,
            'provider' => $template['provider_type'],
            'base_url' => $baseUrl,
            'capabilities' => json_encode($capabilities, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'extra_config' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
    }

    /**
     * Allocate a stable interface code from a client hint without relying on
     * the client to make it unique. Existing codes must include soft-deleted
     * rows because the database unique key intentionally continues to cover
     * those rows.
     */
    public static function allocateInterfaceCode(array $input, array $existingCodes): string
    {
        $templateCode = strtolower(trim((string)($input['template_code'] ?? '')));
        if ($templateCode === self::KOUKOUTU_TEMPLATE_CODE) {
            $normalizedExisting = array_map(
                static fn($code): string => self::normalizeInterfaceCodePart((string)$code),
                $existingCodes
            );
            if (in_array(self::KOUKOUTU_INTERFACE_CODE, $normalizedExisting, true)) {
                throw new RuntimeException('抠抠图背景移除接口已存在，请直接编辑现有接口');
            }
            // 背景移除模型只绑定这一稳定编码，禁止客户端生成随机编码导致配置保存后仍不可用。
            return self::KOUKOUTU_INTERFACE_CODE;
        }

        $requested = trim((string)($input['code'] ?? ''));
        if ($requested === '') {
            $seed = self::normalizeInterfaceCodePart((string)($input['name'] ?? ''));
            if ($seed === '') {
                $seed = self::normalizeInterfaceCodePart((string)($input['template_code'] ?? $input['provider'] ?? ''));
            }
            $requested = 'ai_key_' . ($seed !== '' ? $seed : 'interface');
        }

        $base = self::normalizeInterfaceCodePart($requested);
        if ($base === '') {
            $base = 'ai_key_interface';
        }
        if ($base === self::KOUKOUTU_INTERFACE_CODE) {
            throw new RuntimeException('background_remove_api 为抠抠图背景移除模板保留编码');
        }
        $base = substr($base, 0, 64);
        $used = [];
        foreach ($existingCodes as $code) {
            $code = strtolower(trim((string)$code));
            if ($code !== '') {
                $used[$code] = true;
            }
        }

        for ($sequence = 1; ; $sequence++) {
            $suffix = $sequence === 1 ? '' : '_' . $sequence;
            $candidate = substr($base, 0, 64 - strlen($suffix)) . $suffix;
            if (!isset($used[strtolower($candidate)])) {
                return $candidate;
            }
        }
    }

    /**
     * Keep the Koukoutu binding server-owned on edits as well as creates.
     * Existing codes must exclude the row currently being edited but include
     * soft-deleted rows because the database unique key still covers them.
     */
    public static function resolveInterfaceCodeForEdit(array $input, array $current, array $existingCodes): string
    {
        $templateCode = strtolower(trim((string)($input['template_code'] ?? $current['template_code'] ?? '')));
        $currentCode = self::normalizeInterfaceCodePart((string)($current['code'] ?? ''));
        $requestedCode = self::normalizeInterfaceCodePart((string)($input['code'] ?? $current['code'] ?? ''));
        $normalizedExisting = array_values(array_filter(array_map(
            static fn($code): string => self::normalizeInterfaceCodePart((string)$code),
            $existingCodes
        )));

        if ($templateCode === self::KOUKOUTU_TEMPLATE_CODE) {
            if (in_array(self::KOUKOUTU_INTERFACE_CODE, $normalizedExisting, true)) {
                throw new RuntimeException('抠抠图背景移除接口已存在，请直接编辑现有接口');
            }
            return self::KOUKOUTU_INTERFACE_CODE;
        }

        if ($currentCode === self::KOUKOUTU_INTERFACE_CODE || $requestedCode === self::KOUKOUTU_INTERFACE_CODE) {
            throw new RuntimeException('background_remove_api 为抠抠图背景移除模板保留编码，不能改作其他接口');
        }
        if ($requestedCode === '') {
            throw new RuntimeException('接口编码不能为空');
        }
        $requestedCode = substr($requestedCode, 0, 64);
        if (in_array($requestedCode, $normalizedExisting, true)) {
            throw new RuntimeException('接口编码已存在，请使用其他编码');
        }
        return $requestedCode;
    }

    private static function normalizeInterfaceCodePart(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9_-]+/', '_', $value) ?? '';
        return trim($value, '_-');
    }

    /**
     * 系统接口行只提供模板，不得把全局凭据复制给任意租户。
     */
    public static function sanitizeTenantSeed(array $row): array
    {
        $row['api_key'] = '';
        $row['secret_key'] = '';
        $extra = self::decodeObject($row['extra_config'] ?? []);
        $row['extra_config'] = json_encode(
            self::stripSensitiveConfig($extra),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        return $row;
    }

    /** Keep ambiguous empty connections intact; the wizard creates a new one. */
    public static function connectionRowsByTemplate(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['template_code'] ?? ''));
            if ($code === '') continue;
            if (trim((string)($row['api_key'] ?? '')) !== '') {
                throw new RuntimeException('所选能力中已有完成配置的连接，请直接编辑现有连接');
            }
            $result[$code] = isset($result[$code]) ? [] : $row;
        }
        return $result;
    }

    /**
     * API responses never expose provider credentials implicitly. The fixed
     * mask is intentionally non-reversible and accompanied by presence flags
     * so list/detail UIs do not infer configuration from secret length.
     */
    public static function maskCredentialsForResponse(array $row): array
    {
        $apiKey = trim((string)($row['api_key'] ?? ''));
        $secretKey = trim((string)($row['secret_key'] ?? ''));
        $extra = self::decodeObject($row['extra_config'] ?? []);
        $template = self::template((string)($row['template_code'] ?? ''));
        $maskAllUrlQuery = !$template || !empty($template['custom']);
        $hasHeaders = false;
        $hasExtraSecret = false;
        $hasUrlSecret = false;
        $maskedExtra = self::maskSensitiveConfig(
            $extra,
            $hasHeaders,
            $hasExtraSecret,
            $hasUrlSecret,
            $maskAllUrlQuery
        );
        $row['base_url'] = self::maskUrlQuerySecrets(
            (string)($row['base_url'] ?? ''),
            $hasUrlSecret,
            $maskAllUrlQuery
        );

        $row['has_api_key'] = $apiKey !== '' ? 1 : 0;
        $row['has_secret_key'] = $secretKey !== '' ? 1 : 0;
        $row['has_custom_headers'] = $hasHeaders ? 1 : 0;
        $row['has_extra_secret'] = $hasExtraSecret ? 1 : 0;
        $row['has_url_secret'] = $hasUrlSecret ? 1 : 0;
        $row['api_key'] = $apiKey !== '' ? self::CREDENTIAL_MASK : '';
        $row['secret_key'] = $secretKey !== '' ? self::CREDENTIAL_MASK : '';
        $row['extra_config'] = json_encode($maskedExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $row;
    }

    /** Preserve saved credentials when an edit form submits response masks. */
    public static function credentialFieldsForSave(
        array $input,
        array $current = [],
        array $normalized = [],
        int $tenantId = 0
    ): array
    {
        $normalizedExtra = self::decodeObject($normalized['extra_config'] ?? []);
        $authSourceCode = trim((string)($normalizedExtra['auth_source_code'] ?? ''));
        if ($tenantId > 0 && $authSourceCode !== '') {
            $template = self::template((string)($normalized['template_code'] ?? $current['template_code'] ?? ''));
            $source = self::assertReusableCredentialSource(
                $tenantId,
                $authSourceCode,
                (string)($input['code'] ?? $current['code'] ?? ''),
                $template
            );
            return [
                'api_key' => trim((string)($source['api_key'] ?? '')),
                'secret_key' => trim((string)($source['secret_key'] ?? '')),
            ];
        }
        $fields = [];
        $targetChanged = $current && $normalized
            ? self::executionTargetChanged($current, $normalized)
            : false;
        foreach (['api_key', 'secret_key'] as $field) {
            if (!array_key_exists($field, $input) || self::isMaskedValue($input[$field])) {
                $fields[$field] = $targetChanged ? '' : (string)($current[$field] ?? '');
                continue;
            }
            $fields[$field] = trim((string)$input[$field]);
        }
        return $fields;
    }

    /**
     * 连接向导在写入任何接口前先锁定并校验复用源，确保只能使用当前租户、
     * 当前服务商账号分组中直接保存了 API Key 的连接。
     */
    public static function assertReusableCredentialSourceForGroup(
        int $tenantId,
        string $sourceCode,
        string $credentialGroup
    ): array {
        $credentialGroup = trim($credentialGroup);
        if ($credentialGroup === '') {
            throw new RuntimeException('服务商账号分组不能为空');
        }
        return self::assertReusableCredentialSource(
            $tenantId,
            trim($sourceCode),
            '',
            ['credential_group' => $credentialGroup],
            true
        );
    }

    private static function assertReusableCredentialSource(
        int $tenantId,
        string $sourceCode,
        string $targetCode,
        array $targetTemplate,
        bool $lock = false
    ): array {
        if ($tenantId <= 0 || $sourceCode === '' || $sourceCode === trim($targetCode)) {
            throw new RuntimeException('请选择其他已配置的服务商连接');
        }
        $query = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('code', $sourceCode)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order('id', 'desc');
        if ($lock) {
            $query->lock(true);
        }
        $source = $query->find();
        if (!is_array($source) || trim((string)($source['api_key'] ?? '')) === '') {
            throw new RuntimeException('复用的服务商连接不存在、已停用或尚未配置 API Key');
        }
        $sourceExtra = self::decodeObject($source['extra_config'] ?? []);
        if (trim((string)($sourceExtra['auth_source_code'] ?? '')) !== '') {
            throw new RuntimeException('请选择直接保存 API Key 的服务商连接');
        }
        $sourceTemplate = self::template((string)($source['template_code'] ?? ''));
        $sourceGroup = trim((string)($sourceTemplate['credential_group'] ?? ''));
        $targetGroup = trim((string)($targetTemplate['credential_group'] ?? ''));
        if ($sourceGroup === '' || $targetGroup === '' || $sourceGroup !== $targetGroup) {
            throw new RuntimeException('只能复用同一服务商账号的 API Key');
        }
        return $source;
    }

    /** 同步源连接密钥更新，并在接口编码变化时修正引用。 */
    public static function syncSharedCredentialDependents(
        array $source,
        int $tenantId,
        string $previousCode = ''
    ): void {
        $sourceCode = trim((string)($source['code'] ?? ''));
        $previousCode = trim($previousCode) ?: $sourceCode;
        if ($tenantId <= 0 || $sourceCode === '') return;
        $sourceApiKey = trim((string)($source['api_key'] ?? ''));
        $rows = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('delete_time', 0)
            ->where('id', '<>', intval($source['id'] ?? 0))
            ->select()
            ->toArray();
        $sourceTemplate = self::template((string)($source['template_code'] ?? ''));
        $sourceGroup = trim((string)($sourceTemplate['credential_group'] ?? ''));
        foreach ($rows as $row) {
            $extra = self::decodeObject($row['extra_config'] ?? []);
            if (trim((string)($extra['auth_source_code'] ?? '')) !== $previousCode) continue;
            $dependentTemplate = self::template((string)($row['template_code'] ?? ''));
            if ($sourceApiKey === ''
                || $sourceGroup === ''
                || $sourceGroup !== trim((string)($dependentTemplate['credential_group'] ?? ''))) {
                // 源连接清空密钥或改成其他服务商时，不影响已运行业务；解除引用并保留旧快照。
                unset($extra['auth_source_code']);
                Db::name('ed_ai_interface')->where('id', intval($row['id']))->where('tenant_id', $tenantId)->update([
                    'extra_config' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'update_time' => time(),
                ]);
                continue;
            }
            $extra['auth_source_code'] = $sourceCode;
            Db::name('ed_ai_interface')->where('id', intval($row['id']))->where('tenant_id', $tenantId)->update([
                'api_key' => (string)($source['api_key'] ?? ''),
                'secret_key' => (string)($source['secret_key'] ?? ''),
                'extra_config' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'update_time' => time(),
            ]);
        }
    }

    /** 删除源连接时解除引用，保留最后一次同步的密钥快照，业务不会突然中断。 */
    public static function detachSharedCredentialSources(int $tenantId, array $sourceCodes): void
    {
        $sourceCodes = array_values(array_unique(array_filter(array_map('strval', $sourceCodes))));
        if ($tenantId <= 0 || !$sourceCodes) return;
        $rows = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $extra = self::decodeObject($row['extra_config'] ?? []);
            if (!in_array(trim((string)($extra['auth_source_code'] ?? '')), $sourceCodes, true)) continue;
            unset($extra['auth_source_code']);
            Db::name('ed_ai_interface')->where('id', intval($row['id']))->where('tenant_id', $tenantId)->update([
                'extra_config' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'update_time' => time(),
            ]);
        }
    }

    public static function isMaskedValue($value): bool
    {
        $value = trim((string)$value);
        return $value === self::CREDENTIAL_MASK
            || preg_match('/^[*•●]{3,}$/u', $value) === 1;
    }

    private static function restoreMaskedValues(array $incoming, array $current): array
    {
        foreach ($incoming as $key => $value) {
            if (is_array($value)) {
                $incoming[$key] = self::restoreMaskedValues(
                    $value,
                    is_array($current[$key] ?? null) ? $current[$key] : []
                );
                continue;
            }
            if (!self::isEndpointKey((string)$key)
                && self::isMaskedValue($value)
                && array_key_exists($key, $current)) {
                $incoming[$key] = $current[$key];
            }
        }
        return $incoming;
    }

    private static function restoreMaskedEndpointUrls(array $incoming, array $current, bool $maskAllQuery = false): array
    {
        foreach ($incoming as $key => $value) {
            if (is_array($value)) {
                $incoming[$key] = self::restoreMaskedEndpointUrls(
                    $value,
                    is_array($current[$key] ?? null) ? $current[$key] : [],
                    $maskAllQuery
                );
                continue;
            }
            if (self::isEndpointKey((string)$key)) {
                $incoming[$key] = self::restoreMaskedUrlQuery(
                    (string)$value,
                    is_scalar($current[$key] ?? null) ? (string)$current[$key] : '',
                    $maskAllQuery
                );
            }
        }
        return $incoming;
    }

    /**
     * Restore URL-query masks only when endpoint, parameter sequence and every
     * non-sensitive parameter are identical. A changed target never inherits a
     * query credential from the old target.
     */
    private static function restoreMaskedUrlQuery(string $incoming, string $current, bool $maskAllQuery = false): string
    {
        $incomingParams = self::urlQueryParameters($incoming);
        $hasMask = false;
        foreach ($incomingParams as $param) {
            if (($maskAllQuery || $param['sensitive'])
                && $param['has_value']
                && self::isMaskedValue(urldecode($param['raw_value']))) {
                $hasMask = true;
                break;
            }
        }
        if (!$hasMask) {
            return $incoming;
        }

        $incomingParts = parse_url($incoming);
        $currentParts = parse_url($current);
        $currentParams = self::urlQueryParameters($current);
        if (!is_array($incomingParts)
            || !is_array($currentParts)
            || self::urlEndpointIdentity($incomingParts) !== self::urlEndpointIdentity($currentParts)
            || count($incomingParams) !== count($currentParams)) {
            return self::clearMaskedUrlQuery($incoming, $maskAllQuery);
        }

        foreach ($incomingParams as $index => $param) {
            $saved = $currentParams[$index];
            if ($param['name'] !== $saved['name']
                || $param['separator'] !== $saved['separator']
                || $param['has_value'] !== $saved['has_value']) {
                return self::clearMaskedUrlQuery($incoming, $maskAllQuery);
            }
            if (!$maskAllQuery && !$param['sensitive']
                && urldecode($param['raw_value']) !== urldecode($saved['raw_value'])) {
                return self::clearMaskedUrlQuery($incoming, $maskAllQuery);
            }
        }

        $replacements = [];
        foreach ($incomingParams as $index => $param) {
            if (($maskAllQuery || $param['sensitive'])
                && $param['has_value']
                && self::isMaskedValue(urldecode($param['raw_value']))) {
                $replacements[$param['segment_index']] = $param['raw_name'] . '=' . $currentParams[$index]['raw_value'];
            }
        }
        return self::replaceUrlQuerySegments($incoming, $replacements);
    }

    private static function clearMaskedUrlQuery(string $url, bool $maskAllQuery = false): string
    {
        $replacements = [];
        foreach (self::urlQueryParameters($url) as $param) {
            if (($maskAllQuery || $param['sensitive'])
                && $param['has_value']
                && self::isMaskedValue(urldecode($param['raw_value']))) {
                $replacements[$param['segment_index']] = $param['raw_name'] . '=';
            }
        }
        return self::replaceUrlQuerySegments($url, $replacements);
    }

    private static function maskUrlQuerySecrets(
        string $url,
        bool &$hasUrlSecret,
        bool $maskAllQuery = false
    ): string
    {
        $replacements = [];
        foreach (self::urlQueryParameters($url) as $param) {
            if ((!$maskAllQuery && !$param['sensitive'])
                || !$param['has_value']
                || urldecode($param['raw_value']) === '') {
                continue;
            }
            $hasUrlSecret = true;
            $replacements[$param['segment_index']] = $param['raw_name'] . '=' . self::CREDENTIAL_MASK;
        }
        return self::replaceUrlQuerySegments($url, $replacements);
    }

    /** @return list<array{name:string,raw_name:string,raw_value:string,has_value:bool,sensitive:bool,separator:string,segment_index:int}> */
    private static function urlQueryParameters(string $url): array
    {
        $queryStart = strpos($url, '?');
        if ($queryStart === false) return [];
        $fragmentStart = strpos($url, '#', $queryStart + 1);
        $query = substr(
            $url,
            $queryStart + 1,
            $fragmentStart === false ? null : $fragmentStart - $queryStart - 1
        );
        $segments = preg_split('/([&;])/', (string)$query, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $params = [];
        $separator = '';
        foreach ($segments as $index => $segment) {
            if ($segment === '&' || $segment === ';') {
                $separator = $segment;
                continue;
            }
            $equals = strpos($segment, '=');
            $rawName = $equals === false ? $segment : substr($segment, 0, $equals);
            $rawValue = $equals === false ? '' : substr($segment, $equals + 1);
            $name = urldecode($rawName);
            $params[] = [
                'name' => $name,
                'raw_name' => $rawName,
                'raw_value' => $rawValue,
                'has_value' => $equals !== false,
                'sensitive' => self::isSensitiveQueryName($name),
                'separator' => $separator,
                'segment_index' => $index,
            ];
            $separator = '';
        }
        return $params;
    }

    private static function replaceUrlQuerySegments(string $url, array $replacements): string
    {
        if (!$replacements) return $url;
        $queryStart = strpos($url, '?');
        if ($queryStart === false) return $url;
        $fragmentStart = strpos($url, '#', $queryStart + 1);
        $query = substr(
            $url,
            $queryStart + 1,
            $fragmentStart === false ? null : $fragmentStart - $queryStart - 1
        );
        $segments = preg_split('/([&;])/', (string)$query, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($replacements as $index => $replacement) {
            if (array_key_exists($index, $segments)) $segments[$index] = $replacement;
        }
        $suffix = $fragmentStart === false ? '' : substr($url, $fragmentStart);
        return substr($url, 0, $queryStart + 1) . implode('', $segments) . $suffix;
    }

    private static function urlEndpointIdentity(array $parts): array
    {
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $defaultPort = $scheme === 'http' ? 80 : ($scheme === 'https' ? 443 : 0);
        return [
            'scheme' => $scheme,
            'host' => strtolower(trim((string)($parts['host'] ?? ''), '[]')),
            'port' => intval($parts['port'] ?? $defaultPort),
            'path' => (string)($parts['path'] ?? ''),
            'user' => (string)($parts['user'] ?? ''),
            'pass' => (string)($parts['pass'] ?? ''),
            'fragment' => (string)($parts['fragment'] ?? ''),
        ];
    }

    private static function isSensitiveQueryName(string $name): bool
    {
        $normalized = strtolower((string)preg_replace('/[^a-z0-9]/i', '', urldecode($name)));
        foreach ([
            'apikey', 'key', 'token', 'secret', 'signature', 'sig',
            'credential', 'password', 'passwd', 'authorization', 'auth',
        ] as $suffix) {
            if ($normalized !== '' && str_ends_with($normalized, $suffix)) return true;
        }
        return false;
    }

    private static function executionTargetChanged(array $current, array $normalized): bool
    {
        if (!$current) return false;
        return self::executionTargetIdentity($current) !== self::executionTargetIdentity($normalized);
    }

    private static function executionTargetIdentity(array $row): array
    {
        $extra = self::decodeObject($row['extra_config'] ?? []);
        return [
            'template_code' => trim((string)($row['template_code'] ?? '')),
            'provider' => trim((string)($row['provider'] ?? '')),
            'base_url' => trim((string)($row['base_url'] ?? '')),
            'protocol' => trim((string)($extra['protocol'] ?? '')),
            'edit_api_url' => trim((string)($extra['edit_api_url'] ?? '')),
            'query_api_url' => trim((string)($extra['query_api_url'] ?? '')),
            'cancel_api_url' => trim((string)($extra['cancel_api_url'] ?? '')),
        ];
    }

    /**
     * 执行目标变化后只接受本次请求显式提交的真实敏感值；掩码和缺失值均视为清空。
     */
    private static function resetInheritedSensitiveConfig(array $final, array $incoming): array
    {
        foreach ($final as $key => $value) {
            $name = strtolower((string)$key);
            if ($name === 'headers') {
                $headers = is_array($incoming[$key] ?? null) ? $incoming[$key] : [];
                $final[$key] = array_filter($headers, static function ($headerValue): bool {
                    return is_scalar($headerValue)
                        && trim((string)$headerValue) !== ''
                        && !self::isMaskedValue($headerValue);
                });
                continue;
            }
            if (self::isEndpointKey((string)$key) && !is_array($value)) {
                // URL query masks were already restored or cleared under the
                // strict same-target rule before this reset pass.
                continue;
            }
            if (preg_match('/key|secret|token|authorization|credential|password|passwd|cookie|session/i', $name)) {
                $final[$key] = array_key_exists($key, $incoming)
                    ? self::explicitSecretValue($incoming[$key])
                    : (is_array($value) ? [] : '');
                continue;
            }
            if (is_array($value)) {
                $final[$key] = self::resetInheritedSensitiveConfig(
                    $value,
                    is_array($incoming[$key] ?? null) ? $incoming[$key] : []
                );
            }
        }
        return $final;
    }

    private static function explicitSecretValue($value)
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $clean = self::explicitSecretValue($item);
                if ($clean !== '' && $clean !== []) $result[$key] = $clean;
            }
            return $result;
        }
        if (!is_scalar($value) || self::isMaskedValue($value)) return '';
        return trim((string)$value);
    }

    private static function maskSensitiveConfig(
        array $value,
        bool &$hasHeaders,
        bool &$hasExtraSecret,
        bool &$hasUrlSecret,
        bool $maskAllUrlQuery = false
    ): array
    {
        foreach ($value as $key => $item) {
            $name = strtolower((string)$key);
            if ($name === 'headers') {
                if (is_array($item)) {
                    foreach ($item as $headerName => $headerValue) {
                        $present = is_array($headerValue)
                            ? $headerValue !== []
                            : trim((string)$headerValue) !== '';
                        if ($present) {
                            $hasHeaders = true;
                            $item[$headerName] = self::CREDENTIAL_MASK;
                        }
                    }
                    $value[$key] = $item;
                } elseif (trim((string)$item) !== '') {
                    $hasHeaders = true;
                    $value[$key] = self::CREDENTIAL_MASK;
                }
                continue;
            }
            if (self::isEndpointKey((string)$key) && !is_array($item)) {
                $value[$key] = self::maskUrlQuerySecrets((string)$item, $hasUrlSecret, $maskAllUrlQuery);
                continue;
            }
            if (preg_match('/key|secret|token|authorization|credential|password|passwd|cookie|session/i', $name)) {
                $present = is_array($item) ? $item !== [] : trim((string)$item) !== '';
                if ($present) {
                    $hasExtraSecret = true;
                    $value[$key] = self::CREDENTIAL_MASK;
                }
                continue;
            }
            if (is_array($item)) {
                $value[$key] = self::maskSensitiveConfig(
                    $item,
                    $hasHeaders,
                    $hasExtraSecret,
                    $hasUrlSecret,
                    $maskAllUrlQuery
                );
            }
        }
        return $value;
    }

    private static function stripSensitiveConfig(array $value): array
    {
        foreach ($value as $key => $item) {
            $name = strtolower((string)$key);
            if ($name === 'headers') {
                // 任意自定义头的值都可能承载凭据，不能按头名猜测是否安全。
                $value[$key] = [];
                continue;
            }
            if (preg_match('/key|secret|token|authorization|credential|password|passwd|cookie|session/i', $name)) {
                $value[$key] = is_array($item) ? [] : '';
                continue;
            }
            if (is_array($item)) {
                $value[$key] = self::stripSensitiveConfig($item);
            }
        }
        return $value;
    }

    private static function assertSafeHeaders($headers): void
    {
        if ($headers === null || $headers === '') {
            return;
        }
        if (!is_array($headers)) {
            throw new RuntimeException('自定义请求头格式无效');
        }
        foreach ($headers as $name => $value) {
            $headerName = trim((string)$name);
            $lower = strtolower($headerName);
            if (!preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/", $headerName)
                || in_array($lower, ['authorization', 'proxy-authorization', 'host', 'content-length'], true)
                || is_array($value)
                || str_contains((string)$value, "\r")
                || str_contains((string)$value, "\n")) {
                throw new RuntimeException('自定义请求头包含不安全字段');
            }
        }
    }

    private static function assertSafeEndpoints(string $baseUrl, array $extra, string $label): void
    {
        OutboundUrlGuard::inspect($baseUrl, $label, true);
        foreach ($extra as $key => $value) {
            if (!self::isEndpointKey((string)$key)) continue;
            if (is_array($value) || is_object($value)) {
                throw new RuntimeException($label . '附加端点格式无效');
            }
            $endpoint = trim((string)$value);
            if ($endpoint !== '') OutboundUrlGuard::inspect($endpoint, $label, true);
        }
    }

    private static function isEndpointKey(string $key): bool
    {
        return preg_match('/(?:url|uri|endpoint)$/i', trim($key)) === 1;
    }

    public static function enrich(array $row, int $tenantId): array
    {
        $region = self::normalizeRegion($row['operation_region'] ?? '');
        $row['operation_region'] = $region;
        $row['operation_region_label'] = self::regionLabel($region);
        $row['operation_region_confirmed'] = $region !== '' ? 1 : 0;
        $row['operation_region_available'] = self::regionAvailable($region, self::currentRegion($tenantId)) ? 1 : 0;
        $template = self::template((string)($row['template_code'] ?? ''));
        $row['template_name'] = $template['name'] ?? '';
        $row['credential_group'] = $template['credential_group'] ?? '';
        $savedExtra = self::decodeObject($row['extra_config'] ?? []);
        $row['auth_source_code'] = trim((string)($savedExtra['auth_source_code'] ?? ''));
        $row['auth_source_name'] = '';
        if ($row['auth_source_code'] !== '' && $tenantId > 0) {
            $row['auth_source_name'] = (string)(Db::name('ed_ai_interface')
                ->where('tenant_id', $tenantId)
                ->where('code', $row['auth_source_code'])
                ->where('delete_time', 0)
                ->value('name') ?? '');
        }
        if ($template && empty($template['custom'])) {
            $extra = $savedExtra;
            $extra['model_options'] = $template['model_options'];
            $row['extra_config'] = json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $row['model_capabilities'] = self::templateModelCapabilities($template);
        } else {
            $row['model_capabilities'] = [];
        }
        $configurationMessage = self::configurationMessage($row, $tenantId);
        $row['configured'] = $configurationMessage === '' ? 1 : 0;
        $row['configuration_message'] = $configurationMessage;
        return self::maskCredentialsForResponse($row);
    }

    public static function assertAvailable(array $row, int $tenantId): void
    {
        if (!self::regionAvailable((string)($row['operation_region'] ?? ''), self::currentRegion($tenantId))) {
            throw new RuntimeException('AI 接口不属于当前运营模式：' . (string)($row['name'] ?? $row['code'] ?? ''));
        }
    }

    public static function isConfigured(array $row, int $tenantId): bool
    {
        return self::configurationMessage($row, $tenantId) === '';
    }

    public static function assertConfigured(array $row, int $tenantId): void
    {
        $message = self::configurationMessage($row, $tenantId);
        if ($message !== '') {
            throw new RuntimeException($message);
        }
    }

    public static function modelAvailable(array $model, int $tenantId): bool
    {
        $interfaceCode = trim((string)($model['interface_code'] ?? ''));
        if ($interfaceCode === '' || intval($model['status'] ?? 0) !== 1) {
            return false;
        }
        $interface = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('code', $interfaceCode)
            ->where('delete_time', 0)
            ->order('id', 'desc')
            ->find();
        return is_array($interface)
            && self::isConfigured($interface, $tenantId)
            && self::modelCompatibilityMessage($interface, $model) === '';
    }

    public static function assertModelCompatible(array $interface, array $model): void
    {
        $message = self::modelCompatibilityMessage($interface, $model);
        if ($message !== '') {
            throw new RuntimeException($message);
        }
    }

    /** 管理员保存的接口能力是模型归属校验的唯一能力边界。 */
    public static function supportsModelType($capabilities, string $modelType): bool
    {
        $modelType = strtolower(trim($modelType));
        $capabilityList = array_map('strtolower', self::decodeStringList($capabilities));
        if ($modelType === '' || !$capabilityList) {
            return false;
        }
        return in_array($modelType, $capabilityList, true);
    }

    /**
     * 接口保存后，把每种能力的首个已配置模板同步到稳定的 default_* 模型编码。
     * 显式默认接口可以替换已有能力；普通接口只补齐当前尚不可用的能力，使客户
     * 第一次填写 API Key 后即可使用，同时不会覆盖已经生效的客户模型。
     */
    public static function syncDefaultModels(array $interface, int $tenantId, bool $allowTemplateBootstrap = false): void
    {
        if ($tenantId <= 0 || intval($interface['status'] ?? 0) !== 1) {
            return;
        }
        if (!self::isConfigured($interface, $tenantId)) {
            if (intval($interface['is_default'] ?? 0) === 1) {
                self::assertConfigured($interface, $tenantId);
            }
            return;
        }
        $template = self::template((string)($interface['template_code'] ?? ''));
        if (!$template || !empty($template['custom'])) {
            return;
        }
        // 一个内置服务商连接可能包含多个真实模型。先恢复/绑定这个模板完整的
        // 系统模型能力库，再维护 builtin_* 稳定默认路由。这样删除连接不会让
        // 模型库消失，重新连接后也不需要租户逐条手工补模型。
        self::restoreBuiltInTemplateModels($interface, $tenantId, $template);
        self::syncImage25Models($interface, $tenantId);
        if ((string)($template['code'] ?? '') === FashionToolService::TEMPLATE_CODE) {
            self::repairLegacyImage2SceneRoutes($tenantId);
        }
        if ((string)($template['code'] ?? '') === self::KOUKOUTU_TEMPLATE_CODE) {
            // 背景移除使用 background_remove_model 固定蓝图，不能占用通用 default_image。
            return;
        }
        $turnkeyTemplates = [
            'duomi_image2', 'duomi_veo_grok_video', 'duomi_seedance2', 'volcengine_seedance2',
            'deepseek_chat', 'zhipu_glm',
        ];
        if (!$allowTemplateBootstrap
            && intval($interface['is_default'] ?? 0) !== 1
            && !in_array((string)($template['code'] ?? ''), $turnkeyTemplates, true)) {
            // 未完整核验输出参数的其他模板保留高级配置路径，避免仅凭接口能力
            // 就把文生图模型误绑定到 SKU 换色、参考仿制等编辑场景。
            return;
        }
        $modelName = trim((string)($template['model_options'][0]['value'] ?? ''));
        if ($modelName === '') {
            return;
        }
        $plans = [];
        foreach (self::decodeStringList($interface['capabilities'] ?? []) as $modelType) {
            $modelType = strtolower(trim((string)$modelType));
            $code = self::defaultModelCodeForTemplate($template, $modelType);
            if ($code === '') {
                continue;
            }
            $current = Db::name('ed_ai_model')
                ->where(['tenant_id' => $tenantId, 'code' => $code])
                ->order('id', 'desc')
                ->find() ?: [];
            // 软删除模型是管理员的明确决定；保留占位并跳过自动同步，绝不复活。
            if ($current && intval($current['delete_time'] ?? 0) > 0) {
                continue;
            }
            if ($current
                && intval($current['delete_time'] ?? 0) === 0
                && intval($interface['is_default'] ?? 0) !== 1
                && self::modelAvailable($current, $tenantId)) {
                continue;
            }
            $base = Db::name('ed_ai_model')
                ->whereIn('tenant_id', [0, $tenantId])
                ->where('code', $code)
                ->where('delete_time', 0)
                ->order(['tenant_id' => 'desc', 'id' => 'desc'])
                ->find() ?: [];
            $data = array_merge($base, [
                'tenant_id' => $tenantId,
                'code' => $code,
                // 前台展示模板能力名（例如“多米 Image2”），服务商请求仍使用 model_name。
                // 避免把模型 ID 写进展示名后，前台再次拼接造成 gpt-image-2 重复显示。
                'name' => trim((string)($template['name'] ?? $interface['name'] ?? 'AI 模型')),
                'interface_code' => (string)($interface['code'] ?? ''),
                'model_name' => $modelName,
                'model_type' => $modelType,
                'capabilities' => json_encode(
                    self::automaticModelCapabilities($template, $modelType, $modelName),
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                ),
                'remark' => '由默认 AI 接口模板自动同步，可在模型能力中继续调整参数。',
                'status' => 1,
                'update_time' => time(),
                'delete_time' => 0,
            ]);
            $data['default_params'] = AiModelCapabilityService::normalizeModelDefaultParams($data, $interface);
            unset($data['id']);
            $plans[$code] = ['current_id' => intval($current['id'] ?? 0), 'data' => $data];
        }
        if (!$plans) {
            if ((string)($template['code'] ?? '') === FashionToolService::TEMPLATE_CODE) {
                self::syncDefaultSceneAssignments($tenantId, $interface, [FashionToolService::MODEL_CODE]);
                FashionToolService::bootstrapTenantDefaults($tenantId);
            }
            return;
        }
        if (self::hasActiveAttempts($tenantId, array_keys($plans))) {
            throw new RuntimeException('默认模型仍被进行中的任务使用，请等待任务结束后再切换默认接口');
        }
        $now = time();
        foreach ($plans as $code => $plan) {
            $data = $plan['data'];
            $data['update_time'] = $now;
            $currentId = intval($plan['current_id']);
            if ($currentId > 0) {
                unset($data['tenant_id'], $data['code'], $data['create_time']);
                Db::name('ed_ai_model')->where('id', $currentId)->where('tenant_id', $tenantId)->update($data);
            } else {
                $data['create_time'] = $now;
                Db::name('ed_ai_model')->insert($data);
            }
        }
        self::syncDefaultSceneAssignments($tenantId, $interface, array_keys($plans));
        if ((string)($template['code'] ?? '') === FashionToolService::TEMPLATE_CODE
            && isset($plans[FashionToolService::MODEL_CODE])) {
            FashionToolService::bootstrapTenantDefaults($tenantId);
        }
    }

    /** Add independent Image2.5 choices on an explicit provider save only. */
    public static function syncImage25Models(array $interface, int $tenantId): void
    {
        if ($tenantId <= 0 || intval($interface['tenant_id'] ?? 0) !== $tenantId
            || (string)($interface['template_code'] ?? '') !== 'duomi_image2'
            || intval($interface['status'] ?? 0) !== 1
            || intval($interface['delete_time'] ?? 0) !== 0
            || trim((string)($interface['api_key'] ?? '')) === '') {
            return;
        }
        // Include disabled and deleted records: neither is permission to replace
        // a customer's model, revive it, or assign a different interface.
        $existing = Db::name('ed_ai_model')->where('tenant_id', $tenantId)
            ->field('code,model_name')->select()->toArray();
        $codes = array_column($existing, 'code');
        $names = array_column($existing, 'model_name');
        foreach (['flare' => 'Flare', 'sunburst' => 'Sunburst'] as $variant => $label) {
            $code = 'duomi_image25_' . $variant;
            $modelName = 'gpt-image-2.5-' . $variant;
            if (in_array($code, $codes, true) || in_array($modelName, $names, true)) continue;
            $row = [
                'tenant_id' => $tenantId, 'code' => $code,
                'name' => 'Image2.5 ' . $label,
                'interface_code' => (string)$interface['code'],
                'model_name' => $modelName, 'model_type' => 'image',
                'capabilities' => '["image","image_generation","image_edit"]',
                'status' => 1, 'delete_time' => 0,
                'create_time' => time(), 'update_time' => time(),
            ];
            $row['default_params'] = AiModelCapabilityService::normalizeModelDefaultParams($row, $interface);
            Db::name('ed_ai_model')->insert($row);
        }
    }

    /**
     * Restore every system model blueprint owned by the selected provider
     * template and bind unavailable copies to the tenant's current connection.
     * Working customer bindings always win. Soft-deleted rows here are legacy
     * tombstones created by the old interface-cascade behavior.
     */
    private static function restoreBuiltInTemplateModels(array $interface, int $tenantId, array $template): void
    {
        $templateCode = trim((string)($template['code'] ?? ''));
        $interfaceCode = trim((string)($interface['code'] ?? ''));
        if ($templateCode === '' || $interfaceCode === '') {
            return;
        }

        $systemInterfaceCodes = Db::name('ed_ai_interface')
            ->where('tenant_id', 0)
            ->where('template_code', $templateCode)
            ->where('delete_time', 0)
            ->column('code');
        $systemInterfaceCodes = array_values(array_unique(array_filter(array_map(
            static fn($code): string => trim((string)$code),
            (array)$systemInterfaceCodes
        ))));
        if (!$systemInterfaceCodes) {
            return;
        }

        $systemModels = Db::name('ed_ai_model')
            ->where('tenant_id', 0)
            ->whereIn('interface_code', $systemInterfaceCodes)
            ->where('delete_time', 0)
            ->order('id', 'asc')
            ->select()
            ->toArray();
        $now = time();
        foreach ($systemModels as $systemModel) {
            $code = trim((string)($systemModel['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $current = Db::name('ed_ai_model')
                ->where('tenant_id', $tenantId)
                ->where('code', $code)
                ->order('id', 'desc')
                ->lock(true)
                ->find() ?: [];
            $currentInterface = $current ? Db::name('ed_ai_interface')
                ->where('tenant_id', $tenantId)
                ->where('code', trim((string)($current['interface_code'] ?? '')))
                ->order('id', 'desc')
                ->find() ?: [] : [];
            $restoreProgramOwnedModel = self::shouldRestoreProgramOwnedModel(
                $current,
                $currentInterface,
                $template,
                $code
            );
            // Image2 一键配置必须尊重管理员删除模型的明确决定；保留墓碑，
            // 让就绪检查报告缺失项，而不是在后台静默复活。
            if ($current
                && intval($current['delete_time'] ?? 0) > 0
                && $templateCode === FashionToolService::TEMPLATE_CODE) {
                continue;
            }
            if ($current && intval($current['delete_time'] ?? 0) === 0
                && self::modelAvailable($current, $tenantId)
                && !$restoreProgramOwnedModel) {
                $capabilities = AiModelCapabilityService::repairableLegacyImage2Capabilities(
                    $current,
                    $interface
                );
                if ($capabilities) {
                    Db::name('ed_ai_model')
                        ->where('tenant_id', $tenantId)
                        ->where('id', intval($current['id']))
                        ->update([
                            'capabilities' => json_encode(
                                $capabilities,
                                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                            ),
                            'update_time' => $now,
                        ]);
                }
                continue;
            }

            if ($current) {
                // 保留租户对名称、规格和能力的编辑；只恢复旧级联墓碑并重新接线。
                $updates = [
                    'interface_code' => $interfaceCode,
                    'status' => intval($current['delete_time'] ?? 0) > 0
                        ? 1
                        : intval($current['status'] ?? 0),
                    'delete_time' => 0,
                    'update_time' => $now,
                ];
                if ($restoreProgramOwnedModel) {
                    // builtin_image 是程序固定的 Image2 身份。旧逻辑可能将它原地
                    // 改成 Seedream/Wan/Banana；恢复时必须连同服务商模型身份和
                    // 参数协议一起回正，但继续保留租户定价、排序与停用决定。
                    foreach (['name', 'model_name', 'model_type', 'capabilities', 'context_length', 'max_output', 'remark'] as $field) {
                        if (array_key_exists($field, $systemModel)) {
                            $updates[$field] = $systemModel[$field];
                        }
                    }
                    $updates['default_params'] = AiModelCapabilityService::normalizeModelDefaultParams(
                        array_merge($current, $updates),
                        $interface
                    );
                } else {
                    $capabilities = AiModelCapabilityService::repairableLegacyImage2Capabilities(
                        $current,
                        $interface
                    );
                    if ($capabilities) {
                        $updates['capabilities'] = json_encode(
                            $capabilities,
                            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        );
                    }
                }
                Db::name('ed_ai_model')
                    ->where('tenant_id', $tenantId)
                    ->where('id', intval($current['id']))
                    ->update($updates);
                continue;
            }

            $row = $systemModel;
            unset($row['id']);
            $row['tenant_id'] = $tenantId;
            $row['interface_code'] = $interfaceCode;
            $row['status'] = 1;
            $row['create_time'] = $now;
            $row['update_time'] = $now;
            $row['delete_time'] = 0;
            Db::name('ed_ai_model')->insert($row);
        }
    }

    /**
     * Stable default codes are shared routing identities except builtin_image:
     * since v1.5.3 that code is the program-owned Duomi Image2 contract used by
     * the fashion tools and must never be repurposed by another image provider.
     */
    private static function defaultModelCodeForTemplate(array $template, string $modelType): string
    {
        $modelType = strtolower(trim($modelType));
        if ($modelType === 'image') {
            return strtolower(trim((string)($template['code'] ?? ''))) === FashionToolService::TEMPLATE_CODE
                ? FashionToolService::MODEL_CODE
                : '';
        }
        return [
            'text' => 'builtin_text',
            'vision' => 'builtin_vision',
            'multimodal' => 'builtin_multimodal',
            'video' => 'builtin_video',
        ][$modelType] ?? '';
    }

    /**
     * Detect legacy cross-provider contamination of the program-owned Image2
     * row. A valid customer Image2 binding keeps its custom pricing/schema;
     * only a mismatched provider/model identity is rebuilt from the blueprint.
     */
    private static function shouldRestoreProgramOwnedModel(
        array $current,
        array $currentInterface,
        array $targetTemplate,
        string $modelCode
    ): bool
    {
        if (!$current
            || trim($modelCode) !== FashionToolService::MODEL_CODE
            || strtolower(trim((string)($targetTemplate['code'] ?? ''))) !== FashionToolService::TEMPLATE_CODE) {
            return false;
        }
        return strtolower(trim((string)($current['model_name'] ?? ''))) !== FashionToolService::MODEL_NAME
            || strtolower(trim((string)($current['model_type'] ?? ''))) !== 'image'
            || strtolower(trim((string)($currentInterface['template_code'] ?? ''))) !== FashionToolService::TEMPLATE_CODE;
    }

    /**
     * Repoint only unavailable legacy Image2 routes to the stable built-in
     * model. Existing working custom Image2 connections and unrelated scene
     * whitelists remain administrator-owned.
     */
    public static function repairLegacyImage2SceneRoutes(int $tenantId): void
    {
        if ($tenantId <= 0) {
            return;
        }
        $interfaces = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->select()
            ->toArray();
        $interfacesByCode = [];
        foreach ($interfaces as $interface) {
            $code = trim((string)($interface['code'] ?? ''));
            if ($code !== '') {
                $interfacesByCode[$code] = $interface;
            }
        }

        $models = Db::name('ed_ai_model')
            ->where('tenant_id', $tenantId)
            ->select()
            ->toArray();
        $builtin = [];
        foreach ($models as $model) {
            if (trim((string)($model['code'] ?? '')) === FashionToolService::MODEL_CODE) {
                $builtin = $model;
                break;
            }
        }
        $builtinInterface = $interfacesByCode[trim((string)($builtin['interface_code'] ?? ''))] ?? [];
        if (!$builtin
            || intval($builtin['status'] ?? 0) !== 1
            || intval($builtin['delete_time'] ?? 0) !== 0
            || strtolower(trim((string)($builtin['model_name'] ?? ''))) !== FashionToolService::MODEL_NAME
            || strtolower(trim((string)($builtin['model_type'] ?? ''))) !== 'image'
            || intval($builtinInterface['status'] ?? 0) !== 1
            || intval($builtinInterface['delete_time'] ?? 0) !== 0
            || trim((string)($builtinInterface['template_code'] ?? '')) !== FashionToolService::TEMPLATE_CODE
            || !self::isConfigured($builtinInterface, $tenantId)) {
            return;
        }

        $legacyCodes = [];
        foreach ($models as $model) {
            $code = trim((string)($model['code'] ?? ''));
            if ($code === '' || $code === FashionToolService::MODEL_CODE
                || strtolower(trim((string)($model['model_name'] ?? ''))) !== FashionToolService::MODEL_NAME
                || strtolower(trim((string)($model['model_type'] ?? ''))) !== 'image') {
                continue;
            }
            $legacyInterface = $interfacesByCode[trim((string)($model['interface_code'] ?? ''))] ?? [];
            if (trim((string)($legacyInterface['template_code'] ?? '')) !== FashionToolService::TEMPLATE_CODE) {
                continue;
            }
            $available = intval($model['status'] ?? 0) === 1
                && intval($model['delete_time'] ?? 0) === 0
                && intval($legacyInterface['status'] ?? 0) === 1
                && intval($legacyInterface['delete_time'] ?? 0) === 0
                && self::isConfigured($legacyInterface, $tenantId);
            if (!$available) {
                $legacyCodes[$code] = true;
            }
        }
        if (!$legacyCodes) {
            return;
        }

        $scenes = Db::name('ed_ai_scene_assignment')
            ->where('tenant_id', $tenantId)
            ->where('scene_type', 'image')
            ->where('status', 1)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        $now = time();
        foreach ($scenes as $scene) {
            $updates = self::legacyImage2SceneRouteUpdates($scene, $legacyCodes);
            if (!$updates) {
                continue;
            }
            $updates['update_time'] = $now;
            Db::name('ed_ai_scene_assignment')
                ->where('tenant_id', $tenantId)
                ->where('id', intval($scene['id'] ?? 0))
                ->where('status', 1)
                ->where('delete_time', 0)
                ->update($updates);
        }
    }

    /**
     * Build the customer-data-preserving part of the legacy route migration.
     * Kept separate from database access so duplicate whitelist entries and
     * per-model prices can be covered by deterministic contract tests.
     *
     * @param array<string,bool> $legacyCodes
     */
    private static function legacyImage2SceneRouteUpdates(array $scene, array $legacyCodes): array
    {
        $updates = [];
        $primary = trim((string)($scene['model_code'] ?? ''));
        $fallback = trim((string)($scene['fallback_model_code'] ?? ''));
        if (isset($legacyCodes[$primary])) {
            $updates['model_code'] = FashionToolService::MODEL_CODE;
        }
        if (isset($legacyCodes[$fallback])) {
            $updates['fallback_model_code'] = FashionToolService::MODEL_CODE;
        }

        $extra = json_decode((string)($scene['extra_config'] ?? ''), true);
        $extraChanged = false;
        if (is_array($extra) && is_array($extra['selectable_model_codes'] ?? null)) {
            $codes = [];
            foreach ($extra['selectable_model_codes'] as $code) {
                $code = trim((string)$code);
                if (isset($legacyCodes[$code])) {
                    $code = FashionToolService::MODEL_CODE;
                    $extraChanged = true;
                }
                if ($code !== '' && !in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
            $extra['selectable_model_codes'] = $codes;
        }
        if (is_array($extra) && is_array($extra['model_credit_rules'] ?? null)) {
            foreach (array_keys($legacyCodes) as $legacyCode) {
                if (!array_key_exists($legacyCode, $extra['model_credit_rules'])) {
                    continue;
                }
                if (!array_key_exists(FashionToolService::MODEL_CODE, $extra['model_credit_rules'])) {
                    $extra['model_credit_rules'][FashionToolService::MODEL_CODE]
                        = $extra['model_credit_rules'][$legacyCode];
                }
                unset($extra['model_credit_rules'][$legacyCode]);
                $extraChanged = true;
            }
        }
        if ($extraChanged) {
            $updates['extra_config'] = json_encode(
                $extra,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        return $updates;
    }

    /** Activate only still-unassigned built-in scenes; customer bindings always win. */
    private static function syncDefaultSceneAssignments(int $tenantId, array $interface, array $modelCodes): void
    {
        foreach ($modelCodes as $modelCode) {
            $model = Db::name('ed_ai_model')
                ->where(['tenant_id' => $tenantId, 'code' => $modelCode, 'delete_time' => 0])
                ->find() ?: [];
            if (!$model) continue;
            $modelType = strtolower(trim((string)($model['model_type'] ?? '')));
            $sceneTypes = [
                'text' => ['copywriting'],
                'image' => ['image'],
                'vision' => ['analysis'],
                'multimodal' => ['analysis'],
                'video' => ['video'],
            ][$modelType] ?? [];
            if (!$sceneTypes) continue;
            $capabilities = self::decodeStringList($model['capabilities'] ?? []);
            if (in_array('analysis', $sceneTypes, true)
                && !array_intersect($capabilities, ['analysis', 'image_analysis'])) {
                continue;
            }
            $profile = AiModelCapabilityService::effectiveProfile($model, $interface);
            $supportsReferenceVideo = !empty($profile['inputs']['reference_videos']['supported']);
            $systemScenes = Db::name('ed_ai_scene_assignment')
                ->where('tenant_id', 0)
                ->whereIn('scene_type', $sceneTypes)
                ->where('delete_time', 0)
                ->order('id', 'asc')
                ->select()
                ->toArray();
            foreach ($systemScenes as $systemScene) {
                $sceneCode = trim((string)($systemScene['code'] ?? ''));
                if ($sceneCode === '' || $sceneCode === BackgroundRemovalService::SCENE_CODE) continue;
                if ($sceneCode === 'viral_video_remix' && !$supportsReferenceVideo) continue;
                $current = Db::name('ed_ai_scene_assignment')
                    ->where(['tenant_id' => $tenantId, 'code' => $sceneCode])
                    ->order('id', 'desc')
                    ->find() ?: [];
                // 软删除是管理员的明确决定；保留占位以阻止自动补种，并且绝不复活。
                if ($current && intval($current['delete_time'] ?? 0) > 0) {
                    continue;
                }
                // 任何已有行都属于客户配置；status=0 可能是管理员主动停用，
                // 不能仅凭空 model_code 推断为可自动覆盖的历史占位。
                if ($current) {
                    continue;
                }
                $data = $systemScene;
                unset($data['id']);
                $data['tenant_id'] = $tenantId;
                $data['model_code'] = $modelCode;
                $data['fallback_model_code'] = '';
                $data['status'] = 1;
                $data['create_time'] = time();
                $data['update_time'] = time();
                $data['delete_time'] = 0;
                Db::name('ed_ai_scene_assignment')->insert($data);
            }
        }
    }

    private static function automaticModelCapabilities(array $template, string $modelType, string $modelName): array
    {
        $capabilities = [$modelType];
        if ($modelType === 'image') {
            $capabilities[] = 'image_generation';
        }
        if ($modelType === 'video') {
            $capabilities[] = 'video_generation';
        }
        $profile = AiModelCapabilityService::verifiedProfile((string)($template['code'] ?? ''), $modelName);
        if (!empty($profile['inputs']['reference_images']['supported'])) {
            $capabilities[] = 'image_edit';
        }
        if (!empty($profile['inputs']['reference_videos']['supported'])) {
            $capabilities[] = 'reference_video';
        }
        if ($modelType === 'text') {
            $capabilities[] = 'copywriting';
        }
        if (in_array($modelType, ['vision', 'multimodal'], true)
            && (string)($template['code'] ?? '') === 'zhipu_glm') {
            array_push($capabilities, 'analysis', 'image_analysis');
        }
        return array_values(array_unique($capabilities));
    }

    public static function environment(): array
    {
        $ffmpeg = self::findBinary('ECOM_DESIGN_FFMPEG_BIN', 'ffmpeg');
        $ffprobe = self::findBinary(
            'ECOM_DESIGN_FFPROBE_BIN',
            'ffprobe',
            $ffmpeg !== '' ? [dirname($ffmpeg)] : []
        );
        if ($ffmpeg === '' && $ffprobe !== '') {
            $ffmpeg = self::findBinary('ECOM_DESIGN_FFMPEG_BIN', 'ffmpeg', [dirname($ffprobe)]);
        }
        try {
            $scheduler = Db::name('dev_crontab')->where('command', 'ecom_design:ai-worker')->whereNull('delete_time')->find();
        } catch (\Throwable) {
            $scheduler = [];
        }
        $schedulerConfigured = is_array($scheduler) && !empty($scheduler) && intval($scheduler['status'] ?? 0) === 1;
        $schedulerLastTime = intval($scheduler['last_time'] ?? 0);
        $schedulerReady = $schedulerConfigured && $schedulerLastTime >= time() - 180;
        return [
            'ffmpeg_ready' => $ffmpeg !== '' && self::processRunnerReady(),
            'ffmpeg_path' => $ffmpeg,
            'ffprobe_ready' => $ffprobe !== '' && self::processRunnerReady(),
            'ffprobe_path' => $ffprobe,
            'process_ready' => self::processRunnerReady(),
            'worker_command' => 'ecom_design:ai-worker',
            'worker_ready' => class_exists('app\ecom_design\command\AiWorker'),
            'scheduler_configured' => $schedulerConfigured,
            'scheduler_ready' => $schedulerReady,
            'scheduler_last_time' => $schedulerLastTime,
        ];
    }

    private static function configurationMessage(array $row, int $tenantId): string
    {
        $name = trim((string)($row['name'] ?? $row['code'] ?? '当前接口')) ?: '当前接口';
        if ($tenantId > 0 && intval($row['tenant_id'] ?? 0) !== $tenantId) {
            return '租户尚未配置独立 AI 接口：' . $name;
        }
        if (intval($row['status'] ?? 0) !== 1) {
            return 'AI 接口已停用：' . $name;
        }
        if (!self::regionAvailable((string)($row['operation_region'] ?? ''), self::currentRegion($tenantId))) {
            return 'AI 接口不属于当前运营模式：' . $name;
        }
        $templateCode = trim((string)($row['template_code'] ?? ''));
        if ($templateCode === '' || !self::template($templateCode)) {
            return 'AI 接口尚未选择有效模板：' . $name;
        }
        if (trim((string)($row['base_url'] ?? '')) === '') {
            return 'AI 接口尚未配置地址：' . $name;
        }
        if (trim((string)($row['api_key'] ?? '')) === '') {
            return 'AI 接口尚未配置 API Key：' . $name;
        }
        return '';
    }

    private static function modelCompatibilityMessage(array $interface, array $model): string
    {
        $modelName = trim((string)($model['model_name'] ?? ''));
        $displayName = trim((string)($model['name'] ?? $model['code'] ?? $modelName)) ?: '当前模型';
        if ($modelName === '') {
            return '模型尚未填写服务商模型名称：' . $displayName;
        }
        $template = self::template((string)($interface['template_code'] ?? ''));
        if (!$template) {
            return '模型所属接口尚未选择有效模板：' . $displayName;
        }
        $modelType = trim((string)($model['model_type'] ?? ''));
        $interfaceCapabilities = self::decodeStringList($interface['capabilities'] ?? []);
        if ($interfaceCapabilities && !self::supportsModelType($interfaceCapabilities, $modelType)) {
            return '模型类型不属于接口能力：' . $displayName;
        }
        $allowedModels = array_values(array_filter(array_map(
            static fn($item) => trim((string)($item['value'] ?? '')),
            (array)($template['model_options'] ?? [])
        )));
        if ($allowedModels && !in_array($modelName, $allowedModels, true)) {
            return '模型“' . $modelName . '”不属于接口“' . (string)($interface['name'] ?? $interface['code'] ?? '') . '”支持列表，请在模型能力中重新配置';
        }
        return '';
    }

    private static function decodeStringList($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map('strval', $value)));
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? array_values(array_filter(array_map('strval', $decoded))) : [];
    }

    public static function normalizeRegion($value): string
    {
        $value = strtolower(trim((string)$value));
        return in_array($value, [self::REGION_DOMESTIC, self::REGION_FOREIGN], true) ? $value : '';
    }

    public static function regionAvailable(string $providerRegion, string $currentRegion): bool
    {
        $providerRegion = self::normalizeRegion($providerRegion);
        $currentRegion = self::normalizeRegion($currentRegion) ?: self::REGION_DOMESTIC;
        if ($providerRegion === '') {
            return $currentRegion === self::REGION_FOREIGN;
        }
        return $currentRegion === self::REGION_FOREIGN || $providerRegion === self::REGION_DOMESTIC;
    }

    private static function regionLabel(string $region): string
    {
        return $region === self::REGION_FOREIGN ? '国外运营' : ($region === self::REGION_DOMESTIC ? '国内运营' : '待确认');
    }

    private static function allTemplates(): array
    {
        $templates = [
            self::tpl('aliyun_wan_image', '阿里百炼 Wan 生图', self::REGION_DOMESTIC, 'dashscope_image', 'dashscope_image', 'async', 'https://dashscope.aliyuncs.com/api/v1/services/aigc/image-generation/generation', '', 'https://dashscope.aliyuncs.com/api/v1/tasks/{task_id}', ['wan2.6-t2i','wan2.5-t2i-preview'], ['image'], 900),
            self::tpl('volcengine_seedream_image', '火山方舟 Seedream 生图', self::REGION_DOMESTIC, 'volcengine_image', 'volcengine_image', 'sync', 'https://ark.cn-beijing.volces.com/api/v3/images/generations', '', '', ['doubao-seedream-5-0-260128','doubao-seedream-4-5-251128'], ['image'], 900),
            self::tpl('duomi_seedance2', '多米 Seedance 2.0', self::REGION_DOMESTIC, 'seedance', 'seedance', 'async', 'https://duomiapi.com/api/v3/contents/generations/tasks', '', 'https://duomiapi.com/api/v3/contents/generations/tasks/{task_id}', ['doubao-seedance-2-0-260128'], ['video'], 3600),
            self::tpl('volcengine_seedance2', '火山引擎 Seedance 2.0', self::REGION_DOMESTIC, 'seedance', 'seedance', 'async', 'https://ark.cn-beijing.volces.com/api/v3/contents/generations/tasks', '', 'https://ark.cn-beijing.volces.com/api/v3/contents/generations/tasks/{task_id}', ['doubao-seedance-2-0-260128','doubao-seedance-2-0-fast-260128','doubao-seedance-2-0-mini-260615'], ['video'], 3600),
            self::tpl('aliyun_happyhorse_t2v', '阿里百炼 HappyHorse', self::REGION_DOMESTIC, 'dashscope_video', 'dashscope_video', 'async', 'https://dashscope.aliyuncs.com/api/v1/services/aigc/video-generation/video-synthesis', '', 'https://dashscope.aliyuncs.com/api/v1/tasks/{task_id}', ['happyhorse-1.1','happyhorse-1.0'], ['video'], 3600),
            self::tpl('duomi_image2', '多米 Image2', self::REGION_FOREIGN, 'openai_compatible', 'openai', 'async', 'https://duomiapi.com/v1/images/generations', 'https://duomiapi.com/v1/images/generations', 'https://duomiapi.com/v1/tasks/{task_id}', ['gpt-image-2', 'gpt-image-2.5-flare', 'gpt-image-2.5-sunburst'], ['image'], 900),
            self::tpl('duomi_banana', '多米 Banana', self::REGION_FOREIGN, 'banana_compatible', 'banana', 'async', 'https://duomiapi.com/api/gemini/nano-banana', 'https://duomiapi.com/api/gemini/nano-banana-edit', 'https://duomiapi.com/api/gemini/nano-banana/{task_id}', ['gemini-3-pro-image-preview','gemini-3.1-flash-image-preview','gemini-2.5-flash-image'], ['image','vision'], 900),
            self::tpl('duomi_midjourney', '多米 Midjourney', self::REGION_FOREIGN, 'duomi_midjourney', 'duomi_midjourney', 'async', 'https://duomiapi.com/api/midjourney/imagine/fast', '', 'https://duomiapi.com/api/midjourney/feed?task_id={task_id}', ['midjourney'], ['image'], 900),
            self::tpl('duomi_veo_grok_video', '多米 Veo / Grok 视频', self::REGION_FOREIGN, 'duomi_video', 'duomi_video', 'async', 'https://duomiapi.com/v1/videos/generations', '', 'https://duomiapi.com/v1/videos/tasks/{task_id}', ['veo3.1-fast','veo3.1-pro','grok-video','grok-video-1.5'], ['video'], 3600),
            self::tpl('koukoutu_background_removal', '抠抠图背景移除', self::REGION_DOMESTIC, 'koukoutu', 'koukoutu_background_removal', 'sync', 'https://sync.koukoutu.com/v1/create', '', '', ['background-removal'], ['image'], 120),
            self::tpl('deepseek_chat', 'DeepSeek V4 文本', self::REGION_DOMESTIC, 'openai_compatible', 'openai', 'sync', 'https://api.deepseek.com/chat/completions', '', '', ['deepseek-v4-flash','deepseek-v4-pro'], ['text'], 120),
            self::tpl('zhipu_glm', '智谱 GLM-4.6V', self::REGION_DOMESTIC, 'openai_compatible', 'openai', 'sync', 'https://open.bigmodel.cn/api/paas/v4/chat/completions', '', '', ['glm-4.6v'], ['vision','multimodal'], 180),
            array_merge(self::tpl('custom_openai', '自定义 OpenAI 兼容', '', 'openai_compatible', 'openai', 'sync', '', '', '', [], ['text','image','vision','multimodal'], 900), ['custom' => 1, 'operation_regions' => [self::REGION_DOMESTIC, self::REGION_FOREIGN]]),
        ];
        $credentialGroups = [
            'aliyun_wan_image' => 'aliyun_dashscope',
            'aliyun_happyhorse_t2v' => 'aliyun_dashscope',
            'volcengine_seedream_image' => 'volcengine_ark',
            'volcengine_seedance2' => 'volcengine_ark',
            'duomi_seedance2' => 'duomi',
            'duomi_image2' => 'duomi',
            'duomi_banana' => 'duomi',
            'duomi_midjourney' => 'duomi',
            'duomi_veo_grok_video' => 'duomi',
        ];
        $turnkeyReadyTemplates = [
            'duomi_image2',
            'duomi_banana',
            'duomi_midjourney',
            'duomi_veo_grok_video',
            'duomi_seedance2',
            'volcengine_seedance2',
            'aliyun_wan_image',
            'volcengine_seedream_image',
            'aliyun_happyhorse_t2v',
            'koukoutu_background_removal',
            'deepseek_chat',
            'zhipu_glm',
        ];
        foreach ($templates as &$template) {
            $code = (string)($template['code'] ?? '');
            // 独立服务商默认只能复用同一模板；已确认共用账号体系的服务商使用连接组。
            $template['credential_group'] = $credentialGroups[$code] ?? $code;
            if (!empty($template['custom'])) {
                // 自定义 OpenAI 兼容连接由客户提供地址与文档，不参与内置模板的一键开通认证。
                $template['turnkey_ready'] = false;
                $template['turnkey_status'] = self::TURNKEY_STATUS_NOT_APPLICABLE;
                $template['documentation_status'] = self::DOCUMENTATION_STATUS_USER_SUPPLIED;
                $template['documentation_notice'] = '';
                continue;
            }
            $turnkeyReady = in_array($code, $turnkeyReadyTemplates, true);
            $template['turnkey_ready'] = $turnkeyReady;
            $template['turnkey_status'] = $turnkeyReady
                ? self::TURNKEY_STATUS_READY
                : self::TURNKEY_STATUS_BLOCKED;
            $template['documentation_status'] = $turnkeyReady
                ? self::DOCUMENTATION_STATUS_VERIFIED
                : self::DOCUMENTATION_STATUS_PENDING;
            $template['documentation_notice'] = $turnkeyReady ? '' : self::DOCUMENTATION_PENDING_NOTICE;
        }
        unset($template);
        return $templates;
    }

    private static function tpl(string $code, string $name, string $region, string $provider, string $protocol, string $mode, string $api, string $edit, string $query, array $models, array $caps, int $timeout): array
    {
        return [
            'code' => $code, 'name' => $name, 'operation_region' => $region,
            'operation_regions' => [$region], 'provider_type' => $provider, 'protocol' => $protocol,
            'submit_mode' => $mode, 'api_url' => $api, 'edit_api_url' => $edit, 'query_api_url' => $query,
            'cancel_api_url' => '',
            'model_options' => array_map(fn($model) => ['label' => $model, 'value' => $model], $models),
            'capabilities' => $caps, 'task_timeout' => $timeout, 'custom' => 0,
        ];
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function findBinary(string $envName, string $name, array $preferredDirs = []): string
    {
        $candidates = [];
        foreach ([
            getenv($envName),
            $_ENV[$envName] ?? '',
            $_SERVER[$envName] ?? '',
        ] as $configured) {
            $configured = trim((string)$configured);
            if ($configured !== '') $candidates[] = $configured;
        }
        foreach ($preferredDirs as $dir) {
            $dir = trim((string)$dir);
            if ($dir !== '') $candidates[] = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
        }

        // PHP-FPM 常关闭 shell_exec，且它继承的 PATH 往往和 SSH/CLI 不同。
        // 直接扫描 FPM 实际 PATH 可以在不启动 shell 的情况下识别已安装二进制。
        $paths = [];
        foreach ([getenv('PATH'), $_ENV['PATH'] ?? '', $_SERVER['PATH'] ?? ''] as $pathValue) {
            foreach (explode(PATH_SEPARATOR, (string)$pathValue) as $dir) {
                $dir = trim($dir, " \t\n\r\0\x0B\"'");
                if ($dir !== '') $paths[$dir] = true;
            }
        }
        foreach (array_keys($paths) as $dir) {
            $candidates[] = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
        }
        if (function_exists('shell_exec')) {
            $command = PHP_OS_FAMILY === 'Windows' ? 'where ' . $name . ' 2>NUL' : 'command -v ' . $name . ' 2>/dev/null';
            $found = preg_split('/\r?\n/', trim((string)@shell_exec($command)));
            $candidates = array_merge($candidates, $found ?: []);
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            foreach ([
                '/usr/bin', '/usr/local/bin', '/usr/local/sbin', '/bin', '/snap/bin',
                '/opt/ffmpeg', '/opt/ffmpeg/bin', '/www/server/ffmpeg', '/www/server/ffmpeg/bin',
                '/www/server/panel/pyenv/bin', '/usr/local/ffmpeg/bin',
            ] as $dir) {
                $candidates[] = $dir . '/' . $name;
            }
        } else {
            $candidates = array_merge($candidates, array_map(
                static fn(string $candidate): string => preg_match('/\.exe$/i', $candidate) ? $candidate : $candidate . '.exe',
                $candidates
            ));
        }
        foreach (array_values(array_unique(array_filter(array_map('strval', $candidates)))) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '' || str_contains($candidate, "\0") || !is_file($candidate)) continue;
            $real = realpath($candidate);
            if ($real !== false && (PHP_OS_FAMILY === 'Windows' || is_executable($real))) {
                return $real;
            }
        }
        return '';
    }

    private static function processRunnerReady(): bool
    {
        return function_exists('proc_open') && function_exists('proc_get_status') && function_exists('proc_close');
    }
}
