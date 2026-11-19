<?php

declare(strict_types=1);

$script = file_get_contents(dirname(__DIR__, 3) . '/scripts/release/build-v1.5.2-dual-full-install.ps1');
if (!is_string($script)) {
    throw new RuntimeException('无法读取 v1.5.2 双完整包构建脚本');
}

$descriptorOffset = strpos($script, 'config\install-package.json');
assertDescriptorContract($descriptorOffset !== false, '构建脚本缺少 config/install-package.json 写入');
$descriptorBlock = substr($script, (int)$descriptorOffset, 900);
assertDescriptorContract(
    str_contains($descriptorBlock, "package_type = 'full_install'"),
    'config/install-package.json 必须使用安装器接受的 full_install 包型'
);
assertDescriptorContract(
    substr_count($script, "package_type = 'full_install'") >= 2
        && !str_contains($script, "package_type = 'full_fresh_install'"),
    '完整安装描述与发布清单必须统一使用 full_install 包型'
);
assertDescriptorContract(
    str_contains($script, '$requiredAppCodes = @($Spec.modules')
        && str_contains($script, "-ne 'qisaas'"),
    '必需应用授权必须从实际模块清单排除 qisaas 后确定性生成'
);
assertDescriptorContract(
    str_contains($script, "modules = @('qisaas', 'image2', 'ecom_design')")
        && str_contains($script, "modules = @('qisaas', 'ecom_design')"),
    '两个完整包必须分别声明 Image2 + 电商与纯电商模块边界'
);
assertDescriptorContract(
    substr_count($script, 'required_app_codes = $requiredAppCodes') >= 2,
    '安装授权描述和发布清单必须同时写入 required_app_codes'
);
assertDescriptorContract(
    str_contains($script, '完整安装授权清单 package_type 必须为 full_install'),
    '构建脚本必须在压缩前自检安装授权包型'
);
assertDescriptorContract(
    str_contains($script, '完整安装授权清单缺少应用授权'),
    '构建脚本必须在压缩前自检必需应用授权'
);
assertDescriptorContract(
    str_contains($script, '安装授权清单与发布清单 package_type 不一致')
        && str_contains($script, '安装授权清单与发布清单 required_app_codes 不一致'),
    '安装授权清单与发布清单的包型及应用授权列表必须交叉校验'
);
assertDescriptorContract(
    str_contains($script, 'function Assert-Image2AiResourceMenuOwnership')
        && substr_count($script, 'Assert-Image2AiResourceMenuOwnership $result') >= 2,
    '完整种子和累计 SQL 都必须门禁 Image2 的 AI资源 app_menu 归属'
);
assertDescriptorContract(
    str_contains($script, "电商租户会串出空 AI资源菜单"),
    '构建门禁必须明确拒绝 AI资源 父菜单漏归属'
);

echo "Full install entitlement descriptor contracts passed: installer type, required app codes and Image2 menu ownership are release-gated\n";

function assertDescriptorContract(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
