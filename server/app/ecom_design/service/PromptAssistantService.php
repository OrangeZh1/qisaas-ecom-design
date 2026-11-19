<?php
namespace app\ecom_design\service;

use app\ecom_design\service\provider\ProviderAdapterFactory;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class PromptAssistantService
{
    public const SCENE_PROMPT_POLISH = 'prompt_polish';
    public const SCENE_VIRAL_PROMPT_CLONE = 'viral_prompt_clone';
    public const DEFAULT_TEXT_MODEL = 'deepseek-v4-flash';
    public const DEFAULT_MULTIMODAL_MODEL = 'glm-4.6v';

    public static function polish(int $tenantId, int $userId, array $params): array
    {
        self::assertUser($tenantId, $userId);
        $prompt = self::limitText($params['prompt'] ?? '', 4000);
        $productName = self::limitText($params['product_name'] ?? '', 200);
        $productDesc = self::limitText($params['product_desc'] ?? '', 2000);
        if ($prompt === '' && $productName === '' && $productDesc === '') {
            throw new RuntimeException('请先填写提示词或商品信息');
        }

        $guard = self::acquireUsageGuard(
            $tenantId,
            $userId,
            self::SCENE_PROMPT_POLISH,
            self::limitText($params['_client_ip'] ?? '', 128)
        );
        $credits = 0;
        $requestNo = '';
        $debited = false;
        try {
            $resource = self::resolveResource(
                $tenantId,
                self::SCENE_PROMPT_POLISH,
                self::limitText($params['model_code'] ?? '', 64)
            );
            $credits = self::sceneCredits($resource['scene']);
            $requestNo = self::requestNo($tenantId, $userId, self::SCENE_PROMPT_POLISH);
            CreditService::consume(
                $tenantId,
                $userId,
                $credits,
                self::SCENE_PROMPT_POLISH,
                'prompt_assistant',
                $requestNo
            );
            $debited = $credits > 0;

            $context = self::promptContext($params, $prompt, $productName, $productDesc);
            $submitParams = ['temperature' => 0.7, 'max_tokens' => 1800];
            if (self::supportsThinkingOption($resource)) {
                $submitParams['thinking'] = ['type' => 'disabled'];
            }
            $result = self::submit($resource, [
                'system_prompt' => self::polishSystemPrompt(),
                'prompt' => $context,
                'params' => $submitParams,
            ], '提示词润色');

            return [
                'content' => self::limitText($result, 6000),
                'scene_code' => self::SCENE_PROMPT_POLISH,
                'model_code' => (string)$resource['model']['code'],
                'model_name' => (string)$resource['model']['name'],
                'interface_code' => (string)$resource['interface']['code'],
                'credits_cost' => $credits,
                'credits_remaining' => CreditService::account($tenantId, $userId)['balance'],
                'request_no' => $requestNo,
            ];
        } catch (\Throwable $e) {
            self::refundOnFailure($tenantId, $userId, $credits, self::SCENE_PROMPT_POLISH, $requestNo, $debited);
            throw $e;
        } finally {
            self::releaseUsageGuard($guard);
        }
    }

    public static function viralClone(int $tenantId, int $userId, array $params): array
    {
        self::assertUser($tenantId, $userId);
        $rawImages = self::normalizeImages($params['images'] ?? $params['source_images'] ?? []);
        if (!$rawImages) {
            throw new RuntimeException('请上传要复刻的参考图片');
        }
        $requirement = self::limitText($params['requirement'] ?? '', 800);
        $guard = self::acquireUsageGuard(
            $tenantId,
            $userId,
            self::SCENE_VIRAL_PROMPT_CLONE,
            self::limitText($params['_client_ip'] ?? '', 128)
        );
        $credits = 0;
        $requestNo = '';
        $debited = false;
        $images = [];
        try {
            $verifiedImageParams = SourceAssetGuard::providerParams(
                ['source_images' => $rawImages],
                $tenantId,
                $userId
            );
            $images = (array)($verifiedImageParams['source_images'] ?? []);
            $resource = self::resolveResource(
                $tenantId,
                self::SCENE_VIRAL_PROMPT_CLONE,
                self::limitText($params['model_code'] ?? '', 64)
            );
            $credits = self::sceneCredits($resource['scene']);
            $requestNo = self::requestNo($tenantId, $userId, self::SCENE_VIRAL_PROMPT_CLONE);
            CreditService::consume(
                $tenantId,
                $userId,
                $credits,
                self::SCENE_VIRAL_PROMPT_CLONE,
                'prompt_assistant',
                $requestNo
            );
            $debited = $credits > 0;

            $prompt = '请根据参考图片反推出可直接用于 AI 生图的中文提示词。'
                . ($requirement !== '' ? "\n补充要求：" . $requirement : '');
            $submitParams = $verifiedImageParams + [
                'temperature' => 0.35,
                'max_tokens' => 2400,
            ];
            if (self::supportsThinkingOption($resource)) {
                $submitParams['thinking'] = ['type' => 'disabled'];
            }
            $result = self::submit($resource, [
                'system_prompt' => self::viralCloneSystemPrompt(),
                'prompt' => $prompt,
                'params' => $submitParams,
            ], '爆款复刻');

            return [
                'prompt' => self::limitText($result, 6000),
                'images' => $images,
                'requirement' => $requirement,
                'scene_code' => self::SCENE_VIRAL_PROMPT_CLONE,
                'model_code' => (string)$resource['model']['code'],
                'model_name' => (string)$resource['model']['name'],
                'interface_code' => (string)$resource['interface']['code'],
                'credits_cost' => $credits,
                'credits_remaining' => CreditService::account($tenantId, $userId)['balance'],
                'request_no' => $requestNo,
            ];
        } catch (\Throwable $e) {
            self::refundOnFailure($tenantId, $userId, $credits, self::SCENE_VIRAL_PROMPT_CLONE, $requestNo, $debited);
            throw $e;
        } finally {
            self::releaseUsageGuard($guard);
        }
    }

    private static function assertUser(int $tenantId, int $userId): void
    {
        if ($tenantId <= 0) throw new RuntimeException('租户不存在');
        if ($userId <= 0) throw new RuntimeException('请先登录');
    }

    private static function resolveResource(
        int $tenantId,
        string $sceneCode,
        string $requestedModelCode
    ): array {
        $scene = self::activeRow('ed_ai_scene_assignment', 'code', $sceneCode, $tenantId);
        if (!$scene) {
            throw new RuntimeException('提示词助手场景不存在或已停用');
        }

        $sceneModelCode = trim((string)($scene['model_code'] ?? ''));
        if ($sceneModelCode === '') {
            throw new RuntimeException('提示词助手场景尚未配置主模型');
        }
        self::assertFixedModelRequest($requestedModelCode, $sceneModelCode);

        $model = self::activeRow('ed_ai_model', 'code', $sceneModelCode, $tenantId);
        if (!$model) {
            throw new RuntimeException('提示词助手场景主模型不存在或已停用');
        }
        if (!self::modelSupportsScene($model, $sceneCode)) {
            throw new RuntimeException($sceneCode === self::SCENE_PROMPT_POLISH
                ? '提示词润色主模型缺少明确的 text/copywriting 能力'
                : '爆款复刻主模型缺少 prompt_reverse 提示词反推能力');
        }

        $interface = self::activeRow(
            'ed_ai_interface',
            'code',
            (string)($model['interface_code'] ?? ''),
            $tenantId,
            false
        );
        if (!$interface) throw new RuntimeException('助手模型接口不存在或已停用');
        AiInterfaceResourceService::assertConfigured($interface, $tenantId);
        AiInterfaceResourceService::assertModelCompatible($interface, $model);
        $extra = self::decodeObject($interface['extra_config'] ?? '');
        if (($extra['submit_mode'] ?? 'sync') !== 'sync') {
            throw new RuntimeException('提示词助手仅支持同步文字/多模态接口');
        }
        return ['scene' => $scene, 'model' => $model, 'interface' => $interface];
    }

    private static function assertFixedModelRequest(string $requestedModelCode, string $sceneModelCode): void
    {
        $requestedModelCode = trim($requestedModelCode);
        if ($requestedModelCode !== '' && $requestedModelCode !== $sceneModelCode) {
            throw new RuntimeException('当前提示词助手场景固定使用管理员配置的主模型，不能切换模型');
        }
    }

    private static function modelSupportsScene(array $model, string $sceneCode): bool
    {
        $modelType = strtolower(trim((string)($model['model_type'] ?? '')));
        $capabilities = array_values(array_unique(array_filter(array_map(
            static fn($item): string => strtolower(trim((string)$item)),
            self::decodeObject($model['capabilities'] ?? [])
        ), static fn(string $item): bool => $item !== '')));

        if ($sceneCode === self::SCENE_PROMPT_POLISH) {
            return in_array($modelType, ['text', 'multimodal'], true)
                && (in_array('text', $capabilities, true)
                    || in_array('copywriting', $capabilities, true));
        }
        if ($sceneCode === self::SCENE_VIRAL_PROMPT_CLONE) {
            return SceneModelCapabilityService::supports(
                $model,
                'analysis',
                self::SCENE_VIRAL_PROMPT_CLONE
            );
        }
        return false;
    }

    private static function activeRow(
        string $table,
        string $field,
        string $value,
        int $tenantId,
        bool $allowSystemFallback = true
    ): array {
        if ($value === '') return [];
        $row = Db::name($table)
            ->whereIn('tenant_id', $allowSystemFallback ? array_values(array_unique([0, $tenantId])) : [$tenantId])
            ->where($field, $value)
            ->where('delete_time', 0)
            ->order(['tenant_id' => 'desc', 'id' => 'desc'])
            ->find();
        return is_array($row) && intval($row['status'] ?? 0) === 1 ? $row : [];
    }

    private static function supportsThinkingOption(array $resource): bool
    {
        return in_array(
            (string)($resource['interface']['template_code'] ?? ''),
            ['deepseek_chat', 'zhipu_glm'],
            true
        );
    }

    private static function sceneCredits(array $scene): int
    {
        $extra = self::decodeObject($scene['extra_config'] ?? '');
        $rule = self::decodeObject($extra['credit_rule'] ?? []);
        return max(0, (int)ceil(floatval($rule['base_credits'] ?? 1)));
    }

    private static function requestNo(int $tenantId, int $userId, string $sceneCode): string
    {
        return 'PA-' . strtoupper(substr(hash('sha256', implode('|', [
            $tenantId,
            $userId,
            $sceneCode,
            microtime(true),
            bin2hex(random_bytes(16)),
        ])), 0, 40));
    }

    private static function refundOnFailure(
        int $tenantId,
        int $userId,
        int $credits,
        string $sceneCode,
        string $requestNo,
        bool $debited
    ): void {
        if (!$debited || $credits <= 0 || $requestNo === '') return;
        try {
            CreditRefundQueueService::enqueueAndProcess(
                $tenantId,
                $userId,
                $credits,
                $sceneCode,
                'prompt_assistant',
                $requestNo,
                '提示词助手调用失败，退回积分'
            );
        } catch (\Throwable $refundError) {
            Log::error('Prompt assistant credit refund queue failed: ' . $refundError->getMessage());
        }
    }

    private static function acquireUsageGuard(
        int $tenantId,
        int $userId,
        string $sceneCode,
        string $clientIp
    ): array {
        $lockName = 'ed_prompt_busy_' . substr(hash('sha256', implode('|', [
            $tenantId,
            $userId,
            $sceneCode,
        ])), 0, 40);
        if (!self::acquireNamedLock($lockName)) {
            throw new RuntimeException('当前提示词助手请求仍在处理中，请勿重复提交');
        }

        try {
            $minute = date('YmdHi');
            $limits = [
                ['ecom_design:prompt_rate:user:' . $tenantId . ':' . $userId . ':' . $sceneCode . ':' . $minute, 8],
            ];
            if ($clientIp !== '') {
                $limits[] = [
                    'ecom_design:prompt_rate:ip:' . hash('sha256', $tenantId . '|' . $clientIp . '|' . $sceneCode . '|' . $minute),
                    30,
                ];
            }
            foreach ($limits as [$key, $limit]) {
                $rateLock = 'ed_prompt_rate_' . substr(hash('sha256', $key), 0, 40);
                if (!self::acquireNamedLock($rateLock, 1)) {
                    throw new RuntimeException('提示词助手调用过于频繁，请稍后再试');
                }
                try {
                    if (!Cache::has($key)) Cache::set($key, 0, 90);
                    $count = Cache::inc($key);
                    if ($count === false) {
                        $count = intval(Cache::get($key, 0)) + 1;
                        Cache::set($key, $count, 90);
                    }
                } finally {
                    self::releaseNamedLock($rateLock);
                }
                if ($count > $limit) {
                    throw new RuntimeException('提示词助手调用过于频繁，请稍后再试');
                }
            }
            return ['lock_name' => $lockName];
        } catch (\Throwable $e) {
            self::releaseNamedLock($lockName);
            throw $e;
        }
    }

    private static function releaseUsageGuard(array $guard): void
    {
        self::releaseNamedLock((string)($guard['lock_name'] ?? ''));
    }

    private static function acquireNamedLock(string $name, int $timeout = 0): bool
    {
        if ($name === '') return false;
        $rows = Db::query('SELECT GET_LOCK(?, ?) AS `acquired`', [substr($name, 0, 64), max(0, $timeout)]);
        return intval($rows[0]['acquired'] ?? 0) === 1;
    }

    private static function releaseNamedLock(string $name): void
    {
        if ($name === '') return;
        try {
            Db::query('SELECT RELEASE_LOCK(?) AS `released`', [substr($name, 0, 64)]);
        } catch (\Throwable $e) {
            Log::warning('Prompt assistant named lock release failed: ' . $e->getMessage());
        }
    }

    private static function submit(array $resource, array $context, string $label): string
    {
        $model = $resource['model'];
        $context['model_name'] = (string)($model['model_name'] ?? '');
        $context['model_type'] = (string)($model['model_type'] ?? '');
        $result = ProviderAdapterFactory::make($resource['interface'])->submit($context);
        $status = (string)($result['status'] ?? 'failed');
        if ($status !== 'succeeded') {
            $message = trim((string)($result['error']['message'] ?? ''));
            if ($status === 'processing') $message = '接口返回异步任务，当前提示词助手需要同步结果';
            throw new RuntimeException($message !== '' ? $message : $label . '失败，请稍后再试');
        }
        $text = self::extractText((array)($result['outputs'] ?? []));
        if ($text === '') throw new RuntimeException($label . '无结果');
        return $text;
    }

    private static function extractText(array $outputs): string
    {
        foreach ($outputs as $output) {
            if (!is_array($output)) continue;
            if (($output['type'] ?? '') === 'text') {
                $text = self::stripMarkdownFence((string)($output['text'] ?? ''));
                if ($text !== '') return $text;
            }
            if (($output['type'] ?? '') === 'json' && isset($output['data'])) {
                $data = $output['data'];
                if (is_array($data)) {
                    foreach (['prompt', 'content', 'text'] as $key) {
                        $text = self::stripMarkdownFence((string)($data[$key] ?? ''));
                        if ($text !== '') return $text;
                    }
                }
            }
        }
        return '';
    }

    private static function normalizeImages($images): array
    {
        if (!is_array($images)) $images = [$images];
        $result = [];
        foreach ($images as $image) {
            if (is_array($image)) $image = $image['url'] ?? $image['path'] ?? $image['uri'] ?? '';
            $image = trim((string)$image);
            if ($image === '' || strlen($image) > 4096 || str_starts_with(strtolower($image), 'data:')) continue;
            if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $image) && !preg_match('#^https?://#i', $image)) continue;
            if (!in_array($image, $result, true)) $result[] = $image;
            if (count($result) >= 3) break;
        }
        return $result;
    }

    private static function promptContext(
        array $params,
        string $prompt,
        string $productName,
        string $productDesc
    ): string {
        $lines = [];
        if ($prompt !== '') $lines[] = '原始提示词：' . $prompt;
        if ($productName !== '') $lines[] = '商品名称：' . $productName;
        if ($productDesc !== '') $lines[] = '商品信息：' . $productDesc;
        foreach ([
            'platform_code' => '投放平台',
            'industry_code' => '商品行业',
            'material_type' => '物料类型',
            'ratio' => '画面比例',
        ] as $key => $label) {
            $value = self::limitText($params[$key] ?? '', 100);
            if ($value !== '') $lines[] = $label . '：' . $value;
        }
        return implode("\n", $lines);
    }

    private static function polishSystemPrompt(): string
    {
        return '你是专业电商 AI 绘图提示词润色助手。保留用户核心意图和真实商品信息，补全主体、使用场景、构图、镜头、光影、色彩、材质、细节、平台适配与画面比例，使结果可直接用于图像生成。不得虚构用户未提供的参数、认证、销量、品牌背书或功效，不得加入 Logo、水印和侵权元素。只输出润色后的中文提示词，不要解释，不要标题，不要 Markdown。';
    }

    private static function viralCloneSystemPrompt(): string
    {
        return '你是专业电商爆款视觉拆解与 AI 绘图提示词反推助手。先观察参考图的商品主体、卖点层级、构图、留白、镜头、光线、材质、色彩、背景、文字区域与营销节奏，再输出一段可直接用于图像生成的中文提示词。只复用通用版式、构图、风格和营销表达，不复制参考图的 Logo、水印、品牌专属文案、人物肖像或其他受保护元素；不要虚构图片中不存在的核心主体。只输出提示词本身，不要解释，不要 Markdown。';
    }

    private static function limitText($value, int $max): string
    {
        $value = trim((string)$value);
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    private static function stripMarkdownFence(string $text): string
    {
        $text = trim($text);
        if (preg_match('/^```(?:json|text)?\s*(.*?)\s*```$/isu', $text, $matches)) {
            return trim((string)$matches[1]);
        }
        return $text;
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) return $value;
        $decoded = json_decode((string)$value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
