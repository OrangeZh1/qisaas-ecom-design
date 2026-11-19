<?php

declare(strict_types=1);

// Run on the assembled server tree before archiving it. No signing or online authorization occurs.
function fullInstallContract(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function readPackageJson(string $file): array
{
    return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
}

function stagedFullInstallModules(string $root): array
{
    $modules = ['qisaas' => ['type' => 'framework', 'version' => readPackageJson("$root/config/version.json")['version']]];
    foreach (glob("$root/app/*/manifest.json") as $file) {
        $manifest = readPackageJson($file);
        $code = basename(dirname($file));
        fullInstallContract(in_array($code, ['ecom_design', 'image2'], true) && $manifest['code'] === $code, "应用目录与清单不匹配或组合不支持：$code");
        fullInstallContract(is_string($manifest['version']) && $manifest['version'] !== '', "应用未声明版本：$code");
        $modules[$code] = ['type' => 'application', 'version' => $manifest['version']];
    }
    fullInstallContract(isset($modules['ecom_design']), '完整电商包缺少电商应用清单');
    return isset($modules['image2'])
        ? ['qisaas' => $modules['qisaas'], 'image2' => $modules['image2'], 'ecom_design' => $modules['ecom_design']]
        : $modules;
}

function checkFullInstallMenu(string $file, bool $withImage2): void
{
    $sql = file_get_contents($file);
    fullInstallContract(is_string($sql) && trim($sql) !== '', "包内 SQL 为空：$file");
    if (!$withImage2) {
        fullInstallContract(!str_contains($sql, "'/ai-resource'"), "纯电商 SQL 混入 Image2 菜单：$file");
        return;
    }
    $sql = str_replace('__PREFIX__', 'la_', $sql);
    $marker = 'DELETE FROM `la_app_menu` WHERE `app_id` = @app_id;';
    $at = strrpos($sql, $marker);
    fullInstallContract($at !== false, "缺少 Image2 菜单归属重建：$file");
    // Only the INSERT immediately after the final DELETE can restore ownership.
    $insert = explode(';', trim(substr($sql, $at + strlen($marker))), 2)[0];
    $insert = str_replace('`', '', $insert);
    fullInstallContract(
        preg_match('/^INSERT\s+IGNORE\s+INTO\s+la_app_menu\s*\(app_id,\s*menu_id\)\s+SELECT\s+@app_id,\s*id\s+FROM\s+la_tenant_system_menu\s+WHERE\s+tenant_id\s*=\s*0\b/is', $insert) === 1
        && preg_match("~\\bpaths\\s+IN\\s*\\([^)]*'/ai-resource'[^)]*\\)~i", $insert) === 1,
        "Image2 的 AI资源父菜单未与应用关联：$file"
    );
}

function fullInstallDescriptors(string $root, string $buildId, bool $write): void
{
    fullInstallContract($buildId !== '', '构建编号不能为空');
    $modules = stagedFullInstallModules($root);
    $withImage2 = isset($modules['image2']);
    $codes = array_values(array_diff(array_keys($modules), ['qisaas']));
    $seeds = ['public/install/db/qisaas.sql', 'public/install/db/qisaas-mysql56.sql'];
    foreach ([...$seeds, 'update.sql'] as $file) {
        checkFullInstallMenu("$root/$file", $withImage2);
    }
    $common = [
        'package_type' => 'full_install',
        'package_code' => $withImage2 ? 'framework-image2-ecom' : 'framework-ecom',
        'build_id' => $buildId,
        'required_app_codes' => $codes,
    ];
    $expected = [
        'config/install-package.json' => $common + [
            'schema_version' => 1,
            'version' => $modules['qisaas']['version'],
            'installer_seeds' => $seeds,
            'cumulative_update_sql' => 'update.sql',
        ],
        'release-manifest.json' => $common + [
            'schema_version' => 3,
            'system_version' => $modules['qisaas']['version'],
            'modules' => $modules,
        ],
    ];
    foreach ($expected as $file => $fields) {
        if ($write && !is_file("$root/$file")) {
            $json = json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
            fullInstallContract(file_put_contents("$root/$file", $json) === strlen($json), "无法写入 $file");
        }
        $actual = readPackageJson("$root/$file");
        foreach ($fields as $key => $value) {
            fullInstallContract(($actual[$key] ?? null) === $value, "$file 中的 $key 与实际安装组合不一致");
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    if ($argc !== 4 || !in_array($argv[1], ['write', 'verify'], true)) {
        fwrite(STDERR, "Usage: php full-install-descriptors.php write|verify STAGED_SERVER_ROOT BUILD_ID\n");
        exit(2);
    }
    fullInstallDescriptors($argv[2], $argv[3], $argv[1] === 'write');
}
