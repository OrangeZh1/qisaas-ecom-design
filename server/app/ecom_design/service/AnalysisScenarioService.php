<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;

class AnalysisScenarioService
{
    private const PUBLIC_SCENARIO_CODES = [
        'main_image_prediction',
        'ad_creative',
        'detail_page',
        'ecommerce_page',
        'store_visual',
        'competitor_compare',
        'reference_clone_quality',
        'video_cover',
    ];

    private const RULE_NAMES = [
        'default_main_image_prediction' => '默认主图预测评分',
        'default_ad_creative_score' => '广告创意效果评分',
        'default_detail_page_score' => '详情页转化力评分',
        'default_ecommerce_page_score' => '电商页面综合评分',
        'default_store_visual_score' => '店铺视觉体系评分',
        'default_competitor_compare_score' => '竞品视觉对比评分',
        'default_reference_clone_score' => '参考仿制质量评分',
        'default_video_cover_score' => '短视频封面评分',
    ];

    private const SCENARIOS = [
        'main_image_prediction' => [
            'code' => 'main_image_prediction',
            'name' => '主图预测',
            'description' => '预测单张商品主图的点击表现，分析主体、色彩、构图、文字与质感。',
            'skill_code' => 'main_image_predict',
            'task_type' => 'main_image_predict',
            'scene_code' => 'main_image_predict',
            'score_rule_code' => 'default_main_image_prediction',
            'source_types' => ['image_upload'],
            'source_type_limits' => ['image_upload' => 1],
            'source_count_min' => 1,
            'source_count_max' => 1,
            'recommended_source_count' => 1,
            'upload_label' => '待预测的商品主图',
            'report_title' => '商品主图表现预测',
        ],
        'ad_creative' => [
            'code' => 'ad_creative',
            'name' => '广告创意效果',
            'description' => '评估广告图、推广图或 Banner 的注意力、卖点聚焦、可读性与转化驱动力。',
            'skill_code' => 'ad_creative_analyze',
            'task_type' => 'ad_creative_analyze',
            'scene_code' => 'ad_creative_analyze',
            'score_rule_code' => 'default_ad_creative_score',
            'source_types' => ['image_upload'],
            'source_type_limits' => ['image_upload' => 10],
            'source_count_min' => 1,
            'source_count_max' => 10,
            'recommended_source_count' => 1,
            'upload_label' => '广告图、推广图或 Banner',
            'report_title' => '广告创意效果诊断',
        ],
        'detail_page' => [
            'code' => 'detail_page',
            'name' => '详情页转化力',
            'description' => '分析详情长图或完整页面截图的结构、证据与转化表达；URL 仅接受公开图片地址，不抓取 HTML 页面。',
            'skill_code' => 'detail_page_analyze',
            'task_type' => 'detail_page_analyze',
            'scene_code' => 'detail_page_analyze',
            'score_rule_code' => 'default_detail_page_score',
            'source_types' => ['image_upload', 'public_url'],
            'source_type_limits' => ['image_upload' => 10, 'public_url' => 1],
            'source_type_notes' => ['public_url' => '每次仅支持 1 个公开图片 URL，不支持 HTML 页面地址'],
            'source_count_min' => 1,
            'source_count_max' => 10,
            'recommended_source_count' => 1,
            'upload_label' => '详情长图、完整截图或公开图片 URL',
            'report_title' => '详情页转化诊断',
        ],
        'ecommerce_page' => [
            'code' => 'ecommerce_page',
            'name' => '电商页面综合',
            'description' => '综合评估电商页面完整截图的平台适配、视觉质量、卖点、详情结构与转化能力；URL 仅接受公开图片地址，不抓取 HTML 页面。',
            'skill_code' => 'ecommerce_page_analyze',
            'task_type' => 'ecommerce_page_analyze',
            'scene_code' => 'ecommerce_page_analyze',
            'score_rule_code' => 'default_ecommerce_page_score',
            'source_types' => ['image_upload', 'public_url'],
            'source_type_limits' => ['image_upload' => 10, 'public_url' => 1],
            'source_type_notes' => ['public_url' => '每次仅支持 1 个公开图片 URL，不支持 HTML 页面地址'],
            'source_count_min' => 1,
            'source_count_max' => 10,
            'recommended_source_count' => 1,
            'upload_label' => '电商页面完整截图或公开图片 URL',
            'report_title' => '电商页面综合诊断',
        ],
        'store_visual' => [
            'code' => 'store_visual',
            'name' => '店铺视觉体系',
            'description' => '综合检查同一店铺多张商品图、活动图与详情首屏的视觉一致性。',
            'skill_code' => 'store_image_analyze',
            'task_type' => 'store_image_analyze',
            'scene_code' => 'store_image_analyze',
            'score_rule_code' => 'default_store_visual_score',
            'source_types' => ['image_upload'],
            'source_type_limits' => ['image_upload' => 10],
            'source_count_min' => 3,
            'source_count_max' => 10,
            'recommended_source_count' => 3,
            'upload_label' => '同一店铺的商品图、活动图或详情首屏',
            'report_title' => '店铺视觉体系诊断',
        ],
        'competitor_compare' => [
            'code' => 'competitor_compare',
            'name' => '竞品视觉对比',
            'description' => '依次对照自有素材与竞品素材，识别视觉差异、卖点竞争力、信息可读性与平台适配机会。',
            'skill_code' => 'competitor_compare_analyze',
            'task_type' => 'competitor_compare_analyze',
            'scene_code' => 'competitor_compare_analyze',
            'score_rule_code' => 'default_competitor_compare_score',
            'source_types' => ['image_upload'],
            'source_type_limits' => ['image_upload' => 2],
            'source_count_min' => 2,
            'source_count_max' => 2,
            'recommended_source_count' => 2,
            'source_roles' => ['own_material', 'competitor_material'],
            'upload_label' => '自有素材和竞品素材（按此顺序）',
            'report_title' => '竞品视觉对比诊断',
        ],
        'reference_clone_quality' => [
            'code' => 'reference_clone_quality',
            'name' => '参考仿制质量',
            'description' => '依次对照自有商品图、参考图与生成结果，评估商品保真、版式借鉴、风格一致与合规性。',
            'skill_code' => 'reference_clone_analyze',
            'task_type' => 'reference_clone_analyze',
            'scene_code' => 'reference_clone_analyze',
            'score_rule_code' => 'default_reference_clone_score',
            'source_types' => ['image_upload'],
            'source_type_limits' => ['image_upload' => 3],
            'source_count_min' => 3,
            'source_count_max' => 3,
            'recommended_source_count' => 3,
            'source_roles' => ['product_image', 'reference_image', 'generated_result'],
            'upload_label' => '自有商品图、参考图和生成结果（按此顺序）',
            'report_title' => '参考仿制质量诊断',
        ],
        'video_cover' => [
            'code' => 'video_cover',
            'name' => '短视频封面',
            'description' => '评估短视频封面的首屏吸引力、主体识别、信息可读性、构图情绪与平台适配。',
            'skill_code' => 'video_cover_analyze',
            'task_type' => 'video_cover_analyze',
            'scene_code' => 'video_cover_analyze',
            'score_rule_code' => 'default_video_cover_score',
            'source_types' => ['image_upload'],
            'source_type_limits' => ['image_upload' => 1],
            'source_count_min' => 1,
            'source_count_max' => 1,
            'recommended_source_count' => 1,
            'upload_label' => '短视频封面或首帧图片',
            'report_title' => '短视频封面诊断',
        ],
    ];

    public static function catalog(): array
    {
        return array_values(array_filter(
            self::SCENARIOS,
            static fn(array $scenario): bool => in_array(
                (string)($scenario['code'] ?? ''),
                self::PUBLIC_SCENARIO_CODES,
                true
            )
        ));
    }

    public static function publicList(int $tenantId): array
    {
        if ($tenantId <= 0) {
            return [];
        }

        // Standalone contract tests do not bootstrap ThinkPHP. Keep the built-in
        // catalog available there, while the real application always reads the
        // tenant's enabled Skill -> analysis scene -> score rule chain.
        if (!class_exists(Db::class)) {
            return self::legacyPublicList();
        }

        $result = [];
        foreach (self::activeAnalysisScenes($tenantId) as $scene) {
            $skillCode = trim((string)($scene['skill_code'] ?? ''));
            $taskType = trim((string)($scene['task_type'] ?? ''));
            if ($skillCode === '' || $taskType === '') {
                continue;
            }
            $skill = self::activeRow('ed_skill', 'code', $skillCode, $tenantId);
            if (!$skill
                || trim((string)($skill['task_type'] ?? '')) !== $taskType
                || trim((string)($scene['scene_type'] ?? '')) !== 'analysis') {
                continue;
            }

            $extra = self::decodeObject($scene['extra_config'] ?? []);
            $legacy = self::legacyScenarioForScene($scene);
            $ruleCode = trim((string)($extra['score_rule_code'] ?? $legacy['score_rule_code'] ?? ''));
            if ($ruleCode === '') {
                continue;
            }
            $rule = self::activeRow('ed_score_rule', 'code', $ruleCode, $tenantId);
            if (!$rule || !self::hasValidDimensions($rule)) {
                continue;
            }

            $scenario = self::scenarioFromRows($scene, $skill, $rule, $extra, $legacy);
            $publicCode = (string)$scenario['code'];
            if ($publicCode !== '') {
                // Tenant rows already override system rows in activeAnalysisScenes;
                // this also prevents two scenes from publishing the same entry.
                $result[$publicCode] = $scenario;
            }
        }
        return array_values($result);
    }

    public static function normalizeCreateParams(array $params, int $tenantId = 0): array
    {
        self::assertNoGenerationSourceAliases($params);
        $scenario = self::scenarioForRequest($params, $tenantId);
        $taskType = trim((string)($params['task_type'] ?? $scenario['task_type']));
        if ($taskType !== $scenario['task_type']) {
            throw new RuntimeException('分析 Skill 与任务类型不匹配');
        }
        $sceneCode = trim((string)($params['scene_code'] ?? $scenario['scene_code']));
        if ($sceneCode !== $scenario['scene_code']) {
            throw new RuntimeException('当前分析 Skill 不支持所选执行场景');
        }

        $ruleCode = trim((string)($params['score_rule_code'] ?? $scenario['score_rule_code']));
        if ($ruleCode !== $scenario['score_rule_code']) {
            throw new RuntimeException('当前分析 Skill 不支持所选评分规则');
        }

        $sources = self::requestSources($params);
        $sourceCount = count($sources);
        $sourceMin = intval($scenario['source_count_min']);
        $sourceMax = intval($scenario['source_count_max']);
        if ($sourceCount < $sourceMin || $sourceCount > $sourceMax) {
            $countPolicy = $sourceMin === $sourceMax
                ? sprintf('必须提交 %d 个分析来源', $sourceMin)
                : sprintf('支持 %d 至 %d 个分析来源', $sourceMin, $sourceMax);
            throw new RuntimeException($scenario['name'] . $countPolicy);
        }
        $sourceIdentities = [];
        $sourceTypeCounts = [];
        foreach ($sources as $index => &$source) {
            $sourceType = trim((string)($source['source_type'] ?? 'image_upload'));
            if (!in_array($sourceType, $scenario['source_types'], true)) {
                throw new RuntimeException($scenario['name'] . '不支持该素材来源：' . $sourceType);
            }
            $sourceTypeCounts[$sourceType] = intval($sourceTypeCounts[$sourceType] ?? 0) + 1;
            $typeLimit = intval($scenario['source_type_limits'][$sourceType] ?? $scenario['source_count_max']);
            if ($sourceTypeCounts[$sourceType] > $typeLimit) {
                $typeLabel = $sourceType === 'public_url' ? '公开图片 URL' : '上传图片';
                throw new RuntimeException($scenario['name'] . '的' . $typeLabel . '最多允许 ' . $typeLimit . ' 个');
            }
            $sourceIdentity = self::sourceIdentity($source, $sourceType);
            if ($sourceIdentity === '') {
                throw new RuntimeException($scenario['name'] . '存在缺少有效地址的分析来源');
            }
            if (isset($sourceIdentities[$sourceIdentity])) {
                throw new RuntimeException($scenario['name'] . '不允许重复提交同一素材');
            }
            $sourceIdentities[$sourceIdentity] = true;
            $source['source_type'] = $sourceType;
            if (isset($scenario['source_roles'][$index])) {
                $source['source_role'] = $scenario['source_roles'][$index];
            } else {
                unset($source['source_role']);
            }
        }
        unset($source);

        if (count($sourceTypeCounts) !== 1) {
            throw new RuntimeException($scenario['name'] . '的上传图片与公开图片 URL 不能混合提交');
        }

        $params['skill_code'] = $scenario['skill_code'];
        $params['task_type'] = $scenario['task_type'];
        $params['scene_code'] = $scenario['scene_code'];
        $params['score_rule_code'] = $scenario['score_rule_code'];
        $params['source_type'] = trim((string)($sources[0]['source_type'] ?? 'image_upload'));
        $params['sources'] = $sources;
        if (isset($scenario['source_roles'])) {
            $params['source_roles'] = $scenario['source_roles'];
        } else {
            unset($params['source_roles']);
        }
        return $params;
    }

    public static function assertResolved(array $params, array $skill, array $scene, int $tenantId = 0): void
    {
        $normalized = self::normalizeCreateParams($params, $tenantId);
        $scenario = self::scenarioForRequest($normalized, $tenantId);
        if (trim((string)($params['skill_code'] ?? '')) !== $normalized['skill_code']
            || trim((string)($params['task_type'] ?? '')) !== $normalized['task_type']
            || trim((string)($params['scene_code'] ?? '')) !== $normalized['scene_code']
            || trim((string)($params['score_rule_code'] ?? '')) !== $normalized['score_rule_code']
            || trim((string)($skill['code'] ?? '')) !== $scenario['skill_code']
            || trim((string)($skill['task_type'] ?? '')) !== $scenario['task_type']
            || trim((string)($scene['scene_type'] ?? '')) !== 'analysis'
            || trim((string)($scene['code'] ?? '')) !== $scenario['scene_code']
            || trim((string)($scene['skill_code'] ?? '')) !== $scenario['skill_code']
            || trim((string)($scene['task_type'] ?? '')) !== $scenario['task_type']) {
            throw new RuntimeException('分析场景配置与所选评分协议不一致，请联系管理员检查场景与模型');
        }
    }

    private static function scenarioForRequest(array $params, int $tenantId = 0): array
    {
        $skillCode = trim((string)($params['skill_code'] ?? ''));
        $taskType = trim((string)($params['task_type'] ?? ''));
        if ($skillCode === '' && $taskType === '') {
            return self::SCENARIOS['detail_page'];
        }
        $scenarios = $tenantId > 0 ? self::publicList($tenantId) : self::catalog();
        foreach ($scenarios as $scenario) {
            if (($skillCode === '' || $skillCode === $scenario['skill_code'])
                && ($taskType === '' || $taskType === $scenario['task_type'])) {
                return $scenario;
            }
        }
        throw new RuntimeException('当前页面分析不支持该 Skill 或任务类型');
    }

    private static function legacyPublicList(): array
    {
        return array_map(
            static fn(array $scenario): array => $scenario + [
                'rule_name' => self::RULE_NAMES[(string)$scenario['score_rule_code']] ?? (string)$scenario['name'],
                'rule_total_score' => 100,
            ],
            self::catalog()
        );
    }

    private static function activeAnalysisScenes(int $tenantId): array
    {
        $rows = Db::name('ed_ai_scene_assignment')
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->where('scene_type', 'analysis')
            ->order(['tenant_id' => 'asc', 'sort' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '') {
                $map[$code] = $row;
            }
        }
        $rows = array_values(array_filter(
            $map,
            static fn(array $row): bool => intval($row['status'] ?? 0) === 1
                && intval($row['delete_time'] ?? 0) === 0
                && trim((string)($row['skill_code'] ?? '')) !== ''
        ));
        usort($rows, static function (array $left, array $right): int {
            $sort = intval($right['sort'] ?? 0) <=> intval($left['sort'] ?? 0);
            return $sort !== 0 ? $sort : intval($right['id'] ?? 0) <=> intval($left['id'] ?? 0);
        });
        return $rows;
    }

    private static function activeRow(string $table, string $field, string $value, int $tenantId): array
    {
        $row = Db::name($table)
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->where($field, $value)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->find();
        return is_array($row)
            && intval($row['status'] ?? 0) === 1
            && intval($row['delete_time'] ?? 0) === 0
            ? $row
            : [];
    }

    private static function hasValidDimensions(array $rule): bool
    {
        $rows = Db::name('ed_score_dimension')
            ->where('tenant_id', intval($rule['tenant_id'] ?? 0))
            ->where('rule_code', trim((string)($rule['code'] ?? '')))
            ->where('status', 1)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        if (!$rows) {
            return false;
        }
        $weight = 0;
        foreach ($rows as $dimension) {
            if (trim((string)($dimension['criteria'] ?? '')) === '') {
                return false;
            }
            $weight += max(0, intval($dimension['weight'] ?? 0));
        }
        return $weight === max(1, intval($rule['total_score'] ?? 100));
    }

    private static function legacyScenarioForScene(array $scene): array
    {
        foreach (self::SCENARIOS as $scenario) {
            if (trim((string)($scene['code'] ?? '')) === $scenario['scene_code']
                && trim((string)($scene['skill_code'] ?? '')) === $scenario['skill_code']
                && trim((string)($scene['task_type'] ?? '')) === $scenario['task_type']) {
                return $scenario;
            }
        }
        return [];
    }

    private static function scenarioFromRows(array $scene, array $skill, array $rule, array $extra, array $legacy): array
    {
        $presentation = self::decodeObject($extra['analysis_presentation'] ?? []);
        $sourcePolicy = self::decodeObject($extra['source_policy'] ?? []);
        $sourceTypes = self::stringList($sourcePolicy['types'] ?? ($legacy['source_types'] ?? ['image_upload']));
        if (!$sourceTypes) {
            $sourceTypes = ['image_upload'];
        }
        $sourceMin = max(1, intval($sourcePolicy['min_count'] ?? $legacy['source_count_min'] ?? 1));
        $sourceMax = max($sourceMin, min(10, intval($sourcePolicy['max_count'] ?? $legacy['source_count_max'] ?? $sourceMin)));
        $typeLimits = self::decodeObject($sourcePolicy['type_limits'] ?? ($legacy['source_type_limits'] ?? []));
        foreach ($sourceTypes as $sourceType) {
            if (!isset($typeLimits[$sourceType])) {
                $typeLimits[$sourceType] = $sourceType === 'public_url' ? 1 : $sourceMax;
            }
            $typeLimits[$sourceType] = max(1, min($sourceMax, intval($typeLimits[$sourceType])));
        }
        $sourceRoles = self::stringList($sourcePolicy['ordered_roles'] ?? ($legacy['source_roles'] ?? []));
        $name = trim((string)($presentation['name'] ?? $legacy['name'] ?? $skill['name'] ?? $scene['name'] ?? '分析能力'));
        $description = trim((string)($presentation['description'] ?? $legacy['description'] ?? $skill['desc'] ?? $scene['remark'] ?? ''));
        $publicCode = trim((string)($presentation['code'] ?? $legacy['code'] ?? $scene['code'] ?? ''));
        $recommended = max($sourceMin, min($sourceMax, intval($presentation['recommended_source_count'] ?? $legacy['recommended_source_count'] ?? $sourceMin)));
        $scenario = [
            'code' => $publicCode,
            'name' => $name,
            'description' => $description !== '' ? $description : '依据当前评分规则分析素材并生成可执行的诊断报告。',
            'skill_code' => trim((string)$scene['skill_code']),
            'task_type' => trim((string)$scene['task_type']),
            'scene_code' => trim((string)$scene['code']),
            'score_rule_code' => trim((string)$rule['code']),
            'source_types' => $sourceTypes,
            'source_type_limits' => $typeLimits,
            'source_count_min' => $sourceMin,
            'source_count_max' => $sourceMax,
            'recommended_source_count' => $recommended,
            'upload_label' => trim((string)($presentation['upload_label'] ?? $legacy['upload_label'] ?? ('待分析的' . $name . '素材'))),
            'report_title' => trim((string)($presentation['report_title'] ?? $legacy['report_title'] ?? ($name . '诊断'))),
            'rule_name' => trim((string)($rule['name'] ?? $name)),
            'rule_total_score' => max(1, intval($rule['total_score'] ?? 100)),
        ];
        if (in_array('public_url', $sourceTypes, true)) {
            $scenario['source_type_notes'] = [
                'public_url' => trim((string)($presentation['public_url_note'] ?? '每次仅支持 1 个公开图片 URL，不支持 HTML 页面地址')),
            ];
        }
        if ($sourceRoles) {
            $scenario['source_roles'] = $sourceRoles;
        }
        return $scenario;
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function stringList($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map(
            static fn($item): string => trim((string)$item),
            $value
        ))));
    }

    private static function requestSources(array $params): array
    {
        $sources = [];
        if (is_array($params['sources'] ?? null)) {
            foreach ($params['sources'] as $source) {
                if (is_array($source)) {
                    $sources[] = $source;
                }
            }
        }
        if (!$sources) {
            $sourceUrl = trim((string)($params['source_url'] ?? ''));
            $fileUrl = trim((string)($params['file_url'] ?? ''));
            if ($sourceUrl !== '' || $fileUrl !== '') {
                $sources[] = [
                    'source_type' => trim((string)($params['source_type'] ?? ($sourceUrl !== '' ? 'public_url' : 'image_upload'))),
                    'source_url' => $sourceUrl,
                    'file_url' => $fileUrl,
                    'file_name' => trim((string)($params['file_name'] ?? '')),
                ];
            }
        }
        return $sources;
    }

    /**
     * 分析协议只接受 sources（或单条 source_url/file_url 兼容字段）。生成接口的
     * 参考图别名若同时保留，会绕过场景数量、来源类型和三图角色顺序校验。
     */
    private static function assertNoGenerationSourceAliases(array $params): void
    {
        foreach (['source_images', 'images', 'source_image'] as $key) {
            if (!array_key_exists($key, $params)) {
                continue;
            }
            $values = is_array($params[$key]) ? $params[$key] : [$params[$key]];
            foreach ($values as $value) {
                if (!is_scalar($value) || trim((string)$value) !== '') {
                    throw new RuntimeException('分析任务不支持生成参考图字段，请通过 sources 提交素材');
                }
            }
        }
    }

    private static function sourceIdentity(array $source, string $sourceType): string
    {
        $value = trim((string)($sourceType === 'public_url'
            ? ($source['source_url'] ?? $source['file_url'] ?? '')
            : ($source['file_url'] ?? $source['source_url'] ?? '')));
        if ($value === '' || str_contains($value, '\\')) {
            return '';
        }
        if ($sourceType === 'public_url' && !preg_match('#^https?://#i', $value)) {
            return '';
        }
        if (!preg_match('#^https?://#i', $value)) {
            $path = self::canonicalSourcePath($value);
            return $path === '' ? '' : 'local:' . $path;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || trim((string)($parts['host'] ?? '')) === '' || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string)$parts['host'], '.'));
        $port = intval($parts['port'] ?? 0);
        $portPart = $port > 0 && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))
            ? ':' . $port
            : '';
        $path = self::canonicalSourcePath((string)($parts['path'] ?? ''));
        if ($host === 'uploads') {
            return 'local:' . self::canonicalSourcePath('uploads/' . $path);
        }
        $query = isset($parts['query']) ? '?' . (string)$parts['query'] : '';
        return $scheme . '://' . $host . $portPart . '/' . $path . $query;
    }

    private static function canonicalSourcePath(string $value): string
    {
        $value = ltrim(str_replace('\\', '/', trim($value)), '/');
        $value = preg_replace('#/+#', '/', $value) ?: '';
        $segments = [];
        foreach (explode('/', $value) as $segment) {
            $decoded = rawurldecode($segment);
            $segments[] = rawurlencode($decoded);
        }
        return implode('/', $segments);
    }

}
