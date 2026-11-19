<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$source = file_get_contents($projectRoot . '/tenant/ecom_design/views/ai-interface/index.vue') ?: '';
$built = file_get_contents($projectRoot . '/tenant/dist-app/ecom_design/ai-interface/index.js') ?: '';
$logic = file_get_contents($projectRoot . '/server/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';

foreach ([$source, $built] as $content) {
    assertContains('抠抠图背景移除', $content, 'AI 接口页面缺少抠抠图供应商入口');
    assertContains('X-API-Key', $content, 'AI 接口页面没有说明抠抠图密钥格式');
    assertContains('连接 AI 服务商', $content, '抠图模板没有归入简易服务商连接向导');
    assertContains('自定义接口 / 高级配置', $content, '通用编辑与自定义能力没有保留独立高级入口');
    assertNotContains('AI 智能抠图接口', $content, 'AI 接口页面仍保留写死的顶部抠图专属卡片');
    assertNotContains('data-koukoutu-config', $content, 'AI 接口页面仍保留独立抠图快捷入口标记');
    assertNotContains('openKoukoutuConfig', $content, 'AI 接口页面仍保留独立抠图快捷入口处理器');
    assertNotContains('koukoutuInterface', $content, 'AI 接口页面仍为独立抠图入口维护额外接口状态');
    assertContains('多米 AI', $content, 'AI 接口向导缺少多米服务商分组');
    assertContains('智谱 AI', $content, 'AI 接口向导缺少智谱服务商分组');
    assertContains('DeepSeek', $content, 'AI 接口向导缺少 DeepSeek 服务商分组');
    assertContains('同一服务商的 API Key 只需填写一次', $content, 'AI 接口页面没有说明同账号凭据自动复用');
    assertNotContains('Worker 命令', $content, 'AI 接口页面不应展示 Worker 诊断状态');
    assertNotContains('任务执行器：', $content, 'AI 接口页面不应展示任务执行器诊断状态');
    assertNotContains('FFmpeg：', $content, 'AI 接口页面不应展示 FFmpeg 诊断状态');
    assertNotContains('ffprobe：', $content, 'AI 接口页面不应展示 ffprobe 诊断状态');
}

assertContains("value: 'koukoutu'", $source, 'AI 接口供应商筛选缺少 koukoutu');
assertContains("provider_type === 'koukoutu'", $source, '抠抠图模板没有独立配置提示');
assertContains("KOUKOUTU_TEMPLATE_CODE = 'koukoutu_background_removal'", $source, '抠图模板没有稳定的专用编码');
assertContains("KOUKOUTU_INTERFACE_CODE = 'background_remove_api'", $source, '抠图模板未绑定背景移除模型使用的稳定接口编码');
assertContains('? KOUKOUTU_INTERFACE_CODE', $source, '抠图模板保存时仍可能生成随机接口编码');
assertContains("Number(right.code === KOUKOUTU_TEMPLATE_CODE)", $source, '抠图模板未置顶，仍可能被埋在通用模板列表底部');
assertContains('@click="openEdit(row)">编辑</el-button>', $source, '抠图接口没有统一归入普通列表编辑入口');
assertContains("v-perms=\"['app.ecom_design.ai_interface/edit']\"", $source, '普通列表编辑入口缺少接口编辑权限');
assertSame(7, substr_count($source, 'await loadConfig()'), '向导新增/密钥更换、高级保存、状态切换、删除与初始化后没有同步刷新接口列表');
assertContains('v-if="!isKoukoutuTemplate" label="能力分配"', $source, '抠图配置仍展示无关的通用能力分配');
assertContains('v-if="!isKoukoutuTemplate" v-model="advancedNames"', $source, '抠图配置仍展示无关的高级 Provider 字段');
assertContains('不会下发到 PC 前台或写入浏览器日志', $source, '租户后台没有明确凭证服务端边界');
assertContains('已保存密钥不可读取', $source, '租户后台没有说明抠抠图凭据为服务端只写');
assertContains('editForm.id && !isKoukoutuTemplate', $source, '抠抠图模板仍显示读取已保存凭据按钮');
assertContains('if (!editForm.id || isKoukoutuTemplate.value) return', $source, '抠抠图模板仍可触发凭据读取请求');
assertNotContains('凭证加密保存在服务端', $source, '租户后台不得在没有应用层加密实现时宣称凭证已加密存储');
assertNotContains('environment-row', $source, 'AI 接口页面不应保留已删除环境状态区域的样式或模板');
assertNotContains('AiInterfaceResourceService::environment()', $logic, 'AI 接口配置请求不应继续执行已删除的 Worker/FFmpeg 环境探测');

echo 'Koukoutu tenant interface UI contracts passed: unified list edit, recommended setup, built-in blueprint and write-only credential', PHP_EOL;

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

function assertSame(int $expected, int $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected=' . $expected . ' actual=' . $actual);
    }
}
