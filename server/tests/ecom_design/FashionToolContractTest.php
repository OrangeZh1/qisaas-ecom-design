<?php
declare(strict_types=1);

use app\ecom_design\service\FashionToolService;

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
require_once $serverRoot . '/app/ecom_design/service/FashionToolService.php';

$tryOn = privateFashionMethod('normalizeTryOn');
$background = privateFashionMethod('normalizeBackground');
$pose = privateFashionMethod('normalizePose');
$integerRange = privateFashionMethod('integerRange');
$normalizeRequestId = privateFashionMethod('normalizeClientRequestId');

$base = [
    'model_image' => 'uploads/ecom_design/sources/model.png',
    'ratio' => '3:4',
    'generate_count' => 1,
];

$single = $tryOn->invoke(null, $base, [
    'fashion_mode' => 'single',
    'fashion_prompt' => '保持衣摆自然垂坠并贴合腰线',
    'garments' => [['category' => 'top', 'image' => 'uploads/ecom_design/sources/top.png']],
]);
assertFashionSame(['model', 'garment:top'], $single['reference_roles'] ?? [], '单件换装参考图角色顺序错误');
assertFashionSame(2, count($single['source_images'] ?? []), '单件换装没有生成模特+服装参考图');
foreach ([
    '只修改服装实际覆盖区域',
    '版型轮廓',
    '长短比例',
    '面料厚薄',
    '图案的内容、尺度、方向、位置和密度',
    '蕾丝',
    '肩带',
    '手部和手指',
    '背景、构图、镜头',
    '禁止重新设计',
    '保持衣摆自然垂坠并贴合腰线',
] as $promptBoundary) {
    assertFashionContains($promptBoundary, (string)($single['prompt'] ?? ''), 'AI 换装提示词缺少服装复刻或人物锁定边界');
}

$multi = $tryOn->invoke(null, $base, [
    'fashion_mode' => 'multi',
    'garments' => [
        ['category' => 'shoes', 'image' => 'uploads/ecom_design/sources/shoes.png'],
        ['category' => 'outerwear', 'image' => 'uploads/ecom_design/sources/coat.png'],
        ['category' => 'top', 'image' => 'uploads/ecom_design/sources/top.png'],
    ],
]);
assertFashionSame(
    ['model', 'garment:top', 'garment:outerwear', 'garment:shoes'],
    $multi['reference_roles'] ?? [],
    '多件换装没有按固定服装分类顺序组装参考图'
);
assertFashionThrows(static fn() => $tryOn->invoke(null, $base, [
    'fashion_mode' => 'multi',
    'garments' => [
        ['category' => 'dress', 'image' => 'dress.png'],
        ['category' => 'top', 'image' => 'top.png'],
    ],
]), '连衣裙与上衣冲突未被拒绝');
assertFashionThrows(static fn() => $tryOn->invoke(null, $base, [
    'fashion_mode' => 'multi',
    'garments' => [['category' => 'top', 'image' => 'top.png']],
]), '多件上身少于两件未被拒绝');

$presetBackground = $background->invoke(null, $base, [
    'background' => ['mode' => 'preset', 'preset_code' => 'white_studio', 'prompt' => '增加柔和的侧逆光'],
]);
assertFashionSame(['model'], $presetBackground['reference_roles'] ?? [], '预设换背景不应加入第二张参考图');
assertFashionContains('仅将背景替换为', (string)($presetBackground['prompt'] ?? ''), '背景提示词没有锁定只替换背景');
assertFashionContains('增加柔和的侧逆光', (string)($presetBackground['prompt'] ?? ''), '预设背景没有接收润色后的补充要求');
$promptBackground = $background->invoke(null, $base, [
    'background' => ['mode' => 'prompt', 'prompt' => '雨后的巴黎街头'],
]);
assertFashionContains('雨后的巴黎街头', (string)($promptBackground['prompt'] ?? ''), '自定义背景描述未进入服务端提示词');
$referenceBackground = $background->invoke(null, $base, [
    'background' => ['mode' => 'reference', 'reference_image' => 'uploads/ecom_design/sources/background.jpg'],
]);
assertFashionSame(['model', 'background_reference'], $referenceBackground['reference_roles'] ?? [], '背景参考图角色顺序错误');

$poseResult = $pose->invoke(null, $base, [
    'pose' => ['preset_codes' => ['walking', 'seated'], 'prompt' => '看向镜头'],
]);
assertFashionSame(['model'], $poseResult['reference_roles'] ?? [], '动作裂变只能提交一张模特参考图');
assertFashionContains('互不重复', (string)($poseResult['prompt'] ?? ''), '动作裂变提示词没有要求同批动作去重');
assertFashionThrows(static fn() => $pose->invoke(null, $base, ['pose' => ['preset_codes' => [], 'prompt' => '']]), '空动作要求未被拒绝');

assertFashionSame(1, $integerRange->invoke(null, 1, 1, 10, 'invalid'), '数量下界错误');
assertFashionSame(10, $integerRange->invoke(null, '10', 1, 10, 'invalid'), '数量上界错误');
foreach ([0, 11, 1.5, '2.5', null] as $invalidCount) {
    assertFashionThrows(static fn() => $integerRange->invoke(null, $invalidCount, 1, 10, 'invalid'), '非法自定义数量未被拒绝');
}
$requestId = '6ba7b810-9dad-4e7d-80b4-00c04fd430c8';
assertFashionSame($requestId, $normalizeRequestId->invoke(null, strtoupper($requestId)), 'UUID v4 未规范化');
assertFashionThrows(static fn() => $normalizeRequestId->invoke(null, '6ba7b810-9dad-1e7d-80b4-00c04fd430c8'), '非 UUID v4 请求键未被拒绝');

$fashionSource = fashionRead($serverRoot . '/app/ecom_design/service/FashionToolService.php');
$appData = fashionRead($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php');
$assetService = fashionRead($serverRoot . '/app/ecom_design/service/GenerationResultAssetService.php');
$interfaceResource = fashionRead($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php');
$interfaceLogic = fashionRead($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php');
$interfaceView = fashionRead($projectRoot . '/tenant/ecom_design/views/ai-interface/index.vue');
$skillTypes = json_decode(fashionRead($projectRoot . '/app/ecom_design/config/skill-types.json'), true, 512, JSON_THROW_ON_ERROR);
$installSql = fashionRead($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = fashionRead($projectRoot . '/app/ecom_design/database/update.sql');

foreach (['fashion_try_on', 'model_background', 'pose_variation'] as $code) {
    assertFashionContains("'{$code}'", $fashionSource, '服务端缺少 AI 换装工具编码');
    foreach ([$installSql, $updateSql] as $sql) {
        assertFashionContains("(0,'{$code}'", $sql, 'SQL 缺少 Skill/场景/开关种子：' . $code);
    }
}
foreach (['1:1', '3:4', '4:3', '9:16'] as $ratio) {
    assertFashionContains("'{$ratio}'", $fashionSource, '服务端缺少输出比例：' . $ratio);
}
foreach ([$installSql, $updateSql] as $sql) {
    assertFashionContains('"base_credits":6,"unit":"image","max_count":10', $sql, 'AI 换装场景没有按 6 积分/成功图片配置');
    assertFashionContains('INSERT IGNORE INTO `__PREFIX__ed_material_type`', $sql, '工具开关种子不支持幂等安装');
    assertFashionContains('INSERT IGNORE INTO `__PREFIX__ed_skill`', $sql, 'Skill 种子不支持幂等安装');
    assertFashionContains('INSERT IGNORE INTO `__PREFIX__ed_ai_scene_assignment`', $sql, '场景种子不支持幂等安装');
    assertFashionContains('DROP TEMPORARY TABLE IF EXISTS `ecom_v152_active_tenant`', $sql, '租户升级临时表不可安全重复执行');
    assertFashionNotContains('INSERT_YOUR_API_KEY_HERE', $sql, 'SQL 中禁止出现明文示例密钥');
}
$toolType = array_values(array_filter($skillTypes['skill_types'] ?? [], static fn(array $row): bool => ($row['code'] ?? '') === 'tool'))[0] ?? [];
assertFashionSame(['model_image', 'garment_images', 'background_reference'], $toolType['source_types'] ?? [], '现有 tool Skill 类型没有声明完整输入来源');
assertFashionContains('只改背景', (string)($toolType['risk_policy'] ?? ''), 'tool Skill 类型缺少换背景风险边界');
assertFashionContains('只改姿态', (string)($toolType['risk_policy'] ?? ''), 'tool Skill 类型缺少动作裂变风险边界');

assertFashionContains('self::assertToolEnabled($tenantId, $skillCode)', $fashionSource, '服务端生成接口没有执行工具开关防绕过');
assertFashionContains("where(['tenant_id' => \$tenantId, 'code' => \$code])", $fashionSource, '工具开关没有优先读取租户记录');
assertFashionContains("intval(\$row['delete_time'] ?? 0) > 0", $fashionSource, '服务端没有拒绝软删除工具');
assertFashionContains('SourceAssetGuard::normalizeParams($params, $tenantId, $userId)', $appData, 'AI 换装参考图未执行所有权校验');
assertFashionContains('FashionToolService::finalizeOwnedParams($params)', $appData, '所有权校验后没有重新绑定固定素材角色');
assertFashionContains("where('tasks.user_id', \$userId)", $assetService, '作品复用没有校验当前用户所有权');
assertFashionContains("where('results.result_type', 'image')", $assetService, '作品复用没有限制为图片结果');
assertFashionContains("where('results.status', 'succeeded')", $assetService, '作品复用没有限制为成功落库的结果');
assertFashionContains("whereIn('tasks.status', ['success', 'succeeded', 'completed'])", $assetService, '作品复用允许非成功任务');
assertFashionNotContains('result_url', $assetService, '作品复用服务不应信任客户端结果 URL');
assertFashionContains('inspectImageFile($sourcePath)', $assetService, '作品复用仍信任历史文件后缀而未检测真实内容');
assertFashionContains("'image/gif' => 'gif'", $assetService, '作品复用与已支持的 GIF 生成结果格式不一致');
assertFashionContains('OutboundUrlGuard::inspect($url', $assetService, '云存储作品复用缺少 SSRF 和 DNS 固定校验');
assertFashionContains('CURLOPT_RESOLVE', $assetService, '云存储作品下载未锁定已验证 DNS');
assertFashionContains('MAX_SOURCE_BYTES', $assetService, '作品复用缺少素材文件大小上限');
assertFashionContains('MAX_IMAGE_PIXELS', $assetService, '作品复用缺少图片像素上限');
assertFashionContains("'fashion_suite' => FashionToolService::readiness(\$tenantId)", $interfaceLogic, '一键配置接口没有返回套件就绪状态');
assertFashionContains('FashionToolService::bootstrapTenantDefaults($tenantId)', $interfaceResource, 'Image2 保存后没有补齐 Skill 与工具开关');
assertFashionContains('soft-deleted rows always win', $fashionSource, '一键配置没有声明保留软删除配置');
assertFashionContains('Image2 一键配置必须尊重管理员删除模型', $interfaceResource, 'Image2 一键配置仍可能复活软删除模型');
assertFashionNotContains('fashion-suite-card', $interfaceView, 'AI 接口页不应额外展示换装套件区域');
assertFashionNotContains('同步套件配置', $interfaceView, 'AI 接口页不应提供重复的套件同步入口');

require_once $serverRoot . '/app/ecom_design/service/GenerationResultAssetService.php';
$inspectImage = new ReflectionMethod(\app\ecom_design\service\GenerationResultAssetService::class, 'inspectImageFile');
$inspectImage->setAccessible(true);
$misleadingImage = tempnam(sys_get_temp_dir(), 'fashion_asset_');
if ($misleadingImage === false) throw new RuntimeException('无法创建作品类型契约临时文件');
$misleadingJpg = $misleadingImage . '.jpg';
@unlink($misleadingImage);
$pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
if (!is_string($pngBytes) || file_put_contents($misleadingJpg, $pngBytes) !== strlen($pngBytes)) {
    @unlink($misleadingJpg);
    throw new RuntimeException('无法写入作品类型契约临时文件');
}
try {
    $inspected = $inspectImage->invoke(null, $misleadingJpg);
    assertFashionSame('png', $inspected['extension'] ?? '', '历史 .jpg 后缀的真实 PNG 作品未按内容识别');
    assertFashionSame(1, $inspected['width'] ?? 0, '作品真实宽度未从图片内容读取');
    assertFashionSame(1, $inspected['height'] ?? 0, '作品真实高度未从图片内容读取');
} finally {
    @unlink($misleadingJpg);
}

echo "AI fashion contracts passed: structured modes, ordered owned inputs, switches, works reuse and idempotent turnkey seeds\n";

function privateFashionMethod(string $name): ReflectionMethod
{
    $method = new ReflectionMethod(FashionToolService::class, $name);
    $method->setAccessible(true);
    return $method;
}

function fashionRead(string $path): string
{
    $source = file_get_contents($path);
    if (!is_string($source) || $source === '') throw new RuntimeException('源码不存在或为空：' . $path);
    return str_replace(["\r\n", "\r"], "\n", $source);
}

function assertFashionSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
}

function assertFashionContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) throw new RuntimeException($message . ' missing=' . $needle);
}

function assertFashionNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) throw new RuntimeException($message . ' unexpected=' . $needle);
}

function assertFashionThrows(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
}
