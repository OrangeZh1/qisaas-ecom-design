<?php
declare(strict_types=1);

// Run against a disposable MySQL instance, never a customer database.
$pdo = new PDO($argv[1], $argv[2] ?? 'root', $argv[3] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database = 'ecom_image25_test_' . bin2hex(random_bytes(5));
$pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$pdo->exec("USE `$database`");
$root = dirname(__DIR__, 3);
$install = file_get_contents($root . '/app/ecom_design/database/install.sql');
$update = file_get_contents($root . '/app/ecom_design/database/update.sql');
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
foreach (['ed_ai_interface', 'ed_ai_model'] as $table) {
    preg_match('/CREATE TABLE IF NOT EXISTS `__PREFIX__' . $table . '`.*?;\r?\n/s', $install, $match);
    check(isset($match[0]), 'Missing real table schema');
    $pdo->exec(str_replace('__PREFIX__', 'qa_', $match[0]));
}
preg_match('/-- BEGIN v1\.6\.4 image25.*?-- END v1\.6\.4 image25/s', $install, $a);
preg_match('/-- BEGIN v1\.6\.4 image25.*?-- END v1\.6\.4 image25/s', $update, $b);
check(!empty($a[0]) && $a[0] === $b[0], 'Install/update migrations differ');
$addInterface = $pdo->prepare('INSERT INTO qa_ed_ai_interface (tenant_id,code,template_code,api_key,status,delete_time) VALUES (?,?,?,?,?,?)');
foreach ([[0,'system','duomi_image2','',1,0], [1,'empty_old','duomi_image2','',1,0],
    [1,'connected','duomi_image2','test-key',1,0], [1,'connected_later','duomi_image2','other-test-key',1,0],
    [2,'unconnected','duomi_image2','',1,0], [3,'custom_account','duomi_image2','test-key',1,0],
    [4,'collision_account','duomi_image2','test-key',1,0], [5,'disabled','duomi_image2','test-key',0,0],
    [6,'deleted','duomi_image2','test-key',1,123], [7,'other_provider','duomi_banana','test-key',1,0]] as $row) {
    $addInterface->execute($row);
}
$addModel = $pdo->prepare('INSERT INTO qa_ed_ai_model (tenant_id,code,model_name,status,delete_time,unit_cost,update_time) VALUES (?,?,?,?,?,?,42)');
foreach ([[1,'builtin_image','gpt-image-2',1,0,12.5],
    [3,'custom_flare','gpt-image-2.5-flare',0,0,5],
    [3,'custom_sunburst','gpt-image-2.5-sunburst',1,123,9],
    [4,'duomi_image25_flare','some-custom-model',1,0,7]] as $row) $addModel->execute($row);
$snapshot = fn(string $table): array => $pdo->query("SELECT * FROM $table ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$oldModels = $snapshot('qa_ed_ai_model');
$oldInterfaces = $snapshot('qa_ed_ai_interface');
$migration = str_replace('__PREFIX__', 'qa_', $a[0]);
$pdo->exec($migration);
$models = $snapshot('qa_ed_ai_model');
check(count($models) === count($oldModels) + 3, 'Migration did not insert the expected three independent choices');
check(array_slice($models, 0, count($oldModels)) === $oldModels, 'Existing/deleted/custom models or prices changed');
check($snapshot('qa_ed_ai_interface') === $oldInterfaces, 'Interface records or credentials changed');
foreach (array_slice($models, count($oldModels)) as $row) {
    check(in_array((int)$row['tenant_id'], [1,4], true), 'Migration crossed tenant/eligibility boundary');
    if ((int)$row['tenant_id'] === 1) check($row['interface_code'] === 'connected', 'Configured account priority is wrong');
    $profile = json_decode($row['default_params'], true);
    check(!empty($profile['param_schema']['provider_profile']['verified']), 'Verified parameters missing');
}
$pdo->exec($migration);
check($snapshot('qa_ed_ai_model') === $models, 'Repeat migration was not idempotent');
check($snapshot('qa_ed_ai_interface') === $oldInterfaces, 'Repeat migration changed credentials');
echo "Image2.5 migration passed on MySQL: real schemas, duplicate interfaces, configured account priority, idempotency, tenant isolation, deleted/custom records and prices preserved\n";
// Only the randomly named test database created above is removed.
$pdo->exec("DROP DATABASE `$database`");
