<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdScoreDimension;
use app\ecom_design\model\EdScoreRule;
use app\ecom_design\model\EdAiModel;
use think\facade\Db;

class ScoreRuleLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdScoreRule::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'platform_code' => '',
        'industry_code' => '',
        'total_score' => 100,
        'url_policy' => '',
        'sort' => 0,
        'status' => 1,
    ];

    public static function add(array $params): bool
    {
        $dimensions = self::normalizeDimensions($params['dimensions'] ?? [], intval($params['total_score'] ?? 100));
        if ($dimensions === false) {
            return false;
        }

        $tenantId = static::currentTenantId();
        $code = trim((string)($params['code'] ?? ''));
        if (EdScoreRule::where('tenant_id', $tenantId)->where('code', $code)->count()) {
            self::setError('评分规则编码已存在');
            return false;
        }

        Db::startTrans();
        try {
            $data = static::pickData($params);
            $data['tenant_id'] = $tenantId;
            EdScoreRule::create($data);
            self::saveDimensions($tenantId, $code, $dimensions);
            self::syncAnalysisCapability($tenantId, $code, $params);
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function edit(array $params): bool
    {
        $dimensions = self::normalizeDimensions($params['dimensions'] ?? [], intval($params['total_score'] ?? 100));
        if ($dimensions === false) {
            return false;
        }

        $tenantId = static::currentTenantId();
        $id = intval($params['id'] ?? 0);
        $rule = EdScoreRule::where('tenant_id', $tenantId)->where('id', $id)->findOrEmpty()->toArray();
        if (empty($rule)) {
            self::setError('评分规则不存在');
            return false;
        }

        $code = trim((string)($params['code'] ?? ''));
        if ($code !== (string)$rule['code']) {
            self::setError('评分规则编码创建后不可修改，如需替换请新增规则并停用旧规则');
            return false;
        }
        $duplicate = EdScoreRule::where('tenant_id', $tenantId)
            ->where('code', $code)
            ->where('id', '<>', $id)
            ->count();
        if ($duplicate) {
            self::setError('评分规则编码已存在');
            return false;
        }

        Db::startTrans();
        try {
            EdScoreRule::update(static::pickData($params), ['id' => $id, 'tenant_id' => $tenantId]);
            EdScoreDimension::where('tenant_id', $tenantId)
                ->whereIn('rule_code', array_values(array_unique([(string)$rule['code'], $code])))
                ->delete();
            self::saveDimensions($tenantId, $code, $dimensions);
            self::syncAnalysisCapability($tenantId, $code, $params);
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function delete(array $params): bool
    {
        $ids = array_filter(array_map('intval', (array)($params['id'] ?? [])));
        if (empty($ids)) {
            self::setError('请选择要删除的评分规则');
            return false;
        }

        $tenantId = static::currentTenantId();
        $codes = EdScoreRule::where('tenant_id', $tenantId)->whereIn('id', $ids)->column('code');
        Db::startTrans();
        try {
            foreach ($codes as $code) {
                self::removeAnalysisCapability($tenantId, (string)$code);
            }
            EdScoreRule::where('tenant_id', $tenantId)->whereIn('id', $ids)->delete();
            if (!empty($codes)) {
                EdScoreDimension::where('tenant_id', $tenantId)->whereIn('rule_code', $codes)->delete();
            }
            Db::commit();
            return true;
        } catch (\Exception $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function status(array $params): bool
    {
        if (intval($params['status'] ?? 0) === 1) {
            $ids = array_values(array_filter(array_map('intval', (array)($params['id'] ?? []))));
            if (!$ids) {
                self::setError('请选择要启用的评分规则');
                return false;
            }
            $tenantId = static::currentTenantId();
            $rules = EdScoreRule::where('tenant_id', $tenantId)->whereIn('id', $ids)->select()->toArray();
            foreach ($rules as $rule) {
                $dimensions = EdScoreDimension::where('tenant_id', $tenantId)
                    ->where('rule_code', (string)$rule['code'])
                    ->where('status', 1)
                    ->select()
                    ->toArray();
                $weight = array_sum(array_map(static fn(array $row): int => intval($row['weight'] ?? 0), $dimensions));
                if (!$dimensions || $weight !== intval($rule['total_score'] ?? 0)) {
                    self::setError('规则“' . (string)$rule['name'] . '”的维度权重尚未校准，不能启用');
                    return false;
                }
                foreach ($dimensions as $dimension) {
                    if (trim((string)($dimension['criteria'] ?? '')) === '') {
                        self::setError('规则“' . (string)$rule['name'] . '”存在未填写判定标准的维度，不能启用');
                        return false;
                    }
                }
            }
        }
        Db::startTrans();
        try {
            $result = parent::status($params);
            if (!$result) {
                Db::rollback();
                return false;
            }
            $tenantId = static::currentTenantId();
            $ids = array_values(array_filter(array_map('intval', (array)($params['id'] ?? []))));
            $codes = EdScoreRule::where('tenant_id', $tenantId)->whereIn('id', $ids)->column('code');
            $status = intval($params['status'] ?? 0) === 1 ? 1 : 0;
            $now = time();
            foreach ($codes as $code) {
                $scene = self::findCapabilityScene($tenantId, (string)$code);
                if (!$scene) {
                    continue;
                }
                Db::name('ed_ai_scene_assignment')->where('tenant_id', $tenantId)->where('id', intval($scene['id']))
                    ->update(['status' => $status, 'update_time' => $now]);
                $skillCode = trim((string)($scene['skill_code'] ?? ''));
                if ($skillCode !== '') {
                    Db::name('ed_skill')->where('tenant_id', $tenantId)->where('code', $skillCode)->where('delete_time', 0)
                        ->update(['status' => $status, 'update_time' => $now]);
                }
            }
            Db::commit();
            return true;
        } catch (\Throwable $e) {
            Db::rollback();
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function detail(array $params): array
    {
        $rule = parent::detail($params);
        if (empty($rule)) {
            return [];
        }
        $rule['dimensions'] = EdScoreDimension::where('tenant_id', static::currentTenantId())
            ->where('rule_code', (string)$rule['code'])
            ->order(['sort' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $rule['analysis_capability'] = self::analysisCapability(static::currentTenantId(), (string)$rule['code']);
        return $rule;
    }

    /**
     * One-click analysis capability: a score rule is saved together with the
     * Skill and analysis scene that can actually execute it. The UI only asks
     * for business fields; internal routing identifiers are generated here.
     */
    private static function syncAnalysisCapability(int $tenantId, string $ruleCode, array $params): void
    {
        if (!array_key_exists('analysis_capability', $params)) {
            return;
        }
        $input = $params['analysis_capability'];
        if (is_string($input)) {
            $input = json_decode($input, true);
        }
        if (!is_array($input)) {
            throw new \RuntimeException('分析能力配置格式无效');
        }
        if (intval($input['enabled'] ?? 1) !== 1) {
            throw new \RuntimeException('分析规则必须同时创建 Skill 和分析场景');
        }

        $existing = self::findCapabilityScene($tenantId, $ruleCode);
        $existingExtra = self::decodeObject($existing['extra_config'] ?? []);
        $existingPresentation = self::decodeObject($existingExtra['analysis_presentation'] ?? []);
        $publicCode = trim((string)($input['code'] ?? $existingPresentation['code'] ?? ''));
        if (!preg_match('/^[a-z][a-z0-9_]{1,47}$/', $publicCode)) {
            throw new \RuntimeException('能力编码需以小写字母开头，仅使用小写字母、数字和下划线，长度不超过 48 位');
        }
        if ($existing && trim((string)($existingPresentation['code'] ?? '')) !== ''
            && $publicCode !== trim((string)$existingPresentation['code'])) {
            throw new \RuntimeException('能力编码创建后不可修改，以免历史报告失去对应场景');
        }

        $name = trim((string)($input['name'] ?? $params['name'] ?? ''));
        if ($name === '') {
            throw new \RuntimeException('分析能力名称不能为空');
        }
        $description = trim((string)($input['description'] ?? ''));
        if ($description === '') {
            $description = '依据“' . trim((string)($params['name'] ?? $name)) . '”检查素材并生成证据、评分与改进建议。';
        }
        $sourceMin = max(1, intval($input['source_count_min'] ?? 1));
        $sourceMax = max($sourceMin, min(10, intval($input['source_count_max'] ?? $sourceMin)));
        if ($sourceMin > 10) {
            throw new \RuntimeException('单次分析素材数量不能超过 10 个');
        }
        $allowPublicUrl = intval($input['allow_public_url'] ?? 0) === 1;
        $modelCode = trim((string)($input['model_code'] ?? $existing['model_code'] ?? ''));
        if ($modelCode === '') {
            $modelCode = self::defaultAnalysisModelCode($tenantId);
        }
        if ($modelCode !== '' && !self::activeModelExists($tenantId, $modelCode)) {
            throw new \RuntimeException('所选分析模型不存在、已停用或接口尚不可用');
        }
        $status = intval($params['status'] ?? 1) === 1 ? 1 : 0;
        $sort = intval($params['sort'] ?? 0);
        $now = time();
        $skillCode = trim((string)($existing['skill_code'] ?? ''));
        if ($skillCode === '') {
            $skillCode = str_ends_with($publicCode, '_analyze') ? $publicCode : $publicCode . '_analyze';
        }
        if (strlen($skillCode) > 64) {
            throw new \RuntimeException('能力编码过长，无法生成 Skill 路由');
        }
        $sceneCode = trim((string)($existing['code'] ?? $skillCode));

        self::ensureCustomAnalysisSkillType($tenantId, $now);
        $existingSkill = Db::name('ed_skill')->where('tenant_id', $tenantId)->where('code', $skillCode)->find() ?: [];
        $skillData = [
            'skill_type_code' => trim((string)($existingSkill['skill_type_code'] ?? '')) ?: 'custom_analysis',
            'code' => $skillCode,
            'name' => $name . ' Skill',
            'desc' => $description,
            'icon' => 'i-lucide-scan-search',
            'task_type' => $skillCode,
            'default_platform' => trim((string)($params['platform_code'] ?? '')),
            'default_language' => 'zh-CN',
            'context_menu' => '',
            'prompt_template' => trim((string)($existingSkill['prompt_template'] ?? '')) ?: '请依据评分规则逐项分析用户提交的素材，只引用画面中可观察的证据，并给出可执行的改进建议。',
            'negative_prompt' => trim((string)($existingSkill['negative_prompt'] ?? '')) ?: '不要虚构不可见信息，不要修改评分维度，不要自行声明未经证据支持的经营结果。',
            'default_ratio' => '',
            'default_size' => '',
            'generate_count' => 1,
            'sort' => $sort,
            'status' => $status,
            'update_time' => $now,
            'delete_time' => 0,
        ];
        self::upsertTenantRow('ed_skill', $tenantId, 'code', $skillCode, $skillData, $now);

        $sourceTypes = $allowPublicUrl ? ['image_upload', 'public_url'] : ['image_upload'];
        $sourcePolicy = [
            'types' => $sourceTypes,
            'min_count' => $sourceMin,
            'max_count' => $sourceMax,
            'type_limits' => $allowPublicUrl
                ? ['image_upload' => $sourceMax, 'public_url' => 1]
                : ['image_upload' => $sourceMax],
            'exclusive_types' => true,
        ];
        $extra = $existingExtra;
        $extra['phase'] = 'skill_resolved';
        $extra['score_rule_code'] = $ruleCode;
        $extra['source_policy'] = $sourcePolicy;
        $extra['analysis_presentation'] = [
            'code' => $publicCode,
            'name' => $name,
            'description' => $description,
            'recommended_source_count' => max($sourceMin, min($sourceMax, intval($input['recommended_source_count'] ?? $sourceMin))),
            'upload_label' => trim((string)($input['upload_label'] ?? ('待分析的' . $name . '素材'))),
            'report_title' => trim((string)($input['report_title'] ?? ($name . '诊断'))),
            'public_url_note' => $allowPublicUrl ? '每次仅支持 1 个公开图片 URL，不支持 HTML 页面地址' : '',
        ];
        $extra['credit_rule'] = array_merge(
            ['base_credits' => 5, 'unit' => 'task', 'ratios' => [], 'sizes' => [], 'qualities' => [], 'durations' => [], 'modes' => [['label' => '图片理解', 'value' => 'vision', 'credits' => 0]]],
            self::decodeObject($extra['credit_rule'] ?? []),
            ['base_credits' => max(0, intval($input['base_credits'] ?? ($extra['credit_rule']['base_credits'] ?? 5)))]
        );
        $sceneData = [
            'code' => $sceneCode,
            'name' => $name . '分析场景',
            'scene_type' => 'analysis',
            'skill_code' => $skillCode,
            'task_type' => $skillCode,
            'material_type' => 'custom_material',
            'platform_code' => trim((string)($params['platform_code'] ?? '')),
            'spec_codes' => '[]',
            'model_code' => $modelCode,
            'fallback_model_code' => trim((string)($existing['fallback_model_code'] ?? '')),
            'priority' => intval($existing['priority'] ?? 100),
            'extra_config' => json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'remark' => $description,
            'sort' => $sort,
            'status' => $status,
            'update_time' => $now,
            'delete_time' => 0,
        ];
        self::upsertTenantRow('ed_ai_scene_assignment', $tenantId, 'code', $sceneCode, $sceneData, $now);
    }

    private static function ensureCustomAnalysisSkillType(int $tenantId, int $now): void
    {
        self::upsertTenantRow('ed_skill_type', $tenantId, 'code', 'custom_analysis', [
            'code' => 'custom_analysis',
            'name' => '自定义分析',
            'icon' => 'i-lucide-scan-search',
            'task_kind' => 'analysis',
            'business' => '电商分析',
            'source_types' => 'image_upload,public_url',
            'risk_policy' => '仅依据用户提交素材中的可见证据进行判断。',
            'sort' => 10,
            'status' => 1,
            'update_time' => $now,
            'delete_time' => 0,
        ], $now);
    }

    private static function upsertTenantRow(string $table, int $tenantId, string $key, string $value, array $data, int $now): void
    {
        $row = Db::name($table)->where('tenant_id', $tenantId)->where($key, $value)->find();
        if ($row) {
            Db::name($table)->where('id', intval($row['id']))->where('tenant_id', $tenantId)->update($data);
            return;
        }
        $data['tenant_id'] = $tenantId;
        $data['create_time'] = $now;
        Db::name($table)->insert($data);
    }

    private static function activeModelExists(int $tenantId, string $code): bool
    {
        $row = (new EdAiModel())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('code', $code)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->findOrEmpty()
            ->toArray();
        return !empty($row) && intval($row['status'] ?? 0) === 1;
    }

    private static function defaultAnalysisModelCode(int $tenantId): string
    {
        $rows = Db::name('ed_ai_model')
            ->whereIn('tenant_id', [0, $tenantId])
            ->where('status', 1)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'sort' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $seen = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $type = strtolower(trim((string)($row['model_type'] ?? '')));
            $capabilities = array_map('strtolower', array_map('strval', (array)json_decode((string)($row['capabilities'] ?? '[]'), true)));
            if (in_array($type, ['vision', 'multimodal'], true)
                || array_intersect($capabilities, ['analysis', 'image_analysis', 'vision', 'multimodal'])) {
                return $code;
            }
        }
        throw new \RuntimeException('暂无可用于素材分析的视觉模型，请先添加一个视觉或多模态模型');
    }

    private static function findCapabilityScene(int $tenantId, string $ruleCode): array
    {
        $rows = Db::name('ed_ai_scene_assignment')
            ->where('tenant_id', $tenantId)
            ->where('scene_type', 'analysis')
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $extra = self::decodeObject($row['extra_config'] ?? []);
            if (trim((string)($extra['score_rule_code'] ?? '')) === $ruleCode) {
                return $row;
            }
        }
        return [];
    }

    private static function analysisCapability(int $tenantId, string $ruleCode): array
    {
        $scene = self::findCapabilityScene($tenantId, $ruleCode);
        if (!$scene) {
            return [];
        }
        $extra = self::decodeObject($scene['extra_config'] ?? []);
        $presentation = self::decodeObject($extra['analysis_presentation'] ?? []);
        $sourcePolicy = self::decodeObject($extra['source_policy'] ?? []);
        $types = (array)($sourcePolicy['types'] ?? []);
        $legacyCodes = [
            'default_main_image_prediction' => 'main_image_prediction',
            'default_ad_creative_score' => 'ad_creative',
            'default_detail_page_score' => 'detail_page',
            'default_ecommerce_page_score' => 'ecommerce_page',
            'default_store_visual_score' => 'store_visual',
            'default_competitor_compare_score' => 'competitor_compare',
            'default_reference_clone_score' => 'reference_clone_quality',
            'default_video_cover_score' => 'video_cover',
        ];
        return [
            'enabled' => 1,
            'code' => trim((string)($presentation['code'] ?? $legacyCodes[$ruleCode] ?? $scene['code'] ?? '')),
            'name' => trim((string)($presentation['name'] ?? $scene['name'] ?? '')),
            'description' => trim((string)($presentation['description'] ?? $scene['remark'] ?? '')),
            'skill_code' => trim((string)($scene['skill_code'] ?? '')),
            'scene_code' => trim((string)($scene['code'] ?? '')),
            'source_count_min' => max(1, intval($sourcePolicy['min_count'] ?? 1)),
            'source_count_max' => max(1, intval($sourcePolicy['max_count'] ?? 1)),
            'recommended_source_count' => max(1, intval($presentation['recommended_source_count'] ?? $sourcePolicy['min_count'] ?? 1)),
            'allow_public_url' => in_array('public_url', $types, true) ? 1 : 0,
            'model_code' => trim((string)($scene['model_code'] ?? '')),
            'base_credits' => max(0, intval($extra['credit_rule']['base_credits'] ?? 5)),
            'upload_label' => trim((string)($presentation['upload_label'] ?? '')),
            'report_title' => trim((string)($presentation['report_title'] ?? '')),
        ];
    }

    private static function removeAnalysisCapability(int $tenantId, string $ruleCode): void
    {
        $scene = self::findCapabilityScene($tenantId, $ruleCode);
        if (!$scene) {
            return;
        }
        $now = time();
        $sceneId = intval($scene['id'] ?? 0);
        $skillCode = trim((string)($scene['skill_code'] ?? ''));
        Db::name('ed_ai_scene_assignment')->where('tenant_id', $tenantId)->where('id', $sceneId)
            ->update(['status' => 0, 'delete_time' => $now, 'update_time' => $now]);
        if ($skillCode !== '') {
            $references = Db::name('ed_ai_scene_assignment')
                ->where('tenant_id', $tenantId)
                ->where('skill_code', $skillCode)
                ->where('delete_time', 0)
                ->count();
            if (!$references) {
                Db::name('ed_skill')->where('tenant_id', $tenantId)->where('code', $skillCode)
                    ->update(['status' => 0, 'delete_time' => $now, 'update_time' => $now]);
            }
        }
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function normalizeDimensions($value, int $totalScore)
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value) || empty($value)) {
            self::setError('请至少配置一个评分维度');
            return false;
        }

        $result = [];
        $codes = [];
        $activeWeightSum = 0;
        $activeCount = 0;
        foreach (array_values($value) as $index => $row) {
            $code = trim((string)($row['code'] ?? ''));
            $name = trim((string)($row['name'] ?? ''));
            $weight = intval($row['weight'] ?? 0);
            if ($code === '' || $name === '') {
                self::setError('评分维度的编码和名称不能为空');
                return false;
            }
            if (isset($codes[$code])) {
                self::setError('评分维度编码不能重复');
                return false;
            }
            if ($weight <= 0) {
                self::setError('评分维度权重必须大于 0');
                return false;
            }
            $criteria = trim((string)($row['criteria'] ?? ''));
            if ($criteria === '') {
                self::setError('评分维度“' . $name . '”缺少可观察的判定标准');
                return false;
            }
            $status = intval($row['status'] ?? 1) === 0 ? 0 : 1;
            $codes[$code] = true;
            if ($status === 1) {
                $activeWeightSum += $weight;
                $activeCount += 1;
            }
            $result[] = [
                'code' => $code,
                'name' => $name,
                'weight' => $weight,
                'criteria' => $criteria,
                'sort' => intval($row['sort'] ?? (count($value) - $index) * 10),
                'status' => $status,
            ];
        }
        if ($activeCount === 0 || $activeWeightSum !== $totalScore) {
            self::setError('启用评分维度的权重合计必须等于规则总分');
            return false;
        }
        return $result;
    }

    private static function saveDimensions(int $tenantId, string $ruleCode, array $dimensions): void
    {
        $now = time();
        foreach ($dimensions as $row) {
            $row['tenant_id'] = $tenantId;
            $row['rule_code'] = $ruleCode;
            $row['create_time'] = $now;
            $row['update_time'] = $now;
            EdScoreDimension::create($row);
        }
    }
}
