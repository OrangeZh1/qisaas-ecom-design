<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$script = file_get_contents($projectRoot . '/tenant/build-app.mjs') ?: '';

assertContains("process.env.QISAAS_TENANT_NODE_MODULES", $script, '租户构建没有保留显式依赖目录入口');
assertContains("'..', 'pc', 'node_modules'", $script, '租户构建没有使用当前项目的完整 PC 依赖作为候选');
assertContains("createRequire(path.join(root, 'package.json'))('@vue/compiler-sfc')", $script, '租户构建只检查文件存在，没有验证编译器可加载');
assertContains('catch {', $script, '租户构建无法跳过损坏或不完整的候选依赖目录');

echo 'Tenant build dependency resolution contracts passed: explicit, local and loadable candidates', PHP_EOL;

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}
