<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
$logic = file_get_contents($root . '/server/app/api/logic/app/ecom_design/AppDataLogic.php');
$controller = file_get_contents($root . '/server/app/api/controller/app/ecom_design/TaskController.php');
$execution = file_get_contents($root . '/server/app/ecom_design/service/AiExecutionService.php');
$resource = file_get_contents($root . '/server/app/ecom_design/service/AiInterfaceResourceService.php');
if ($logic === false || $controller === false || $execution === false || $resource === false) {
    throw new RuntimeException('无法读取任务归属契约源码');
}

$guard = 'if ($userId <= 0 || self::currentTenantId() <= 0)';
if (substr_count($logic, $guard) < 2) {
    throw new RuntimeException('任务列表和详情必须在无有效用户或租户时拒绝读取');
}
foreach ([
    'AppDataLogic::taskLists($this->request->get(), $this->userId)',
    'AppDataLogic::taskDetail($this->request->get(), $this->userId)',
] as $fragment) {
    if (!str_contains($controller, $fragment)) {
        throw new RuntimeException('任务控制器未传递当前用户归属: ' . $fragment);
    }
}
if (substr_count($logic, "->where('user_id', \$userId)") < 5) {
    throw new RuntimeException('任务查询缺少当前用户过滤');
}
if (!str_contains($execution, '($userId <= 0 && !$allowTenantWide)')) {
    throw new RuntimeException('公开任务取消缺少有效用户归属保护');
}
if (!str_contains($resource, '], true);')) {
    throw new RuntimeException('系统级租户任务取消必须显式声明租户级权限');
}

echo "Task ownership contract passed.\n";
