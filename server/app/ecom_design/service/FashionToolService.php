<?php
namespace app\ecom_design\service;

use RuntimeException;
use think\facade\Db;

/**
 * AI fashion workspace contract.
 *
 * The browser only describes the requested business operation. Reference-image
 * order, provider mode, model routing and the final prompt are rebuilt here so
 * a crafted request cannot swap roles or route the task to another provider.
 */
class FashionToolService
{
    public const MODEL_CODE = 'builtin_image';
    public const MODEL_NAME = 'gpt-image-2';
    public const TEMPLATE_CODE = 'duomi_image2';
    public const INTERFACE_CODE = 'duomi_image_api';

    public const FASHION_TRY_ON = 'fashion_try_on';
    public const MODEL_BACKGROUND = 'model_background';
    public const POSE_VARIATION = 'pose_variation';

    private const SKILL_CODES = [
        self::FASHION_TRY_ON,
        self::MODEL_BACKGROUND,
        self::POSE_VARIATION,
    ];
    private const RATIOS = ['1:1', '3:4', '4:3', '9:16'];
    private const SPEC_BY_RATIO = [
        '1:1' => 'image_1_1',
        '3:4' => 'image_3_4',
        '4:3' => 'image_4_3',
        '9:16' => 'image_9_16',
    ];
    private const GARMENT_ORDER = ['top', 'bottom', 'dress', 'outerwear', 'shoes'];
    private const BACKGROUND_PRESETS = [
        'white_studio' => '干净的纯白商业摄影棚背景，柔和均匀布光和自然接地阴影',
        'gray_studio' => '高级中性灰摄影棚背景，柔和渐变和真实棚拍光影',
        'city_street' => '现代城市街道时尚场景，真实景深与自然日光',
        'fashion_runway' => '简洁高级的时装秀场背景，专业秀场灯光',
        'beach' => '明亮自然的海滩场景，真实阳光、海面和沙滩层次',
        'cafe' => '质感现代咖啡馆场景，温暖自然光和轻微景深',
        'home_interior' => '现代简约室内生活场景，真实家居比例与自然光',
        'nature' => '清新自然户外场景，柔和绿植与真实环境光',
    ];
    private const POSE_PRESETS = [
        'front_standing' => '自然正面站立，全身重心稳定',
        'side_standing' => '自然侧身站立，身体轻微转向镜头',
        'walking' => '自然行走抓拍，步态协调且四肢结构准确',
        'seated' => '自然坐姿，身体与环境接触关系真实',
        'turn_back' => '回身看向镜头，躯干与头部转动自然',
        'hand_on_hip' => '单手叉腰的时尚站姿，肩胯关系自然',
        'crossed_arms' => '自然抱臂站姿，手臂与衣服遮挡关系准确',
        'editorial' => '时尚杂志感姿态，具有张力但符合真实人体结构',
    ];

    public static function isRequest(array $params): bool
    {
        return in_array(self::skillCode($params), self::SKILL_CODES, true);
    }

    public static function skillCodes(): array
    {
        return self::SKILL_CODES;
    }

    public static function normalizeCreateParams(array $params, int $tenantId, bool $requireClientRequestId = true): array
    {
        $skillCode = self::skillCode($params);
        if (!in_array($skillCode, self::SKILL_CODES, true)) {
            throw new RuntimeException('AI 换装工具类型无效');
        }
        self::assertToolEnabled($tenantId, $skillCode);

        $modelImage = self::requiredImage($params['model_image'] ?? null, '请上传模特图片');
        $ratio = self::enum($params['ratio'] ?? '3:4', self::RATIOS, '输出比例无效');
        $count = self::integerRange($params['generate_count'] ?? $params['count'] ?? 1, 1, 10, '生成数量必须为 1–10 张');
        $clientRequestId = null;
        if ($requireClientRequestId || array_key_exists('client_request_id', $params)) {
            $clientRequestId = self::normalizeClientRequestId($params['client_request_id'] ?? null);
        }

        $normalized = [
            'skill_code' => $skillCode,
            'task_type' => $skillCode,
            'scene_code' => $skillCode,
            'material_type' => $skillCode,
            'model_code' => self::MODEL_CODE,
            'model_image' => $modelImage,
            'ratio' => $ratio,
            'spec_code' => self::SPEC_BY_RATIO[$ratio],
            'mode' => 'image_to_image',
            'quality' => 'medium',
            'generate_count' => $count,
            'count' => $count,
            'language_codes' => ['zh'],
        ];
        if ($clientRequestId !== null) {
            $normalized['client_request_id'] = $clientRequestId;
        }

        if ($skillCode === self::FASHION_TRY_ON) {
            return self::normalizeTryOn($normalized, $params);
        }
        if ($skillCode === self::MODEL_BACKGROUND) {
            return self::normalizeBackground($normalized, $params);
        }
        return self::normalizePose($normalized, $params);
    }

    /** Rebind nested role fields to the tenant-owned paths normalized by SourceAssetGuard. */
    public static function finalizeOwnedParams(array $params): array
    {
        if (!self::isRequest($params)) return $params;
        $images = array_values(array_filter((array)($params['source_images'] ?? []), static fn($item): bool => is_scalar($item) && trim((string)$item) !== ''));
        $roles = array_values(array_filter((array)($params['reference_roles'] ?? []), static fn($item): bool => is_scalar($item) && trim((string)$item) !== ''));
        if (!$images || count($images) !== count($roles) || ($roles[0] ?? '') !== 'model') {
            throw new RuntimeException('AI 换装素材角色校验失败');
        }
        $params['model_image'] = (string)$images[0];
        $skillCode = self::skillCode($params);
        if ($skillCode === self::FASHION_TRY_ON) {
            $garments = [];
            foreach (array_slice($roles, 1) as $index => $role) {
                if (!str_starts_with((string)$role, 'garment:')) throw new RuntimeException('服装素材角色校验失败');
                $garments[] = [
                    'category' => substr((string)$role, strlen('garment:')),
                    'image' => (string)$images[$index + 1],
                ];
            }
            $params['garments'] = $garments;
        } elseif ($skillCode === self::MODEL_BACKGROUND && ($roles[1] ?? '') === 'background_reference') {
            $params['background']['reference_image'] = (string)($images[1] ?? '');
        }
        return $params;
    }

    /** Seed missing tenant rows only; disabled, customized and soft-deleted rows always win. */
    public static function bootstrapTenantDefaults(int $tenantId): void
    {
        if ($tenantId <= 0) return;
        $now = time();
        foreach ([
            ['table' => 'ed_skill', 'key' => 'code'],
            ['table' => 'ed_material_type', 'key' => 'code'],
        ] as $target) {
            $systemRows = Db::name($target['table'])
                ->where('tenant_id', 0)
                ->whereIn($target['key'], self::SKILL_CODES)
                ->where('delete_time', 0)
                ->select()
                ->toArray();
            foreach ($systemRows as $row) {
                $exists = Db::name($target['table'])
                    ->where('tenant_id', $tenantId)
                    ->where($target['key'], (string)$row[$target['key']])
                    ->find();
                if ($exists) continue;
                unset($row['id']);
                $row['tenant_id'] = $tenantId;
                $row['create_time'] = $now;
                $row['update_time'] = $now;
                $row['delete_time'] = 0;
                Db::name($target['table'])->insert($row);
            }
        }
    }

    public static function readiness(int $tenantId): array
    {
        $configured = Db::name('ed_ai_interface')
            ->where('tenant_id', $tenantId)
            ->where('template_code', self::TEMPLATE_CODE)
            ->where('status', 1)
            ->where('delete_time', 0)
            ->where('api_key', '<>', '')
            ->find() ?: [];
        $models = Db::name('ed_ai_model')->where([
            'tenant_id' => $tenantId,
            'code' => self::MODEL_CODE,
            'status' => 1,
            'delete_time' => 0,
        ])->column('code');
        $skills = self::activeCodes('ed_skill', $tenantId, 'code', self::SKILL_CODES);
        $scenes = self::activeCodes('ed_ai_scene_assignment', $tenantId, 'code', self::SKILL_CODES);
        $tools = self::activeCodes('ed_material_type', $tenantId, 'code', self::SKILL_CODES);
        $ready = (bool)$configured
            && in_array(self::MODEL_CODE, $models, true)
            && count($skills) === count(self::SKILL_CODES)
            && count($scenes) === count(self::SKILL_CODES)
            && count($tools) === count(self::SKILL_CODES);
        return [
            'ready' => $ready,
            'template_code' => self::TEMPLATE_CODE,
            'interface_configured' => (bool)$configured,
            'model_ready' => in_array(self::MODEL_CODE, $models, true),
            'skills_ready' => count($skills),
            'scenes_ready' => count($scenes),
            'tools_ready' => count($tools),
            'expected_count' => count(self::SKILL_CODES),
            'message' => $ready ? 'AI 换装套件已可用' : ((bool)$configured ? 'Image2 已连接，保存一次连接即可补齐套件配置' : '填写一次 Image2 API Key 即可开通'),
        ];
    }

    private static function normalizeTryOn(array $normalized, array $params): array
    {
        $mode = self::enum($params['fashion_mode'] ?? 'single', ['single', 'multi'], '换装模式无效');
        $fashionPrompt = self::boundedText($params['fashion_prompt'] ?? '', 500, '穿搭要求最多 500 个字符');
        $garments = self::decodeArray($params['garments'] ?? []);
        $expectedMin = $mode === 'multi' ? 2 : 1;
        $expectedMax = $mode === 'multi' ? 4 : 1;
        if (count($garments) < $expectedMin || count($garments) > $expectedMax) {
            throw new RuntimeException($mode === 'multi' ? '多件上身必须上传 2–4 件服装' : '单件上身必须上传 1 件服装');
        }
        $byCategory = [];
        foreach ($garments as $garment) {
            if (!is_array($garment)) throw new RuntimeException('服装参数格式无效');
            $category = self::enum($garment['category'] ?? '', self::GARMENT_ORDER, '服装分类无效');
            if (isset($byCategory[$category])) throw new RuntimeException('同一服装分类只能上传一件');
            $byCategory[$category] = self::requiredImage($garment['image'] ?? null, '请上传服装图片');
        }
        if (isset($byCategory['dress']) && (isset($byCategory['top']) || isset($byCategory['bottom']))) {
            throw new RuntimeException('连衣裙不能与上衣或下装同时使用');
        }
        $ordered = [];
        $sourceImages = [$normalized['model_image']];
        $roles = ['model'];
        foreach (self::GARMENT_ORDER as $category) {
            if (!isset($byCategory[$category])) continue;
            $ordered[] = ['category' => $category, 'image' => $byCategory[$category]];
            $sourceImages[] = $byCategory[$category];
            $roles[] = 'garment:' . $category;
        }
        $normalized['fashion_mode'] = $mode;
        $normalized['fashion_prompt'] = $fashionPrompt;
        $normalized['garments'] = $ordered;
        $normalized['source_images'] = $sourceImages;
        $normalized['reference_roles'] = $roles;
        $normalized['prompt'] = '参考图角色顺序严格为：第 1 张是必须保留的模特原图，后续图片依次是服装素材（' . implode('、', array_column($ordered, 'category')) . '）。'
            . '任务边界：只修改服装实际覆盖区域，以及穿着后必需的自然褶皱、边缘遮挡和接触阴影；未被服装覆盖的人体与背景区域尽量逐像素保留。'
            . '人物锁定：不得改变人物身份、脸部五官、表情、发型、肤色、体型和身体比例；不得改变头部、躯干、四肢、原始姿态、手部和手指，保持原有遮挡关系。'
            . '服装复刻：逐件忠实复刻参考服装的版型轮廓、松紧结构、长短比例、层叠关系、领口、袖型、肩线和下摆；保留面料厚薄、垂坠感、织理、光泽、透明度和弹性表现。'
            . '图案与工艺必须高保真：保持图案的内容、尺度、方向、位置和密度，保留花边、蕾丝、刺绣、印花、条纹、肩带、吊带、系带、纽扣、拉链、缝线、包边和其他装饰的数量、形状与位置。'
            . '只做符合当前人体透视的穿着贴合，不把服装素材图中的人物、道具或背景带入结果。保持模特原图的背景、构图、镜头、景别、光线、色调和画面风格不变。'
            . '禁止重新设计、简化或脑补服装，禁止改色、改款、替换图案，禁止添加未提供的配饰、文字、标识或品牌元素。'
            . ($fashionPrompt !== '' ? '用户补充穿搭要求（仅在不违反以上人物、服装和背景锁定规则时执行）：' . $fashionPrompt . '。' : '');
        return $normalized;
    }

    private static function normalizeBackground(array $normalized, array $params): array
    {
        $background = self::decodeObject($params['background'] ?? []);
        $mode = self::enum($background['mode'] ?? 'preset', ['preset', 'prompt', 'reference'], '背景生成方式无效');
        $presetCode = '';
        $prompt = self::boundedText($background['prompt'] ?? '', 500, '背景描述最多 500 个字符');
        $referenceImage = '';
        $direction = '';
        if ($mode === 'preset') {
            $presetCode = self::enum($background['preset_code'] ?? '', array_keys(self::BACKGROUND_PRESETS), '请选择有效的背景预设');
            $direction = self::BACKGROUND_PRESETS[$presetCode] . ($prompt !== '' ? '，并满足：' . $prompt : '');
        } elseif ($mode === 'prompt') {
            if ($prompt === '') throw new RuntimeException('请填写背景描述');
            $direction = $prompt;
        } else {
            $referenceImage = self::requiredImage($background['reference_image'] ?? null, '请上传背景参考图');
            $direction = '参考第 2 张图片的空间、光线、色调与环境氛围重建背景' . ($prompt !== '' ? '，并满足：' . $prompt : '');
        }
        $normalized['background'] = [
            'mode' => $mode,
            'preset_code' => $presetCode,
            'prompt' => $prompt,
            'reference_image' => $referenceImage,
        ];
        $normalized['source_images'] = [$normalized['model_image']];
        $normalized['reference_roles'] = ['model'];
        if ($referenceImage !== '') {
            $normalized['source_images'][] = $referenceImage;
            $normalized['reference_roles'][] = 'background_reference';
        }
        $normalized['prompt'] = '第 1 张参考图是必须完整保留的模特原图。仅将背景替换为：' . $direction . '。保持人物身份、脸部、发型、体型、服装、动作和构图主体不变，确保发丝和服装边缘自然，人物光线、阴影、透视与新环境一致。';
        return $normalized;
    }

    private static function normalizePose(array $normalized, array $params): array
    {
        $pose = self::decodeObject($params['pose'] ?? []);
        $presetCodes = array_values(array_unique(array_map('strval', self::decodeArray($pose['preset_codes'] ?? []))));
        if (count($presetCodes) > count(self::POSE_PRESETS)) throw new RuntimeException('动作预设数量超过上限');
        $directions = [];
        foreach ($presetCodes as $code) {
            $code = self::enum($code, array_keys(self::POSE_PRESETS), '动作预设无效');
            $directions[] = self::POSE_PRESETS[$code];
        }
        $prompt = self::boundedText($pose['prompt'] ?? '', 500, '动作描述最多 500 个字符');
        if (!$directions && $prompt === '') throw new RuntimeException('请选择动作预设或填写动作描述');
        if ($prompt !== '') $directions[] = $prompt;
        $normalized['pose'] = ['preset_codes' => $presetCodes, 'prompt' => $prompt];
        $normalized['source_images'] = [$normalized['model_image']];
        $normalized['reference_roles'] = ['model'];
        $normalized['prompt'] = '第 1 张参考图是模特原图。只改变人物姿态，动作方向为：' . implode('；', $directions) . '。保持人物身份、脸部、发型、体型、服装款式与纹理、背景、镜头、光线和画面风格不变。生成同批次中互不重复的自然姿态，确保手指、四肢、关节、衣物褶皱和遮挡关系真实。';
        return $normalized;
    }

    private static function assertToolEnabled(int $tenantId, string $code): void
    {
        if ($tenantId <= 0) throw new RuntimeException('租户不存在');
        $tenantRow = Db::name('ed_material_type')->where(['tenant_id' => $tenantId, 'code' => $code])->order('id', 'desc')->find();
        $row = $tenantRow ?: Db::name('ed_material_type')->where(['tenant_id' => 0, 'code' => $code])->order('id', 'desc')->find();
        if (!$row || intval($row['status'] ?? 0) !== 1 || intval($row['delete_time'] ?? 0) > 0) {
            throw new RuntimeException('该 AI 工具已被管理员关闭');
        }
    }

    private static function activeCodes(string $table, int $tenantId, string $field, array $codes): array
    {
        $result = [];
        foreach ($codes as $code) {
            $tenantRow = Db::name($table)->where(['tenant_id' => $tenantId, $field => $code])->order('id', 'desc')->find();
            $row = $tenantRow ?: Db::name($table)->where(['tenant_id' => 0, $field => $code])->order('id', 'desc')->find();
            if ($row && intval($row['status'] ?? 0) === 1 && intval($row['delete_time'] ?? 0) === 0) $result[] = $code;
        }
        return $result;
    }

    private static function normalizeClientRequestId($value): string
    {
        if (!is_string($value)) throw new RuntimeException('AI 换装请求标识无效，请刷新页面后重试');
        $value = strtolower(trim($value));
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $value)) {
            throw new RuntimeException('AI 换装请求标识无效，请刷新页面后重试');
        }
        return $value;
    }

    private static function skillCode(array $params): string
    {
        return strtolower(trim((string)($params['skill_code'] ?? $params['task_type'] ?? '')));
    }

    private static function requiredImage($value, string $message): string
    {
        if (!is_scalar($value) || trim((string)$value) === '') throw new RuntimeException($message);
        return trim((string)$value);
    }

    private static function enum($value, array $allowed, string $message): string
    {
        if (!is_scalar($value)) throw new RuntimeException($message);
        $value = strtolower(trim((string)$value));
        if (!in_array($value, $allowed, true)) throw new RuntimeException($message);
        return $value;
    }

    private static function integerRange($value, int $min, int $max, string $message): int
    {
        if (!is_scalar($value) || !preg_match('/^\d+$/', trim((string)$value))) throw new RuntimeException($message);
        $value = intval($value);
        if ($value < $min || $value > $max) throw new RuntimeException($message);
        return $value;
    }

    private static function boundedText($value, int $max, string $message): string
    {
        if (!is_scalar($value) && $value !== null) throw new RuntimeException($message);
        $value = trim((string)$value);
        if (mb_strlen($value) > $max) throw new RuntimeException($message);
        return $value;
    }

    private static function decodeArray($value): array
    {
        if (is_array($value)) return array_values($value);
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) return array_values($decoded);
        }
        return [];
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) return $value;
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) return $decoded;
        }
        return [];
    }
}
