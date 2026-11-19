<?php
namespace app\ecom_design\service;

/**
 * Business-scene model eligibility requires both the declared media family
 * and the concrete capability. A broad model_type (for example image or
 * multimodal) must never grant every operation in that media family, while a
 * polluted capability list must never move a video model into an image scene
 * (or the reverse).
 */
class SceneModelCapabilityService
{
    private const SCENE_TYPES_BY_TASK = [
        'main_image' => 'image',
        'reference_clone' => 'image',
        'detail_page' => 'image',
        'sku_image' => 'image',
        'bg_replace' => 'image',
        'inpaint' => 'image',
        'banner' => 'image',
        'long_image' => 'image',
        'size_chart' => 'image',
        'param_image' => 'image',
        'ad_image' => 'image',
        'background_remove' => 'image',
        'fashion_try_on' => 'image',
        'model_background' => 'image',
        'pose_variation' => 'image',
        'sellpoint_copy' => 'copywriting',
        'translate' => 'copywriting',
        'prompt_polish' => 'copywriting',
        'main_image_predict' => 'analysis',
        'detail_page_analyze' => 'analysis',
        'store_image_analyze' => 'analysis',
        'ad_creative_analyze' => 'analysis',
        'reference_clone_analyze' => 'analysis',
        'video_cover_analyze' => 'analysis',
        'ecommerce_page_analyze' => 'analysis',
        'competitor_compare_analyze' => 'analysis',
        'viral_prompt_clone' => 'analysis',
        'product_video' => 'video',
        'viral_video_remix' => 'video',
    ];

    private const IMAGE_EDIT_TASKS = [
        'reference_clone',
        'sku_image',
        'bg_replace',
        'inpaint',
        'fashion_try_on',
        'model_background',
        'pose_variation',
    ];

    /**
     * The fashion workspace is a program-owned Image2 contract, not a generic
     * image-edit scene. A tenant may connect the built-in Duomi template under
     * a generated interface code, so the stable boundary is model code,
     * provider model name and interface template rather than interface code.
     */
    private const FIXED_MODEL_PROFILES_BY_TASK = [
        'fashion_try_on' => [
            'model_code' => 'builtin_image',
            'model_name' => 'gpt-image-2',
            'template_code' => 'duomi_image2',
        ],
        'model_background' => [
            'model_code' => 'builtin_image',
            'model_name' => 'gpt-image-2',
            'template_code' => 'duomi_image2',
        ],
        'pose_variation' => [
            'model_code' => 'builtin_image',
            'model_name' => 'gpt-image-2',
            'template_code' => 'duomi_image2',
        ],
    ];

    public static function supports(array $model, string $sceneType, string $taskType): bool
    {
        $taskType = strtolower(trim($taskType));
        $sceneType = self::canonicalSceneType($sceneType, $taskType);
        $modelType = strtolower(trim((string)($model['model_type'] ?? '')));
        $capabilities = self::capabilities($model['capabilities'] ?? []);

        $requiredModelCode = self::requiredModelCode($sceneType, $taskType);
        if ($requiredModelCode !== '') {
            return trim((string)($model['code'] ?? '')) === $requiredModelCode;
        }

        if ($taskType === 'background_remove') {
            return in_array($modelType, ['image', 'multimodal'], true)
                && in_array('background_removal', $capabilities, true);
        }

        if ($sceneType === 'analysis') {
            if ($taskType === 'viral_prompt_clone') {
                return in_array('prompt_reverse', $capabilities, true);
            }
            $canReadImages = in_array($modelType, ['vision', 'multimodal'], true);
            return $canReadImages
                && self::hasAny($capabilities, ['analysis', 'image_analysis']);
        }

        if ($sceneType === 'copywriting') {
            return in_array($modelType, ['text', 'multimodal'], true)
                && self::hasAny($capabilities, ['text', 'copywriting']);
        }

        if ($sceneType === 'video') {
            if (!in_array($modelType, ['video', 'multimodal'], true)
                || !in_array('video_generation', $capabilities, true)) {
                return false;
            }
            return $taskType !== 'viral_video_remix'
                || in_array('reference_video', $capabilities, true);
        }

        if ($sceneType === 'image') {
            if (!in_array($modelType, ['image', 'multimodal'], true)) {
                return false;
            }
            if (in_array($taskType, self::IMAGE_EDIT_TASKS, true)) {
                return in_array('image_edit', $capabilities, true)
                    && !in_array('background_removal', $capabilities, true);
            }
            return in_array('image_generation', $capabilities, true);
        }

        return false;
    }

    /**
     * Analysis, copywriting, the dedicated background-removal operation and
     * program-owned fashion tools expose neither a fallback model nor a
     * customer model switcher.
     */
    public static function isSingleModelScene(string $sceneType, string $taskType): bool
    {
        $taskType = strtolower(trim($taskType));
        $sceneType = self::canonicalSceneType($sceneType, $taskType);
        return $taskType === 'background_remove'
            || self::requiredModelCode($sceneType, $taskType) !== ''
            || in_array($sceneType, ['analysis', 'copywriting'], true);
    }

    public static function requiredModelCode(string $sceneType, string $taskType): string
    {
        $taskType = strtolower(trim($taskType));
        $sceneType = self::canonicalSceneType($sceneType, $taskType);
        if ($sceneType !== 'image') {
            return '';
        }
        return (string)(self::FIXED_MODEL_PROFILES_BY_TASK[$taskType]['model_code'] ?? '');
    }

    public static function matchesFixedModelProfile(
        array $model,
        array $interface,
        string $sceneType,
        string $taskType
    ): bool {
        $taskType = strtolower(trim($taskType));
        $sceneType = self::canonicalSceneType($sceneType, $taskType);
        $profile = $sceneType === 'image'
            ? (self::FIXED_MODEL_PROFILES_BY_TASK[$taskType] ?? [])
            : [];
        if (!$profile) {
            return true;
        }
        return trim((string)($model['code'] ?? '')) === (string)$profile['model_code']
            && trim((string)($model['model_name'] ?? '')) === (string)$profile['model_name']
            && trim((string)($interface['template_code'] ?? '')) === (string)$profile['template_code'];
    }

    public static function canonicalSceneType(string $sceneType, string $taskType): string
    {
        $taskType = strtolower(trim($taskType));
        return self::SCENE_TYPES_BY_TASK[$taskType] ?? strtolower(trim($sceneType));
    }

    public static function requirementLabel(string $sceneType, string $taskType): string
    {
        $taskType = strtolower(trim($taskType));
        $sceneType = self::canonicalSceneType($sceneType, $taskType);
        if (self::requiredModelCode($sceneType, $taskType) !== '') return '内置多米 Image2';
        if ($taskType === 'background_remove') return '背景移除';
        if ($taskType === 'viral_prompt_clone') return '提示词反推';
        if ($sceneType === 'analysis') return '视觉分析';
        if ($sceneType === 'copywriting') return '文本生成';
        if ($sceneType === 'video') {
            return $taskType === 'viral_video_remix' ? '参考视频生成' : '视频生成';
        }
        if ($sceneType === 'image' && in_array($taskType, self::IMAGE_EDIT_TASKS, true)) {
            return '图片编辑';
        }
        return $sceneType === 'image' ? '图片生成' : '未支持能力';
    }

    private static function capabilities($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) return [];
        return array_values(array_unique(array_filter(array_map(
            static fn($item): string => strtolower(trim((string)$item)),
            $value
        ), static fn(string $item): bool => $item !== '')));
    }

    private static function hasAny(array $values, array $expected): bool
    {
        return (bool)array_intersect($values, $expected);
    }
}
