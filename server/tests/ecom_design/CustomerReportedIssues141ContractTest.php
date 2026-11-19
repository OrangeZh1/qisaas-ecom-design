<?php
declare(strict_types=1);

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);

$execution = file_get_contents($serverRoot . '/app/ecom_design/service/AiExecutionService.php') ?: '';
$resources = file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php') ?: '';
$ffmpeg = file_get_contents($serverRoot . '/app/ecom_design/service/FfmpegCoverService.php') ?: '';
$tenantTask = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/GenerationTaskLogic.php') ?: '';
$modelLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiModelLogic.php') ?: '';
$credentialController = file_get_contents($serverRoot . '/app/tenantapi/controller/app/ecom_design/AiInterfaceController.php') ?: '';
$installSql = file_get_contents($projectRoot . '/app/ecom_design/database/install.sql') ?: '';
$updateSql = file_get_contents($projectRoot . '/app/ecom_design/database/update.sql') ?: '';

assertContains('private static function processImageBatch(', $execution, '多米多图缺少顺序单图编排');
assertContains("=== 'duomi_image2'", $execution, '多图编排未限定到客户使用的多米 Image2 模板');
assertContains('$context[\'params\'][\'generate_count\'] = 1', $execution, '多图子请求未固定 generate_count=1');
assertContains('$context[\'params\'][\'count\'] = 1', $execution, '多图子请求未固定 count=1');
assertContains("'image_batch_orchestration'", $execution, '多图编排状态未持久化，Worker 重入会丢失进度');
assertContains("'external_task_ids'", $execution, '多图编排未保留全部供应商任务编号');
assertContains("'generation_output_count_mismatch'", $execution, '普通多图任务仍可能在返回数量不足时静默成功');
assertContains('$distinct = count(array_unique(', $execution, '多图成功前未排除供应商重复结果');
assertContains('其中不同结果 ', $execution, '多图数量不足缺少明确失败原因');
assertContains('$savedIds = array_values(array_unique(', $execution, '多图持久化未按不同结果 ID 复核最终保存数量');
assertContains('已阻止不完整任务成功结算', $execution, '多图持久化数量不足仍可能误报任务成功');

assertContains('use app\\common\\service\\FileService;', $tenantTask, '租户任务详情未接入统一文件 URL 解析');
assertContains('foreach ([\'file_url\', \'thumb_url\'] as $field)', $tenantTask, '租户任务详情未同时转换原图和缩略图 URL');
assertContains('FileService::getFileUrl($uri)', $tenantTask, '云存储对象键仍会由浏览器按站点域名解析');

foreach (['/www/server/ffmpeg', '/www/server/ffmpeg/bin', '/www/server/panel/pyenv/bin'] as $baotaPath) {
    assertContains($baotaPath, $resources, 'FFmpeg 探测缺少宝塔常见目录：' . $baotaPath);
}
foreach (['proc_open', 'proc_get_status', 'proc_close'] as $function) {
    assertContains("function_exists('$function')", $resources, 'FFmpeg 运行环境未检查 PHP 函数：' . $function);
}
assertContains('ECOM_DESIGN_FFMPEG_BIN / ECOM_DESIGN_FFPROBE_BIN', $ffmpeg, 'FFmpeg 错误未提供宝塔 PHP-FPM 可执行路径配置建议');
assertContains('PHP proc_open/proc_get_status/proc_close 被禁用', $ffmpeg, 'FFmpeg 错误未区分 PHP 禁用进程函数');

assertContains('detachSceneAssignments($tenantId, $codes)', $modelLogic, '模型删除仍会被场景引用永久阻止');
assertContains('$updates[\'status\'] = 0', $modelLogic, '无兜底模型时未自动停用依赖场景');
assertContains('$updates[\'model_code\'] = $fallback', $modelLogic, '有可用兜底时未自动提升为主模型');
assertContains("->where('tenant_id', \$tenantId)", $modelLogic, '模型删除可能错误修改系统租户公共场景');
assertContains('public function viewCredential()', $credentialController, '读取已保存凭据路由缺失');
assertContains('public function viewSecret()', $credentialController, '读取已保存凭据缺少旧客户端兼容路由');

foreach ([$installSql, $updateSql] as $sql) {
    assertContains("`code` = 'background_remove_model'", $sql, '背景移除能力升级未锁定稳定模型编码');
    assertContains("`model_name` = 'background-removal'", $sql, '背景移除能力升级未锁定供应商模型');
    assertContains("`interface_code` = 'background_remove_api'", $sql, '背景移除能力升级未锁定接口编码');
    assertContains('`default_params` = \'{"param_schema":', $sql, '背景移除能力升级缺少完整内置参数回填');
    assertContains("`code` = 'background_remove_model'", $sql, '背景移除能力升级缺少稳定编码边界');
}
assertContains('@ecom_koukoutu_wan_mismatch_extra_config', $updateSql, '历史错配清理未锁定候选 extra_config 指纹');
if (!preg_match('/DELETE\s+dirty\s+FROM\s+`__PREFIX__ed_ai_interface`\s+AS\s+dirty(?<body>.*?);/is', $updateSql, $mismatchDelete)) {
    throw new RuntimeException('update.sql 缺少历史抠图/Wan 错配清理语句');
}
$mismatchDeleteSql = (string)($mismatchDelete[0] ?? '');
foreach ([
    "BINARY dirty.`code` = BINARY 'background_remove_api'" => '历史错配清理未锁定系统种子稳定编码',
    "BINARY dirty.`name` = BINARY '抠抠图背景移除接口'" => '升级未清理名称与模板错配的未配置历史接口',
    "dirty.`template_code` = 'aliyun_wan_image'" => '历史脏接口清理未严格限定错误的 Wan 模板',
    "dirty.`model_image` = 'background-removal'" => '历史错配清理未锁定原抠图模型残留指纹',
    "BINARY dirty.`remark` = BINARY 'AI 工具背景移除专用接口；API Key 仅保存在租户后端，未配置前不会提交任务。'" => '历史错配清理未锁定系统种子备注指纹',
    'BINARY dirty.`capabilities` = BINARY @ecom_koukoutu_wan_mismatch_capabilities' => '历史错配清理未锁定候选 capabilities 完整指纹',
    'BINARY dirty.`extra_config` = BINARY @ecom_koukoutu_wan_mismatch_extra_config' => '历史错配清理未锁定候选 extra_config 完整指纹',
    'NOT EXISTS (' => '历史脏接口清理缺少模型或活动任务引用保护',
] as $needle => $message) {
    assertContains($needle, $mismatchDeleteSql, $message);
}

echo 'Customer reported issue contracts passed: Baota FFmpeg, exact multi-image, background removal and cloud URLs', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}
