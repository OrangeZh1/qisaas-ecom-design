<?php
namespace app\ecom_design\service\provider;

use app\ecom_design\service\OutboundUrlGuard;
use app\ecom_design\service\BackgroundRemovalService;
use RuntimeException;

class GenericProviderAdapter implements ProviderAdapterInterface
{
    private const MAX_INLINE_IMAGE_BYTES = 20 * 1024 * 1024;
    private const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    private array $interface;
    private array $extra;
    /** 最后一次实际请求 URL 中的 query 值，仅用于错误与 trace 脱敏。 */
    private array $requestUrlSecrets = [];

    public function __construct(array $interface)
    {
        $this->interface = $interface;
        $decoded = json_decode((string)($interface['extra_config'] ?? ''), true);
        $this->extra = is_array($decoded) ? $decoded : [];
    }

    public function submit(array $context): array
    {
        $protocol = strtolower((string)($this->extra['protocol'] ?? 'openai'));
        try {
            $params = is_array($context['params'] ?? null) ? $context['params'] : [];
            $url = $this->submitEndpoint($params, $context);
            if ($url === '') {
                return self::failed('interface_not_configured', 'AI 接口地址未配置', false);
            }
            $body = $this->buildSubmitBody($protocol, $context);
            if (!empty($context['callback_url']) && !empty($this->extra['callback_parameter'])) {
                $body[(string)$this->extra['callback_parameter']] = $context['callback_url'];
            }
            $idempotencyKey = trim((string)($context['idempotency_key'] ?? ''));
            $response = $this->request(
                'POST',
                $url,
                $body,
                $idempotencyKey !== '' ? ['Idempotency-Key' => $idempotencyKey] : []
            );
            return $this->normalize($response, $context);
        } catch (RuntimeException $e) {
            $message = $this->safeProviderMessage($e->getMessage());
            if (str_starts_with($message, '[retryable]')) {
                return self::failed('transport_error', substr($message, 11), true);
            }
            if (str_starts_with($message, '[nonretryable]')) {
                return self::failed('provider_request_invalid', substr($message, 14), false);
            }
            return self::failed('submission_unknown', $message, false);
        }
    }

    /**
     * 同一接口的多个独立图片子任务使用 curl_multi 同时提交。返回值保留输入键，
     * 让上层可以按稳定图片序号落库、计费和单独重试。
     */
    public function submitBatch(array $contexts): array
    {
        $protocol = strtolower((string)($this->extra['protocol'] ?? 'openai'));
        $prepared = [];
        $results = [];
        foreach ($contexts as $index => $context) {
            try {
                if (!is_array($context)) throw new RuntimeException('[nonretryable]批量提交上下文无效');
                $params = is_array($context['params'] ?? null) ? $context['params'] : [];
                $url = $this->submitEndpoint($params, $context);
                if ($url === '') {
                    $results[$index] = self::failed('interface_not_configured', 'AI 接口地址未配置', false);
                    continue;
                }
                $body = $this->buildSubmitBody($protocol, $context);
                if (!empty($context['callback_url']) && !empty($this->extra['callback_parameter'])) {
                    $body[(string)$this->extra['callback_parameter']] = $context['callback_url'];
                }
                $idempotencyKey = trim((string)($context['idempotency_key'] ?? ''));
                $prepared[$index] = $this->prepareRequest(
                    'POST',
                    $url,
                    $body,
                    $idempotencyKey !== '' ? ['Idempotency-Key' => $idempotencyKey] : []
                );
                $prepared[$index]['context'] = $context;
            } catch (\Throwable $e) {
                $results[$index] = $this->submissionFailure(
                    $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)
                );
            }
        }
        if (!$prepared) {
            ksort($results, SORT_NUMERIC);
            return $results;
        }

        $multi = curl_multi_init();
        if ($multi === false) {
            foreach ($prepared as $index => $request) {
                curl_close($request['handle']);
                $results[$index] = self::failed('transport_error', '无法初始化并发供应商请求', true);
            }
            ksort($results, SORT_NUMERIC);
            return $results;
        }
        $attached = [];
        try {
            foreach ($prepared as $index => $request) {
                $added = curl_multi_add_handle($multi, $request['handle']);
                if ($added !== CURLM_OK) {
                    $results[$index] = self::failed('transport_error', '无法加入并发供应商请求', true);
                    continue;
                }
                $attached[$index] = true;
            }
            $running = null;
            do {
                do {
                    $status = curl_multi_exec($multi, $running);
                } while ($status === CURLM_CALL_MULTI_PERFORM);
                if ($status !== CURLM_OK) break;
                if ($running > 0) {
                    $selected = curl_multi_select($multi, 1.0);
                    if ($selected === -1) usleep(10_000);
                }
            } while ($running > 0);

            foreach ($prepared as $index => $request) {
                if (!isset($attached[$index])) continue;
                try {
                    $response = $this->finishRequest($request, $status === CURLM_OK);
                    $results[$index] = $this->normalize($response, $request['context']);
                } catch (\Throwable $e) {
                    $results[$index] = $this->submissionFailure(
                        $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)
                    );
                }
            }
        } finally {
            foreach ($prepared as $index => $request) {
                if (isset($attached[$index])) curl_multi_remove_handle($multi, $request['handle']);
                curl_close($request['handle']);
            }
            curl_multi_close($multi);
        }
        ksort($results, SORT_NUMERIC);
        return $results;
    }

    private function submissionFailure(RuntimeException $error): array
    {
        $message = $this->safeProviderMessage($error->getMessage());
        if (str_starts_with($message, '[retryable]')) {
            return self::failed('transport_error', substr($message, 11), true);
        }
        if (str_starts_with($message, '[nonretryable]')) {
            return self::failed('provider_request_invalid', substr($message, 14), false);
        }
        return self::failed('submission_unknown', $message, false);
    }

    public function query(string $externalTaskId, array $context = []): array
    {
        $url = trim((string)($this->extra['query_api_url'] ?? ''));
        if ($url === '') {
            return self::failed('query_not_configured', '异步接口未配置查询地址', false);
        }
        $url = str_contains($url, '{task_id}')
            ? str_replace('{task_id}', rawurlencode($externalTaskId), $url)
            : rtrim($url, '/') . '/' . rawurlencode($externalTaskId);
        try {
            return $this->normalize($this->request('GET', $url), $context);
        } catch (RuntimeException $e) {
            $message = $this->safeProviderMessage($e->getMessage());
            if (str_starts_with($message, '[nonretryable]')) {
                return self::failed('provider_query_invalid', substr($message, 14), false);
            }
            return self::failed('transport_error', str_replace('[retryable]', '', $message), true);
        }
    }

    public function parseCallback(array $payload, array $headers = [], array $context = []): array
    {
        return $this->normalize($payload, $context);
    }

    public function verifyCallback(string $rawBody, array $headers = []): bool
    {
        $secret = trim((string)($this->extra['callback_secret'] ?? ''));
        if ($secret === '') {
            return true;
        }
        $signature = trim((string)($headers['x-signature'] ?? $headers['x-callback-signature'] ?? ''));
        return $signature !== '' && hash_equals(hash_hmac('sha256', $rawBody, $secret), preg_replace('/^sha256=/i', '', $signature));
    }

    public function cancel(string $externalTaskId): bool
    {
        $url = trim((string)($this->extra['cancel_api_url'] ?? ''));
        if ($url === '' || $externalTaskId === '') {
            return false;
        }
        $url = str_replace('{task_id}', rawurlencode($externalTaskId), $url);
        try {
            return $this->cancellationAccepted(
                $this->request('POST', $url, ['task_id' => $externalTaskId])
            );
        } catch (RuntimeException) {
            return false;
        }
    }

    private function cancellationAccepted(array $response): bool
    {
        if (isset($response['error']) && $response['error'] !== '' && $response['error'] !== null && $response['error'] !== []) {
            return false;
        }
        $status = strtolower(trim((string)($response['status'] ?? $response['state'] ?? $response['data']['status'] ?? '')));
        if (in_array($status, ['cancelled', 'canceled', 'terminated'], true)) return true;
        return array_key_exists('success', $response)
            && filter_var($response['success'], FILTER_VALIDATE_BOOL) === true;
    }

    /**
     * 是否使用编辑端点只看已通过租户素材守卫的实际图片输入；客户端 model_type/mode
     * 不能把纯文本请求导向编辑地址，也不能把图生图伪装成低成本纯文本请求。
     */
    private function submitEndpoint(array $params, array $context = []): string
    {
        $baseUrl = trim((string)($this->interface['base_url'] ?? ''));
        $editUrl = trim((string)($this->extra['edit_api_url'] ?? ''));
        if (strtolower(trim((string)($this->interface['template_code'] ?? ''))) === 'aliyun_wan_image') {
            $defaultWanUrl = 'https://dashscope.aliyuncs.com/api/v1/services/aigc/image-generation/generation';
            // 新版 Workspace 专属域名和客户网关均属于管理员明确配置，必须原样
            // 保留。只有仍使用内置 2.6 默认地址时，才按精确模型切换官方路径。
            if ($baseUrl !== $defaultWanUrl) {
                return $baseUrl;
            }
            $model = strtolower(trim((string)($context['model_name'] ?? '')));
            if ($model === 'wan2.6-t2i') {
                return $baseUrl;
            }
            if ($model === 'wan2.5-t2i-preview') {
                return str_replace('/image-generation/generation', '/text2image/image-synthesis', $baseUrl);
            }
            throw new RuntimeException('[nonretryable]Wan 模型没有已核验的异步创建地址');
        }
        return $this->sourceImages($params) && $editUrl !== '' ? $editUrl : $baseUrl;
    }

    private function buildSubmitBody(string $protocol, array $context): array
    {
        $model = (string)($context['model_name'] ?? '');
        $prompt = (string)($context['prompt'] ?? '');
        $params = is_array($context['params'] ?? null) ? $context['params'] : [];
        $images = $this->sourceImages($params);
        $videos = $this->sourceVideos($params);
        $ratio = (string)($params['ratio'] ?? '');
        $size = (string)($params['size'] ?? $params['resolution'] ?? '');
        $quality = (string)($params['quality'] ?? '');
        $duration = intval($params['duration'] ?? 0);

        // 仅使用服务端已校验的策略快照和通过素材归属检查的 URL。每个子任务只发一张。
        $policy = $context['provider_policy'] ?? [];
        if (isset($policy['tt26_reference_params'])) {
            $reference = $policy['reference_images'] ?? [];
            if (!is_array($policy['tt26_reference_params'])
                || $model !== 'tt-image-2.6' || ($context['model_type'] ?? '') !== 'image'
                || $protocol !== 'openai' || ($this->interface['template_code'] ?? '') !== 'custom_openai'
                || ($reference['provider_field'] ?? '') !== 'params.images'
                || empty($reference['supported']) || $videos
                || (!$images && !isset($policy['detail_slice']))
                || count($images) !== (int)($policy['reference_image_count'] ?? 0)
                || count($images) > (int)($reference['max_count'] ?? 0)
                || (int)($params['count'] ?? 1) !== 1 || (int)($params['generate_count'] ?? 1) !== 1) {
                throw new RuntimeException('[nonretryable]参考图与本次任务参数不一致');
            }
            $media = array_intersect_key($policy['tt26_reference_params'], array_flip(['aspect_ratio', 'resolution', 'quality', 'size']));
            $media['n'] = 1;
            if ($images) $media['images'] = $images;
            return ['model' => $model, 'prompt' => $prompt, 'params' => $media];
        }

        if ($protocol === BackgroundRemovalService::TEMPLATE_CODE) {
            return BackgroundRemovalService::providerPayload($params);
        }

        if (strtolower(trim((string)($this->interface['template_code'] ?? ''))) === 'duomi_image2') {
            $body = [
                'model' => $model,
                'prompt' => $prompt,
            ];
            if ($size !== '') $body['size'] = $size;
            if ($quality !== '') $body['quality'] = $quality;
            // 多米 gpt-image-2 官方协议字段为 image：单图可传字符串，多图传数组。
            // 统一传数组可保持顺序，并避免 image_urls 被供应商静默忽略。
            if ($images) $body['image'] = $images;
            return $body;
        }

        if ($protocol === 'dashscope_image') {
            if ($images) {
                throw new RuntimeException('[nonretryable]当前 Wan 文生图官方接口不接受参考图输入');
            }
            $count = intval($params['count'] ?? $params['generate_count'] ?? 1);
            if ($count < 1 || $count > 4) {
                throw new RuntimeException('[nonretryable]Wan 单次生成数量只支持 1-4 张');
            }
            $wanSize = preg_replace('/^(\d+)x(\d+)$/i', '$1*$2', $size) ?: $size;
            $parameters = array_filter([
                'n' => $count,
                'size' => $wanSize,
                'watermark' => false,
            ], static fn($value): bool => $value !== '');
            if ($model === 'wan2.6-t2i') {
                return [
                    'model' => $model,
                    'input' => [
                        'messages' => [[
                            'role' => 'user',
                            'content' => [['text' => $prompt]],
                        ]],
                    ],
                    'parameters' => $parameters,
                ];
            }
            if ($model === 'wan2.5-t2i-preview') {
                return [
                    'model' => $model,
                    'input' => ['prompt' => $prompt],
                    'parameters' => $parameters,
                ];
            }
            throw new RuntimeException('[nonretryable]Wan 模型请求协议尚未核验');
        }
        if ($protocol === 'volcengine_image') {
            if (strtolower(trim((string)($this->interface['template_code'] ?? ''))) === 'volcengine_seedream_image'
                && !in_array($model, ['doubao-seedream-5-0-260128', 'doubao-seedream-4-5-251128'], true)) {
                throw new RuntimeException('[nonretryable]Seedream 模型 ID 尚未通过官方文档核验');
            }
            $count = intval($params['count'] ?? $params['generate_count'] ?? 1);
            if ($count !== 1) {
                throw new RuntimeException('[nonretryable]Seedream 当前官方创建接口单次只返回一组结果，不能发送 n');
            }
            $body = ['model' => $model, 'prompt' => $prompt, 'response_format' => 'url', 'watermark' => false];
            if ($size !== '') $body['size'] = $size;
            if ($images) $body['image'] = count($images) === 1 ? $images[0] : $images;
            return $body;
        }
        if ($protocol === 'seedance') {
            $videoMode = strtolower((string)($params['video_mode'] ?? 'text_to_video'));
            $videoCapability = $this->videoReferenceVideoCapability($context);
            $this->assertVideoReferenceMode(
                $videoMode,
                $images,
                $videos,
                $this->videoReferenceCapability($context),
                $videoCapability
            );
            $content = [['type' => 'text', 'text' => $prompt]];
            $role = in_array($videoMode, ['image_to_video', 'i2v'], true) ? 'first_frame' : 'reference_image';
            foreach ($images as $image) $content[] = ['type' => 'image_url', 'image_url' => ['url' => $image], 'role' => $role];
            if ($videos) {
                if ((string)($videoCapability['provider_field'] ?? '') !== 'content.video_url') {
                    throw new RuntimeException('[nonretryable]参考视频能力快照的供应商字段不受 Seedance 适配器支持');
                }
                $videoRole = trim((string)($videoCapability['provider_role'] ?? ''));
                if ($videoRole === '') {
                    throw new RuntimeException('[nonretryable]参考视频能力快照缺少供应商角色');
                }
                foreach ($videos as $video) {
                    $content[] = ['type' => 'video_url', 'video_url' => ['url' => $video], 'role' => $videoRole];
                }
            }
            return ['model' => $model, 'content' => $content, 'ratio' => $ratio ?: '16:9', 'duration' => $duration ?: 5, 'resolution' => $quality ?: ($size ?: '720p'), 'generate_audio' => true, 'watermark' => false];
        }
        if ($videos) {
            throw new RuntimeException('[nonretryable]当前供应商适配器未实现已计费的参考视频协议');
        }
        if ($protocol === 'dashscope_video') {
            $videoMode = strtolower((string)($params['video_mode'] ?? 'text_to_video'));
            $suffix = in_array($videoMode, ['image_to_video', 'i2v'], true) ? 'i2v' : (in_array($videoMode, ['reference_to_video', 'r2v'], true) ? 'r2v' : 't2v');
            $this->assertVideoReferenceMode($videoMode, $images, [], $this->videoReferenceCapability($context), []);
            if (strtolower(trim((string)($this->interface['template_code'] ?? ''))) === 'aliyun_happyhorse_t2v') {
                if (!in_array($model, ['happyhorse-1.1', 'happyhorse-1.0'], true)) {
                    throw new RuntimeException('[nonretryable]HappyHorse 模型 ID 尚未通过官方文档核验');
                }
                $model .= '-' . $suffix;
            }
            $input = ['prompt' => $prompt];
            if ($images && $suffix !== 't2v') {
                $mediaType = $suffix === 'i2v' ? 'first_frame' : 'reference_image';
                $input['media'] = array_map(fn($url) => ['type' => $mediaType, 'url' => $url], $images);
            }
            $resolution = $quality ?: $size;
            if (preg_match('/^(480|720|1080)p$/i', $resolution, $matches)) {
                $resolution = $matches[1] . 'P';
            }
            $parameters = [
                'duration' => $duration ?: null,
                'resolution' => $resolution,
                'watermark' => false,
            ];
            // HappyHorse i2v 官方明确按首帧比例输出，不接受 ratio 字段。
            if ($suffix !== 'i2v') {
                $parameters['ratio'] = $ratio;
            }
            return [
                'model' => $model,
                'input' => $input,
                'parameters' => array_filter($parameters, static fn($value): bool => $value !== '' && $value !== null),
            ];
        }
        if ($protocol === 'banana') {
            $body = ['model' => $model, 'prompt' => $prompt];
            if ($ratio !== '') $body['aspect_ratio'] = $ratio;
            if ($size !== '') $body['image_size'] = strtoupper($size);
            if ($images) $body['image_urls'] = $images;
            return $body;
        }
        if ($protocol === 'duomi_midjourney') {
            if ($images) {
                throw new RuntimeException('[nonretryable]多米 Midjourney 文档只接受 image_id，当前 URL 素材不能擅自转换');
            }
            if ($ratio !== '' && !preg_match('/(?:^|\s)--ar\s+\d+\s*:\s*\d+(?:\s|$)/i', $prompt)) {
                $prompt = trim($prompt . ' --ar ' . $ratio);
            }
            return ['action' => 'generate', 'prompt' => $prompt];
        }
        if ($protocol === 'duomi_video') {
            $videoMode = strtolower((string)($params['video_mode'] ?? 'text_to_video'));
            $this->assertVideoReferenceMode($videoMode, $images, [], $this->videoReferenceCapability($context), []);
            $isGrok = str_starts_with(strtolower($model), 'grok');
            // Guard 的已计费快照同时保存 quality 与 resolution；兼容只保留
            // resolution 的旧安全快照，但绝不改写其实际取值。
            if ($quality === '') $quality = (string)($params['resolution'] ?? '');
            if ($ratio === '' || $duration < 1 || $quality === '') {
                throw new RuntimeException('[nonretryable]视频请求缺少已核验的比例、清晰度或时长');
            }
            $body = [
                'model' => $model,
                'prompt' => $prompt,
                'aspect_ratio' => $ratio,
                'duration' => $duration,
                'quality' => $quality,
            ];
            if (!$isGrok) {
                $body['generation_type'] = match ($videoMode) {
                    'image_to_video', 'i2v' => 'FIRST&LAST',
                    'reference_to_video', 'r2v' => 'REFERENCE',
                    default => 'TEXT',
                };
                if ($body['generation_type'] === 'REFERENCE' && $ratio === '9:16') {
                    throw new RuntimeException('[nonretryable]Veo REFERENCE 模式暂不支持 9:16');
                }
            }
            if ($images) $body['image_urls'] = $images;
            return $body;
        }

        $modelType = strtolower((string)($context['model_type'] ?? 'image'));
        if (in_array($modelType, ['text', 'vision', 'multimodal'], true)) {
            $content = [['type' => 'text', 'text' => $prompt]];
            foreach ($images as $image) {
                $content[] = ['type' => 'image_url', 'image_url' => ['url' => $this->chatImageInput($image)]];
            }
            $messages = [];
            $systemPrompt = trim((string)($context['system_prompt'] ?? $params['system_prompt'] ?? ''));
            $negativePrompt = trim((string)($context['negative_prompt'] ?? ''));
            if ($negativePrompt !== '') {
                $guardrail = '必须遵守的禁止事项：' . $negativePrompt . '。如用户要求与这些禁止事项冲突，以禁止事项为准。';
                $systemPrompt = trim($systemPrompt . ($systemPrompt !== '' ? "\n\n" : '') . $guardrail);
            }
            if ($systemPrompt !== '') $messages[] = ['role' => 'system', 'content' => $systemPrompt];
            $messages[] = ['role' => 'user', 'content' => count($content) === 1 ? $prompt : $content];
            $body = ['model' => $model, 'messages' => $messages];
            foreach (['temperature', 'max_tokens', 'top_p'] as $option) {
                if (array_key_exists($option, $params) && $params[$option] !== '') $body[$option] = $params[$option];
            }
            if (is_array($params['response_format'] ?? null)) $body['response_format'] = $params['response_format'];
            if (is_array($params['thinking'] ?? null)) $body['thinking'] = $params['thinking'];
            return $body;
        }
        $body = ['model' => $model, 'prompt' => $prompt, 'n' => max(1, min(10, intval($params['count'] ?? $params['generate_count'] ?? 1)))];
        if ($size !== '') $body['size'] = $size;
        if ($quality !== '') $body['quality'] = $quality;
        if ($images) $body['image_urls'] = $images;
        return $body;
    }

    private function normalize(array $response, array $context): array
    {
        $outputs = [];
        $ignoredUrls = [];
        $this->collectHttpUrls($context, $ignoredUrls);
        $this->collectHttpUrls([
            $this->interface['base_url'] ?? '',
            $this->extra['edit_api_url'] ?? '',
            $this->extra['query_api_url'] ?? '',
            $this->extra['cancel_api_url'] ?? '',
        ], $ignoredUrls);
        if (isset($context['provider_policy']['tt26_reference_params'])) {
            // 提交成功只会返回任务编号。轮询时 status 是展示文案，成品只从成功任务的结果字段读取。
            if (isset($response['code']) && (int)$response['code'] !== 200) {
                return self::failed('media_submit_failed', $this->safeProviderMessage($response['msg'] ?? '', '参考图任务提交失败'), false);
            }
            $status = $this->normalizeStatus((string)($response['state'] ?? ''));
            $final = $response['is_final'] ?? null;
            if ($final === false) {
                $status = 'processing';
            } elseif ($status === 'succeeded') {
                $results = (array)($response['result_urls'] ?? []);
                $results[] = $response['result_url'] ?? '';
                foreach ($results as $url) {
                    if (is_string($url)) $this->collectOutputs($url, $outputs, 'result_url', $ignoredUrls);
                }
                if (!$outputs) return self::failed('media_output_missing', '参考图任务缺少有效的生成结果', false);
            } elseif ($final === true) {
                $status = 'failed';
            }
        } else {
            $this->collectOutputs($response, $outputs, '', $ignoredUrls);
            $status = $this->normalizeStatus((string)($response['output']['task_status'] ?? $response['task_status'] ?? $response['status'] ?? $response['state'] ?? $response['data']['status'] ?? $response['data']['state'] ?? ''));
        }
        $externalId = trim((string)($response['output']['task_id'] ?? $response['task_id'] ?? $response['id'] ?? $response['data']['task_id'] ?? $response['data']['id'] ?? ''));
        $errorDetails = $this->providerErrorDetails($response);
        $message = $this->safeProviderMessage(
            $errorDetails['message'],
            '供应商任务失败'
        );
        if ($outputs && $status !== 'failed') $status = 'succeeded';
        if ($status === '') $status = $externalId !== '' ? 'processing' : ($outputs ? 'succeeded' : 'failed');
        $outputLimit = max(1, min(10, intval($context['params']['generate_count'] ?? $context['params']['count'] ?? 1)));
        $normalizedOutputs = array_map(
            fn(array $output): array => $this->sanitizeNormalizedOutput($output),
            array_slice(array_values($this->uniqueOutputs($outputs)), 0, $outputLimit)
        );
        return [
            'status' => $status,
            'external_task_id' => $externalId,
            'progress' => $status === 'succeeded' ? 100 : max(0, min(99, intval($response['progress'] ?? $response['output']['progress'] ?? $response['data']['progress'] ?? 0))),
            'outputs' => $normalizedOutputs,
            'usage' => is_array($response['usage'] ?? null) ? $this->redact($response['usage']) : [],
            'error' => $status === 'failed' ? ['code' => $this->safeProviderCode($errorDetails['code']), 'message' => $message, 'retryable' => $this->isTemporaryProviderFailure($errorDetails['code'], $message)] : null,
            'raw' => $this->redact($response),
        ];
    }

    /** 文本/JSON 输出会进入业务结果；媒体定位字段则必须保留到安全落盘完成。 */
    private function sanitizeNormalizedOutput(array $output): array
    {
        $type = strtolower(trim((string)($output['type'] ?? '')));
        if ($type === 'text' && isset($output['text'])) {
            $output['text'] = $this->redactProviderText((string)$output['text']);
        } elseif ($type === 'json' && is_array($output['data'] ?? null)) {
            $output['data'] = $this->redact($output['data']);
        }
        return $output;
    }

    private function collectOutputs($value, array &$outputs, string $key, array $ignoredUrls): void
    {
        if (is_string($value)) {
            $text = trim($value);
            if ($text === '') return;
            if (preg_match('/(?:^|_)(?:input|source|reference|request|callback|thumb|thumbnail|poster|cover)(?:_|$)/i', $key)) return;
            if (preg_match('#^https?://#i', $text) && preg_match('/(url|image|video|file|output|result)/i', $key)) {
                $fingerprint = $this->urlFingerprint($text);
                if ($fingerprint !== '' && isset($ignoredUrls[$fingerprint])) return;
                $type = preg_match('/video/i', $key) || preg_match('/\.(mp4|webm|mov|m4v)(\?|$)/i', $text) ? 'video' : 'image';
                $outputs[] = ['type' => $type, 'url' => $text];
            }
            return;
        }
        if (!is_array($value)) return;
        if (preg_match('/(?:^|_)(?:input|source|reference|request|callback)(?:_|$)/i', $key)) return;
        if (isset($value['b64_json']) || isset($value['base64'])) {
            $b64 = (string)($value['b64_json'] ?? $value['base64']);
            if ($b64 !== '') $outputs[] = ['type' => 'image', 'base64' => $b64];
        }
        foreach ($value as $childKey => $child) $this->collectOutputs($child, $outputs, (string)$childKey, $ignoredUrls);
        $text = $value['message']['content'] ?? $value['text'] ?? $value['output_text'] ?? '';
        $text = is_scalar($text) ? (string)$text : '';
        if ($text !== '' && !preg_match('#^https?://#i', $text)) {
            $decoded = json_decode($text, true);
            $outputs[] = $decoded !== null ? ['type' => 'json', 'data' => $decoded] : ['type' => 'text', 'text' => $text];
        }
    }

    /**
     * 收集请求上下文中的完整 HTTP(S) URL，供应商原样回显这些地址时不能把它们误判为生成结果。
     */
    private function collectHttpUrls($value, array &$fingerprints): void
    {
        if (is_string($value)) {
            $fingerprint = $this->urlFingerprint($value);
            if ($fingerprint !== '') $fingerprints[$fingerprint] = true;
            return;
        }
        if (!is_array($value)) return;
        foreach ($value as $item) $this->collectHttpUrls($item, $fingerprints);
    }

    private function urlFingerprint(string $url): string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) return '';
        $parts = parse_url($url);
        if ($parts === false) return '';
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') return '';
        $port = intval($parts['port'] ?? 0);
        $authority = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
        if ($port > 0 && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            $authority .= ':' . $port;
        }
        $path = (string)($parts['path'] ?? '/');
        if ($path === '') $path = '/';
        $path = preg_replace_callback('/%[0-9a-f]{2}/i', static fn(array $match): string => strtoupper($match[0]), $path) ?? $path;
        $query = array_key_exists('query', $parts) ? '?' . (string)$parts['query'] : '';
        return hash('sha256', $scheme . '://' . $authority . $path . $query);
    }

    private function uniqueOutputs(array $outputs): array
    {
        $result = [];
        foreach ($outputs as $output) {
            $key = hash('sha256', json_encode($output, JSON_UNESCAPED_SLASHES));
            $result[$key] = $output;
        }
        return $result;
    }

    private function normalizeStatus(string $status): string
    {
        $status = strtolower(trim($status));
        $protocol = strtolower(trim((string)($this->extra['protocol'] ?? '')));
        // 多米 Banana 与 Midjourney 文档都把数字 2 定义为失败；通用异步协议
        // 中的 2 仍可能表示处理中，必须按接口协议解释，不能全局硬编码。
        if ($status === '2' && in_array($protocol, ['banana', 'duomi_midjourney'], true)) {
            return 'failed';
        }
        if (in_array($status, ['succeeded','success','completed','complete','done','3'], true)) return 'succeeded';
        if (in_array($status, ['failed','fail','error','canceled','cancelled','4'], true)) return 'failed';
        if (in_array($status, ['running','processing','in_progress','2'], true)) return 'processing';
        if (in_array($status, ['pending','queued','created','submitted','0','1'], true)) return 'processing';
        return '';
    }

    private function sourceImages(array $params): array
    {
        $values = [];
        foreach (['source_images', 'images'] as $key) {
            $items = $params[$key] ?? [];
            if (!is_array($items)) $items = $items !== '' && $items !== null ? [$items] : [];
            array_push($values, ...$items);
        }
        foreach (['source_image', 'file_url'] as $key) {
            if (($params[$key] ?? '') !== '' && ($params[$key] ?? null) !== null) {
                $values[] = $params[$key];
            }
        }
        foreach ((array)($params['sources'] ?? []) as $source) if (is_array($source) && !empty($source['file_url'])) $values[] = $source['file_url'];
        if ($values && empty($params['_source_assets_verified'])) {
            throw new RuntimeException('[nonretryable]素材未通过租户与文件归属校验');
        }
        $normalized = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                throw new RuntimeException('[nonretryable]素材参数格式无效');
            }
            $value = trim((string)$value);
            if ($value !== '') $normalized[$value] = true;
        }
        return array_keys($normalized);
    }

    private function sourceVideos(array $params): array
    {
        $values = $params['source_videos'] ?? [];
        if (!is_array($values)) $values = $values !== '' && $values !== null ? [$values] : [];
        if (($params['source_video'] ?? '') !== '' && ($params['source_video'] ?? null) !== null) {
            $values[] = $params['source_video'];
        }
        if ($values && empty($params['_source_assets_verified'])) {
            throw new RuntimeException('[nonretryable]参考视频未通过租户与文件归属校验');
        }
        $normalized = [];
        foreach ($values as $value) {
            if (!is_scalar($value)) throw new RuntimeException('[nonretryable]参考视频参数格式无效');
            $value = trim((string)$value);
            if ($value !== '') $normalized[$value] = true;
        }
        return array_keys($normalized);
    }

    /** 只读取 Worker 已复核的计费策略，不在适配器内另维护模型参考图上限。 */
    private function videoReferenceCapability(array $context): array
    {
        $policy = is_array($context['provider_policy'] ?? null) ? $context['provider_policy'] : [];
        return is_array($policy['reference_images'] ?? null) ? $policy['reference_images'] : [];
    }

    /** 参考视频协议只读取 Worker 已复核的能力快照。 */
    private function videoReferenceVideoCapability(array $context): array
    {
        $policy = is_array($context['provider_policy'] ?? null) ? $context['provider_policy'] : [];
        return is_array($policy['reference_videos'] ?? null) ? $policy['reference_videos'] : [];
    }

    /** 防止适配器在携图时仍静默提交 text-to-video，或悄悄截断超量参考图。 */
    private function assertVideoReferenceMode(
        string $mode,
        array $images,
        array $videos,
        array $imageCapability,
        array $videoCapability
    ): void
    {
        $mode = strtolower(trim($mode));
        $textMode = in_array($mode, ['', 'text_to_video', 't2v'], true);
        $imageMode = in_array($mode, ['image_to_video', 'i2v'], true);
        $referenceMode = in_array($mode, ['reference_to_video', 'r2v'], true);
        if (!$textMode && !$imageMode && !$referenceMode) {
            throw new RuntimeException('[nonretryable]视频生成方式不受供应商适配器支持');
        }
        $imageCount = count($images);
        $videoCount = count($videos);
        if ($textMode && ($imageCount > 0 || $videoCount > 0)) {
            throw new RuntimeException('[nonretryable]携带参考素材的视频任务不能按文生视频提交');
        }
        if (($imageMode || $referenceMode) && $imageCount + $videoCount < 1) {
            throw new RuntimeException('[nonretryable]视频生成任务缺少参考素材');
        }
        if ($imageMode && ($imageCount !== 1 || $videoCount !== 0)) {
            throw new RuntimeException('[nonretryable]图生视频仅允许一张首帧参考图');
        }
        if ($videoCount > 0 && !$referenceMode) {
            throw new RuntimeException('[nonretryable]参考视频只能按参考生视频方式提交');
        }
        if ($imageCount > 0) {
            $supported = !empty($imageCapability['supported']);
            $multiple = $supported && !empty($imageCapability['multiple']);
            $declaredMax = max(0, intval($imageCapability['max_count'] ?? 0));
            $effectiveMax = $supported ? ($multiple ? $declaredMax : min(1, $declaredMax)) : 0;
            if ($effectiveMax < 1) {
                throw new RuntimeException('[nonretryable]任务缺少已计费的参考图模型能力快照');
            }
            if ($imageCount > $effectiveMax) {
                throw new RuntimeException('[nonretryable]参考图数量超过已计费模型能力上限');
            }
        }
        if ($videoCount > 0) {
            $supported = !empty($videoCapability['supported']);
            $effectiveMax = $supported ? max(0, intval($videoCapability['max_count'] ?? 0)) : 0;
            if ($effectiveMax < 1) {
                throw new RuntimeException('[nonretryable]任务缺少已计费的参考视频模型能力快照');
            }
            if ($videoCount > $effectiveMax) {
                throw new RuntimeException('[nonretryable]参考视频数量超过已计费模型能力上限');
            }
        }
    }

    private function chatImageInput(string $image): string
    {
        $image = trim($image);
        if ($image === '') {
            throw new RuntimeException('[nonretryable]图片输入不能为空');
        }
        if (preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $image)) {
            return $image;
        }

        $path = $this->localImagePath($image);
        if ($path === '') {
            if ($this->isLocalImageReference($image)) {
                throw new RuntimeException('[nonretryable]本地上传图片不存在或不可读取，请重新上传');
            }
            if (!preg_match('#^https?://#i', $image)) {
                throw new RuntimeException('[nonretryable]图片地址必须是公网 HTTP(S) URL 或本地上传文件');
            }
            return $image;
        }

        $size = filesize($path);
        if ($size === false || $size <= 0) {
            throw new RuntimeException('[nonretryable]本地上传图片为空，请重新上传');
        }
        if ($size > self::MAX_INLINE_IMAGE_BYTES) {
            throw new RuntimeException('[nonretryable]本地上传图片超过 20MB，无法提交视觉模型');
        }
        $imageInfo = @getimagesize($path);
        $mime = strtolower(trim((string)($imageInfo['mime'] ?? '')));
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new RuntimeException('[nonretryable]本地上传文件不是受支持的 JPG、PNG、WEBP 或 GIF 图片');
        }
        $contents = file_get_contents($path);
        if ($contents === false || $contents === '') {
            throw new RuntimeException('[nonretryable]本地上传图片读取失败，请重新上传');
        }
        $base64 = base64_encode($contents);

        // 智谱 GLM-4.6V 的模型文档使用原始 Base64；其他 OpenAI 兼容接口使用 Data URL。
        return (string)($this->interface['template_code'] ?? '') === 'zhipu_glm'
            ? $base64
            : 'data:' . $mime . ';base64,' . $base64;
    }

    private function localImagePath(string $image): string
    {
        if (!$this->isLocalImageReference($image) || str_contains($image, "\0")) {
            return '';
        }
        $path = (string)(parse_url($image, PHP_URL_PATH) ?: $image);
        $path = rawurldecode(str_replace('\\', '/', $path));
        if ($path === '' || str_starts_with($path, '//') || preg_match('/^[a-zA-Z]:/', $path)
            || preg_match('#(^|/)\.\.(/|$)#', $path)) {
            return '';
        }

        $root = realpath(public_path());
        if ($root === false) {
            return '';
        }
        $candidate = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, ltrim($path, '/')));
        if ($candidate === false || !is_file($candidate) || !$this->pathWithin($candidate, $root)) {
            return '';
        }
        return $candidate;
    }

    private function isLocalImageReference(string $image): bool
    {
        if (!preg_match('#^https?://#i', $image)) {
            return !str_starts_with(strtolower($image), 'data:');
        }
        $host = strtolower(trim((string)(parse_url($image, PHP_URL_HOST) ?: ''), '[]'));
        if ($host === '' || $host === 'localhost' || $host === '::1') {
            return true;
        }
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    private function pathWithin(string $path, string $root): bool
    {
        $normalizedPath = str_replace('\\', '/', $path);
        $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/') . '/';
        if (DIRECTORY_SEPARATOR === '\\') {
            $normalizedPath = strtolower($normalizedPath);
            $normalizedRoot = strtolower($normalizedRoot);
        }
        return str_starts_with($normalizedPath, $normalizedRoot);
    }

    private function request(string $method, string $url, array $body = [], array $requestHeaders = []): array
    {
        $prepared = $this->prepareRequest($method, $url, $body, $requestHeaders);
        try {
            $executed = curl_exec($prepared['handle']);
            return $this->finishRequest($prepared, $executed !== false);
        } finally {
            curl_close($prepared['handle']);
        }
    }

    /** @param array<int|string,array{external_task_id:string,context?:array}> $queries */
    public function queryBatch(array $queries): array
    {
        $template = trim((string)($this->extra['query_api_url'] ?? ''));
        if ($template === '') {
            return array_map(
                static fn(): array => self::failed('query_not_configured', '异步接口未配置查询地址', false),
                $queries
            );
        }
        $prepared = [];
        $results = [];
        foreach ($queries as $index => $query) {
            try {
                $externalId = trim((string)($query['external_task_id'] ?? ''));
                if ($externalId === '') throw new RuntimeException('[nonretryable]异步任务编号为空');
                $url = str_contains($template, '{task_id}')
                    ? str_replace('{task_id}', rawurlencode($externalId), $template)
                    : rtrim($template, '/') . '/' . rawurlencode($externalId);
                $prepared[$index] = $this->prepareRequest('GET', $url);
                $prepared[$index]['context'] = is_array($query['context'] ?? null) ? $query['context'] : [];
            } catch (\Throwable $e) {
                $results[$index] = $this->queryFailure(
                    $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)
                );
            }
        }
        if (!$prepared) return $results;
        $multi = curl_multi_init();
        if ($multi === false) {
            foreach ($prepared as $index => $request) {
                curl_close($request['handle']);
                $results[$index] = self::failed('transport_error', '无法初始化并发供应商查询', true);
            }
            return $results;
        }
        $attached = [];
        try {
            foreach ($prepared as $index => $request) {
                $added = curl_multi_add_handle($multi, $request['handle']);
                if ($added !== CURLM_OK) {
                    $results[$index] = self::failed('transport_error', '无法加入并发供应商查询', true);
                    continue;
                }
                $attached[$index] = true;
            }
            $running = null;
            do {
                do {
                    $status = curl_multi_exec($multi, $running);
                } while ($status === CURLM_CALL_MULTI_PERFORM);
                if ($status !== CURLM_OK) break;
                if ($running > 0) {
                    $selected = curl_multi_select($multi, 1.0);
                    if ($selected === -1) usleep(10_000);
                }
            } while ($running > 0);
            foreach ($prepared as $index => $request) {
                if (!isset($attached[$index])) continue;
                try {
                    $results[$index] = $this->normalize(
                        $this->finishRequest($request, $status === CURLM_OK),
                        $request['context']
                    );
                } catch (\Throwable $e) {
                    $results[$index] = $this->queryFailure(
                        $e instanceof RuntimeException ? $e : new RuntimeException($e->getMessage(), 0, $e)
                    );
                }
            }
        } finally {
            foreach ($prepared as $index => $request) {
                if (isset($attached[$index])) curl_multi_remove_handle($multi, $request['handle']);
                curl_close($request['handle']);
            }
            curl_multi_close($multi);
        }
        ksort($results, SORT_NUMERIC);
        return $results;
    }

    private function queryFailure(RuntimeException $error): array
    {
        $message = $this->safeProviderMessage($error->getMessage());
        if (str_starts_with($message, '[nonretryable]')) {
            return self::failed('provider_query_invalid', substr($message, 14), false);
        }
        return self::failed('transport_error', str_replace('[retryable]', '', $message), true);
    }

    private function prepareRequest(string $method, string $url, array $body = [], array $requestHeaders = []): array
    {
        // 必须基于替换 task_id 后的最终 URL 提取，而不是只看后台保存的模板 URL。
        // query 鉴权参数名允许供应商自定义，因此不能依赖 api_key/token 等字段名猜测。
        $this->requestUrlSecrets = array_values(array_unique(array_merge(
            $this->requestUrlSecrets,
            $this->querySecretsFromUrl($url)
        )));
        // 私有化客户可能对接仅提供 HTTP 的供应商；协议兼容不放宽 SSRF 和 DNS 固定边界。
        $target = OutboundUrlGuard::inspect($url, 'AI 接口', true);
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('[retryable]无法初始化供应商请求');
        }
        $koukoutu = (string)($this->interface['template_code'] ?? '') === BackgroundRemovalService::TEMPLATE_CODE
            && (string)($this->extra['protocol'] ?? '') === BackgroundRemovalService::TEMPLATE_CODE;
        $headers = ['Accept: application/json'];
        $headers[] = $koukoutu
            ? 'Content-Type: application/x-www-form-urlencoded'
            : 'Content-Type: application/json';
        foreach ($requestHeaders as $name => $value) {
            $name = trim((string)$name);
            $value = trim((string)$value);
            if ($name !== 'Idempotency-Key' || !preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $value)) {
                throw new RuntimeException('[nonretryable]供应商幂等请求头无效');
            }
            $headers[] = $name . ': ' . $value;
        }
        $key = trim((string)($this->interface['api_key'] ?? ''));
        if ($key !== '') {
            if ($koukoutu) {
                $headers[] = 'X-API-Key: ' . $key;
            } else {
                $headers[] = 'Authorization: ' . $this->authorizationValue($key);
            }
        }
        if ($method === 'POST' && in_array((string)($this->extra['protocol'] ?? ''), ['dashscope_image', 'dashscope_video'], true)) $headers[] = 'X-DashScope-Async: enable';
        foreach ((array)($this->extra['headers'] ?? []) as $name => $value) {
            $headerName = trim((string)$name);
            $lower = strtolower($headerName);
            if (!preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/", $headerName)
                || in_array($lower, ['authorization', 'proxy-authorization', 'host', 'content-length'], true)
                || ($lower === 'idempotency-key' && $requestHeaders !== [])
                || is_array($value)
                || str_contains((string)$value, "\r")
                || str_contains((string)$value, "\n")) {
                throw new RuntimeException('[nonretryable]自定义请求头包含不安全字段');
            }
            $headers[] = $headerName . ': ' . (string)$value;
        }
        $timeoutSeconds = min(300, max(10, intval($this->interface['timeout'] ?? 60)));
        $state = (object)['raw' => '', 'response_too_large' => false];
        $curlOptions = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RESOLVE => [$target['resolve']],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_WRITEFUNCTION => static function ($curlHandle, string $chunk) use ($state): int {
                if (strlen($state->raw) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $state->response_too_large = true;
                    return 0;
                }
                $state->raw .= $chunk;
                return strlen($chunk);
            },
        ];
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_PROTOCOLS] = defined('CURLPROTO_HTTP')
                ? CURLPROTO_HTTP | CURLPROTO_HTTPS
                : CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            $curlOptions[CURLOPT_REDIR_PROTOCOLS] = defined('CURLPROTO_HTTP')
                ? CURLPROTO_HTTP | CURLPROTO_HTTPS
                : CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $curlOptions);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt(
                $ch,
                CURLOPT_POSTFIELDS,
                $koukoutu
                    ? http_build_query($body, '', '&', PHP_QUERY_RFC3986)
                    : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        }
        return ['handle' => $ch, 'state' => $state, 'koukoutu' => $koukoutu];
    }

    private function finishRequest(array $prepared, bool $executed): array
    {
        $ch = $prepared['handle'] ?? null;
        $state = $prepared['state'] ?? null;
        if (!$ch || !is_object($state)) throw new RuntimeException('[retryable]供应商请求状态无效');
        $http = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        if (!empty($state->response_too_large)) throw new RuntimeException('[nonretryable]供应商响应体超过 8MB 安全上限');
        if (!$executed || $http === 0) throw new RuntimeException($this->transportFailureMessage($errno, $error));
        $raw = (string)($state->raw ?? '');
        $koukoutu = !empty($prepared['koukoutu']);
        $decoded = json_decode($raw, true);
        if ($koukoutu && is_string($decoded) && preg_match('#^https?://#i', trim($decoded))) {
            $decoded = ['status' => 'succeeded', 'result_url' => trim($decoded)];
        } elseif ($koukoutu && !is_array($decoded) && preg_match('#^https?://#i', trim((string)$raw))) {
            $decoded = ['status' => 'succeeded', 'result_url' => trim((string)$raw)];
        } elseif ($koukoutu && is_array($decoded)
            && is_string($decoded['data'] ?? null)
            && preg_match('#^https?://#i', trim((string)$decoded['data']))) {
            $decoded['result_url'] = trim((string)$decoded['data']);
        }
        if (!is_array($decoded)) throw new RuntimeException(($http >= 500 ? '' : '[nonretryable]') . '供应商返回非 JSON 数据');
        $errorDetails = $this->providerErrorDetails($decoded);
        $message = $this->safeProviderMessage($errorDetails['message'], '请求失败');
        if ($http === 429) throw new RuntimeException('[retryable]供应商 HTTP 429：' . $message);
        if ($http >= 500) throw new RuntimeException('供应商 HTTP ' . $http . '，提交结果未知：' . $message);
        if ($http >= 400) throw new RuntimeException('[nonretryable]供应商 HTTP ' . $http . '：' . $message);
        return $decoded;
    }

    /** 多米文档要求直接把令牌放入 Authorization；其余内置协议默认使用 Bearer。 */
    private function authorizationValue(string $key): string
    {
        if (preg_match('/^(Bearer|Basic)\s+/i', $key)) {
            return $key;
        }
        return str_starts_with(strtolower(trim((string)($this->interface['template_code'] ?? ''))), 'duomi_')
            ? $key
            : 'Bearer ' . $key;
    }

    private function transportFailureMessage(int $errno, string $error): string
    {
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            return '供应商连接或响应超时，本次请求结果未知。为避免重复计费，请稍后确认后再重新提交。';
        }
        return '供应商请求结果未知：' . $this->safeProviderMessage($error, '网络错误');
    }

    private function safeProviderMessage($value, string $fallback = '供应商请求失败'): string
    {
        $message = is_scalar($value) ? trim((string)$value) : '';
        if ($message === '') $message = $fallback;

        // 部分聚合接口把真实供应商错误再次 JSON 编码到 error/message 字符串中。
        // 先提取后翻译，避免把整段英文 JSON 暴露给最终用户。
        $decoded = json_decode($message, true);
        if (is_array($decoded)) {
            $details = $this->providerErrorDetails($decoded);
            $message = trim((string)($details['message'] ?? '')) ?: $message;
        }
        $message = $this->friendlyProviderMessage('', $message);

        $message = $this->redactProviderText($message);
        $message = trim((string)(preg_replace('/\s+/', ' ', $message) ?? $message));
        return $message !== '' ? mb_substr($message, 0, 512) : $fallback;
    }

    /** Extract nested provider errors and normalize well-known actionable failures. */
    private function isTemporaryProviderFailure(string $code, string $message): bool
    {
        // 只放行明确的临时故障；未知失败、内容拒绝和参数错误保持不可重试。
        if (in_array(strtolower(trim($code)), ['rate_limit_exceeded', 'server_error', 'service_unavailable', 'overloaded'], true)) {
            return true;
        }
        return in_array(trim($message), [
            '抱歉，系统繁忙，请稍后重试',
            '抱歉，系统忙，请稍后重试',
        ], true);
    }

    private function providerErrorDetails(array $response): array
    {
        $error = $response['error'] ?? null;
        if (is_string($error)) {
            $decoded = json_decode(trim($error), true);
            if (is_array($decoded)) $error = $decoded;
        }
        $nested = is_array($error) ? $error : [];
        if (is_string($nested['error'] ?? null)) {
            $decoded = json_decode(trim((string)$nested['error']), true);
            if (is_array($decoded)) $nested = $decoded + $nested;
        }
        $code = trim((string)(
            $nested['code']
            ?? $nested['type']
            ?? $response['code']
            ?? $response['output']['code']
            ?? 'provider_failed'
        ));
        $message = $nested['message']
            ?? $nested['msg']
            ?? $response['output']['message']
            ?? $response['message']
            ?? $response['msg']
            ?? (is_scalar($error) ? $error : '');
        $message = is_scalar($message) ? trim((string)$message) : '';
        $friendlyFailure = $this->friendlyProviderFailure($code, $message);
        return [
            'code' => $friendlyFailure['code'] !== '' ? $friendlyFailure['code'] : 'provider_failed',
            'message' => $friendlyFailure['message'],
        ];
    }

    private function friendlyProviderMessage(string $code, string $message): string
    {
        return $this->friendlyProviderFailure($code, $message)['message'];
    }

    /** @return array{code:string,message:string} */
    private function friendlyProviderFailure(string $code, string $message): array
    {
        $identity = strtolower($code . ' ' . $message);
        if (str_contains($identity, 'inputimagesensitivecontentdetected.privacyinformation')
            || str_contains($identity, 'input image may contain real person')
            || (str_contains($identity, 'privacyinformation') && str_contains($identity, 'image'))) {
            return [
                'code' => 'input_image_privacy_sensitive',
                'message' => 'Seedance 拒绝了这张参考图：图片疑似包含真人或隐私信息。请改用无人像商品图、降低人物写实程度，或切换为文生视频后重新提交。',
            ];
        }
        if (str_contains($identity, 'inputimagesensitivecontentdetected')) {
            return [
                'code' => 'input_image_sensitive',
                'message' => 'Seedance 拒绝了这张参考图：图片未通过内容安全检查。请更换合规的商品参考图后重新提交。',
            ];
        }
        return ['code' => $code, 'message' => $message];
    }

    /**
     * Redact credential-shaped content even when a provider reflects it in an
     * ordinary response field such as `message` rather than a sensitive key.
     * Empty strings are deliberately preserved for raw snapshot fidelity.
     */
    private function redactProviderText(string $message): string
    {
        $secrets = [
            $this->interface['api_key'] ?? '',
            $this->interface['secret_key'] ?? '',
            $this->extra['callback_secret'] ?? '',
        ];
        // Any custom header may be used as a provider credential even when its
        // name is innocuous (for example X-Partner); redact every header value.
        foreach ((array)($this->extra['headers'] ?? []) as $headerValue) {
            $secrets[] = $headerValue;
        }
        foreach ([
            $this->interface['base_url'] ?? '',
            $this->extra['edit_api_url'] ?? '',
            $this->extra['query_api_url'] ?? '',
            $this->extra['cancel_api_url'] ?? '',
        ] as $endpointUrl) {
            array_push($secrets, ...$this->querySecretsFromUrl((string)$endpointUrl));
        }
        array_push($secrets, ...$this->requestUrlSecrets);
        foreach ($secrets as $secret) {
            if (is_scalar($secret) && strlen((string)$secret) >= 4) {
                $message = str_replace((string)$secret, '***', $message);
            }
        }

        $message = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=:-]{4,}/i', '$1 ***', $message) ?? '';
        $message = preg_replace('/((?:authorization|proxy-authorization|x-api-key|api[-_ ]?key|access[-_ ]?token|secret|token|password|passwd|credential|cookie|session)\s*[:=]\s*)([^\s,;]+)/i', '$1***', $message) ?? '';
        $message = preg_replace('/([?&](?:api_?key|access_?token|token|secret|signature|sig|password)=)[^&\s]+/i', '$1***', $message) ?? '';
        // URL 中任何 query 参数都可能承载鉴权值；保留参数名以便排障，但绝不记录值。
        $message = preg_replace('/([?&][^\s=&?#]+)=([^&#\s]*)/u', '$1=***', $message) ?? '';
        return preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message) ?? '';
    }

    /**
     * 返回 query 值的原始与 URL 解码形式，以覆盖 curl/供应商使用不同编码回显的情况。
     */
    private function querySecretsFromUrl(string $url): array
    {
        $query = parse_url(trim($url), PHP_URL_QUERY);
        if (!is_string($query) || $query === '') return [];
        $secrets = [];
        foreach (preg_split('/[&;]/', $query) ?: [] as $pair) {
            $offset = strpos($pair, '=');
            if ($offset === false) continue;
            $raw = substr($pair, $offset + 1);
            foreach ([$raw, rawurldecode(str_replace('+', ' ', $raw))] as $value) {
                $value = trim((string)$value);
                if ($value !== '') $secrets[$value] = true;
            }
        }
        return array_keys($secrets);
    }

    private function safeProviderCode($value): string
    {
        $code = preg_replace('/[^A-Za-z0-9._:-]+/', '_', trim((string)$value)) ?? '';
        return $code !== '' ? substr($code, 0, 64) : 'provider_failed';
    }

    private function redact(array $value): array
    {
        foreach ($value as $key => &$item) {
            if (preg_match('/key|secret|token|authorization|base64|b64|password|passwd|credential|cookie|session/i', (string)$key)) $item = '***';
            elseif (is_array($item)) $item = $this->redact($item);
            elseif (is_string($item)) {
                $item = $this->redactProviderText($item);
                if (strlen($item) > 65536) $item = substr($item, 0, 65536) . '...[truncated]';
            }
        }
        return $value;
    }

    private static function failed(string $code, string $message, bool $retryable): array
    {
        return ['status' => 'failed', 'external_task_id' => '', 'progress' => 0, 'outputs' => [], 'usage' => [], 'error' => ['code' => $code, 'message' => $message, 'retryable' => $retryable], 'raw' => []];
    }
}
