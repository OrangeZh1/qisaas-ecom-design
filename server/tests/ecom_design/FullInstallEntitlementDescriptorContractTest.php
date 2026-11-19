<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/scripts/release/full-install-descriptors.php';

$framework = getenv('QISAAS_FRAMEWORK_ROOT');
$image2 = getenv('QISAAS_IMAGE2_ROOT');
fullInstallContract($framework && $image2, '请通过 QISAAS_FRAMEWORK_ROOT、QISAAS_IMAGE2_ROOT 指定公开框架及 Image2 的源码目录');
$framework .= '/server';
$image2 .= '/server/app/image2';
$ecom = dirname(__DIR__, 3) . '/app/ecom_design';

function expectPackageRejection(callable $verify, string $reason): void
{
    try {
        $verify();
    } catch (RuntimeException $e) {
        fullInstallContract(str_contains($e->getMessage(), $reason), '未命中预期拒绝原因：' . $e->getMessage());
        return;
    }
    throw new RuntimeException("损坏的包仍然通过：$reason");
}

foreach ([false, true] as $withImage2) {
    $root = sys_get_temp_dir() . '/qisaas-package-contract-' . bin2hex(random_bytes(12));
    $codes = $withImage2 ? ['image2', 'ecom_design'] : ['ecom_design'];
    $sources = ['ecom_design' => $ecom, 'image2' => $image2];
    $buildId = 'descriptor-contract';
    $verify = static fn () => fullInstallDescriptors($root, $buildId, false);
    try {
        foreach (['config', 'public/install/db', ...array_map(fn ($code) => "app/$code", $codes)] as $dir) {
            fullInstallContract(mkdir("$root/$dir", 0700, true), "无法准备 $dir");
        }
        foreach ($codes as $code) {
            copy("$sources[$code]/manifest.json", "$root/app/$code/manifest.json");
        }
        copy("$framework/config/version.json", "$root/config/version.json");
        copy("$framework/public/install/model.php", "$root/public/install/model.php");
        $install = ($withImage2 ? file_get_contents("$image2/database/install.sql") . "\n" : '')
            . file_get_contents("$ecom/database/menu.sql") . "\n" . file_get_contents("$ecom/database/install.sql");
        foreach (['qisaas.sql', 'qisaas-mysql56.sql'] as $seed) {
            file_put_contents("$root/public/install/db/$seed", file_get_contents("$framework/public/install/db/$seed")
                . "\n" . str_replace('__PREFIX__', 'la_', $install));
        }
        $update = array_map('file_get_contents', glob("$framework/upgrade/*.sql"));
        if ($withImage2) {
            $update[] = file_get_contents("$image2/database/update.sql");
        }
        $update[] = file_get_contents("$ecom/database/update.sql");
        file_put_contents("$root/update.sql", implode("\n", $update));
        fullInstallDescriptors($root, $buildId, true);
        $verify();

        // Exercise the published installation model for valid entitlements and each missing app.
        putenv("QISAAS_INSTALL_PACKAGE_ROOT=$root");
        putenv('QISAAS_EXPECTED_APP_CODES=' . implode(',', $codes));
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$framework/tests/install/PackagedInstallEntitlementContractTest.php"), $exit);
        fullInstallContract($exit === 0, '真实框架安装器授权回归失败');
        foreach (['config/install-package.json', 'release-manifest.json'] as $file) {
            $original = file_get_contents("$root/$file");
            foreach (['package_type' => 'invalid', 'required_app_codes' => []] as $field => $invalid) {
                $changed = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
                $changed[$field] = $invalid;
                file_put_contents("$root/$file", json_encode($changed, JSON_THROW_ON_ERROR));
                expectPackageRejection($verify, $field);
            }
            file_put_contents("$root/$file", $original);
        }
        if ($withImage2) {
            foreach (['public/install/db/qisaas.sql', 'public/install/db/qisaas-mysql56.sql', 'update.sql'] as $file) {
                $original = file_get_contents("$root/$file");
                file_put_contents("$root/$file", str_replace("'/ai-resource'", "'/missing-resource'", $original));
                expectPackageRejection($verify, 'AI资源父菜单');
                file_put_contents("$root/$file", $original);
            }
        }
    } finally {
        if (is_dir($root)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }
}

echo "Full install descriptors passed for both module combinations, installer entitlement rejection and fresh/upgrade menu ownership\n";
