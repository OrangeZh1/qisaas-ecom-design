<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
$logicPath = $root . '/server/app/tenantapi/logic/app/ecom_design/BaseEdCrudLogic.php';
$logic = file_get_contents($logicPath);
if ($logic === false) {
    throw new RuntimeException('无法读取 BaseEdCrudLogic.php');
}

$required = [
    "if (\$field === 'status')",
    "!array_key_exists(\$field, \$params) || !static::canWriteStatus()",
    'new TenantAdminAuthCache($adminId)',
    "strtolower(Str::camel((string)\$uri)) === \$requiredUri",
    "if (array_key_exists('status', static::\$fields) && !static::canWriteStatus())",
    "\$data['status'] = 0;",
];

foreach ($required as $fragment) {
    if (!str_contains($logic, $fragment)) {
        throw new RuntimeException('状态权限契约缺失: ' . $fragment);
    }
}

if (!str_contains($logic, "(string)\$request->controller() . '/status'")) {
    throw new RuntimeException('状态写入必须显式校验当前资源的 status 路由权限');
}

echo "Tenant status permission contract passed.\n";
