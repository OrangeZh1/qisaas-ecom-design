<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\cache\TenantAdminAuthCache;
use app\common\model\OperationLog;
use app\ecom_design\model\EdAiInterface;
use app\ecom_design\service\AiInterfaceResourceService;
use app\ecom_design\service\BackgroundRemovalService;
use app\ecom_design\service\FashionToolService;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use think\helper\Str;

class AiInterfaceLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdAiInterface::class;
    protected static $optionFields = 'id,tenant_id,code,name,template_code,operation_region,provider,capabilities,status';
    protected static $fields = [
        'code' => '',
        'name' => '',
        'template_code' => '',
        'operation_region' => '',
        'provider' => 'openai_compatible',
        'base_url' => '',
        'api_key' => '',
        'secret_key' => '',
        'capabilities' => '[]',
        'extra_config' => '{}',
        'timeout' => 60,
        'max_retries' => 1,
        'is_default' => 0,
        'remark' => '',
        'sort' => 0,
        'status' => 1,
    ];

    public static function add(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $tenantId): bool {
                return Db::transaction(function () use ($params, $tenantId): bool {
                    // 抠图模板只允许一个固定编码。管理员显式重新连接时，应恢复已删除的
                    // 租户墓碑，而不是将其当成新增编码冲突。其他软删除编码仍继续占用唯一索引。
                    $current = self::deletedKoukoutuInterfaceForReconnect($params, $tenantId, true);
                    if ($current) {
                        $params['id'] = intval($current['id']);
                        $params['code'] = AiInterfaceResourceService::KOUKOUTU_INTERFACE_CODE;
                    } else {
                        // 使用原始查询读取同租户全部编码（包括软删除行）；唯一索引也覆盖软删除行。
                        $params['code'] = AiInterfaceResourceService::allocateInterfaceCode(
                            $params,
                            Db::name('ed_ai_interface')->where('tenant_id', $tenantId)->column('code')
                        );
                    }
                    $normalized = AiInterfaceResourceService::normalizeForSave($params, $tenantId, $current);
                    $credentials = $current
                        ? AiInterfaceResourceService::credentialFieldsForSave($params, $current, $normalized, $tenantId)
                        : AiInterfaceResourceService::credentialFieldsForSave($params, [], $normalized, $tenantId);
                    $params = array_merge($params, $normalized, $credentials);
                    if (!empty($params['is_default'])) {
                        static::clearDefault();
                    }
                    if ($current) {
                        $saved = self::restoreDeletedInterface($params, $tenantId);
                    } else {
                        $saved = parent::add($params);
                    }
                    if (!$saved) {
                        throw new RuntimeException(self::getError() ?: 'AI 接口保存失败，本次操作已回滚');
                    }
                    $interface = EdAiInterface::where('tenant_id', $tenantId)->where('code', (string)($params['code'] ?? ''))->findOrEmpty()->toArray();
                    if ($interface) {
                        AiInterfaceResourceService::syncSharedCredentialDependents($interface, $tenantId);
                        AiInterfaceResourceService::syncDefaultModels($interface, $tenantId);
                    }
                    return true;
                });
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 简易连接向导：同一服务商账号只填写一次密钥，事务内为所选能力模板
     * 创建执行连接，其余模板自动引用第一条直接凭据连接。
     */
    public static function addConnection(array $params): bool
    {
        try {
            $templateCodes = $params['template_codes'] ?? [];
            if (is_string($templateCodes)) {
                $decoded = json_decode($templateCodes, true);
                $templateCodes = is_array($decoded) ? $decoded : explode(',', $templateCodes);
            }
            $templateCodes = array_values(array_unique(array_filter(array_map(
                static fn($code): string => trim((string)$code),
                (array)$templateCodes
            ))));
            if (!$templateCodes) {
                throw new RuntimeException('请至少选择一项需要开通的 AI 能力');
            }
            if (count($templateCodes) > 8) {
                throw new RuntimeException('单次最多开通 8 项 AI 能力');
            }

            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $templateCodes, $tenantId): bool {
                return Db::transaction(function () use ($params, $templateCodes, $tenantId): bool {
                    $currentRegion = AiInterfaceResourceService::currentRegion($tenantId);
                    $templates = [];
                    $credentialGroup = '';
                    foreach ($templateCodes as $templateCode) {
                        $template = AiInterfaceResourceService::template($templateCode);
                        if (!$template || !empty($template['custom'])) {
                            throw new RuntimeException('连接向导只支持系统内置服务商能力');
                        }
                        if (empty($template['turnkey_ready'])
                            || (string)($template['turnkey_status'] ?? '') !== AiInterfaceResourceService::TURNKEY_STATUS_READY
                            || (string)($template['documentation_status'] ?? '') !== AiInterfaceResourceService::DOCUMENTATION_STATUS_VERIFIED
                        ) {
                            $templateName = trim((string)($template['name'] ?? $templateCode));
                            throw new RuntimeException($templateName . '：' . AiInterfaceResourceService::DOCUMENTATION_PENDING_NOTICE . '，暂不能一键开通');
                        }
                        if (!AiInterfaceResourceService::regionAvailable((string)($template['operation_region'] ?? ''), $currentRegion)) {
                            throw new RuntimeException('所选能力不属于当前运营区域');
                        }
                        $group = trim((string)($template['credential_group'] ?? ''));
                        if ($group === '') {
                            throw new RuntimeException('所选内置能力缺少服务商账号分组');
                        }
                        if ($credentialGroup !== '' && $credentialGroup !== $group) {
                            throw new RuntimeException('一次只能配置同一个服务商账号下的能力');
                        }
                        $credentialGroup = $group;
                        $templates[] = $template;
                    }

                    $existingTemplateRows = Db::name('ed_ai_interface')
                        ->where('tenant_id', $tenantId)
                        ->whereIn('template_code', $templateCodes)
                        ->where('delete_time', 0)
                        ->lock(true)
                        ->select()
                        ->toArray();
                    $existingByTemplate = AiInterfaceResourceService::connectionRowsByTemplate($existingTemplateRows);
                    $deletedByTemplate = [];
                    if (in_array(AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE, $templateCodes, true)
                        && !isset($existingByTemplate[AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE])
                    ) {
                        $deletedKoukoutu = self::deletedKoukoutuInterfaceForReconnect(
                            ['template_code' => AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE],
                            $tenantId,
                            true
                        );
                        if ($deletedKoukoutu) {
                            $deletedByTemplate[AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE] = $deletedKoukoutu;
                        }
                    }

                    $sourceCode = trim((string)($params['auth_source_code'] ?? ''));
                    $apiKey = trim((string)($params['api_key'] ?? ''));
                    if ($sourceCode !== '' && $apiKey !== '') {
                        throw new RuntimeException('已有账号连接会自动复用，请勿重复提交 API Key');
                    }
                    if ($sourceCode === '' && $apiKey === '') {
                        throw new RuntimeException('请填写服务商 API Key');
                    }
                    $credentialSource = [];
                    if ($sourceCode !== '') {
                        $credentialSource = AiInterfaceResourceService::assertReusableCredentialSourceForGroup(
                            $tenantId,
                            $sourceCode,
                            $credentialGroup
                        );
                    }
                    $existingCodes = Db::name('ed_ai_interface')
                        ->where('tenant_id', $tenantId)
                        ->column('code');
                    $primaryCode = $sourceCode;

                    foreach ($templates as $index => $template) {
                        $templateCode = (string)$template['code'];
                        $restoringDeleted = !isset($existingByTemplate[$templateCode])
                            && isset($deletedByTemplate[$templateCode]);
                        $current = $existingByTemplate[$templateCode]
                            ?? $deletedByTemplate[$templateCode]
                            ?? [];
                        $preferredCode = $templateCode === AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE
                            ? AiInterfaceResourceService::KOUKOUTU_INTERFACE_CODE
                            : '';
                        $record = [
                            'code' => $preferredCode,
                            'name' => (string)$template['name'],
                            'template_code' => $templateCode,
                            'operation_region' => (string)$template['operation_region'],
                            'provider' => (string)$template['provider_type'],
                            'base_url' => (string)$template['api_url'],
                            'api_key' => $index === 0 && $sourceCode === '' ? $apiKey : '',
                            'secret_key' => '',
                            'capabilities' => json_encode((array)$template['capabilities'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            'extra_config' => '{}',
                            'timeout' => max(1, intval($template['task_timeout'] ?? 60)),
                            'max_retries' => 1,
                            'is_default' => intval($current['is_default'] ?? 0),
                            'remark' => trim((string)($current['remark'] ?? '')) ?: '由服务商连接向导自动配置',
                            'sort' => max(0, 100 - $index),
                            'status' => 1,
                            'auth_source_code' => $index === 0 ? $sourceCode : $primaryCode,
                        ];
                        if ($current) {
                            $record['id'] = intval($current['id']);
                            $record['code'] = (string)$current['code'];
                        } else {
                            $record['code'] = AiInterfaceResourceService::allocateInterfaceCode($record, $existingCodes);
                        }
                        $normalized = AiInterfaceResourceService::normalizeForSave($record, $tenantId, $current);
                        $credentials = AiInterfaceResourceService::credentialFieldsForSave($record, $current, $normalized, $tenantId);
                        $record = array_merge($record, $normalized, $credentials);
                        $saved = $restoringDeleted
                            ? self::restoreDeletedInterface($record, $tenantId)
                            : ($current ? parent::edit($record) : parent::add($record));
                        if (!$saved) {
                            throw new RuntimeException(self::getError() ?: '服务商能力连接创建失败，本次操作已回滚');
                        }
                        if (!$current) {
                            $existingCodes[] = (string)$record['code'];
                        }
                        if ($primaryCode === '') {
                            $primaryCode = (string)$record['code'];
                        }
                        $interfaceQuery = EdAiInterface::withoutGlobalScope(['tenantId'])
                            ->where('tenant_id', $tenantId);
                        if (!empty($record['id'])) {
                            $interfaceQuery->where('id', intval($record['id']));
                        } else {
                            $interfaceQuery->where('code', (string)$record['code']);
                        }
                        $interface = $interfaceQuery->findOrEmpty()->toArray();
                        if (!$interface) {
                            throw new RuntimeException('服务商能力连接保存后读取失败，本次操作已回滚');
                        }
                        AiInterfaceResourceService::syncSharedCredentialDependents($interface, $tenantId);
                        AiInterfaceResourceService::syncDefaultModels($interface, $tenantId, true);
                    }
                    if ($credentialSource) {
                        AiInterfaceResourceService::syncImage25Models($credentialSource, $tenantId);
                    }
                    return true;
                });
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function edit(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $tenantId): bool {
                return Db::transaction(function () use ($params, $tenantId): bool {
                    $current = EdAiInterface::where('tenant_id', $tenantId)
                        ->where('id', intval($params['id'] ?? 0))
                        ->where('delete_time', 0)
                        ->lock(true)
                        ->findOrEmpty()
                        ->toArray();
                    if (!$current) {
                        self::setError('要编辑的接口不存在');
                        return false;
                    }
                    if (static::hasActiveAttempts([(string)($current['code'] ?? '')])) {
                        self::setError('接口仍被进行中的任务使用，请等待任务结束后再修改执行配置');
                        return false;
                    }
                    $params['code'] = AiInterfaceResourceService::resolveInterfaceCodeForEdit(
                        $params,
                        $current,
                        Db::name('ed_ai_interface')
                            ->where('tenant_id', $tenantId)
                            ->where('id', '<>', intval($current['id']))
                            ->column('code')
                    );
                    $normalized = AiInterfaceResourceService::normalizeForSave($params, $tenantId, $current);
                    $credentials = AiInterfaceResourceService::credentialFieldsForSave($params, $current, $normalized, $tenantId);
                    $params = array_merge($params, $normalized, $credentials);
                    if (!empty($params['is_default'])) {
                        static::clearDefault(intval($params['id']));
                    }
                    $saved = parent::edit($params);
                    if (!$saved) {
                        throw new RuntimeException(self::getError() ?: 'AI 接口编辑失败，本次操作已回滚');
                    }
                    $interface = EdAiInterface::where('tenant_id', $tenantId)->where('id', intval($params['id']))->findOrEmpty()->toArray();
                    if ($interface) {
                        AiInterfaceResourceService::syncSharedCredentialDependents(
                            $interface,
                            $tenantId,
                            (string)($current['code'] ?? '')
                        );
                        AiInterfaceResourceService::syncDefaultModels($interface, $tenantId);
                    }
                    return true;
                });
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * 仅轮换服务商账号源连接的 API Key，并把新密钥快照同步到该源连接下的全部能力。
     * 普通高级编辑继续走 edit()，避免最小轮换请求触发整条配置校验或覆盖其他字段。
     */
    public static function rotateCredential(array $params): bool
    {
        try {
            if (!is_string($params['api_key'] ?? null)) {
                throw new RuntimeException('服务商 API Key 格式无效');
            }
            $apiKey = trim($params['api_key']);
            if ($apiKey === '' || AiInterfaceResourceService::isMaskedValue($apiKey)) {
                throw new RuntimeException('请填写新的服务商 API Key');
            }

            $tenantId = static::currentTenantId();
            if ($tenantId <= 0) {
                throw new RuntimeException('当前租户身份无效');
            }
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $apiKey, $tenantId): bool {
                return Db::transaction(function () use ($params, $apiKey, $tenantId): bool {
                    $source = Db::name('ed_ai_interface')
                        ->where('tenant_id', $tenantId)
                        ->where('id', intval($params['id'] ?? 0))
                        ->where('delete_time', 0)
                        ->lock(true)
                        ->find();
                    if (!is_array($source)) {
                        throw new RuntimeException('要更新的服务商账号连接不存在');
                    }
                    if (static::hasActiveAttempts([(string)($source['code'] ?? '')])) {
                        throw new RuntimeException('接口仍被进行中的任务使用，请等待任务结束后再更换 API Key');
                    }

                    $template = AiInterfaceResourceService::template((string)($source['template_code'] ?? ''));
                    $credentialGroup = trim((string)($template['credential_group'] ?? ''));
                    AiInterfaceResourceService::assertReusableCredentialSourceForGroup(
                        $tenantId,
                        (string)($source['code'] ?? ''),
                        $credentialGroup
                    );

                    Db::name('ed_ai_interface')
                        ->where('tenant_id', $tenantId)
                        ->where('id', intval($source['id']))
                        ->where('delete_time', 0)
                        ->update([
                            'api_key' => $apiKey,
                            'update_time' => time(),
                        ]);
                    $source['api_key'] = $apiKey;
                    $source['update_time'] = time();
                    AiInterfaceResourceService::syncSharedCredentialDependents($source, $tenantId);
                    AiInterfaceResourceService::syncDefaultModels($source, $tenantId);
                    return true;
                });
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function config(): array
    {
        $tenantId = static::currentTenantId();
        $region = AiInterfaceResourceService::currentRegion($tenantId);
        $backgroundInterface = EdAiInterface::withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('code', AiInterfaceResourceService::KOUKOUTU_INTERFACE_CODE)
            ->where('delete_time', 0)
            ->order('id', 'desc')
            ->findOrEmpty()
            ->toArray();
        return [
            'operation_region' => $region,
            'operation_regions' => AiInterfaceResourceService::regionOptions(),
            'templates' => AiInterfaceResourceService::templatesForConfig($region),
            'credential_sources' => AiInterfaceResourceService::reusableCredentialSources($tenantId),
            'configured_template_codes' => array_values(array_unique(array_filter(array_map(
                'strval',
                EdAiInterface::withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->where('delete_time', 0)
                    ->where('api_key', '<>', '')
                    ->column('template_code')
            )))),
            // 只返回列表同级的脱敏字段，供“配置抠图 API”快捷入口判断新增/编辑。
            'background_removal_interface' => $backgroundInterface
                ? AiInterfaceResourceService::enrich($backgroundInterface, $tenantId)
                : null,
            'fashion_suite' => FashionToolService::readiness($tenantId),
        ];
    }

    public static function detail(array $params): array
    {
        $row = parent::detail($params);
        return $row ? AiInterfaceResourceService::enrich($row, static::currentTenantId()) : [];
    }

    /** Explicit, permission-gated single-record credential reveal. */
    public static function viewCredential(array $params): array
    {
        $tenantId = static::currentTenantId();
        $id = intval($params['id'] ?? 0);
        if ($tenantId <= 0 || $id <= 0) {
            throw new RuntimeException('AI 接口不存在');
        }
        $admin = static::assertCanViewSecret();
        static::assertSecretRevealRateLimit($tenantId, intval($admin['admin_id'] ?? 0));
        $row = EdAiInterface::withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->where('delete_time', 0)
            ->findOrEmpty()
            ->toArray();
        if (!$row) {
            throw new RuntimeException('AI 接口不存在或不属于当前租户');
        }

        if (BackgroundRemovalService::isServerOnlyCredentialInterface($row)) {
            throw new RuntimeException('抠抠图凭据仅保存在服务端，不能读取；如需更换请直接输入新密钥保存');
        }

        static::auditSecretReveal($tenantId, $id, $admin);
        $extra = (string)($row['extra_config'] ?? '{}');
        $presence = AiInterfaceResourceService::maskCredentialsForResponse($row);
        return [
            'id' => $id,
            'base_url' => (string)($row['base_url'] ?? ''),
            'api_key' => (string)($row['api_key'] ?? ''),
            'secret_key' => (string)($row['secret_key'] ?? ''),
            'extra_config' => $extra !== '' ? $extra : '{}',
            'has_api_key' => trim((string)($row['api_key'] ?? '')) !== '' ? 1 : 0,
            'has_secret_key' => trim((string)($row['secret_key'] ?? '')) !== '' ? 1 : 0,
            'has_url_secret' => intval($presence['has_url_secret'] ?? 0),
        ];
    }

    public static function saveOperationRegion(array $params): bool
    {
        try {
            if (!AiInterfaceResourceService::saveRegion(static::currentTenantId(), (string)($params['operation_region'] ?? ''))) {
                self::setError('请选择运营模式');
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function options(array $params = []): array
    {
        $tenantId = static::currentTenantId();
        $result = [];
        foreach (parent::options($params) as $row) {
            $full = EdAiInterface::withoutGlobalScope(['tenantId'])
                ->where('tenant_id', $tenantId)
                ->where('code', $row['code'])
                ->where('delete_time', 0)
                ->order('id', 'desc')
                ->findOrEmpty()
                ->toArray();
            if (!$full || !AiInterfaceResourceService::isConfigured($full, $tenantId)) {
                continue;
            }
            $enriched = AiInterfaceResourceService::enrich($full, $tenantId);
            $result[] = array_intersect_key($enriched, array_flip([
                'id', 'tenant_id', 'code', 'name', 'template_code', 'template_name',
                'operation_region', 'operation_region_label', 'operation_region_confirmed',
                'operation_region_available', 'provider', 'capabilities', 'status',
                'configured', 'configuration_message', 'model_capabilities',
                'extra_config', 'credential_group', 'auth_source_code', 'auth_source_name',
            ]));
        }
        return $result;
    }

    public static function delete(array $params): bool
    {
        try {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array)($params['id'] ?? [])))));
            if (!$ids) {
                throw new \RuntimeException('请选择要删除的接口');
            }
            $tenantId = static::currentTenantId();
            AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($ids, $tenantId): void {
                Db::transaction(function () use ($ids, $tenantId): void {
                    $interfaces = EdAiInterface::withoutGlobalScope(['tenantId'])
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $ids)
                        ->where('delete_time', 0)
                        ->lock(true)
                        ->select()
                        ->toArray();
                    if (count($interfaces) !== count($ids)) {
                        throw new \RuntimeException('接口不存在或不属于当前租户');
                    }
                    $codes = array_values(array_unique(array_filter(array_map(
                        static fn(array $row): string => trim((string)($row['code'] ?? '')),
                        $interfaces
                    ))));
                    $active = $codes ? Db::name('ed_ai_execution_attempt')
                        ->where('tenant_id', $tenantId)
                        ->whereIn('interface_code', $codes)
                        ->whereIn('status', ['queued', 'submitting', 'processing', 'persisting'])
                        ->lock(true)
                        ->count() : 0;
                    if (intval($active) > 0) {
                        throw new \RuntimeException('接口仍被进行中的任务使用，请先停用并等待任务结束');
                    }

                    // 接口只代表服务商账号连接和凭据。删除连接不能级联删除模型能力、
                    // Skill 或场景；这些业务蓝图继续保留为“待连接”，重新配置同一
                    // 服务商后会自动绑定回来。真正执行时仍会严格拒绝已删除的接口。
                    AiInterfaceResourceService::detachSharedCredentialSources($tenantId, $codes);
                    $now = time();
                    // 保留软删除墓碑，使租户默认数据补齐能够识别管理员的明确删除，
                    // 不会在下一次列表请求时把内置接口蓝图自动复活。
                    $deletedInterfaces = Db::name('ed_ai_interface')
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $ids)
                        ->where('delete_time', 0)
                        ->update([
                            'status' => 0,
                            'delete_time' => $now,
                            'update_time' => $now,
                        ]);
                    if (intval($deletedInterfaces) !== count($ids)) {
                        throw new \RuntimeException('接口删除不完整，本次操作已回滚');
                    }
                });
            });
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function status(array $params): bool
    {
        try {
            $tenantId = static::currentTenantId();
            return AiInterfaceResourceService::withConfigurationLock($tenantId, function () use ($params, $tenantId): bool {
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($params['id'] ?? [])))));
                $codes = $ids ? EdAiInterface::withoutGlobalScope(['tenantId'])
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $ids)
                    ->where('delete_time', 0)
                    ->column('code') : [];
                if (static::hasActiveAttempts($codes)) {
                    self::setError('接口仍被进行中的任务使用，请先取消任务再停用');
                    return false;
                }
                return parent::status($params);
            });
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function hasActiveAttempts(array $codes): bool
    {
        $codes = array_values(array_unique(array_filter(array_map('strval', $codes))));
        if (!$codes) return false;
        return Db::name('ed_ai_execution_attempt')
            ->where('tenant_id', static::currentTenantId())
            ->whereIn('interface_code', $codes)
            ->whereIn('status', ['queued', 'submitting', 'processing', 'persisting'])
            ->count() > 0;
    }

    /**
     * 只有抠图内置模板的固定编码可在显式重连时命中软删除墓碑。
     */
    private static function deletedKoukoutuInterfaceForReconnect(array $params, int $tenantId, bool $lock = false): array
    {
        if ($tenantId <= 0
            || strtolower(trim((string)($params['template_code'] ?? ''))) !== AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE
        ) {
            return [];
        }
        $query = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('code', AiInterfaceResourceService::KOUKOUTU_INTERFACE_CODE)
            ->where('template_code', AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE)
            ->where('delete_time', '>', 0);
        if ($lock) {
            $query->lock(true);
        }
        $row = $query->find();
        return is_array($row) ? $row : [];
    }

    /**
     * 恢复时复用原主键与创建时间，其余配置按本次显式重连请求覆盖。
     */
    private static function restoreDeletedInterface(array $params, int $tenantId): bool
    {
        $id = intval($params['id'] ?? 0);
        if ($tenantId <= 0 || $id <= 0) {
            self::setError('要恢复的 AI 接口无效');
            return false;
        }
        $data = static::pickData($params);
        if (array_key_exists('status', static::$fields) && !static::canWriteStatus()) {
            $data['status'] = 0;
        }
        $data['delete_time'] = 0;
        $data['update_time'] = time();
        $updated = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('id', $id)
            ->where('code', AiInterfaceResourceService::KOUKOUTU_INTERFACE_CODE)
            ->where('template_code', AiInterfaceResourceService::KOUKOUTU_TEMPLATE_CODE)
            ->where('delete_time', '>', 0)
            ->update($data);
        if (intval($updated) !== 1) {
            self::setError('已删除的抠图接口恢复失败');
            return false;
        }
        return true;
    }

    private static function assertCanViewSecret(): array
    {
        $admin = (array)(request()->adminInfo ?? []);
        if (intval($admin['root'] ?? 0) === 1) {
            return $admin;
        }
        $adminId = intval($admin['admin_id'] ?? 0);
        if ($adminId <= 0) {
            throw new RuntimeException('权限不足，无法查看接口凭据');
        }
        $required = [
            strtolower(Str::camel('app.ecom_design.ai_interface/view_credential')),
            // 兼容已显式授予旧权限但尚未执行菜单迁移的租户。
            strtolower(Str::camel('app.ecom_design.ai_interface/view_secret')),
        ];
        $uris = (new TenantAdminAuthCache($adminId))->getAdminUri() ?? [];
        foreach ((array)$uris as $uri) {
            if (in_array(strtolower(Str::camel((string)$uri)), $required, true)) {
                return $admin;
            }
        }
        throw new RuntimeException('权限不足，无法查看接口凭据');
    }

    private static function assertSecretRevealRateLimit(int $tenantId, int $adminId): void
    {
        if ($tenantId <= 0 || $adminId <= 0) {
            throw new RuntimeException('凭据查看身份无效');
        }
        $lockName = 'ed_ai_secret_' . substr(hash('sha256', (string)$tenantId), 0, 48);
        $rows = Db::query('SELECT GET_LOCK(?, 2) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('凭据查看请求过于频繁，请稍后再试');
        }
        try {
            $window = intdiv(time(), 60);
            $ipHash = substr(hash('sha256', (string)request()->ip()), 0, 24);
            $limits = [
                ['key' => "ed_ai_secret:admin:{$tenantId}:{$adminId}:{$window}", 'limit' => 10],
                ['key' => "ed_ai_secret:ip:{$tenantId}:{$ipHash}:{$window}", 'limit' => 20],
                ['key' => "ed_ai_secret:tenant:{$tenantId}:{$window}", 'limit' => 100],
            ];
            foreach ($limits as $item) {
                if (intval(Cache::get($item['key'], 0)) >= intval($item['limit'])) {
                    throw new RuntimeException('凭据查看请求过于频繁，请稍后再试');
                }
            }
            foreach ($limits as $item) {
                Cache::set($item['key'], intval(Cache::get($item['key'], 0)) + 1, 120);
            }
        } finally {
            Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
        }
    }

    private static function auditSecretReveal(int $tenantId, int $interfaceId, array $admin): void
    {
        $request = request();
        $log = new OperationLog();
        $log->admin_id = intval($admin['admin_id'] ?? 0);
        $log->admin_name = mb_substr((string)($admin['name'] ?? ''), 0, 16);
        $log->account = mb_substr((string)($admin['account'] ?? ''), 0, 16);
        $log->action = 'AI接口凭据查看';
        $log->url = mb_substr((string)$request->url(true), 0, 600);
        $log->type = 'POST';
        $log->params = json_encode([
            'tenant_id' => $tenantId,
            'interface_id' => $interfaceId,
            'event' => 'credential_reveal',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $log->ip = (string)$request->ip();
        $log->result = json_encode(['success' => true, 'secret_logged' => false]);
        if (!$log->save()) {
            throw new RuntimeException('安全审计日志写入失败，已拒绝查看凭据');
        }
    }

    protected static function clearDefault(int $exceptId = 0): void
    {
        $query = EdAiInterface::where('tenant_id', static::currentTenantId())
            ->where('is_default', 1);
        if ($exceptId > 0) {
            $query->where('id', '<>', $exceptId);
        }
        $query->update(['is_default' => 0]);
    }
}
