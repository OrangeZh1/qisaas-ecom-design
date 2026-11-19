<?php
declare(strict_types=1);

use app\ecom_design\service\OutboundUrlGuard;
use app\ecom_design\service\provider\GenericProviderAdapter;

$serverRoot = dirname(__DIR__, 2);
require $serverRoot . '/app/ecom_design/service/OutboundUrlGuard.php';
require $serverRoot . '/app/ecom_design/service/provider/ProviderAdapterInterface.php';
require $serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php';

$adapter = file_get_contents($serverRoot . '/app/ecom_design/service/provider/GenericProviderAdapter.php') ?: '';
$resource = file_get_contents($serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php') ?: '';
$persistence = file_get_contents($serverRoot . '/app/ecom_design/service/ResultPersistenceService.php') ?: '';
$email = file_get_contents($serverRoot . '/app/ecom_design/service/AuthEmailService.php') ?: '';
$tenantInterface = file_get_contents(dirname($serverRoot) . '/tenant/ecom_design/views/ai-interface/index.vue') ?: '';

$defaultHttp = OutboundUrlGuard::inspect('http://8.8.8.8/source.jpg', '公开素材');
assertSame('http', (string)($defaultHttp['scheme'] ?? ''), '公开素材默认兼容 HTTP 时仍被拒绝');
assertSame('80', (string)($defaultHttp['port'] ?? ''), 'HTTP 公开素材端口解析错误');
assertThrows(fn() => OutboundUrlGuard::inspect('http://8.8.8.8/v1', 'HTTPS 专用接口', false), 'HTTPS', '显式 HTTPS-only 边界没有生效');
assertThrows(fn() => OutboundUrlGuard::inspect('https://127.0.0.1/v1'), '私网', '回环接口未被拒绝');
assertThrows(fn() => OutboundUrlGuard::inspect('https://169.254.169.254/latest/meta-data'), '私网', '云元数据地址未被拒绝');
assertThrows(fn() => OutboundUrlGuard::inspect('https://100.64.0.1/v1'), '私网', '运营商共享地址未被拒绝');
assertThrows(fn() => OutboundUrlGuard::inspect('https://100.100.100.200/v1'), '私网', '运营商共享网段中的云元数据地址未被拒绝');
assertThrows(fn() => OutboundUrlGuard::inspect('https://198.18.0.1/v1'), '私网', '基准测试网段未被拒绝');
assertThrows(fn() => OutboundUrlGuard::inspect('https://[::ffff:127.0.0.1]/v1'), '私网', 'IPv4映射回环地址未被拒绝');
assertThrows(fn() => OutboundUrlGuard::inspect('https://[::ffff:169.254.169.254]/v1'), '私网', 'IPv4映射云元数据地址未被拒绝');
foreach (['fec0::1', 'fe00::1', '4000::1', '8000::1'] as $nonGlobalIpv6) {
    assertThrows(fn() => OutboundUrlGuard::inspect('https://[' . $nonGlobalIpv6 . ']/v1'), '私网', '非全局IPv6地址未被拒绝');
}
assertThrows(fn() => OutboundUrlGuard::inspect('https://user:pass@example.com/v1'), '账号信息', 'URL 账号信息未被拒绝');
assertThrows(fn() => OutboundUrlGuard::inspect('https://example.com./v1'), '点号结尾', '尾点域名可绕过 cURL DNS 固定');
assertThrows(fn() => OutboundUrlGuard::inspectHost('127.0.0.1', 465, 'SMTP 服务器'), '私网', 'SMTP 回环地址未被拒绝');
assertSame('8.8.8.8', OutboundUrlGuard::inspectHost('8.8.8.8', 443)['addresses'][0] ?? '', '公网 IPv4 被错误拒绝');
assertSame('2001:4860:4860::8888', OutboundUrlGuard::inspectHost('2001:4860:4860::8888', 443)['addresses'][0] ?? '', '公网 IPv6 被错误拒绝');

$cancelAdapter = new GenericProviderAdapter([]);
$cancelAccepted = new ReflectionMethod(GenericProviderAdapter::class, 'cancellationAccepted');
$cancelAccepted->setAccessible(true);
foreach ([[], ['status' => 'processing'], ['status' => 'pending'], ['code' => 200], ['success' => false]] as $unconfirmed) {
    assertFalse($cancelAccepted->invoke($cancelAdapter, $unconfirmed), '供应商未明确确认取消却被判定成功');
}
assertTrue($cancelAccepted->invoke($cancelAdapter, ['success' => true]), '供应商 success=true 未被识别');
assertTrue($cancelAccepted->invoke($cancelAdapter, ['status' => 'cancelled']), '供应商 cancelled 状态未被识别');

assertContains('CURLOPT_RESOLVE', $adapter, '出站请求没有固定安全校验后的 DNS 结果');
assertContains("CURLOPT_PROXY => ''", $adapter, '供应商请求仍可能被环境代理绕过 DNS 固定');
assertContains("CURLOPT_NOPROXY => '*'", $persistence, '结果下载仍可能被环境代理绕过 DNS 固定');
assertContains("OutboundUrlGuard::inspect(\$url, '供应商结果', true)", $persistence, '供应商结果下载未默认兼容 HTTP/HTTPS');
assertContains('CURLOPT_RESOLVE => [$target[\'resolve\']]', $persistence, '供应商结果下载没有固定安全校验后的 DNS 结果');
assertContains('CURLPROTO_HTTP | CURLPROTO_HTTPS', $persistence, '供应商结果 cURL 未同步兼容 HTTP/HTTPS');
assertContains("OutboundUrlGuard::inspect(\$url, 'AI 接口', true)", $adapter, '供应商请求未默认启用 HTTP/HTTPS 兼容');
assertContains('CURLPROTO_HTTP | CURLPROTO_HTTPS', $adapter, '开启 HTTP 兼容后 cURL 协议限制未同步更新');
assertContains('min(300, max(10', $adapter, '供应商超时没有安全上限');
assertContains('MAX_RESPONSE_BYTES', $adapter, '供应商响应体缺少内存上限');
assertContains('CURLOPT_WRITEFUNCTION', $adapter, '供应商响应体未采用限流写入回调');
assertContains('cancellationAccepted', $adapter, '供应商取消接口仍仅凭HTTP 2xx判定成功');
assertContains("array_key_exists('success', \$response)", $adapter, '供应商取消未要求显式 success=true');
assertContains("unset(\$extra['allow_insecure_http'])", $resource, '历史 HTTP 开关字段未清理');
assertContains('self::assertSafeEndpoints(', $resource, '自定义接口保存未统一校验所有端点');
assertContains("'自定义 AI 接口'", $resource, '自定义接口端点校验缺少明确边界');
assertContains('OutboundUrlGuard::inspect($baseUrl, $label, true)', $resource, '自定义接口保存未默认支持 HTTP/HTTPS');
assertContains('HTTP/HTTPS 均可使用', $tenantInterface, '管理端未明确说明供应商接口默认兼容 HTTP/HTTPS');
assertNotContains('customExtra.allow_insecure_http', $tenantInterface, '供应商 HTTP 兼容仍要求管理员额外开启按钮');
assertContains("['authorization', 'proxy-authorization', 'host', 'content-length']", $resource, '危险自定义请求头未被阻止');
assertContains("OutboundUrlGuard::inspectHost(\$host, \$port, 'SMTP 服务器')", $email, 'SMTP 未固定到安全解析后的公网地址');
assertContains("['ssl', 'tls']", $email, 'SMTP 仍允许明文认证或验证码传输');

echo 'Outbound URL guard contracts passed: provider/source HTTP+HTTPS, public IP only, DNS pinning and safe headers', PHP_EOL;

function assertThrows(callable $callback, string $expected, string $message): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        if (str_contains($e->getMessage(), $expected)) {
            return;
        }
        throw new RuntimeException($message . ' actual=' . $e->getMessage());
    }
    throw new RuntimeException($message);
}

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

function assertFalse(bool $value, string $message): void
{
    if ($value) throw new RuntimeException($message);
}

function assertTrue(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}

function assertSame(string $expected, string $actual, string $message): void
{
    if ($expected !== $actual) throw new RuntimeException($message . ' actual=' . $actual);
}
