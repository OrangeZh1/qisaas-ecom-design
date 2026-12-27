<?php
namespace app\api\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\common\model\user\User as FrameworkUser;
use app\ecom_design\model\EdAiModel;
use app\ecom_design\model\EdAiInterface;
use app\ecom_design\model\EdAiSceneAssignment;
use app\ecom_design\model\EdAnalysisResult;
use app\ecom_design\model\EdAnalysisSource;
use app\ecom_design\model\EdAnalysisTask;
use app\ecom_design\model\EdDetailSegment;
use app\ecom_design\model\EdGenerationResult;
use app\ecom_design\model\EdGenerationTask;
use app\ecom_design\model\EdIndustry;
use app\ecom_design\model\EdLanguage;
use app\ecom_design\model\EdMaterialType;
use app\ecom_design\model\EdPcCategory;
use app\ecom_design\model\EdPlatform;
use app\ecom_design\model\EdScoreRule;
use app\ecom_design\model\EdScoreDimension;
use app\ecom_design\model\EdSellingPoint;
use app\ecom_design\model\EdShowcaseCase;
use app\ecom_design\model\EdSkill;
use app\ecom_design\model\EdSkillType;
use app\ecom_design\model\EdSpec;
use app\ecom_design\service\SkillResolverService;
use app\ecom_design\service\AiInterfaceResourceService;
use app\ecom_design\service\AiModelCapabilityService;
use app\ecom_design\service\SceneModelCapabilityService;
use app\ecom_design\service\AiExecutionService;
use app\ecom_design\service\AiExecutionTraceService;
use app\ecom_design\service\DetailPageImageService;
use app\ecom_design\service\TaskBillingService;
use app\ecom_design\service\NotificationService;
use app\ecom_design\service\AuthEmailService;
use app\ecom_design\service\PasswordRecoveryService;
use app\ecom_design\service\PromptAssistantService;
use app\ecom_design\service\SourceAssetGuard;
use app\ecom_design\service\AnalysisScenarioService;
use app\ecom_design\service\BackgroundRemovalService;
use app\ecom_design\service\FashionToolService;
use app\ecom_design\service\ProviderParameterGuard;
use app\ecom_design\service\GenerationReferenceImageService;
use app\ecom_design\service\TaskDeletionService;
use app\ecom_design\service\TenantDefaultDataService;
use app\ecom_design\service\AnalysisWatermarkService;
use app\common\service\ConfigService;
use app\common\service\FileService;
use app\common\service\QiAuthService;
use think\facade\Db;

class AppDataLogic extends BaseLogic
{
    public static function checkAccess(): bool
    {
        $tenantId = self::currentTenantId();
        if ($tenantId <= 0) {
            self::setError('租户不存在');
            return false;
        }

        $tenant = Db::name('tenant')->where('id', $tenantId)->whereNull('delete_time')->find();
        if (empty($tenant)) {
            self::setError('租户不存在');
            return false;
        }

        $app = Db::name('app')->where('code', 'ecom_design')->where('status', 1)->find();
        if (empty($app)) {
            self::setError('应用未安装或已停用');
            return false;
        }

        $installed = Db::name('tenant_app')
            ->where('tenant_id', $tenantId)
            ->where('app_id', intval($app['id']))
            ->count();
        if (!$installed) {
            self::setError('当前租户未授权 AI电商设计');
            return false;
        }

        if (!class_exists(QiAuthService::class) || !method_exists(QiAuthService::class, 'verifyAppCode')) {
            self::setError('中央授权服务未提供应用独立授权校验');
            return false;
        }

        try {
            $verify = (new QiAuthService())->verifyAppCode('ecom_design');
        } catch (\Throwable $e) {
            self::setError('中央授权校验暂不可用，请联系平台管理员');
            return false;
        }
        if (empty($verify['status'])) {
            self::setError((string)($verify['message'] ?? '') ?: 'AI电商设计未获得中央授权');
            return false;
        }
        return true;
    }

    public static function initConfig(): array
    {
        TenantDefaultDataService::ensure(self::currentTenantId());
        $platforms = self::platforms();
        $languages = self::languages();
        $industries = self::industries();
        $materialTypes = self::materialTypes();
        $specs = self::specs();
        $detailSegments = self::detailSegments();
        $sellingPoints = self::sellingPoints();
        $skillTypes = self::skillTypes();
        $skills = self::skills();
        $models = self::aiModels();
        $sceneAssignments = self::sceneAssignments($specs);
        $emailAuthEnabled = boolval(ConfigService::get('login', 'email_auth', config('project.login.email_auth', 1)));
        $registerMode = strtolower(trim((string)ConfigService::get('login', 'register_mode', config('project.login.register_mode', 'direct'))));
        if (!in_array($registerMode, ['direct', 'email', 'sms'], true)) $registerMode = 'direct';
        $emailDeliveryReady = AuthEmailService::isEnabled();
        $passwordRecovery = PasswordRecoveryService::capabilities(self::currentTenantId());
        return [
            'app_code' => 'ecom_design',
            'phase' => 'real_ai_execution',
            'real_ai_enabled' => true,
            'email_auth_enabled' => $emailAuthEnabled,
            'auth_config' => [
                'login_ways' => self::loginWays(ConfigService::get('login', 'login_way', config('project.login.login_way', ['1', '2']))),
                'register_open' => boolval(ConfigService::get('login', 'register_open', config('project.login.register_open', 1))),
                'register_mode' => $registerMode,
                'login_agreement' => boolval(ConfigService::get('login', 'login_agreement', config('project.login.login_agreement', 1))),
                'wechat_auth' => boolval(ConfigService::get('login', 'third_auth', config('project.login.third_auth', 0)))
                    && boolval(ConfigService::get('login', 'wechat_auth', config('project.login.wechat_auth', 0))),
                'login_captcha' => boolval(ConfigService::get('login', 'login_captcha', config('project.login.login_captcha', 0))),
                'register_captcha' => boolval(ConfigService::get('login', 'register_captcha', config('project.login.register_captcha', 0))),
                'register_sms' => boolval(ConfigService::get('login', 'register_sms', config('project.login.register_sms', 0))),
                'email_verification' => $registerMode === 'email',
                'email_delivery_ready' => $emailDeliveryReady,
                'password_recovery_enabled' => $passwordRecovery['password_recovery_enabled'],
                'password_recovery_email_enabled' => $passwordRecovery['password_recovery_email_enabled'],
                'password_recovery_sms_enabled' => $passwordRecovery['password_recovery_sms_enabled'],
            ],
            'agreements' => [
                'service' => [
                    'title' => (string)ConfigService::get('agreement', 'service_title', '用户协议'),
                    'content' => get_file_domain((string)ConfigService::get('agreement', 'service_content', '')),
                ],
                'privacy' => [
                    'title' => (string)ConfigService::get('agreement', 'privacy_title', '隐私政策'),
                    'content' => get_file_domain((string)ConfigService::get('agreement', 'privacy_content', '')),
                ],
            ],
            'stats' => self::publicStats(count($platforms), count($skills)),
            'platforms' => $platforms,
            'languages' => $languages,
            'industries' => $industries,
            'pc_categories' => self::pcCategories(),
            'material_types' => $materialTypes,
            'specs' => $specs,
            'detail_segments' => $detailSegments,
            'selling_points' => $sellingPoints,
            'skill_types' => $skillTypes,
            'skills' => $skills,
            'models' => $models,
            'scene_assignments' => $sceneAssignments,
            'analysis_scenarios' => AnalysisScenarioService::publicList(self::currentTenantId()),
            'score_rules' => self::scoreRules(),
            'analysis_watermark' => AnalysisWatermarkService::publicConfig(self::currentTenantId()),
            'negative_presets' => ['低分辨率', '模糊', '变形', '多余文字', '错误水印', '畸变手指', '杂乱背景'],
        ];
    }

    public static function platformSpecs(array $params = []): array
    {
        $kind = trim((string)($params['kind'] ?? ''));
        $platforms = self::platforms();
        $specs = self::specs($kind);
        return [
            'platforms' => $platforms,
            'specs' => $specs,
            'image_ratios' => array_values(array_filter($specs, fn($row) => $row['kind'] === 'image')),
            'video_ratios' => array_values(array_filter($specs, fn($row) => $row['kind'] === 'video')),
        ];
    }

    private static function loginWays($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        }
        if (!is_array($value)) return [1];
        $ways = array_values(array_unique(array_filter(array_map('intval', $value), static fn(int $way) => in_array($way, [1, 2], true))));
        return $ways ?: [1];
    }

    public static function showcaseLists(array $params = []): array
    {
        return self::showcaseListPage(self::showcaseCases(), $params);
    }

    public static function showcaseDetail(array $params = [])
    {
        $code = trim((string)($params['code'] ?? ''));
        if ($code === '') {
            self::setError('案例编号不能为空');
            return false;
        }

        foreach (self::showcaseCases() as $case) {
            if ((string)$case['code'] === $code) {
                return $case;
            }
        }

        self::setError('案例不存在或已下架');
        return false;
    }

    public static function skillLists(array $params = []): array
    {
        $type = trim((string)($params['type'] ?? $params['skill_type_code'] ?? ''));
        $taskType = trim((string)($params['task_type'] ?? ''));
        $skills = self::skills();
        if ($type !== '') {
            $skills = array_values(array_filter($skills, fn($row) => $row['type'] === $type));
        }
        if ($taskType !== '') {
            $skills = array_values(array_filter($skills, fn($row) => $row['taskType'] === $taskType));
        }
        return [
            'types' => self::skillTypes(),
            'lists' => $skills,
        ];
    }

    public static function polishPrompt(array $params, int $userId = 0)
    {
        try {
            return PromptAssistantService::polish(self::currentTenantId(), $userId, $params);
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function viralPromptClone(array $params, int $userId = 0)
    {
        try {
            return PromptAssistantService::viralClone(self::currentTenantId(), $userId, $params);
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function previewGeneration(array $params)
    {
        try {
            $params = self::prepareGenerationParams($params);
            $tenantId = self::currentTenantId();
            $backgroundRemoval = BackgroundRemovalService::isRequest($params);
            $fashionTool = FashionToolService::isRequest($params);
            if ($backgroundRemoval) {
                $params = BackgroundRemovalService::normalizeCreateParams($params, false);
            } elseif ($fashionTool) {
                $params = FashionToolService::normalizeCreateParams($params, $tenantId, false);
            } elseif (array_key_exists('client_request_id', $params)) {
                throw new \RuntimeException('client_request_id 仅用于支持幂等的 AI 工具任务');
            }
            if (!$backgroundRemoval) {
                $params = GenerationReferenceImageService::canonicalizeParams($params);
            }
            // 预估接口无需读取真实素材；只保留数量与扩展名参与模式、能力和计费解析，
            // 避免未登录请求利用本地路径存在性或图片内容错误形成探测侧信道。
            $params = self::anonymizePreviewReferences($params);
            $skillCode = trim((string)($params['skill_code'] ?? $params['task_type'] ?? ''));
            $resolved = SkillResolverService::resolve($tenantId, $skillCode, $params);
            if (!$resolved['interface_ready']) {
                throw new \RuntimeException('AI 接口尚未配置完整的地址和 API Key');
            }
            AiExecutionService::assertWorkerAvailable();
            $billingUnit = (string)($resolved['billing_unit'] ?? 'task');
            $unitCredits = intval($resolved['unit_credits'] ?? 0);
            $estimatedCredits = intval($resolved['estimated_credits'] ?? 0);
            $quoteText = $billingUnit === 'image' && $unitCredits > 0
                ? $unitCredits . ' 积分/张，本次最多 ' . $estimatedCredits . ' 积分'
                : '本次最多 ' . $estimatedCredits . ' 积分';
            return [
                'skill_code' => (string)$resolved['skill']['code'],
                'scene_code' => (string)$resolved['scene']['code'],
                'scene_name' => (string)$resolved['scene']['name'],
                'model_code' => (string)$resolved['model']['code'],
                'model_name' => (string)$resolved['model']['name'],
                'interface_ready' => boolval($resolved['interface_ready']),
                'estimated_credits' => $estimatedCredits,
                'billing_unit' => $billingUnit,
                'unit_credits' => $unitCredits,
                'message' => '配置校验通过；套餐额度优先，不足时积分兜底（' . $quoteText . '）。',
            ];
        } catch (\Exception $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function createGeneration(array $params, int $userId = 0)
    {
        try {
            $params = self::prepareGenerationParams($params);
            $backgroundRemoval = BackgroundRemovalService::isRequest($params);
            $tenantId = self::currentTenantId();
            $fashionTool = FashionToolService::isRequest($params);
            if ($backgroundRemoval) {
                $params = BackgroundRemovalService::normalizeCreateParams($params);
            } elseif ($fashionTool) {
                $params = FashionToolService::normalizeCreateParams($params, $tenantId);
            } elseif (array_key_exists('client_request_id', $params)) {
                throw new \RuntimeException('client_request_id 仅用于支持幂等的 AI 工具任务');
            }
            if (($backgroundRemoval || $fashionTool) && $userId <= 0) {
                throw new \RuntimeException('请先登录后再创建 AI 工具任务');
            }
            $clientRequestId = ($backgroundRemoval || $fashionTool) ? (string)$params['client_request_id'] : null;
            // Bind the opaque retry key to the normalized business request before
            // SourceAssetGuard imports or decorates any files. This keeps retries
            // stable while preventing the same UUID from authorizing new content.
            $clientRequestFingerprint = $clientRequestId !== null
                ? self::generationRequestFingerprint($params)
                : '';
            if ($clientRequestId !== null) {
                $existingTask = self::findGenerationTaskByClientRequestId($tenantId, $userId, $clientRequestId);
                if ($existingTask) {
                    self::assertGenerationRequestFingerprint($existingTask, $clientRequestFingerprint);
                    return self::formatIdempotentGenerationResult($existingTask);
                }
            }
            $params = SourceAssetGuard::normalizeParams($params, $tenantId, $userId);
            if ($backgroundRemoval) {
                $params = SourceAssetGuard::assertBackgroundRemovalInput($params, $tenantId, $userId);
            } else {
                if ($fashionTool) {
                    $params = FashionToolService::finalizeOwnedParams($params);
                }
                $params = GenerationReferenceImageService::canonicalizeParams($params);
            }
            $now = time();
            $taskNo = self::makeTaskNo('EDG');
            $skillCode = trim((string)($params['skill_code'] ?? $params['task_type'] ?? ''));
            $resolved = SkillResolverService::resolve($tenantId, $skillCode, $params);
            if (!$resolved['interface_ready']) {
                throw new \RuntimeException('AI 接口尚未配置完整的地址和 API Key');
            }
            AiExecutionService::assertWorkerAvailable();
            // request_payload 与任务冗余字段必须使用服务端规范化后的可计费参数，
            // 不能继续保存客户端原始 size/resolution/count 或采样参数。
            $params = $resolved['request_params'];
            $skill = $resolved['skill'];
            $scene = $resolved['scene'];
            $model = $resolved['model'];
            $fallbackModel = $resolved['fallback_model'];
            $interface = $resolved['interface'];
            $payload = self::encodeJson($params);
            $languageCodes = self::encodeJson(self::normalizeList($params['language_codes'] ?? $params['language'] ?? []));
            $segments = self::encodeJson(self::normalizeList($params['detail_segments'] ?? []));
            $points = self::encodeJson(self::normalizeList($params['selling_points'] ?? []));
            $sceneType = trim((string)($scene['scene_type'] ?? 'image'));
            $kind = $sceneType === 'video' ? 'video' : ($sceneType === 'copywriting' ? 'copywriting' : 'image');
            $summary = $resolved['interface_ready']
                ? 'Skill 已解析，等待任务执行器调用模型。'
                : 'Skill 已解析，当前 AiKey 尚未配置完整。';

            $taskData = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_no' => $taskNo,
                'client_request_id' => $clientRequestId,
                'client_request_fingerprint' => $clientRequestFingerprint,
                'skill_code' => (string)$skill['code'],
                'scene_code' => (string)$scene['code'],
                'model_code' => (string)$model['code'],
                'fallback_model_code' => (string)($fallbackModel['code'] ?? ''),
                'interface_code' => (string)$interface['code'],
                'task_type' => trim((string)($skill['task_type'] ?? $scene['task_type'] ?? $skillCode)),
                'material_type' => trim((string)($params['material_type'] ?? $scene['material_type'] ?? 'custom_material')),
                'kind' => $kind,
                'platform_code' => trim((string)($params['platform_code'] ?? $params['platform'] ?? '')),
                'industry_code' => trim((string)($params['industry_code'] ?? $params['industry'] ?? '')),
                'language_codes' => $languageCodes,
                'ratio' => trim((string)($params['ratio'] ?? '1:1')),
                'spec_code' => trim((string)($params['spec_code'] ?? '')),
                // 视频风格没有后台技术配置来源，服务端不接受客户端自定义值。
                'video_style_code' => '',
                'detail_segments' => $segments,
                'selling_points' => $points,
                'generate_count' => max(1, intval($params['generate_count'] ?? $params['count'] ?? 1)),
                'status' => 'queued',
                'progress' => 0,
                'phase' => 'skill_resolved',
                'request_payload' => $payload,
                'execution_snapshot' => self::encodeJson($resolved['snapshot']),
                'estimated_credits' => floatval($resolved['estimated_credits']),
                'quota_status' => 'reserved',
                'result_summary' => $summary,
                'fail_reason' => '',
                'create_time' => $now,
                'update_time' => $now,
            ];
            $creditUnit = strtolower(trim((string)($resolved['snapshot']['credits']['unit'] ?? '')));
            $perImageBilling = $kind === 'image'
                && intval($taskData['generate_count']) > 1
                && $creditUnit === 'image'
                && (
                    DetailPageImageService::isDetailRequest($params)
                    || (string)($resolved['snapshot']['provider_policy']['image_count_mode'] ?? '') === 'serial_single'
                );
            try {
                $task = Db::transaction(function () use ($tenantId, $userId, $taskData, $taskNo, $clientRequestId, $perImageBilling) {
                    // Insert the idempotency owner before reserving quota. A concurrent
                    // request blocks on the unique key and fails before it can reserve
                    // or bill a second time; a reservation failure rolls this row back.
                    if ($clientRequestId !== null) {
                        $task = EdGenerationTask::create($taskData);
                        $reservation = $perImageBilling
                            ? TaskBillingService::reserveGenerationUnit(intval($task['id']), 0, (string)$taskData['model_code'])
                            : TaskBillingService::reserveWithSnapshot(
                                $tenantId,
                                $userId,
                                (string)$taskData['kind'] === 'video' ? 'video' : 'generation',
                                max(1, intval($taskData['generate_count'])),
                                floatval($taskData['estimated_credits']),
                                'generation',
                                $taskNo,
                                intval($task['id'])
                            );
                        $task->save([
                            'billing_mode' => (string)$reservation['mode'],
                            'quota_package_code' => (string)$reservation['package_code'],
                            'quota_entitlement_revision' => intval($reservation['entitlement_revision']),
                        ]);
                        return $task;
                    }

                    if ($perImageBilling) {
                        // 详情分段及单图协议多图由 Worker 按受控并发拆分提交；创建阶段
                        // 只预占第 1 张，其他图片均在各自供应商提交前独立预占。
                        $task = EdGenerationTask::create($taskData);
                        $reservation = TaskBillingService::reserveGenerationUnit(intval($task['id']), 0, (string)$taskData['model_code']);
                        $task->save([
                            'billing_mode' => (string)$reservation['mode'],
                            'quota_package_code' => (string)$reservation['package_code'],
                            'quota_entitlement_revision' => intval($reservation['entitlement_revision']),
                        ]);
                        return $task;
                    }

                    $reservation = TaskBillingService::reserveWithSnapshot(
                        $tenantId,
                        $userId,
                        (string)$taskData['kind'] === 'video' ? 'video' : 'generation',
                        max(1, intval($taskData['generate_count'])),
                        floatval($taskData['estimated_credits']),
                        'generation',
                        $taskNo
                    );
                    $taskData['billing_mode'] = (string)$reservation['mode'];
                    $taskData['quota_package_code'] = (string)$reservation['package_code'];
                    $taskData['quota_entitlement_revision'] = intval($reservation['entitlement_revision']);
                    return EdGenerationTask::create($taskData);
                });
            } catch (\Throwable $e) {
                // The winning concurrent transaction may have committed while this
                // request waited on the unique index. Return that task instead of
                // surfacing a duplicate-key error or attempting another reservation.
                if ($clientRequestId !== null) {
                    $existingTask = self::findGenerationTaskByClientRequestId($tenantId, $userId, $clientRequestId);
                    if ($existingTask) {
                        self::assertGenerationRequestFingerprint($existingTask, $clientRequestFingerprint);
                        return self::formatIdempotentGenerationResult($existingTask);
                    }
                }
                throw $e;
            }

            try {
                AiExecutionService::enqueue('generation', intval($task['id']));
            } catch (\Throwable $e) {
                EdGenerationTask::where('id', intval($task['id']))->update(['status' => 'failed', 'phase' => 'enqueue_failed', 'fail_reason' => substr($e->getMessage(), 0, 512), 'result_summary' => '任务进入执行队列失败。', 'update_time' => time()]);
                TaskBillingService::settle('generation', intval($task['id']), false);
                // Settlement can promote the task to billing_manual_review. The
                // outbox event is immutable, so enqueue it from the post-settlement
                // row instead of the stale queued model returned by create().
                $terminalTask = Db::name('ed_generation_task')->where('id', intval($task['id']))->find() ?: $task->toArray();
                NotificationService::notifyTask('generation', $terminalTask, 'failed');
                throw $e;
            }

            return [
                'task_id' => intval($task['id']),
                'task_no' => $taskNo,
                'status' => 'queued',
                'progress' => 0,
                'phase' => 'skill_resolved',
                'skill_code' => (string)$skill['code'],
                'scene_code' => (string)$scene['code'],
                'model_code' => (string)$model['code'],
                'interface_code' => (string)$interface['code'],
                'interface_ready' => boolval($resolved['interface_ready']),
                'estimated_credits' => intval($resolved['estimated_credits']),
                'billing_unit' => (string)($resolved['billing_unit'] ?? 'task'),
                'unit_credits' => intval($resolved['unit_credits'] ?? 0),
                'billing_mode' => (string)($task['billing_mode'] ?? 'package'),
                'idempotent_replay' => false,
                'message' => $summary,
            ];
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function createAnalysis(array $params, int $userId = 0)
    {
        try {
            $params = self::normalizeAiRequestParams($params, false);
            $tenantId = self::currentTenantId();
            // 先按用户提交的原始来源校验场景，避免公开 URL 被导入后改写成
            // image_upload，从而绕过仅允许上传素材的分析协议。
            $params = AnalysisScenarioService::normalizeCreateParams($params, $tenantId);
            $submittedSourceType = trim((string)($params['source_type'] ?? ''));
            if (!in_array($submittedSourceType, ['image_upload', 'public_url'], true)) {
                throw new \RuntimeException('分析素材提交类型无效');
            }
            $params['submitted_source_type'] = $submittedSourceType;
            $params = SourceAssetGuard::normalizeParams($params, $tenantId, $userId);
            // 素材归属处理会重建 sources；再次锁定路由、数量并恢复位置角色。
            $params = AnalysisScenarioService::normalizeCreateParams($params, $tenantId);
            $now = time();
            $taskNo = self::makeTaskNo('EDA');
            $skillCode = trim((string)$params['skill_code']);
            try {
                $resolved = SkillResolverService::resolve($tenantId, $skillCode, $params);
            } catch (\RuntimeException $exception) {
                $configurationErrors = [
                    'Skill 不存在或已停用',
                    'Skill 尚未配置可用场景',
                    '场景主模型不存在或已停用',
                    '所选模型不存在或已停用',
                    '所选模型不支持当前场景',
                    '模型接口不存在或已停用',
                    '租户尚未配置独立 AI 接口',
                    'AI 接口已停用',
                    'AI 接口不属于当前运营模式',
                    'AI 接口尚未配置',
                    'API Key',
                    '模型尚未填写服务商模型名称',
                    '模型所属接口尚未选择有效模板',
                    '模型类型不属于接口能力',
                    '不属于接口',
                ];
                foreach ($configurationErrors as $configurationError) {
                    if (str_contains($exception->getMessage(), $configurationError)) {
                        throw new \RuntimeException('请先配置分析 API 后再使用素材分析');
                    }
                }
                throw $exception;
            }
            if (!$resolved['interface_ready']) {
                throw new \RuntimeException('请先配置分析 API 后再使用素材分析');
            }
            AiExecutionService::assertWorkerAvailable();
            $params = $resolved['request_params'];
            $skill = $resolved['skill'];
            $scene = $resolved['scene'];
            AnalysisScenarioService::assertResolved($params, $skill, $scene, $tenantId);
            $model = $resolved['model'];
            $fallbackModel = $resolved['fallback_model'];
            $interface = $resolved['interface'];
            $sources = self::normalizeSources($params);
            $summary = $resolved['interface_ready']
                ? '分析 Skill 已解析，等待任务执行器调用模型。'
                : '分析 Skill 已解析，当前 AiKey 尚未配置完整。';
            $taskData = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'task_no' => $taskNo,
                'skill_code' => (string)$skill['code'],
                'scene_code' => (string)$scene['code'],
                'model_code' => (string)$model['code'],
                'fallback_model_code' => (string)($fallbackModel['code'] ?? ''),
                'interface_code' => (string)$interface['code'],
                'task_type' => trim((string)($skill['task_type'] ?? $scene['task_type'] ?? $skillCode)),
                // 执行素材已收敛为受控 image_upload；历史记录保留用户原始提交类型。
                'source_type' => $submittedSourceType,
                'platform_code' => trim((string)($params['platform_code'] ?? $params['platform'] ?? '')),
                'industry_code' => trim((string)($params['industry_code'] ?? $params['industry'] ?? '')),
                'language_code' => trim((string)($params['language_code'] ?? $params['language'] ?? 'zh')),
                'score_rule_code' => trim((string)$params['score_rule_code']),
                'status' => 'queued',
                'progress' => 0,
                'fail_reason' => '',
                'phase' => 'skill_resolved',
                'request_payload' => self::encodeJson($params),
                'execution_snapshot' => self::encodeJson($resolved['snapshot']),
                'estimated_credits' => floatval($resolved['estimated_credits']),
                'quota_status' => 'reserved',
                'result_summary' => $summary,
                'create_time' => $now,
                'update_time' => $now,
            ];
            $task = Db::transaction(function () use ($tenantId, $userId, $taskData, $sources, $now, $taskNo) {
                $reservation = TaskBillingService::reserveWithSnapshot(
                    $tenantId,
                    $userId,
                    'analysis',
                    1,
                    floatval($taskData['estimated_credits']),
                    'analysis',
                    $taskNo
                );
                $taskData['billing_mode'] = (string)$reservation['mode'];
                $taskData['quota_package_code'] = (string)$reservation['package_code'];
                $taskData['quota_entitlement_revision'] = intval($reservation['entitlement_revision']);
                $task = EdAnalysisTask::create($taskData);
                foreach ($sources as $source) {
                    EdAnalysisSource::create([
                        'tenant_id' => $tenantId,
                        'task_id' => intval($task['id']),
                        'source_type' => $source['source_type'],
                        'source_url' => $source['source_url'],
                        'file_url' => $source['file_url'],
                        'file_name' => $source['file_name'],
                        'mime_type' => '',
                        'width' => 0,
                        'height' => 0,
                        'fetch_status' => 'not_started',
                        'fetch_message' => 'Skill 已解析，等待分析执行器处理素材。',
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                }
                return $task;
            });

            try {
                AiExecutionService::enqueue('analysis', intval($task['id']));
            } catch (\Throwable $e) {
                EdAnalysisTask::where('id', intval($task['id']))->update(['status' => 'failed', 'phase' => 'enqueue_failed', 'fail_reason' => substr($e->getMessage(), 0, 512), 'result_summary' => '任务进入执行队列失败。', 'update_time' => time()]);
                TaskBillingService::settle('analysis', intval($task['id']), false);
                $terminalTask = Db::name('ed_analysis_task')->where('id', intval($task['id']))->find() ?: $task->toArray();
                NotificationService::notifyTask('analysis', $terminalTask, 'failed');
                throw $e;
            }

            return [
                'task_id' => intval($task['id']),
                'task_no' => $taskNo,
                'status' => 'queued',
                'phase' => 'skill_resolved',
                'skill_code' => (string)$skill['code'],
                'task_type' => (string)$params['task_type'],
                'score_rule_code' => (string)$params['score_rule_code'],
                'scene_code' => (string)$scene['code'],
                'model_code' => (string)$model['code'],
                'interface_code' => (string)$interface['code'],
                'interface_ready' => boolval($resolved['interface_ready']),
                'estimated_credits' => floatval($resolved['estimated_credits']),
                'billing_mode' => (string)($task['billing_mode'] ?? 'package'),
                'message' => $summary,
            ];
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function taskLists(array $params, int $userId = 0): array
    {
        $type = trim((string)($params['type'] ?? ''));
        $limit = max(1, min(100, intval($params['page_size'] ?? $params['limit'] ?? 20)));
        $lists = [];

        if ($type === 'generation') {
            return self::generationTaskLists($params, $userId);
        }
        if ($type === 'analysis') {
            return self::analysisTaskLists($params, $userId);
        }
        if ($userId <= 0 || self::currentTenantId() <= 0) {
            return ['lists' => [], 'count' => 0];
        }

        if ($type === '') {
            $query = EdGenerationTask::where('tenant_id', self::currentTenantId())
                ->where('delete_time', 0);
            $query->where('user_id', $userId);
            $rows = $query->order(['id' => 'desc'])->limit($limit)->select()->toArray();
            foreach ($rows as $row) {
                $formatted = self::formatGenerationTask($row);
                $formatted['results'] = self::generationResults(intval($row['id']));
                $lists[] = $formatted;
            }
        }

        if ($type === '' || $type === 'analysis') {
            $query = EdAnalysisTask::where('tenant_id', self::currentTenantId());
            $query->where('user_id', $userId);
            $rows = $query->order(['id' => 'desc'])->limit($limit)->select()->toArray();
            foreach ($rows as $row) {
                $formatted = self::formatAnalysisTask($row);
                $result = EdAnalysisResult::where('tenant_id', self::currentTenantId())
                    ->where('task_id', intval($row['id']))
                    ->where('delete_time', 0)
                    ->findOrEmpty()
                    ->toArray();
                $formatted['result'] = self::formatAnalysisResult($result);
                $lists[] = $formatted;
            }
        }

        usort($lists, fn($a, $b) => strcmp((string)$b['created_at'], (string)$a['created_at']));
        return [
            'lists' => array_slice($lists, 0, $limit),
            'count' => count($lists),
        ];
    }

    private static function generationTaskLists(array $params, int $userId): array
    {
        $tenantId = self::currentTenantId();
        $pageNo = max(1, intval($params['page_no'] ?? $params['page'] ?? 1));
        $pageSize = max(1, min(100, intval($params['page_size'] ?? $params['limit'] ?? 20)));
        $status = self::generationTaskStatusFilter((string)($params['status'] ?? 'all'));
        $taskTypes = self::generationTaskTypesFilter($params['task_types'] ?? $params['task_type'] ?? []);
        $resultType = strtolower(trim((string)($params['result_type'] ?? $params['kind'] ?? '')));
        $kind = in_array($resultType, ['image', 'video', 'copywriting'], true) ? $resultType : '';
        $emptyStats = ['total' => 0, 'succeeded' => 0, 'processing' => 0, 'failed' => 0, 'cancelled' => 0];
        if ($tenantId <= 0 || $userId <= 0) {
            return [
                'lists' => [],
                'count' => 0,
                'page_no' => $pageNo,
                'page_size' => $pageSize,
                'more' => false,
                'stats' => $emptyStats,
            ];
        }

        $countQuery = self::ownedGenerationTaskQuery($tenantId, $userId);
        self::applyGenerationTaskFacetFilters($countQuery, $taskTypes, $kind);
        self::applyGenerationTaskStatusFilter($countQuery, $status);
        $count = intval($countQuery->count());

        $listQuery = self::ownedGenerationTaskQuery($tenantId, $userId);
        self::applyGenerationTaskFacetFilters($listQuery, $taskTypes, $kind);
        self::applyGenerationTaskStatusFilter($listQuery, $status);
        $rows = $listQuery
            ->order(['id' => 'desc'])
            ->limit(($pageNo - 1) * $pageSize, $pageSize)
            ->select()
            ->toArray();

        $lists = [];
        foreach ($rows as $row) {
            $formatted = self::formatGenerationTask($row);
            $formatted['results'] = self::generationResults(intval($row['id']));
            $formatted['result_count'] = count($formatted['results']);
            $lists[] = $formatted;
        }

        $stats = $emptyStats;
        $statsQuery = self::ownedGenerationTaskQuery($tenantId, $userId);
        self::applyGenerationTaskFacetFilters($statsQuery, $taskTypes, $kind);
        $statRows = $statsQuery
            ->field('status,COUNT(*) AS aggregate_count')
            ->group('status')
            ->select()
            ->toArray();
        foreach ($statRows as $row) {
            $rowStatus = strtolower(trim((string)($row['status'] ?? '')));
            $rowCount = intval($row['aggregate_count'] ?? 0);
            $stats['total'] += $rowCount;
            if (in_array($rowStatus, ['success', 'succeeded', 'completed'], true)) {
                $stats['succeeded'] += $rowCount;
            } elseif ($rowStatus === 'failed') {
                $stats['failed'] += $rowCount;
            } elseif ($rowStatus === 'cancelled') {
                $stats['cancelled'] += $rowCount;
            } else {
                $stats['processing'] += $rowCount;
            }
        }

        return [
            'lists' => $lists,
            'count' => $count,
            'page_no' => $pageNo,
            'page_size' => $pageSize,
            'more' => $pageNo * $pageSize < $count,
            'stats' => $stats,
        ];
    }

    private static function ownedGenerationTaskQuery(int $tenantId, int $userId)
    {
        return EdGenerationTask::where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('delete_time', 0);
    }

    private static function analysisTaskLists(array $params, int $userId): array
    {
        $tenantId = self::currentTenantId();
        $pageNo = max(1, intval($params['page_no'] ?? $params['page'] ?? 1));
        $pageSize = max(1, min(50, intval($params['page_size'] ?? $params['limit'] ?? 12)));
        $status = self::generationTaskStatusFilter((string)($params['status'] ?? 'all'));
        $emptyStats = ['total' => 0, 'succeeded' => 0, 'processing' => 0, 'failed' => 0, 'cancelled' => 0];
        if ($tenantId <= 0 || $userId <= 0) {
            return [
                'lists' => [],
                'count' => 0,
                'page_no' => $pageNo,
                'page_size' => $pageSize,
                'more' => false,
                'stats' => $emptyStats,
            ];
        }

        $countQuery = self::ownedAnalysisTaskQuery($tenantId, $userId);
        self::applyGenerationTaskStatusFilter($countQuery, $status);
        $count = intval($countQuery->count());

        $listQuery = self::ownedAnalysisTaskQuery($tenantId, $userId);
        self::applyGenerationTaskStatusFilter($listQuery, $status);
        $rows = $listQuery
            ->order(['id' => 'desc'])
            ->limit(($pageNo - 1) * $pageSize, $pageSize)
            ->select()
            ->toArray();
        $lists = [];
        foreach ($rows as $row) {
            $formatted = self::formatAnalysisTask($row);
            $result = EdAnalysisResult::where('tenant_id', $tenantId)
                ->where('task_id', intval($row['id']))
                ->where('delete_time', 0)
                ->findOrEmpty()
                ->toArray();
            $formatted['result'] = self::formatAnalysisResult($result);
            $lists[] = $formatted;
        }

        $stats = $emptyStats;
        $statRows = self::ownedAnalysisTaskQuery($tenantId, $userId)
            ->field('status,COUNT(*) AS aggregate_count')
            ->group('status')
            ->select()
            ->toArray();
        foreach ($statRows as $row) {
            $rowStatus = strtolower(trim((string)($row['status'] ?? '')));
            $rowCount = intval($row['aggregate_count'] ?? 0);
            $stats['total'] += $rowCount;
            if (in_array($rowStatus, ['success', 'succeeded', 'completed'], true)) {
                $stats['succeeded'] += $rowCount;
            } elseif ($rowStatus === 'failed') {
                $stats['failed'] += $rowCount;
            } elseif ($rowStatus === 'cancelled') {
                $stats['cancelled'] += $rowCount;
            } else {
                $stats['processing'] += $rowCount;
            }
        }

        return [
            'lists' => $lists,
            'count' => $count,
            'page_no' => $pageNo,
            'page_size' => $pageSize,
            'more' => $pageNo * $pageSize < $count,
            'stats' => $stats,
        ];
    }

    private static function ownedAnalysisTaskQuery(int $tenantId, int $userId)
    {
        return EdAnalysisTask::where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('delete_time', 0);
    }

    private static function generationTaskStatusFilter(string $status): string
    {
        $status = strtolower(trim($status));
        if (in_array($status, ['success', 'ready', 'completed'], true)) {
            return 'succeeded';
        }
        if (in_array($status, ['queued', 'submitting', 'persisting', 'pending', 'running'], true)) {
            return 'processing';
        }
        return in_array($status, ['all', 'succeeded', 'processing', 'failed', 'cancelled'], true)
            ? $status
            : 'all';
    }

    private static function applyGenerationTaskStatusFilter($query, string $status): void
    {
        if ($status === 'succeeded') {
            $query->whereIn('status', ['success', 'succeeded', 'completed']);
        } elseif ($status === 'processing') {
            $query->whereIn('status', ['queued', 'submitting', 'processing', 'persisting', 'pending', 'running']);
        } elseif (in_array($status, ['failed', 'cancelled'], true)) {
            $query->where('status', $status);
        }
    }

    private static function generationTaskTypesFilter($value): array
    {
        $values = self::normalizeList($value);
        if (count($values) > 20) throw new \RuntimeException('作品类型筛选数量超过上限');
        foreach ($values as $value) {
            if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/', $value)) throw new \RuntimeException('作品类型筛选参数无效');
        }
        return array_values(array_unique($values));
    }

    private static function applyGenerationTaskFacetFilters($query, array $taskTypes, string $kind): void
    {
        if ($taskTypes) $query->whereIn('task_type', $taskTypes);
        if ($kind !== '') $query->where('kind', $kind);
    }

    public static function taskDetail(array $params, int $userId = 0): array
    {
        if ($userId <= 0 || self::currentTenantId() <= 0) {
            return [];
        }
        $id = intval($params['id'] ?? 0);
        $taskNo = trim((string)($params['task_no'] ?? ''));
        $type = trim((string)($params['type'] ?? ''));
        if ($type === '' || $type === 'generation') {
            $query = EdGenerationTask::where('tenant_id', self::currentTenantId())
                ->where('delete_time', 0);
            $id > 0 ? $query->where('id', $id) : $query->where('task_no', $taskNo);
            $query->where('user_id', $userId);
            $task = $query->findOrEmpty()->toArray();
            if ($task) {
                $task = self::formatGenerationTask($task);
                $task['results'] = self::generationResults(intval($task['id']));
                $trace = AiExecutionTraceService::decorateDetail($task, self::currentTenantId(), 'generation');
                $task['external_task_id'] = trim((string)($trace['external_task_id'] ?? ''));
                return $task;
            }
        }

        $query = EdAnalysisTask::where('tenant_id', self::currentTenantId());
        $id > 0 ? $query->where('id', $id) : $query->where('task_no', $taskNo);
        $query->where('user_id', $userId);
        $task = $query->findOrEmpty()->toArray();
        if (!$task) {
            return [];
        }
        $task = self::formatAnalysisTask($task);
        $task['sources'] = EdAnalysisSource::where('tenant_id', self::currentTenantId())
            ->where('task_id', intval($task['id']))
            ->select()
            ->toArray();
        $result = EdAnalysisResult::where('tenant_id', self::currentTenantId())
            ->where('task_id', intval($task['id']))
            ->where('delete_time', 0)
            ->findOrEmpty()
            ->toArray();
        $task['result'] = self::formatAnalysisResult($result);
        return $task;
    }

    public static function deleteGenerationTask(array $params, int $userId = 0): bool
    {
        $tenantId = self::currentTenantId();
        $id = intval($params['id'] ?? $params['task_id'] ?? 0);
        if ($tenantId <= 0 || $userId <= 0 || $id <= 0) throw new \RuntimeException('请选择要删除的作品');
        $task = EdGenerationTask::where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('id', $id)
            ->where('delete_time', 0)
            ->findOrEmpty()
            ->toArray();
        if (!$task) throw new \RuntimeException('作品不存在或无权删除');
        if (!in_array(strtolower((string)($task['status'] ?? '')), ['success', 'succeeded', 'completed', 'failed', 'cancelled', 'canceled'], true)) {
            throw new \RuntimeException('生成中的作品不能删除，请先取消并等待任务结束');
        }
        TaskDeletionService::deleteGeneration($tenantId, [$id], (string)($task['kind'] ?? 'image'));
        return true;
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }

    private static function generationResults(int $taskId): array
    {
        $results = EdGenerationResult::where('tenant_id', self::currentTenantId())
            ->where('task_id', $taskId)
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        $results = array_map(function ($result) {
            $meta = self::decodeObject($result['placeholder_meta'] ?? '');
            $result['role'] = (string)($meta['role'] ?? '');
            $result['segment_code'] = (string)($meta['segment_code'] ?? '');
            $result['segment_name'] = (string)($meta['segment_name'] ?? '');
            $result['segment_index'] = intval($meta['segment_index'] ?? 0);
            $result['segment_count'] = intval($meta['segment_count'] ?? 0);
            $result['file_url'] = trim((string)($result['file_url'] ?? '')) ? FileService::getFileUrl($result['file_url']) : '';
            $result['thumb_url'] = trim((string)($result['thumb_url'] ?? '')) ? FileService::getFileUrl($result['thumb_url']) : '';
            return $result;
        }, $results);
        usort($results, static function ($left, $right) {
            $leftRank = ($left['role'] ?? '') === 'composite' ? 0 : (($left['role'] ?? '') === 'segment' ? 1 : 2);
            $rightRank = ($right['role'] ?? '') === 'composite' ? 0 : (($right['role'] ?? '') === 'segment' ? 1 : 2);
            if ($leftRank !== $rightRank) {
                return $leftRank <=> $rightRank;
            }
            if ($leftRank === 1) {
                return intval($left['segment_index'] ?? 0) <=> intval($right['segment_index'] ?? 0);
            }
            return intval($left['id'] ?? 0) <=> intval($right['id'] ?? 0);
        });
        return $results;
    }

    private static function tenantRows(string $modelClass, string $key = 'code', bool $statusOnly = true): array
    {
        $tenantId = self::currentTenantId();
        $query = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId]);
        $rows = $query->order(['tenant_id' => 'asc', 'sort' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $rowKey = (string)($row[$key] ?? $row['id'] ?? '');
            if ($rowKey === '') {
                continue;
            }
            $map[$rowKey] = $row;
        }
        if ($statusOnly) {
            $map = array_filter($map, fn($row) => intval($row['status'] ?? 0) === 1);
        }
        return array_values($map);
    }

    private static function platforms(): array
    {
        return array_map(function ($row) {
            $imageSpecs = self::decodeList($row['image_specs'] ?? '');
            $videoSpecs = self::decodeList($row['video_specs'] ?? '');
            return [
                'code' => $row['code'],
                'name' => $row['name'],
                'region' => $row['market'] === 'cross_border' ? 'overseas' : 'domestic',
                'market' => $row['market'],
                'color' => $row['color'] ?: '#2563eb',
                'imageRatios' => self::ratioValues($imageSpecs),
                'videoRatios' => self::ratioValues($videoSpecs),
                'image_specs' => $imageSpecs,
                'video_specs' => $videoSpecs,
                'note' => $row['note'] ?? '',
                'score_rule_code' => $row['score_rule_code'] ?? '',
            ];
        }, self::tenantRows(EdPlatform::class));
    }

    private static function languages(): array
    {
        return array_map(function ($row) {
            return [
                'code' => $row['code'],
                'native' => $row['native_name'] ?: $row['name'],
                'zh' => $row['name'],
                'en' => $row['english_name'] ?: $row['prompt_locale'],
                'flag' => $row['flag'] ?? '',
                'locale' => $row['locale'] ?? '',
                'rtl' => boolval($row['rtl'] ?? 0),
                'default' => boolval($row['is_default'] ?? 0),
            ];
        }, self::tenantRows(EdLanguage::class));
    }

    private static function industries(): array
    {
        return array_map(fn($row) => [
            'code' => $row['code'],
            'name' => $row['name'],
            'icon' => $row['icon'] ?: 'i-lucide-tags',
            'parent_id' => intval($row['parent_id'] ?? 0),
            'detail_modules' => self::decodeList($row['detail_module_config'] ?? ''),
        ], self::tenantRows(EdIndustry::class));
    }

    private static function pcCategories(): array
    {
        $rows = self::tenantOverrideRows(EdPcCategory::class, fn($row) => (string)($row['code'] ?? ''));
        $groups = [];
        $children = [];
        foreach ($rows as $row) {
            $item = [
                'code' => (string)$row['code'],
                'name' => (string)$row['name'],
                'description' => (string)($row['description'] ?? ''),
                'icon' => (string)($row['icon'] ?? ''),
                'cover' => (string)($row['cover'] ?? ''),
                'industry_code' => (string)($row['industry_code'] ?? ''),
            ];
            $parentCode = trim((string)($row['parent_code'] ?? ''));
            if ($parentCode === '') {
                $item['children'] = [];
                $groups[$item['code']] = $item;
            } else {
                $children[$parentCode][] = $item;
            }
        }
        foreach ($groups as $code => &$group) {
            $group['children'] = $children[$code] ?? [];
        }
        unset($group);
        return array_values($groups);
    }

    private static function showcaseCases(): array
    {
        $platformNames = [];
        foreach (self::platforms() as $platform) {
            $platformNames[(string)$platform['code']] = (string)$platform['name'];
        }
        $industryNames = [];
        foreach (self::industries() as $industry) {
            $industryNames[(string)$industry['code']] = (string)$industry['name'];
        }
        $categoryLookup = self::pcCategoryLookup();

        return array_map(function ($row) use ($platformNames, $industryNames, $categoryLookup) {
            $platformCode = trim((string)($row['platform_code'] ?? ''));
            $categoryCode = trim((string)($row['category_code'] ?? ''));
            $category = $categoryLookup[$categoryCode] ?? [];
            $industryCode = trim((string)($category['industry_code'] ?? ''));
            return [
                'code' => $row['code'],
                'title' => $row['title'],
                'type' => $row['case_type'],
                'image' => $row['image_url'],
                'platform' => $platformCode,
                'platformName' => $platformNames[$platformCode] ?? $platformCode,
                'category' => $categoryCode,
                'categoryName' => (string)($category['name'] ?? $categoryCode),
                'industry' => $industryCode,
                'industryName' => $industryNames[$industryCode] ?? $industryCode,
                'target' => self::showcaseTarget((string)($row['target_path'] ?? ''), (string)($row['case_type'] ?? '')),
                'prompt' => (string)($row['prompt'] ?? ''),
            ];
        }, self::tenantOverrideRows(EdShowcaseCase::class, fn($row) => (string)($row['code'] ?? '')));
    }

    private static function showcaseListPage(array $cases, array $params): array
    {
        $pageNo = max(1, intval($params['page_no'] ?? $params['page'] ?? 1));
        $pageSize = max(1, min(100, intval($params['page_size'] ?? $params['limit'] ?? 20)));
        $type = self::showcaseListFilter($params['type'] ?? '');
        $platform = self::showcaseListFilter($params['platform'] ?? '');
        $caseTypes = self::showcaseListFilters($params['case_types'] ?? []);
        $platformCodes = self::showcaseListFilters($params['platform_codes'] ?? $params['platforms'] ?? []);

        if ($caseTypes !== []) {
            $cases = array_values(array_filter(
                $cases,
                static fn($case) => in_array((string)($case['type'] ?? ''), $caseTypes, true)
            ));
        }
        if ($type !== '') {
            $cases = array_values(array_filter(
                $cases,
                static fn($case) => (string)($case['type'] ?? '') === $type
            ));
        }
        if ($platformCodes !== []) {
            $cases = array_values(array_filter(
                $cases,
                static fn($case) => in_array((string)($case['platform'] ?? ''), $platformCodes, true)
            ));
        }

        $availablePlatformCodes = array_values(array_unique(array_filter(array_map(
            static fn($case) => trim((string)($case['platform'] ?? '')),
            $cases
        ))));
        if ($platform !== '') {
            $cases = array_values(array_filter(
                $cases,
                static fn($case) => (string)($case['platform'] ?? '') === $platform
            ));
        }

        $count = count($cases);
        return [
            'lists' => array_slice($cases, ($pageNo - 1) * $pageSize, $pageSize),
            'count' => $count,
            'page_no' => $pageNo,
            'page_size' => $pageSize,
            'more' => $pageNo * $pageSize < $count,
            'platform_codes' => $availablePlatformCodes,
        ];
    }

    private static function showcaseListFilter($value): string
    {
        $value = trim((string)$value);
        return strtolower($value) === 'all' ? '' : $value;
    }

    private static function showcaseListFilters($value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : explode(',', $value);
        } elseif (!is_array($value)) {
            $value = [$value];
        }

        $filters = [];
        foreach ($value as $item) {
            $item = trim((string)$item);
            if ($item === '') {
                continue;
            }
            if (strtolower($item) === 'all') {
                return [];
            }
            $filters[$item] = true;
        }
        return array_keys($filters);
    }

    /**
     * 精选案例关联的是 PC 类目，而生成任务需要行业编码。
     * 子类目直接使用自身映射；大类使用排序最高且已启用的子类目作为默认行业，
     * 避免把 fashion 这类导航分组编码误当成行业编码。
     */
    private static function pcCategoryLookup(): array
    {
        $rows = self::tenantOverrideRows(EdPcCategory::class, fn($row) => (string)($row['code'] ?? ''));
        $lookup = [];
        $children = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $lookup[$code] = [
                'name' => (string)($row['name'] ?? $code),
                'industry_code' => trim((string)($row['industry_code'] ?? '')),
            ];
            $parentCode = trim((string)($row['parent_code'] ?? ''));
            if ($parentCode !== '' && $lookup[$code]['industry_code'] !== '') {
                $children[$parentCode][] = $lookup[$code]['industry_code'];
            }
        }
        foreach ($children as $parentCode => $industryCodes) {
            if (isset($lookup[$parentCode]) && $lookup[$parentCode]['industry_code'] === '') {
                $lookup[$parentCode]['industry_code'] = (string)($industryCodes[0] ?? '');
            }
        }
        return $lookup;
    }

    private static function showcaseTarget(string $target, string $caseType): string
    {
        $defaults = [
            'main' => '/studio/image',
            'detail' => '/studio/detail',
            'poster' => '/studio/promo',
            'banner' => '/studio/banner',
            'social' => '/studio/promo',
            'video_cover' => '/studio/video',
        ];
        $allowed = [
            '/studio/image',
            '/studio/detail',
            '/studio/sku',
            '/studio/promo',
            '/studio/banner',
            '/studio/video',
            '/studio/replica',
        ];
        $target = trim($target);
        return in_array($target, $allowed, true) ? $target : ($defaults[$caseType] ?? '/studio/image');
    }

    private static function tenantOverrideRows(string $modelClass, callable $keyBuilder): array
    {
        $tenantId = self::currentTenantId();
        $rows = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->order(['tenant_id' => 'asc', 'sort' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $key = trim((string)$keyBuilder($row));
            if ($key !== '') {
                $map[$key] = $row;
            }
        }
        $result = array_values(array_filter($map, fn($row) => intval($row['status'] ?? 1) === 1));
        usort($result, function ($a, $b) {
            $sortCompare = intval($b['sort'] ?? 0) <=> intval($a['sort'] ?? 0);
            return $sortCompare !== 0 ? $sortCompare : intval($b['id'] ?? 0) <=> intval($a['id'] ?? 0);
        });
        return $result;
    }

    private static function materialTypes(): array
    {
        return array_map(fn($row) => [
            'code' => $row['code'],
            'name' => $row['name'],
            'desc' => $row['desc'] ?? '',
            'icon' => $row['icon'] ?? '',
            'kind' => $row['kind'],
            'route' => self::materialTarget((string)($row['route'] ?? ''), (string)($row['kind'] ?? 'image')),
            'defaultRatio' => $row['default_ratio'],
        ], self::tenantRows(EdMaterialType::class));
    }

    private static function materialTarget(string $target, string $kind): string
    {
        $target = trim($target);
        if ($target === '/studio/reference') {
            return '/studio/replica';
        }
        $allowed = [
            '/studio/image',
            '/studio/detail',
            '/studio/sku',
            '/studio/promo',
            '/studio/banner',
            '/studio/video',
            '/studio/replica',
            '/analysis',
            '/tools/background-remove',
            '/tools/ai-fashion',
        ];
        return in_array($target, $allowed, true)
            ? $target
            : ($kind === 'video' ? '/studio/video' : '/studio/image');
    }

    private static function specs(string $kind = ''): array
    {
        $rows = self::tenantRows(EdSpec::class);
        if ($kind !== '') {
            $rows = array_values(array_filter($rows, fn($row) => $row['kind'] === $kind));
        }
        return array_map(fn($row) => [
            'code' => $row['code'],
            'name' => $row['name'],
            'kind' => $row['kind'],
            'ratio' => $row['ratio'],
            'scene' => $row['scene'],
            'sizes' => self::decodeList($row['sizes'] ?? ''),
            // PC 需要区分租户自建规格：场景已明确选中时，自建比例不应再被内置平台比例表误删。
            'is_custom' => intval($row['tenant_id'] ?? 0) === self::currentTenantId()
                && self::currentTenantId() > 0,
        ], $rows);
    }

    private static function detailSegments(): array
    {
        return array_map(fn($row) => [
            'code' => $row['code'],
            'name' => $row['name'],
            'icon' => $row['icon'],
            'enabled' => boolval($row['enabled']),
        ], self::tenantRows(EdDetailSegment::class));
    }

    private static function sellingPoints(): array
    {
        return array_map(function ($row) {
            $name = trim((string)($row['name'] ?? '')) ?: trim((string)($row['label'] ?? ''));
            $label = trim((string)($row['label'] ?? '')) ?: $name;
            $description = trim((string)($row['prompt_instruction'] ?? ''));
            if ($description === '') {
                $description = '围绕“' . ($name !== '' ? $name : '所选卖点') . '”调整构图、光影、背景或信息层级。';
            }
            return [
                'code' => $row['code'],
                'name' => $name,
                'label' => $label,
                'description' => $description,
            ];
        }, self::tenantRows(EdSellingPoint::class));
    }

    private static function skillTypes(): array
    {
        return array_map(fn($row) => [
            'code' => $row['code'],
            'name' => $row['name'],
            'icon' => $row['icon'] ?: 'i-lucide-sparkles',
            'task_kind' => $row['task_kind'] ?? '',
            'business' => $row['business'] ?? '',
        ], self::tenantRows(EdSkillType::class));
    }

    private static function skills(): array
    {
        return array_map(fn($row) => [
            'code' => $row['code'],
            'name' => $row['name'],
            'desc' => $row['desc'] ?? '',
            'type' => $row['skill_type_code'],
            'taskType' => $row['task_type'] ?: $row['code'],
            'icon' => $row['icon'] ?: 'i-lucide-wand',
            'default_platform' => $row['default_platform'] ?? '',
            'default_language' => $row['default_language'] ?? '',
            'default_ratio' => $row['default_ratio'] ?? '',
            'default_size' => $row['default_size'] ?? '',
            'generate_count' => intval($row['generate_count'] ?? 1),
            'context_menu' => self::decodeList($row['context_menu'] ?? ''),
        ], self::tenantRows(EdSkill::class));
    }

    private static function aiModels(): array
    {
        $tenantId = self::currentTenantId();
        $models = array_values(array_filter(
            self::tenantRows(EdAiModel::class),
            static fn($row) => AiInterfaceResourceService::modelAvailable($row, $tenantId)
        ));
        $interfaces = [];
        foreach (self::tenantRows(EdAiInterface::class) as $interface) {
            $code = trim((string)($interface['code'] ?? ''));
            if ($code !== '') $interfaces[$code] = $interface;
        }
        return array_map(function ($row) use ($interfaces) {
            $interface = $interfaces[(string)($row['interface_code'] ?? '')] ?? [];
            return [
                'code' => (string)$row['code'],
                'name' => (string)$row['name'],
                'model_type' => (string)($row['model_type'] ?? ''),
                'capabilities' => self::decodeList((string)($row['capabilities'] ?? '')),
                'capability_profile' => AiModelCapabilityService::effectiveProfile($row, $interface),
            ];
        }, $models);
    }

    private static function sceneAssignments(array $specs): array
    {
        $specsByCode = array_column($specs, null, 'code');
        $models = [];
        foreach (self::tenantRows(EdAiModel::class) as $model) {
            $code = trim((string)($model['code'] ?? ''));
            if ($code !== '') $models[$code] = $model;
        }
        $interfaces = [];
        foreach (self::tenantRows(EdAiInterface::class) as $interface) {
            $code = trim((string)($interface['code'] ?? ''));
            if ($code !== '') $interfaces[$code] = $interface;
        }
        $tenantId = self::currentTenantId();
        return array_map(function ($row) use ($models, $interfaces, $tenantId, $specsByCode) {
            $extra = self::decodeObject($row['extra_config'] ?? '');
            $creditRule = is_array($extra['credit_rule'] ?? null) ? $extra['credit_rule'] : [];
            $configuredModelRules = is_array($extra['model_credit_rules'] ?? null)
                ? $extra['model_credit_rules']
                : [];
            $sceneType = strtolower(trim((string)($row['scene_type'] ?? '')));
            $taskType = strtolower(trim((string)($row['task_type'] ?? '')));
            $singleModelScene = SceneModelCapabilityService::isSingleModelScene($sceneType, $taskType);
            $requiredModelCode = SceneModelCapabilityService::requiredModelCode($sceneType, $taskType);
            $effectiveModelCode = $requiredModelCode !== ''
                ? $requiredModelCode
                : trim((string)($row['model_code'] ?? ''));
            $model = $models[$effectiveModelCode] ?? [];
            $interface = $interfaces[trim((string)($model['interface_code'] ?? ''))] ?? [];
            try {
                $maxCount = ProviderParameterGuard::generationCountMax($row, $interface);
            } catch (\Throwable) {
                // 无效后台配置不下发宽松上限；生成接口仍会返回明确错误。
                $maxCount = 1;
            }
            try {
                $videoCreditRules = $sceneType === 'video'
                    ? ProviderParameterGuard::normalizeVideoCreditRules($creditRule['video_credit_rules'] ?? [])
                    : [];
            } catch (\Throwable) {
                // 无效后台配置不下发给客户；生成接口仍会失败关闭并返回明确错误。
                $videoCreditRules = [];
            }
            $hasExplicitModels = $singleModelScene || array_key_exists('selectable_model_codes', $extra);
            if ($singleModelScene) {
                $primaryCode = $effectiveModelCode;
                $selectableCodes = $primaryCode === '' ? [] : [$primaryCode];
            } else {
                $selectableCodes = $hasExplicitModels
                    ? self::normalizeList($extra['selectable_model_codes'])
                    : [];
                foreach ([(string)($row['model_code'] ?? ''), (string)($row['fallback_model_code'] ?? '')] as $code) {
                    $code = trim($code);
                    if ($code !== '' && !in_array($code, $selectableCodes, true)) $selectableCodes[] = $code;
                }
            }
            $publicModelRules = [];
            $maxCountByModel = [];
            $publicSelectableCodes = [];
            $sliceRatios = [];
            $detailScene = $sceneType === 'image'
                && DetailPageImageService::isDetailRequest(['scene_code' => $row['code']] + $row);
            foreach ($selectableCodes as $code) {
                $candidate = $models[$code] ?? [];
                if (!$candidate
                    || !AiInterfaceResourceService::modelAvailable($candidate, $tenantId)
                    || !self::publicModelSupportsScene($candidate, $sceneType, $taskType)) {
                    continue;
                }
                $candidateInterface = $interfaces[(string)($candidate['interface_code'] ?? '')] ?? [];
                if (!SceneModelCapabilityService::matchesFixedModelProfile(
                    $candidate,
                    $candidateInterface,
                    $sceneType,
                    $taskType
                )) {
                    continue;
                }
                $hasCandidateRule = is_array($configuredModelRules[$code] ?? null);
                if ($hasCandidateRule) {
                    $candidateRule = $configuredModelRules[$code];
                } elseif ($requiredModelCode !== ''
                    || $code === trim((string)($row['model_code'] ?? ''))
                    || (!$hasExplicitModels && $code === trim((string)($row['fallback_model_code'] ?? '')))) {
                    // 旧场景只允许其原主模型/兜底模型沿用旧版统一价格。显式白名单
                    // 中缺少独立价格的其他模型失败关闭，不能继承主模型价格。
                    $candidateRule = $creditRule;
                } else {
                    continue;
                }
                try {
                    if ($sceneType === 'video') {
                        $rules = ProviderParameterGuard::normalizeVideoCreditRules(
                            $candidateRule['video_credit_rules'] ?? [],
                            $candidate,
                            $candidateInterface
                        );
                        if (!$rules) continue;
                        $publicModelRules[$code] = [
                            'base_credits' => 0,
                            'unit' => 'task',
                            'video_credit_rules' => $rules,
                        ];
                    } else {
                        $base = $candidateRule['base_credits'] ?? null;
                        if (!is_numeric($base) || !is_finite(floatval($base)) || floatval($base) < 0) continue;
                        $publicModelRules[$code] = [
                            'base_credits' => round(floatval($base), 2),
                            'unit' => (string)($candidateRule['unit'] ?? 'task'),
                        ];
                    }
                    $maxCountByModel[$code] = ProviderParameterGuard::generationCountMax($row, $candidateInterface);
                } catch (\Throwable) {
                    continue;
                }
                if ($detailScene) {
                    try {
                        $schema = AiModelCapabilityService::effectiveSchema($candidate, $candidateInterface);
                        $target = ProviderParameterGuard::detailSliceTarget($row, $code, $schema, $specsByCode);
                        $sliceRatios[$code] = $target['ratio'] ?? '';
                    } catch (\Throwable) {
                        // 配置异常时只隐藏该模型的切片选项，普通规格继续按原规则校验。
                        $sliceRatios[$code] = '';
                    }
                }
                $publicSelectableCodes[] = $code;
            }
            return [
                'code' => (string)$row['code'],
                'name' => (string)$row['name'],
                'scene_type' => (string)($row['scene_type'] ?? ''),
                'skill_code' => (string)($row['skill_code'] ?? ''),
                'task_type' => (string)($row['task_type'] ?? ''),
                'material_type' => (string)($row['material_type'] ?? ''),
                'platform_code' => (string)($row['platform_code'] ?? ''),
                'spec_codes' => self::decodeList((string)($row['spec_codes'] ?? '')),
                'model_code' => $effectiveModelCode,
                'fallback_model_code' => $singleModelScene ? '' : (string)($row['fallback_model_code'] ?? ''),
                'selectable_model_codes' => $publicSelectableCodes,
                'model_credit_rules' => $publicModelRules,
                'max_count' => $maxCount,
                'max_count_by_model' => $maxCountByModel,
                'detail_slice_ratio_by_model' => $sliceRatios,
                'video_credit_rules' => $videoCreditRules,
            ];
        }, self::tenantRows(EdAiSceneAssignment::class));
    }

    private static function publicModelSupportsScene(array $model, string $sceneType, string $taskType): bool
    {
        return SceneModelCapabilityService::supports($model, $sceneType, $taskType);
    }

    private static function publicStats(int $platformCount, int $skillCount): array
    {
        $tenantId = self::currentTenantId();
        $today = strtotime(date('Y-m-d'));
        $todayTasks = (new EdGenerationTask())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('create_time', '>=', $today)
            ->count();
        $users = (new FrameworkUser())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->count();
        return [
            ['label' => '今日创作', 'value' => intval($todayTasks), 'suffix' => '', 'unit' => '项'],
            ['label' => '创作用户', 'value' => intval($users), 'suffix' => '', 'unit' => '人'],
            ['label' => '启用平台', 'value' => $platformCount, 'suffix' => '', 'unit' => '个'],
            ['label' => '可用 Skill', 'value' => $skillCount, 'suffix' => '', 'unit' => '个'],
        ];
    }

    private static function ratioValues(array $specs): array
    {
        $ratios = [];
        foreach ($specs as $item) {
            $ratio = is_array($item) ? trim((string)($item['ratio'] ?? '')) : trim((string)$item);
            if ($ratio !== '') {
                $ratios[] = $ratio;
            }
        }
        return array_values(array_unique($ratios));
    }

    private static function scoreRules(): array
    {
        $tenantId = self::currentTenantId();
        return array_map(function ($row) use ($tenantId) {
            $dimensionRows = (new EdScoreDimension())->withoutGlobalScope(['tenantId'])
                ->whereIn('tenant_id', [0, $tenantId])
                ->where('rule_code', (string)$row['code'])
                ->where('status', 1)
                ->where('delete_time', 0)
                ->order(['tenant_id' => 'asc', 'sort' => 'desc', 'id' => 'asc'])
                ->select()
                ->toArray();
            $dimensionMap = [];
            foreach ($dimensionRows as $dimension) {
                $code = trim((string)($dimension['code'] ?? ''));
                if ($code !== '') {
                    $dimensionMap[$code] = $dimension;
                }
            }
            $dimensions = array_values(array_map(static fn($dimension) => [
                'code' => (string)$dimension['code'],
                'name' => (string)$dimension['name'],
                'weight' => intval($dimension['weight'] ?? 0),
                'criteria' => (string)($dimension['criteria'] ?? ''),
                'sort' => intval($dimension['sort'] ?? 0),
            ], $dimensionMap));
            usort($dimensions, static fn($left, $right) => intval($right['sort']) <=> intval($left['sort']));
            return [
                'code' => $row['code'],
                'name' => $row['name'],
                'platform_code' => $row['platform_code'] ?? '',
                'industry_code' => $row['industry_code'] ?? '',
                'total_score' => intval($row['total_score'] ?? 100),
                'url_policy' => $row['url_policy'] ?? '',
                'dimensions' => $dimensions,
            ];
        }, self::tenantRows(EdScoreRule::class));
    }

    private static function decodeList(string $value): array
    {
        $value = trim($value);
        if ($value === '') {
            return [];
        }
        $json = json_decode($value, true);
        if (is_array($json)) {
            return array_values($json);
        }
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    private static function decodeObject($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        $json = json_decode((string)$value, true);
        return is_array($json) ? $json : [];
    }

    private static function normalizeList($value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map(fn($item) => trim((string)$item), $value), fn($item) => $item !== ''));
        }
        $json = json_decode((string)$value, true);
        if (is_array($json)) {
            return self::normalizeList($json);
        }
        return array_values(array_filter(array_map('trim', explode(',', (string)$value)), fn($item) => $item !== ''));
    }

    private static function prepareGenerationParams(array $params): array
    {
        $params = self::normalizeAiRequestParams($params, true);
        if (!DetailPageImageService::isDetailRequest($params)) {
            return $params;
        }
        $segments = DetailPageImageService::assertSegments($params);
        $params['detail_segments'] = $segments;
        $params['generate_count'] = count($segments);
        $params['count'] = count($segments);
        $params['mode'] = 'segment_generate';
        return $params;
    }

    private static function anonymizePreviewReferences(array $params): array
    {
        $index = 0;
        $placeholder = static function ($value) use (&$index): string {
            if (!is_scalar($value)) return '';
            $path = (string)(parse_url(trim((string)$value), PHP_URL_PATH) ?: trim((string)$value));
            $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if (!preg_match('/^[a-z0-9]{1,10}$/', $extension)) $extension = 'unknown';
            $index++;
            return 'https://preview.invalid/ecom-design-reference-' . $index . '.' . $extension;
        };
        foreach (['source_images', 'images'] as $key) {
            if (!array_key_exists($key, $params)) continue;
            $values = is_array($params[$key]) ? $params[$key] : [$params[$key]];
            $params[$key] = array_values(array_filter(array_map($placeholder, $values)));
        }
        foreach (['source_image', 'file_url'] as $key) {
            if (!array_key_exists($key, $params)) continue;
            $params[$key] = $placeholder($params[$key]);
        }
        unset($params['sources'], $params['source_url']);
        return $params;
    }

    private static function normalizeAiRequestParams(array $params, bool $generation): array
    {
        // 历史客户端即使继续提交视频风格，也必须在计费与供应商快照形成前丢弃。
        unset($params['video_style_code'], $params['video_style']);
        $textLimits = [
            'prompt' => 8000,
            'product_name' => 200,
            'product_desc' => 4000,
            'description' => 4000,
            'negative_prompt' => 2000,
            'requirement' => 2000,
            'system_prompt' => 4000,
        ];
        foreach ($textLimits as $key => $limit) {
            if (!array_key_exists($key, $params)) continue;
            if (!is_scalar($params[$key]) && $params[$key] !== null) {
                throw new \RuntimeException($key . ' 参数格式无效');
            }
            $value = trim((string)$params[$key]);
            if (mb_strlen($value) > $limit) {
                throw new \RuntimeException($key . ' 内容过长，最多允许 ' . $limit . ' 个字符');
            }
            $params[$key] = $value;
        }
        foreach ([
            'selling_points' => [30, 200],
            'language_codes' => [20, 32],
            'detail_segments' => [20, 64],
        ] as $key => [$maxItems, $maxLength]) {
            if (!array_key_exists($key, $params)) continue;
            $items = self::normalizeList($params[$key]);
            if (count($items) > $maxItems) throw new \RuntimeException($key . ' 项目数量超过上限');
            foreach ($items as $item) {
                if (mb_strlen($item) > $maxLength) throw new \RuntimeException($key . ' 单项内容过长');
            }
            $params[$key] = $items;
        }
        if ($generation && !DetailPageImageService::isDetailRequest($params)) {
            $count = max(1, intval($params['generate_count'] ?? $params['count'] ?? 1));
            if ($count > 10) throw new \RuntimeException('普通生成任务单次最多生成 10 个结果');
            $params['generate_count'] = $count;
            $params['count'] = $count;
        }
        $encoded = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || strlen($encoded) > 256 * 1024) {
            throw new \RuntimeException('AI 请求参数总大小超过 256KB 安全上限');
        }
        return $params;
    }

    private static function normalizeSources(array $params): array
    {
        $sources = $params['sources'] ?? [];
        if (is_string($sources)) {
            $decoded = json_decode($sources, true);
            if (is_array($decoded)) {
                $sources = $decoded;
            }
        }
        if (!is_array($sources) || empty($sources)) {
            $sources = [[
                'source_type' => $params['source_type'] ?? 'image_upload',
                'source_url' => $params['source_url'] ?? '',
                'file_url' => $params['file_url'] ?? '',
                'file_name' => $params['file_name'] ?? '',
            ]];
        }
        return array_map(fn($row) => [
            'source_type' => trim((string)($row['source_type'] ?? $params['source_type'] ?? 'image_upload')),
            'source_url' => trim((string)($row['source_url'] ?? '')),
            'file_url' => trim((string)($row['file_url'] ?? '')),
            'file_name' => trim((string)($row['file_name'] ?? '')),
        ], $sources);
    }

    private static function encodeJson($value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function makeTaskNo(string $prefix): string
    {
        return $prefix . date('YmdHis') . mt_rand(1000, 9999);
    }

    private static function findGenerationTaskByClientRequestId(int $tenantId, int $userId, string $clientRequestId)
    {
        return EdGenerationTask::where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('client_request_id', $clientRequestId)
            ->find();
    }

    /** Stable SHA-256 of the server-normalized AI tool request. */
    private static function generationRequestFingerprint(array $params): string
    {
        $canonical = self::canonicalFingerprintValue($params);
        $encoded = json_encode(
            $canonical,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        if (!is_string($encoded)) {
            throw new \RuntimeException('创作请求参数无法生成安全指纹，请刷新后重试');
        }
        return hash('sha256', $encoded);
    }

    /** Sort maps recursively while preserving user-significant list order. */
    private static function canonicalFingerprintValue($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn($item) => self::canonicalFingerprintValue($item), $value);
        }

        $canonical = [];
        foreach ($value as $key => $item) {
            $key = (string)$key;
            // Retry identifiers and guard-only verification markers are not part
            // of the user's requested creation content.
            if ($key === 'client_request_id' || str_starts_with($key, '_')) {
                continue;
            }
            $canonical[$key] = self::canonicalFingerprintValue($item);
        }
        ksort($canonical, SORT_STRING);
        return $canonical;
    }

    private static function assertGenerationRequestFingerprint($task, string $fingerprint): void
    {
        $row = is_array($task) ? $task : $task->toArray();
        $stored = strtolower(trim((string)($row['client_request_fingerprint'] ?? '')));
        if (!preg_match('/\A[0-9a-f]{64}\z/D', $stored)) {
            throw new \RuntimeException('该请求标识来自旧任务，无法验证创作内容；请刷新页面并使用新的请求标识重试');
        }
        if (!hash_equals($stored, strtolower($fingerprint))) {
            throw new \RuntimeException('请求标识已被不同创作请求使用，请刷新页面后重试');
        }
    }

    private static function formatIdempotentGenerationResult($task): array
    {
        $row = is_array($task) ? $task : $task->toArray();
        $billingQuote = self::generationBillingQuote($row);
        return [
            'task_id' => intval($row['id'] ?? 0),
            'task_no' => (string)($row['task_no'] ?? ''),
            'status' => (string)($row['status'] ?? 'queued'),
            'progress' => intval($row['progress'] ?? 0),
            'phase' => (string)($row['phase'] ?? 'skill_resolved'),
            'skill_code' => (string)($row['skill_code'] ?? BackgroundRemovalService::SKILL_CODE),
            'scene_code' => (string)($row['scene_code'] ?? BackgroundRemovalService::SCENE_CODE),
            'model_code' => (string)($row['model_code'] ?? BackgroundRemovalService::MODEL_CODE),
            'interface_code' => (string)($row['interface_code'] ?? ''),
            'interface_ready' => trim((string)($row['interface_code'] ?? '')) !== '',
            'estimated_credits' => $billingQuote['total'],
            'billing_unit' => $billingQuote['unit'],
            'unit_credits' => $billingQuote['unit_credits'],
            'billing_mode' => (string)($row['billing_mode'] ?? 'package'),
            'idempotent_replay' => true,
            'message' => trim((string)($row['result_summary'] ?? '')) ?: '已返回同一请求创建的 AI 工具任务。',
        ];
    }

    private static function formatGenerationTask(array $row): array
    {
        $billingQuote = self::generationBillingQuote($row);
        $formatted = [
            'id' => intval($row['id']),
            'type' => 'generation',
            'task_no' => $row['task_no'],
            'skill_code' => $row['skill_code'] ?? '',
            'scene_code' => $row['scene_code'] ?? '',
            'model_code' => $row['model_code'] ?? '',
            'fallback_model_code' => $row['fallback_model_code'] ?? '',
            'interface_code' => $row['interface_code'] ?? '',
            'task_type' => $row['task_type'],
            'material_type' => $row['material_type'],
            'kind' => $row['kind'],
            'platform' => $row['platform_code'],
            'industry' => $row['industry_code'],
            'language_codes' => self::decodeList($row['language_codes'] ?? ''),
            'ratio' => $row['ratio'],
            'status' => $row['status'],
            'progress' => intval($row['progress']),
            'phase' => $row['phase'],
            'summary' => $row['result_summary'] ?? '',
            'fail_reason' => $row['fail_reason'] ?? '',
            'estimated_credits' => $billingQuote['total'],
            'billing_unit' => $billingQuote['unit'],
            'unit_credits' => $billingQuote['unit_credits'],
            'billing_mode' => (string)($row['billing_mode'] ?? 'package'),
            'can_cancel' => in_array((string)$row['status'], ['queued', 'submitting', 'processing', 'persisting'], true),
            'created_at' => self::formatTime($row['create_time'] ?? 0),
            'reference_images' => GenerationReferenceImageService::fromPayload($row['request_payload'] ?? ''),
        ];
        if ((string)($row['skill_code'] ?? '') === BackgroundRemovalService::SKILL_CODE) {
            $formatted['parameters'] = BackgroundRemovalService::historyParameters($row['request_payload'] ?? '');
        }
        return $formatted;
    }

    private static function generationBillingQuote(array $row): array
    {
        $snapshot = self::decodeObject($row['execution_snapshot'] ?? '');
        $creditsByModel = is_array($snapshot['credits_by_model'] ?? null)
            ? $snapshot['credits_by_model']
            : [];
        $activeModelCode = trim((string)($snapshot['active_credit_model_code'] ?? $row['model_code'] ?? ''));
        $credits = $activeModelCode !== '' && is_array($creditsByModel[$activeModelCode] ?? null)
            ? $creditsByModel[$activeModelCode]
            : (is_array($snapshot['credits'] ?? null) ? $snapshot['credits'] : []);
        $unit = strtolower(trim((string)($credits['unit'] ?? 'task')));
        if (!in_array($unit, ['task', 'image', 'second'], true)) $unit = 'task';
        $rawUnit = max(0.0, floatval($credits['base'] ?? 0) + floatval($credits['addition'] ?? 0));
        $unitCredits = $unit === 'image' && $rawUnit > 0.0
            ? max(1, intval(ceil(round($rawUnit, 2))))
            : 0;
        $rawTotal = max(0.0, floatval($row['estimated_credits'] ?? $credits['total'] ?? 0));
        $total = $unit === 'image'
            ? $unitCredits * max(1, intval($credits['multiplier'] ?? $row['generate_count'] ?? 1))
            : ($rawTotal > 0.0 ? max(1, intval(ceil(round($rawTotal, 2)))) : 0);
        return ['unit' => $unit, 'unit_credits' => $unitCredits, 'total' => $total];
    }

    private static function formatAnalysisTask(array $row): array
    {
        return [
            'id' => intval($row['id']),
            'type' => 'analysis',
            'task_no' => $row['task_no'],
            'skill_code' => $row['skill_code'] ?? '',
            'scene_code' => $row['scene_code'] ?? '',
            'model_code' => $row['model_code'] ?? '',
            'fallback_model_code' => $row['fallback_model_code'] ?? '',
            'interface_code' => $row['interface_code'] ?? '',
            'task_type' => $row['task_type'],
            'source_type' => $row['source_type'],
            'platform' => $row['platform_code'],
            'industry' => $row['industry_code'],
            'language' => $row['language_code'],
            'score_rule_code' => $row['score_rule_code'],
            'status' => $row['status'],
            'progress' => intval($row['progress'] ?? ($row['status'] === 'succeeded' ? 100 : 0)),
            'phase' => $row['phase'],
            'summary' => $row['result_summary'] ?? '',
            'fail_reason' => $row['fail_reason'] ?? '',
            'can_cancel' => in_array((string)$row['status'], ['queued', 'submitting', 'processing', 'persisting'], true),
            'created_at' => self::formatTime($row['create_time'] ?? 0),
        ];
    }

    private static function formatAnalysisResult(array $row): array
    {
        if (!$row) {
            return [];
        }
        foreach (['dimension_scores', 'structure_summary', 'optimization_advice', 'risk_summary', 'raw_result'] as $field) {
            if (!array_key_exists($field, $row) || !is_string($row[$field])) {
                continue;
            }
            $value = trim($row[$field]);
            if ($value === '') {
                continue;
            }
            $decoded = json_decode($value, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $row[$field] = $decoded;
            }
        }
        $row['id'] = intval($row['id'] ?? 0);
        $row['task_id'] = intval($row['task_id'] ?? 0);
        $row['total_score'] = floatval($row['total_score'] ?? 0);
        $normalization = is_array($row['raw_result'] ?? null)
            ? ($row['raw_result']['normalization'] ?? null)
            : null;
        if (is_array($normalization)) {
            $row['score_meta'] = $normalization;
        }
        return $row;
    }

    private static function formatTime($value): string
    {
        $text = trim((string)$value);
        if ($text === '') {
            return '';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/', $text)) {
            return $text;
        }
        $timestamp = is_numeric($value) ? intval($value) : intval(strtotime($text));
        return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : '';
    }
}
