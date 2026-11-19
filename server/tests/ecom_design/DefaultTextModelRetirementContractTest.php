<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$installSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/install.sql');
$updateSql = (string)file_get_contents($projectRoot . '/app/ecom_design/database/update.sql');

$purePlaceholderSeeds = [
    "(0,'default_openai_compatible','默认 OpenAI 兼容接口'",
    "(0,'default_text','默认文本模型'",
    "(0,'default_vision','默认视觉模型'",
    "(0,'default_image','默认图片模型'",
    "(0,'default_video','默认视频模型'",
];
foreach ([[$installSql, 'install.sql'], [$updateSql, 'update.sql']] as [$sql, $label]) {
    foreach ($purePlaceholderSeeds as $seedMarker) {
        assertNotContains($seedMarker, $sql, $label . ' 不得播种纯占位接口或模型');
    }
}

assertContains('-- v1.4.1 AI 配置收口', $updateSql, 'update.sql 缺少 v1.4.1 AI 配置收口标记');

$modelFingerprints = [
    'default_text' => '734b6e60400f36f3f7473a254137b2d5666f5f7566552a06f8ae14d80c181232',
    'default_vision' => '9d000439d27fd0226f864b3eb74bc99264cf69d08b38418d831d7396a6dd56a8',
    'default_image' => '7aa8ae84b457f373dfc36e7d47ba5fb9d9ab99368c3d76fe918e209f56228374',
    'default_image_legacy_mode' => 'a2829978c874dcc3adb0fcb97fbfbab5161091be0e9a1639fbb0e179d88adbac',
    'default_video' => '2b366c1496d23eda19610eccaf924473239b444aa225841c9590cb8afcac74aa',
];
foreach ($modelFingerprints as $modelCode => $fingerprint) {
    if ($modelCode !== 'default_image_legacy_mode') {
        assertContains("models.`code` = '" . $modelCode . "'", $updateSql, 'update.sql 缺少严格占位模型编码');
    }
    assertContains($fingerprint, $updateSql, 'update.sql 缺少严格占位模型参数指纹 ' . $modelCode);
}

foreach ([
    'CREATE TEMPORARY TABLE `ecom_v141_placeholder_model`',
    'INSERT IGNORE INTO `ecom_v141_placeholder_model` (`model_id`,`tenant_id`,`code`,`interface_code`)',
    "WHERE models.`interface_code` = 'default_openai_compatible'",
    'AND models.`context_length` = 0',
    'AND models.`max_output` = 0',
    'AND models.`unit_cost` = 0',
    "AND BINARY models.`remark` = BINARY '一期占位模型，不触发真实AI调用。'",
    "AND BINARY models.`remark` = BINARY '一期视频占位模型，不触发真实AI调用。'",
    'JOIN `ecom_v141_placeholder_model` AS placeholders ON placeholders.`model_id` = models.`id`',
    'SET models.`status` = 0',
    'WHERE models.`status` <> 0 OR models.`delete_time` = 0',
] as $cleanupGuard) {
    assertContains($cleanupGuard, $updateSql, 'update.sql 没有按严格指纹识别并收口历史占位模型');
}

foreach ([
    'DELETE models',
    'SELECT 1 FROM `__PREFIX__ed_generation_task` AS tasks',
    'SELECT 1 FROM `__PREFIX__ed_analysis_task` AS tasks',
    'SELECT 1 FROM `__PREFIX__ed_ai_execution_attempt` AS attempts',
    '(tasks.`model_code` = models.`code` AND tasks.`interface_code` = models.`interface_code`)',
    '(tasks.`fallback_model_code` = models.`code` AND tasks.`interface_code` = models.`interface_code`)',
    'attempts.`model_code` = models.`code`',
    'attempts.`interface_code` = models.`interface_code`',
] as $historyGuard) {
    assertContains($historyGuard, $updateSql, 'update.sql 物理删除占位模型前缺少任务/尝试历史或接口编码保护');
}

foreach ([
    'CREATE TEMPORARY TABLE `ecom_v141_placeholder_interface`',
    'INSERT IGNORE INTO `ecom_v141_placeholder_interface` (`interface_id`)',
    'DELETE interfaces',
    'JOIN `ecom_v141_placeholder_interface` AS placeholders',
    "WHERE interfaces.`code` = 'default_openai_compatible'",
    "SHA2(COALESCE(interfaces.`extra_config`, ''), 256) = 'd8282941afc4d1cb52685c080c9c4dc29c6542e7be395840e21c20dc803a7ca3'",
    "OR BINARY interfaces.`extra_config` = BINARY '[]'",
    "OR BINARY interfaces.`extra_config` = BINARY '{}'",
    'BINARY interfaces.`capabilities` = BINARY \'["text","image","vision","video"]\'',
    "BINARY interfaces.`extra_config` IN (BINARY '[]', BINARY '{}')",
    "BINARY interfaces.`remark` = BINARY '一期仅保存配置，不触发真实AI调用。'",
    'tasks.`interface_code` = interfaces.`code`',
    'attempts.`interface_code` = interfaces.`code`',
    'SET interfaces.`status` = 0',
    'interfaces.`delete_time` = IF(interfaces.`delete_time` = 0, UNIX_TIMESTAMP(), interfaces.`delete_time`)',
    'DROP TEMPORARY TABLE IF EXISTS `ecom_v141_placeholder_interface`',
] as $interfaceGuard) {
    assertContains($interfaceGuard, $updateSql, 'update.sql 没有严格保护并清理默认占位接口');
}

echo 'Default placeholder retirement contracts passed: seeds removed, strict fingerprints and history guards retained', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' found=' . $needle);
    }
}
