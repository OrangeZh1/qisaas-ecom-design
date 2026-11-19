<?php
declare(strict_types=1);

use app\ecom_design\service\SourceAssetGuard;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/SourceAssetGuard.php';
$guard = file_get_contents($serverRoot . '/app/ecom_design/service/SourceAssetGuard.php') ?: '';
$publicAssetUrl = file_get_contents($serverRoot . '/app/ecom_design/service/PublicAssetUrlService.php') ?: '';
$appData = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$pcAnalysis = file_get_contents($projectRoot . '/pc/src/views/AnalysisView.vue') ?: '';
$promptAssistant = file_get_contents($serverRoot . '/app/ecom_design/service/PromptAssistantService.php') ?: '';
$sourceController = file_get_contents($serverRoot . '/app/api/controller/app/ecom_design/SourceController.php') ?: '';
$capabilityService = file_get_contents($serverRoot . '/app/ecom_design/service/AiModelCapabilityService.php') ?: '';
$pcService = file_get_contents($projectRoot . '/pc/src/services/ecomDesign.ts') ?: '';

assertContains('SourceAssetGuard::normalizeParams($params, $tenantId, $userId)', $appData, '任务创建前未校验素材归属');
assertContains('GenerationReferenceImageService::canonicalizeParams($params)', $appData, '创建链缺少图片别名收敛步骤');
$sourceGuardAt = strpos($appData, 'SourceAssetGuard::normalizeParams($params, $tenantId, $userId)');
$imageCanonicalizeAt = strpos($appData, 'GenerationReferenceImageService::canonicalizeParams($params)', $sourceGuardAt === false ? 0 : $sourceGuardAt);
if ($sourceGuardAt === false || $imageCanonicalizeAt === false || $sourceGuardAt >= $imageCanonicalizeAt) {
    throw new RuntimeException('创建链必须先完成参考视频/图片归属校验，再执行图片别名收敛');
}
assertContains('SourceAssetGuard::providerParams(', $execution, 'Worker 提交供应商前未二次校验素材归属');
assertContains('SourceAssetGuard::providerParams(', $promptAssistant, '爆款复刻未校验素材租户与用户归属');
assertContains('PublicAssetUrlService::normalize($owned)', $guard, 'Worker 未复用统一的素材公网 URL 规范化服务');
assertContains('TenantDomainService::getPlatformHost()', $publicAssetUrl, 'CLI Worker 未把 localhost 素材地址切换为框架公网域名');
assertContains("return 'https://' . \$platformHost", $publicAssetUrl, '本地素材未按模型文档示例生成公网 HTTPS URL');
assertContains('isNonPublicHost', $publicAssetUrl, 'Worker 未识别 localhost、回环或私网素材地址');
assertContains("return !str_contains(\$host, '.')", $publicAssetUrl, 'CLI 空 domain 形成的 http://uploads 伪主机未被拒绝');
assertContains('不能假定未公开支持的 Data URL/Base64', $guard, '本地素材传输方式没有与供应商已公开协议保持一致');
assertContains('$submitParams = $verifiedImageParams + [', $promptAssistant, '爆款复刻未把已验证标记传给 Provider');
assertContains('素材未通过租户与文件归属校验', file_get_contents($serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php') ?: '', 'Provider 适配器允许绕过素材校验');
foreach (["'tenant_id' => \$tenantId", "'source_id' => \$userId", "'source' => FileEnum::SOURCE_USER", "'type' => FileEnum::IMAGE_TYPE", "'uri' => \$uri"] as $scope) {
    assertContains($scope, $guard, '素材所有权查询缺少边界条件');
}
assertContains("OutboundUrlGuard::inspect(\$url, '公开素材', true)", $guard, '公开素材导入未使用显式 HTTP 兼容的出站 URL 防护');
assertContains("preg_match('#^https?://#i'", $guard, 'HTTP 公开素材未识别为远程导入，可能错当本地上传路径');
assertContains('CURLPROTO_HTTP | CURLPROTO_HTTPS', $guard, '公开素材 cURL 未同步允许 HTTP 客户地址');
assertContains('CURLOPT_RESOLVE', $guard, '公开素材下载未固定 DNS 结果');
assertContains("CURLOPT_PROXY => ''", $guard, '公开素材下载仍可能被环境代理绕过 DNS 固定');
assertContains('MAX_SOURCE_BYTES', $guard, '公开素材导入缺少大小上限');
assertContains('MAX_IMAGE_DIMENSION = 8192', $guard, '公开素材导入缺少单边尺寸上限');
assertContains('MAX_IMAGE_PIXELS = 16_000_000', $guard, '公开素材导入缺少总像素上限');
assertContains('@getimagesize($base)', $guard, '公开 URL 下载后未按真实图片内容嗅探，可能把 HTML 页面当素材');
assertContains('公开素材不是受支持的 JPG、PNG、WebP 或 GIF 图片', $guard, '公开 URL 未明确拒绝 HTML 或伪造图片内容');
assertContains('self::assertSafeImageDimensions($info', $guard, '公开素材未在进入租户存储前校验尺寸');
assertContains('MAX_REMOTE_SOURCES', $guard, '公开素材缺少跨字段总量上限');
assertContains('assertRawReferenceBounds($params)', $guard, '素材去重前缺少原始条目与载荷字节上限');
assertContains('strlen($encoded) > 65536', $guard, '素材引用载荷缺少写库前字节上限');
assertContains('count($value) > self::MAX_SOURCES', $guard, '重复 URI 仍可绕过去重后的数量限制');
assertContains('REMOTE_WALL_SECONDS', $guard, '公开素材导入缺少单请求总墙钟上限');
assertContains('acquireRemoteImportGuard', $guard, '公开素材导入缺少用户级并发与频率防护');
assertContains('hasRemoteImportEntitlement', $guard, '公开素材导入未在落盘前校验可用权益');
foreach (['reserveStorageBudget', 'USER_DAILY_REMOTE_BYTES', 'TENANT_DAILY_REMOTE_BYTES', "'source_bytes'", 'ed_source_budget_'] as $needle) {
    assertNotContains($needle, $guard, '图片素材不应再限制每日累计上传量');
}
assertNotContains('rollbackDirectUploadBudget', $sourceController, '图片上传仍调用已移除的日预算回滚');
$reusedAsset = file_get_contents($serverRoot . '/app/ecom_design/service/GenerationResultAssetService.php') ?: '';
assertNotContains('rollbackDirectUploadBudget', $reusedAsset, '作品复用仍调用已移除的日预算回滚');
assertContains('StorageDriver', $guard, '公开素材未导入受控租户存储');
assertContains('file_url: uploaded.storagePath', $pcAnalysis, 'PC 上传分析素材没有保存受控存储路径');
assertContains("source_url: ''", $pcAnalysis, 'PC 上传分析素材仍把公开预览 URL 当作来源凭据');
assertContains('sourceUrl = uploaded.file_url', $pcAnalysis, 'PC 上传后未保留首个受控存储路径用于规范 sources');
assertContains('sources 是分析素材的唯一规范列表', $pcAnalysis, 'PC 未收敛为唯一 sources 列表');
assertContains("sources: sourceType === 'image_upload' ? uploadedSources", $pcAnalysis, 'PC 长图切片没有按顺序提交全部受控素材');
assertNotContains('sourceUrl = uploaded.previewUrl', $pcAnalysis, 'PC 上传分析素材仍使用预览 URL 作为所有权凭据');
assertContains('/api/app.ecom_design.source/uploadImage', $pcService, 'PC 分析素材仍使用只检查扩展名的框架通用上传');
assertNotContains("apiUrl('/api/upload/image')", sourceSection($pcService, 'function uploadAnalysisImage', 'function normalizePromptAssistantResult'), 'PC 分析素材仍可绕过应用上传安全边界');
foreach (['MAX_SOURCE_BYTES', 'MAX_IMAGE_DIMENSION = 8192', 'MAX_IMAGE_PIXELS = 16_000_000', '@getimagesize($path)', "in_array(\$extension, \$extensions[\$mime], true)", "'uploads/ecom_design/sources'"] as $needle) {
    assertContains($needle, $sourceController, '应用专用素材上传缺少安全校验');
}
assertContains("'tenant_id' => \$tenantId", $sourceController, '专用素材上传仍依赖框架模型静态副作用写入 tenant_id');
assertContains("Db::name('tenant_file')->insertGetId", $sourceController, '专用素材上传没有显式持久化租户文件记录');
assertContains('setUploadFileByReal($path', $sourceController, '本地素材上传未直接写入公开存储目录');
assertNotContains('UploadService::image', $sourceController, '专用素材上传仍使用未显式写 tenant_id 的框架通用服务');
foreach (['acquireDirectUploadGuard', 'releaseDirectUploadGuard'] as $needle) {
    assertContains($needle, $sourceController, '应用专用素材上传缺少滥用控制');
}
$directUploadGuard = sourceSection($guard, 'public static function acquireDirectUploadGuard(', 'public static function releaseDirectUploadGuard(');
assertNotContains('Cache::', $directUploadGuard, '图片素材上传不应再受缓存频率计数限制');
assertNotContains('DIRECT_UPLOAD_LIMIT', $guard, '图片素材上传不应保留次数上限');
foreach (['MAX_SOURCE_BYTES', 'hasRemoteImportEntitlement', 'acquireNamedLock($activeLock, 0)', 'return $activeLock;'] as $needle) {
    assertContains($needle, $directUploadGuard, '本地素材上传缺少文件、权益或并发保护');
}
foreach (['MAX_AVATAR_UPLOAD_BYTES', 'AVATAR_UPLOAD_WINDOW_SECONDS', 'AVATAR_UPLOAD_LIMIT', 'USER_DAILY_AVATAR_BYTES', 'TENANT_DAILY_AVATAR_BYTES', 'acquireAvatarUploadGuard', 'rollbackAvatarUploadBudget', 'releaseAvatarUploadGuard'] as $needle) {
    assertContains($needle, $guard, '头像上传缺少并发、10分钟频率或用户/租户日存储预算');
}
assertContains("'avatar_bytes'", $guard, '头像预算未使用独立缓存命名空间');
assertContains("acquireNamedLock(\$activeLock, 0)", $guard, '头像上传缺少每用户并发命名锁');
foreach (['assertStoredSourceImage', 'isControlledSourceUri', '旧素材缺少安全校验'] as $needle) {
    assertContains($needle, $guard, '任务引用未对本地/历史素材执行绕过兜底');
}
foreach (['source_videos', 'source_video', 'ownedVideoUri', 'FileEnum::VIDEO_TYPE', 'assertStoredSourceVideo', 'isControlledVideoSourceUri'] as $needle) {
    assertContains($needle, $guard, '参考视频未覆盖规范化、租户归属或受控存储边界');
}
foreach (['MAX_VIDEO_SOURCE_BYTES', 'MAX_VIDEO_SOURCE_DURATION_SECONDS', 'DIRECT_VIDEO_UPLOAD_LIMIT', 'USER_DAILY_VIDEO_BYTES', 'TENANT_DAILY_VIDEO_BYTES', 'acquireDirectVideoUploadGuard', 'rollbackDirectVideoUploadBudget', 'releaseDirectVideoUploadGuard'] as $needle) {
    assertContains($needle, $guard, '参考视频上传缺少大小、频率或日存储预算');
}
assertContains('public const MAX_VIDEO_SOURCE_DURATION_SECONDS = 15.0;', $guard, '受控参考视频上传未锁定当前已开放模型的严格时长包络');
assertContains('private const PLATFORM_MAX_REFERENCE_VIDEO_DURATION_SECONDS = 15.0;', $capabilityService, '模型能力与受控上传的参考视频时长上限发生漂移');
foreach (['function uploadVideo()', 'finfo_file', 'FfmpegCoverService::inspect($path)', 'SourceAssetGuard::assertReferenceVideoProbe($probe)', "'video/mp4'", "'video/quicktime'", "'video/webm'", "'uploads/ecom_design/video-sources'", 'FileEnum::VIDEO_TYPE'] as $needle) {
    assertContains($needle, $sourceController, '参考视频专用上传缺少真实类型、FFprobe 或租户文件记录');
}
assertContains("'source_id' => \$userId", $sourceController, '参考视频上传没有绑定当前用户');
assertContains("'tenant_id' => \$tenantId", $sourceController, '参考视频上传没有绑定当前租户');

$dimensions = new ReflectionMethod(SourceAssetGuard::class, 'assertSafeImageDimensions');
$dimensions->setAccessible(true);
assertSame([8000, 2000], $dimensions->invoke(null, [0 => 8000, 1 => 2000], 'invalid'), '公开素材安全尺寸被错误拒绝');
assertThrows(
    fn() => $dimensions->invoke(null, [0 => 8193, 1 => 1], 'dimension rejected'),
    'dimension rejected',
    '公开素材超长单边未被拒绝'
);
assertThrows(
    fn() => $dimensions->invoke(null, [0 => 8001, 1 => 2000], 'pixels rejected'),
    'pixels rejected',
    '公开素材超总像素未被拒绝'
);

$sourceVideoValues = new ReflectionMethod(SourceAssetGuard::class, 'sourceVideoValues');
$sourceVideoValues->setAccessible(true);
assertSame(
    ['uploads/ecom_design/video-sources/a.mp4', 'uploads/ecom_design/video-sources/b.webm'],
    $sourceVideoValues->invoke(null, [
        'source_videos' => ['uploads/ecom_design/video-sources/a.mp4', 'uploads/ecom_design/video-sources/a.mp4'],
        'source_video' => 'uploads/ecom_design/video-sources/b.webm',
    ]),
    '参考视频别名未收敛为顺序稳定的唯一 source_videos'
);
$rawBounds = new ReflectionMethod(SourceAssetGuard::class, 'assertRawReferenceBounds');
$rawBounds->setAccessible(true);
assertThrows(
    fn() => $rawBounds->invoke(null, ['source_videos' => [
        '/uploads/v1.mp4', '/uploads/v2.mp4', '/uploads/v3.mp4', '/uploads/v4.mp4', '/uploads/v5.mp4',
    ]]),
    '最多允许 4 个原始条目',
    '参考视频原始条目可在去重前绕过平台安全上限'
);
SourceAssetGuard::assertReferenceVideoProbe([
    'success' => true,
    'duration' => 15.0,
]);
assertThrows(
    fn() => SourceAssetGuard::assertReferenceVideoProbe([
        'success' => true,
        'duration' => 30.0,
    ]),
    '时长不能超过 15 秒',
    '绕过前端上传的 30 秒云视频可进入 15 秒参考视频模型'
);

echo 'Source asset contracts passed: owner scope, pinned remote import, image bounds, worker revalidation', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ': ' . $needle);
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertThrows(callable $callback, string $expectedMessage, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if (!str_contains($e->getMessage(), $expectedMessage)) {
            throw new RuntimeException($message . ' actual=' . $e->getMessage());
        }
        return;
    }
    throw new RuntimeException($message);
}

function sourceSection(string $source, string $start, string $end): string
{
    $startAt = strpos($source, $start);
    $endAt = strpos($source, $end, $startAt === false ? 0 : $startAt);
    if ($startAt === false || $endAt === false || $endAt <= $startAt) {
        throw new RuntimeException('无法提取源码契约区段');
    }
    return substr($source, $startAt, $endAt - $startAt);
}
