<?php
namespace app\ecom_design\service;

use app\ecom_design\model\EdAiInterface;
use app\ecom_design\model\EdAiModel;
use app\ecom_design\model\EdAiSceneAssignment;
use app\ecom_design\model\EdDetailSegment;
use app\ecom_design\model\EdIndustry;
use app\ecom_design\model\EdLanguage;
use app\ecom_design\model\EdMaterialType;
use app\ecom_design\model\EdPackage;
use app\ecom_design\model\EdPcCategory;
use app\ecom_design\model\EdPlatform;
use app\ecom_design\model\EdScoreDimension;
use app\ecom_design\model\EdScoreRule;
use app\ecom_design\model\EdSellingPoint;
use app\ecom_design\model\EdShowcaseCase;
use app\ecom_design\model\EdSkill;
use app\ecom_design\model\EdSkillType;
use app\ecom_design\model\EdSpec;
use app\ecom_design\model\EdVideoStyle;
use RuntimeException;
use think\facade\Db;

/**
 * Idempotently completes every system-default row for an installed tenant.
 *
 * A tenant row with the same business key always wins, including a soft-deleted
 * row. This lets operators customize, disable or delete a default without a
 * later request silently replacing their decision.
 */
class TenantDefaultDataService
{
    /** @var array<int, bool> */
    private static array $completed = [];

    /** @var array<int, array{0: class-string, 1: array<int, string>}> */
    private const SEEDS = [
        [EdPlatform::class, ['code']],
        [EdIndustry::class, ['code']],
        [EdPcCategory::class, ['code']],
        [EdLanguage::class, ['code']],
        [EdSkillType::class, ['code']],
        [EdSkill::class, ['code']],
        [EdScoreRule::class, ['code']],
        [EdScoreDimension::class, ['rule_code', 'code']],
        [EdMaterialType::class, ['code']],
        [EdSpec::class, ['code']],
        [EdDetailSegment::class, ['code']],
        [EdSellingPoint::class, ['code']],
        [EdVideoStyle::class, ['code']],
        [EdAiInterface::class, ['code']],
        [EdAiModel::class, ['code']],
        [EdAiSceneAssignment::class, ['code']],
        [EdPackage::class, ['code']],
        [EdShowcaseCase::class, ['code']],
    ];

    public static function ensure(int $tenantId): void
    {
        if ($tenantId <= 0 || isset(self::$completed[$tenantId])) {
            return;
        }

        $tenantExists = Db::name('tenant')
            ->where('id', $tenantId)
            ->whereNull('delete_time')
            ->count();
        if (intval($tenantExists) !== 1) {
            throw new RuntimeException('租户不存在或已删除，不能初始化默认数据');
        }

        $lockName = 'ed_defaults_' . substr(hash('sha256', (string)$tenantId), 0, 48);
        $rows = Db::query('SELECT GET_LOCK(?, 5) AS `acquired`', [$lockName]);
        if (intval($rows[0]['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('租户默认数据正在初始化，请稍后重试');
        }

        try {
            Db::transaction(function () use ($tenantId): void {
                foreach (self::SEEDS as [$model, $keyFields]) {
                    self::seedModel($model, $keyFields, $tenantId);
                }
                self::repairVerifiedAiModelCapabilities($tenantId);
                self::repairCrossMediaSceneWhitelists($tenantId);
                AiInterfaceResourceService::repairLegacyImage2SceneRoutes($tenantId);
                self::activateUnassignedDefaultScenes($tenantId);
            });
            self::$completed[$tenantId] = true;
        } finally {
            try {
                Db::query('SELECT RELEASE_LOCK(?) AS `released`', [$lockName]);
            } catch (\Throwable) {
                // MySQL releases named locks when the connection closes.
            }
        }
    }

    /** @param class-string $model @param array<int, string> $keyFields */
    private static function seedModel(string $model, array $keyFields, int $tenantId): void
    {
        $systemRows = (new $model())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', 0)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        if (!$systemRows) {
            return;
        }

        // Deliberately include soft-deleted rows: the unique key still owns the
        // business code and an operator deletion must not be resurrected.
        $tenantRows = (new $model())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->select()
            ->toArray();
        $existing = [];
        foreach ($tenantRows as $row) {
            $existing[self::businessKey($row, $keyFields)] = true;
        }

        $now = time();
        foreach ($systemRows as $row) {
            $key = self::businessKey($row, $keyFields);
            if ($key === '' || isset($existing[$key])) {
                continue;
            }
            unset($row['id']);
            $row = self::prepareRow($model, $row, $tenantId);
            $row['tenant_id'] = $tenantId;
            $row['create_time'] = $now;
            $row['update_time'] = $now;
            $model::create($row);
            $existing[$key] = true;
        }
    }

    /** @param array<int, string> $keyFields */
    private static function businessKey(array $row, array $keyFields): string
    {
        $values = [];
        foreach ($keyFields as $field) {
            $value = trim((string)($row[$field] ?? ''));
            if ($value === '') {
                return '';
            }
            $values[] = $value;
        }
        return implode("\x1f", $values);
    }

    private static function prepareRow(string $model, array $row, int $tenantId): array
    {
        if ($model === EdAiInterface::class) {
            return AiInterfaceResourceService::sanitizeTenantSeed($row);
        }
        if ($model === EdAiSceneAssignment::class) {
            $modelCode = trim((string)($row['model_code'] ?? ''));
            if ($modelCode === '') {
                $sceneType = strtolower(trim((string)($row['scene_type'] ?? '')));
                $modelCode = [
                    'image' => 'builtin_image',
                    'video' => 'builtin_video',
                    'analysis' => 'viral_glm46v',
                    'copywriting' => 'prompt_deepseek',
                    'text' => 'prompt_deepseek',
                ][$sceneType] ?? '';
            }
            if ($modelCode !== '' && !self::activeTenantModelExists($tenantId, $modelCode)) {
                $modelCode = '';
            }
            $fallbackCode = trim((string)($row['fallback_model_code'] ?? ''));
            if ($fallbackCode !== '' && !self::activeTenantModelExists($tenantId, $fallbackCode)) {
                $fallbackCode = '';
            }
            $row['model_code'] = $modelCode;
            $row['fallback_model_code'] = $fallbackCode;
            // Product contract: built-in scenes are displayed as enabled even
            // before credentials are configured. Execution still rejects an
            // unassigned route or an interface without a valid API Key.
            $row['status'] = 1;
        }
        return $row;
    }

    /**
     * v1.4.5：仅修复已发布的系统空能力指纹与 Image2 旧默认指纹。
     * 任何客户自定义过的模型 schema、停用行或软删除行都保持原样。
     */
    private static function repairVerifiedAiModelCapabilities(int $tenantId): void
    {
        $interfaces = (new EdAiInterface())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        $interfacesByCode = [];
        foreach ($interfaces as $interface) {
            $code = trim((string)($interface['code'] ?? ''));
            if ($code !== '') $interfacesByCode[$code] = $interface;
        }
        if (!$interfacesByCode) return;

        $models = (new EdAiModel())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        $legacyHashes = [
            // 空 param_schema（v1.4.4 系统种子）。
            '734b6e60400f36f3f7473a254137b2d5666f5f7566552a06f8ae14d80c181232' => true,
            // 旧版所有视频模型共用的通用 5/10/15 秒能力。
            '5cd9f6d1c7cee1ca81bc069c4bf74ec191e8d35094ed0ad9f83fd75bdcf661ea' => true,
        ];
        $now = time();
        foreach ($models as $model) {
            $interface = $interfacesByCode[trim((string)($model['interface_code'] ?? ''))] ?? [];
            if (!$interface) continue;
            $updates = [];
            $capabilities = AiModelCapabilityService::repairableLegacyImage2Capabilities(
                $model,
                $interface
            );
            if ($capabilities) {
                $updates['capabilities'] = json_encode(
                    $capabilities,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
            }
            $videoCapabilities = AiModelCapabilityService::repairableLegacyBuiltinVideoCapabilities(
                $model,
                $interface
            );
            if ($videoCapabilities) {
                $updates['capabilities'] = json_encode(
                    $videoCapabilities,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                );
            }
            $profile = AiModelCapabilityService::effectiveProfile($model, $interface);
            if (empty($profile['verified']) || empty($profile['output_verified'])) continue;

            $raw = (string)($model['default_params'] ?? '');
            $repair = isset($legacyHashes[hash('sha256', $raw)]);
            if (!$repair && (string)($model['code'] ?? '') === 'builtin_image') {
                $decoded = json_decode($raw, true);
                $schema = is_array($decoded['param_schema'] ?? null) ? $decoded['param_schema'] : [];
                $repair = empty($schema['provider_profile']['verified'])
                    && array_column((array)($schema['ratios'] ?? []), 'value') === ['1:1', '3:2', '2:3']
                    && array_column((array)($schema['sizes'] ?? []), 'value') === ['auto']
                    && array_column((array)($schema['qualities'] ?? []), 'value') === ['medium'];
            }
            if (!$repair && !$updates) continue;

            if ($repair) {
                $updates['default_params'] = AiModelCapabilityService::normalizeModelDefaultParams(
                    $model,
                    $interface
                );
            }
            $updates['update_time'] = $now;
            (new EdAiModel())->withoutGlobalScope(['tenantId'])
                ->where('id', intval($model['id'] ?? 0))
                ->where('tenant_id', $tenantId)
                ->where('delete_time', 0)
                ->update($updates);
        }
    }

    /**
     * Capabilities are repaired above, while customer scene JSON is normalized
     * here for MySQL 5.6 compatibility. Primary/fallback routes are left intact
     * and the runtime media-family guard prevents them from executing.
     */
    private static function repairCrossMediaSceneWhitelists(int $tenantId): void
    {
        $scenes = Db::name('ed_ai_scene_assignment')
            ->where('tenant_id', $tenantId)
            ->where('scene_type', 'image')
            ->where('status', 1)
            ->where('delete_time', 0)
            ->whereLike('extra_config', '%builtin_video%')
            ->select()
            ->toArray();
        $now = time();
        foreach ($scenes as $scene) {
            $raw = (string)($scene['extra_config'] ?? '');
            $cleaned = AiModelCapabilityService::removeModelFromSceneExtraConfig($raw, 'builtin_video');
            if ($cleaned === $raw) {
                continue;
            }
            Db::name('ed_ai_scene_assignment')
                ->where('tenant_id', $tenantId)
                ->where('id', intval($scene['id'] ?? 0))
                ->where('scene_type', 'image')
                ->where('status', 1)
                ->where('delete_time', 0)
                ->update(['extra_config' => $cleaned, 'update_time' => $now]);
        }
    }

    /**
     * Legacy tenants can already own the complete scene catalogue with an empty
     * route. Only an already-enabled, completely unassigned row may receive the
     * stable built-in route; disabled, customized and soft-deleted rows are an
     * administrator decision and must survive upgrades unchanged.
     */
    private static function activateUnassignedDefaultScenes(int $tenantId): void
    {
        $systemScenes = (new EdAiSceneAssignment())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', 0)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        $now = time();
        foreach ($systemScenes as $systemScene) {
            $sceneCode = trim((string)($systemScene['code'] ?? ''));
            if ($sceneCode === '') {
                continue;
            }
            $current = (new EdAiSceneAssignment())->withoutGlobalScope(['tenantId'])
                ->where('tenant_id', $tenantId)
                ->where('code', $sceneCode)
                ->where('status', 1)
                ->where('delete_time', 0)
                ->find();
            if (!$current) {
                continue;
            }
            $currentRow = $current->toArray();
            if (trim((string)($currentRow['model_code'] ?? '')) !== ''
                || trim((string)($currentRow['fallback_model_code'] ?? '')) !== '') {
                continue;
            }
            $modelCode = trim((string)($systemScene['model_code'] ?? ''));
            if ($modelCode === '') {
                $sceneType = strtolower(trim((string)($systemScene['scene_type'] ?? '')));
                $modelCode = [
                    'image' => 'builtin_image',
                    'video' => 'builtin_video',
                    'analysis' => 'viral_glm46v',
                    'copywriting' => 'prompt_deepseek',
                    'text' => 'prompt_deepseek',
                ][$sceneType] ?? '';
                if ($sceneCode === BackgroundRemovalService::SCENE_CODE) {
                    $modelCode = BackgroundRemovalService::MODEL_CODE;
                }
            }
            if ($modelCode === '' || !self::activeTenantModelExists($tenantId, $modelCode)) {
                continue;
            }
            (new EdAiSceneAssignment())->withoutGlobalScope(['tenantId'])
                ->where('id', intval($currentRow['id'] ?? 0))
                ->where('tenant_id', $tenantId)
                ->where('status', 1)
                ->where('delete_time', 0)
                ->update(['model_code' => $modelCode, 'update_time' => $now]);
        }
    }

    private static function activeTenantModelExists(int $tenantId, string $modelCode): bool
    {
        return (new EdAiModel())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('code', $modelCode)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->count() > 0;
    }
}
