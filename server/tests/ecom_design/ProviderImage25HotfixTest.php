<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService as Resource;
use think\facade\Db;

// Pass a ThinkPHP vendor/autoload.php path when testing this standalone app.
require $argv[1] ?? dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/app/ecom_design/service/AiModelCapabilityService.php';
require_once dirname(__DIR__, 2) . '/app/ecom_design/service/AiInterfaceResourceService.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$empty = ['id' => 1, 'template_code' => 'duomi_seedance2', 'api_key' => ''];
check(Resource::connectionRowsByTemplate([]) === [], 'New connection must remain available');
check(Resource::connectionRowsByTemplate([$empty])['duomi_seedance2'] === $empty, 'Single placeholder must be reused');
foreach ([2, 3] as $count) {
    $rows = array_fill(0, $count, $empty);
    $before = $rows;
    check(Resource::connectionRowsByTemplate($rows)['duomi_seedance2'] === [], 'Duplicate placeholders must create a separate connection');
    check($rows === $before, 'Existing connections were changed');
}
foreach ([0, 1, 2] as $position) {
    $rows = array_fill(0, 3, $empty);
    $rows[$position]['api_key'] = 'saved-test-key';
    $blocked = false;
    try { Resource::connectionRowsByTemplate($rows); }
    catch (RuntimeException $e) { $blocked = true; }
    check($blocked, 'Saved credentials must never be overwritten, regardless of row order');
}
$other = array_merge($empty, ['template_code' => 'duomi_banana']);
check(Resource::connectionRowsByTemplate([$empty, $empty, $other])['duomi_banana'] === $other, 'Independent capability was lost');
check(Resource::allocateInterfaceCode(['template_code' => 'duomi_seedance2'], ['ai_key_duomi_seedance2']) === 'ai_key_duomi_seedance2_2', 'New connection must not collide with old codes');

Db::setConfig(['default' => 'sqlite', 'connections' => ['sqlite' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
]]]);
Db::execute('CREATE TABLE ed_ai_model (id INTEGER PRIMARY KEY AUTOINCREMENT,
    tenant_id INTEGER, code TEXT, name TEXT, interface_code TEXT, model_name TEXT,
    model_type TEXT, capabilities TEXT, default_params TEXT, status INTEGER,
    delete_time INTEGER DEFAULT 0, create_time INTEGER, update_time INTEGER,
    unit_cost NUMERIC DEFAULT 0, UNIQUE(tenant_id, code))');
$interface = ['tenant_id' => 7, 'code' => 'customer_duomi', 'template_code' => 'duomi_image2',
    'status' => 1, 'delete_time' => 0, 'api_key' => 'test-key'];
foreach ([['tenant_id' => 8], ['template_code' => 'duomi_banana'], ['status' => 0],
    ['delete_time' => 1], ['api_key' => '']] as $change) {
    Resource::syncImage25Models(array_merge($interface, $change), 7);
}
check(Db::name('ed_ai_model')->count() === 0, 'Ineligible connection created models');
Db::name('ed_ai_model')->insert(['tenant_id' => 7, 'code' => 'builtin_image',
    'name' => 'Customer Image2', 'model_name' => 'gpt-image-2', 'status' => 1,
    'interface_code' => 'existing_duomi', 'unit_cost' => 12.5]);
$builtin = Db::name('ed_ai_model')->where('code', 'builtin_image')->find();
Resource::syncImage25Models($interface, 7);
check(Db::name('ed_ai_model')->count() === 3, 'Two Image2.5 choices were not inserted');
check(Db::name('ed_ai_model')->where('code', 'builtin_image')->find() === $builtin, 'Existing Image2 identity, price or binding changed');
foreach (['flare', 'sunburst'] as $variant) {
    $row = Db::name('ed_ai_model')->where('code', 'duomi_image25_' . $variant)->find();
    check($row['model_name'] === 'gpt-image-2.5-' . $variant, 'Wrong provider model');
    check($row['interface_code'] === 'customer_duomi', 'Wrong account binding');
    $params = json_decode($row['default_params'], true);
    check(!empty($params['param_schema']['provider_profile']['verified']), 'Verified output profile missing');
}
$snapshot = Db::name('ed_ai_model')->order('id')->select()->toArray();
Resource::syncImage25Models(array_merge($interface, ['code' => 'another_duomi']), 7);
check(Db::name('ed_ai_model')->order('id')->select()->toArray() === $snapshot, 'Repeated save duplicated or rebound models');
Db::name('ed_ai_model')->where('code', 'duomi_image25_flare')->update(['status' => 0, 'delete_time' => 123]);
Db::name('ed_ai_model')->where('code', 'duomi_image25_sunburst')->update(['code' => 'custom_sunburst', 'unit_cost' => 9]);
$snapshot = Db::name('ed_ai_model')->order('id')->select()->toArray();
Resource::syncImage25Models($interface, 7);
check(Db::name('ed_ai_model')->order('id')->select()->toArray() === $snapshot, 'Deleted or customized models were overwritten');
Db::name('ed_ai_model')->insert(['tenant_id' => 8, 'code' => 'duomi_image25_flare', 'model_name' => 'custom-model']);
Resource::syncImage25Models(array_merge($interface, ['tenant_id' => 8]), 8);
check(Db::name('ed_ai_model')->where('tenant_id', 8)->count() === 2, 'Model code collision was not preserved');
check(Db::name('ed_ai_model')->where('tenant_id', 7)->order('id')->select()->toArray() === $snapshot, 'Another tenant was changed');

echo "Provider/Image2.5 hotfix passed: duplicate handling, credential protection, real SQLite writes, idempotency, tenant isolation and deleted/custom model preservation\n";
