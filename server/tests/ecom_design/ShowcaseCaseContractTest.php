<?php
declare(strict_types=1);

use app\api\logic\app\ecom_design\AppDataLogic;
use app\tenantapi\logic\app\ecom_design\ShowcaseCaseLogic;
use app\tenantapi\validate\app\ecom_design\ShowcaseCaseValidate;

$sourceServer = dirname(__DIR__, 2);
$runtimeServer = rtrim((string)(getenv('QISAAS_SERVER_ROOT') ?: $sourceServer), '/\\');
$autoload = $runtimeServer . '/vendor/autoload.php';
if (!is_file($autoload)) {
    throw new RuntimeException('缺少框架运行时，请设置 QISAAS_SERVER_ROOT 指向含 vendor 的 server 目录');
}
require $autoload;
// 依赖框架运行时，但契约必须验证当前源码，而不是运行时镜像中的旧副本。
require_once $sourceServer . '/app/api/logic/app/ecom_design/AppDataLogic.php';
require_once $sourceServer . '/app/tenantapi/logic/app/ecom_design/BaseEdCrudLogic.php';
require_once $sourceServer . '/app/tenantapi/logic/app/ecom_design/ShowcaseCaseLogic.php';
require_once $sourceServer . '/app/tenantapi/validate/app/ecom_design/BaseEdCrudValidate.php';
require_once $sourceServer . '/app/tenantapi/validate/app/ecom_design/ShowcaseCaseValidate.php';
$app = new think\App();
$app->initialize();

$targetMethod = privateMethod(AppDataLogic::class, 'showcaseTarget');
assertSame('/studio/detail', $targetMethod->invoke(null, '/studio/detail', 'detail'), '合法案例工作台被错误替换');
assertSame('/studio/detail', $targetMethod->invoke(null, 'javascript:alert(1)', 'detail'), '危险案例路径未回退');
assertSame('/studio/image', $targetMethod->invoke(null, 'https://evil.test', 'main'), '外部案例路径未回退');
assertSame('/studio/replica', $targetMethod->invoke(null, '/studio/replica', 'main'), '合法自定义工作台未保留');

$listPage = privateMethod(AppDataLogic::class, 'showcaseListPage');
$cases = [
    ['code' => 'case_01', 'type' => 'main', 'platform' => 'taobao'],
    ['code' => 'case_02', 'type' => 'detail', 'platform' => 'amazon'],
    ['code' => 'case_03', 'type' => 'main', 'platform' => 'jd'],
    ['code' => 'case_04', 'type' => 'poster', 'platform' => 'taobao'],
    ['code' => 'case_05', 'type' => 'main', 'platform' => 'taobao'],
];
$page = $listPage->invoke(null, $cases, ['page_no' => 2, 'page_size' => 2]);
assertSame(['case_03', 'case_04'], array_column($page['lists'], 'code'), '公开案例分页切片错误');
assertSame(5, $page['count'], '公开案例分页总数错误');
assertSame(2, $page['page_no'], '公开案例页码错误');
assertSame(2, $page['page_size'], '公开案例每页数量错误');
assertSame(true, $page['more'], '公开案例 more 标记错误');
assertSame(['taobao', 'amazon', 'jd'], $page['platform_codes'], '公开案例平台筛选项聚合错误');

$filtered = $listPage->invoke(null, $cases, ['type' => 'main', 'platform' => 'taobao', 'page_size' => 20]);
assertSame(['case_01', 'case_05'], array_column($filtered['lists'], 'code'), '公开案例类型与平台组合筛选错误');
assertSame(2, $filtered['count'], '公开案例筛选总数错误');
assertSame(false, $filtered['more'], '公开案例末页 more 标记错误');
assertSame(['taobao', 'jd'], $filtered['platform_codes'], '平台筛选项不应被当前单个平台选择收窄');

$allowed = $listPage->invoke(null, $cases, [
    'case_types' => ['main', 'poster'],
    'platform_codes' => 'taobao,jd',
    'type' => 'all',
    'platform' => 'all',
    'page_size' => 2,
]);
assertSame(['case_01', 'case_03'], array_column($allowed['lists'], 'code'), '公开案例装修集合筛选或分页错误');
assertSame(4, $allowed['count'], '公开案例装修集合筛选总数错误');
assertSame(true, $allowed['more'], '公开案例装修集合筛选 more 标记错误');

$combined = $listPage->invoke(null, $cases, [
    'case_types' => 'main,poster',
    'platforms' => json_encode(['taobao', 'jd']),
    'type' => 'main',
    'platform' => 'taobao',
]);
assertSame(['case_01', 'case_05'], array_column($combined['lists'], 'code'), '公开案例装修集合与当前筛选组合错误');
assertSame(2, $combined['count'], '公开案例组合筛选总数错误');

$conflict = $listPage->invoke(null, $cases, ['case_types' => ['main'], 'type' => 'detail']);
assertSame([], $conflict['lists'], '公开案例当前类型越过装修允许集合');
assertSame(0, $conflict['count'], '公开案例冲突筛选总数错误');

$all = $listPage->invoke(null, $cases, ['type' => 'all', 'platform' => 'all', 'page_no' => 0, 'page_size' => 1000]);
assertSame(1, $all['page_no'], '公开案例页码下限未生效');
assertSame(100, $all['page_size'], '公开案例每页数量上限未生效');
assertSame(5, $all['count'], '公开案例 all 筛选错误');

$controllerSource = file_get_contents($sourceServer . '/app/api/controller/app/ecom_design/ShowcaseController.php') ?: '';
$logicSource = file_get_contents($sourceServer . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
assertContains("public array \$notNeedLogin = ['lists', 'detail'];", $controllerSource, '公开案例列表未声明免登录');
assertContains('AppDataLogic::showcaseLists', $controllerSource, '公开案例列表控制器未接逻辑层');
assertContains('self::showcaseListPage(self::showcaseCases(), $params)', $logicSource, '公开案例分页未复用租户覆盖结果');
assertNotContains("'showcase_cases' => self::showcaseCases()", $logicSource, '公开初始化接口仍返回全量精选案例');

$valid = [
    'code' => 'main_demo_01',
    'title' => '案例',
    'case_type' => 'main',
    'image_url' => 'resource/demo.webp',
    'platform_code' => '',
    'category_code' => '',
    'target_path' => '/studio/image',
    'prompt' => '可复用提示词',
    'status' => 1,
    'sort' => 1,
];
assertValid($valid, true, '合法案例配置被拒绝');
assertValid(array_merge($valid, ['code' => 'bad code']), false, '非法案例编码未被拒绝');
assertValid(array_merge($valid, ['target_path' => 'javascript:alert(1)']), false, '非法后台跳转路径未被拒绝');

$pickData = privateMethod(ShowcaseCaseLogic::class, 'pickData');
$normalized = $pickData->invoke(null, array_merge($valid, ['target_path' => 'invalid']));
assertSame('/studio/image', $normalized['target_path'], '逻辑层未对非法路径安全回退');
assertThrows(fn() => $pickData->invoke(null, array_merge($valid, ['prompt' => '   '])), '纯空白提示词未被拒绝');
assertThrows(fn() => $pickData->invoke(null, array_merge($valid, ['title' => '   '])), '纯空白标题未被拒绝');
assertThrows(fn() => $pickData->invoke(null, array_merge($valid, ['image_url' => '   '])), '纯空白案例图片未被拒绝');

echo 'Showcase case contracts passed: public pagination, filters, route allowlist, code format, prompt reuse', PHP_EOL;

function privateMethod(string $class, string $name): ReflectionMethod
{
    $method = new ReflectionMethod($class, $name);
    $method->setAccessible(true);
    return $method;
}

function assertValid(array $data, bool $expected, string $message): void
{
    $validator = new ShowcaseCaseValidate();
    if ($validator->scene('add')->check($data) !== $expected) {
        throw new RuntimeException($message);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected) . ' actual=' . json_encode($actual));
    }
}

function assertThrows(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException($message);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message);
    }
}
