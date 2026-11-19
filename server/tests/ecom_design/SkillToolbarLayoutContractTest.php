<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$view = file_get_contents($projectRoot . '/tenant/ecom_design/views/skill/index.vue') ?: '';

assertContains('justify-content: space-between', $view, 'Skill 新增按钮没有与同类列表工具栏统一为两端对齐');
assertContains('flex-direction: column', $view, 'Skill 工具栏缺少窄屏纵向排列');
assertContains('.skill-toolbar .el-button { margin-left: 0; }', $view, '窄屏按钮仍可能继承额外左边距');
assertNotContains('justify-content: flex-start', $view, 'Skill 新增按钮仍紧贴标题说明');

echo 'Skill toolbar layout contracts passed: desktop alignment and responsive stacking', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}
