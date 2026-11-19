<?php
declare(strict_types=1);

if (getenv('ECOM_COLLATION_TEST') !== '1') {
    echo "SQL mixed-collation LOCATE integration skipped; set ECOM_COLLATION_TEST=1 to run\n";
    exit(0);
}

$serverRoot = dirname(__DIR__, 2);
$projectRoot = dirname($serverRoot);
$envPath = (string)(getenv('QISAAS_ENV_PATH') ?: dirname($projectRoot) . '/QiSaas/server/.env');
if (!is_file($envPath)) {
    throw new RuntimeException('Local QiSaaS .env is unavailable');
}

$config = parse_ini_file($envPath, true, INI_SCANNER_RAW);
$database = is_array($config['DATABASE'] ?? null) ? $config['DATABASE'] : [];
$host = trim((string)($database['HOSTNAME'] ?? ''));
$port = (int)($database['HOSTPORT'] ?? 3306);
$databaseName = trim((string)($database['DATABASE'] ?? ''));
$username = (string)($database['USERNAME'] ?? '');
$password = (string)($database['PASSWORD'] ?? '');

if (!in_array($host, ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('Mixed-collation integration is restricted to local MySQL');
}
if ($port <= 0 || $port > 65535 || !preg_match('/^[A-Za-z0-9_]+$/', $databaseName)) {
    throw new RuntimeException('Invalid local MySQL connection settings');
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $databaseName),
    $username,
    $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

$version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
if (version_compare($version, '8.0.0', '<')) {
    echo "SQL mixed-collation LOCATE integration skipped; utf8mb4_0900_ai_ci requires MySQL 8\n";
    exit(0);
}

$pdo->exec('DROP TEMPORARY TABLE IF EXISTS `ecom_collation_scene_probe`');
$pdo->exec('DROP TEMPORARY TABLE IF EXISTS `ecom_collation_legacy_probe`');
$pdo->exec(
    'CREATE TEMPORARY TABLE `ecom_collation_scene_probe` ('
    . ' `extra_config` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL'
    . ') ENGINE=InnoDB'
);
$pdo->exec(
    'CREATE TEMPORARY TABLE `ecom_collation_legacy_probe` ('
    . ' `legacy_model_code` varchar(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL'
    . ') ENGINE=InnoDB'
);
$pdo->exec(
    'INSERT INTO `ecom_collation_scene_probe` (`extra_config`) '
    . 'VALUES (\'{"selectable_model_codes":["ai_model_image_2"]}\')'
);
$pdo->exec(
    'INSERT INTO `ecom_collation_legacy_probe` (`legacy_model_code`) '
    . 'VALUES (\'ai_model_image_2\')'
);

$collationProbe = $pdo->query(
    'SELECT '
    . 'COLLATION(CONCAT(\'"\', legacy.`legacy_model_code`, \'"\')) AS needle_collation, '
    . 'COERCIBILITY(CONCAT(\'"\', legacy.`legacy_model_code`, \'"\')) AS needle_coercibility, '
    . 'COLLATION(COALESCE(scenes.`extra_config`, \'\')) AS haystack_collation, '
    . 'COERCIBILITY(COALESCE(scenes.`extra_config`, \'\')) AS haystack_coercibility '
    . 'FROM `ecom_collation_scene_probe` AS scenes '
    . 'CROSS JOIN `ecom_collation_legacy_probe` AS legacy'
)->fetch();
if (
    ($collationProbe['needle_collation'] ?? '') !== 'utf8mb4_general_ci'
    || ($collationProbe['haystack_collation'] ?? '') !== 'utf8mb4_0900_ai_ci'
    || (int)($collationProbe['needle_coercibility'] ?? -1) !== 2
    || (int)($collationProbe['haystack_coercibility'] ?? -1) !== 2
) {
    throw new RuntimeException('Failed to construct two IMPLICIT operands with different collations');
}

$unsafeFailed = false;
try {
    $pdo->exec(
        'UPDATE `ecom_collation_scene_probe` AS scenes '
        . 'CROSS JOIN `ecom_collation_legacy_probe` AS legacy '
        . 'SET scenes.`extra_config` = CASE '
        . 'WHEN LOCATE(CONCAT(\'"\', legacy.`legacy_model_code`, \'"\'), COALESCE(scenes.`extra_config`, \'\')) > 0 '
        . 'THEN REPLACE(scenes.`extra_config`, CONCAT(\'"\', legacy.`legacy_model_code`, \'"\'), \'"builtin_image"\') '
        . 'ELSE scenes.`extra_config` END'
    );
} catch (PDOException $exception) {
    $unsafeFailed = (int)($exception->errorInfo[1] ?? 0) === 1267;
}
$pdo->exec(
    'UPDATE `ecom_collation_scene_probe` '
    . 'SET `extra_config` = \'{"selectable_model_codes":["ai_model_image_2"]}\''
);

$position = (int)$pdo->query(
    'SELECT LOCATE('
    . ' BINARY CONCAT(\'"\', legacy.`legacy_model_code`, \'"\'),'
    . ' BINARY COALESCE(scenes.`extra_config`, \'\')'
    . ') '
    . 'FROM `ecom_collation_scene_probe` AS scenes '
    . 'CROSS JOIN `ecom_collation_legacy_probe` AS legacy'
)->fetchColumn();
if ($position <= 0) {
    throw new RuntimeException('Binary-safe LOCATE failed to find the exact legacy model code');
}

$pdo->exec(
    'UPDATE `ecom_collation_scene_probe` AS scenes '
    . 'CROSS JOIN `ecom_collation_legacy_probe` AS legacy '
    . 'SET scenes.`extra_config` = CASE '
    . 'WHEN LOCATE('
    . ' BINARY CONCAT(\'"\', legacy.`legacy_model_code`, \'"\'),'
    . ' BINARY COALESCE(scenes.`extra_config`, \'\')'
    . ') > 0 '
    . 'THEN REPLACE('
    . ' BINARY scenes.`extra_config`,'
    . ' BINARY CONCAT(\'"\', legacy.`legacy_model_code`, \'"\'),'
    . ' BINARY \'"builtin_image"\''
    . ') ELSE scenes.`extra_config` END'
);
$replaced = (string)$pdo->query(
    'SELECT `extra_config` FROM `ecom_collation_scene_probe`'
)->fetchColumn();
if ($replaced !== '{"selectable_model_codes":["builtin_image"]}') {
    throw new RuntimeException('Binary-safe REPLACE changed unexpected bytes: ' . $replaced);
}

echo 'SQL mixed-collation LOCATE integration passed: two IMPLICIT collations simulated, '
    . 'binary-safe migration succeeded, local_unsafe_1267=' . ($unsafeFailed ? 'yes' : 'no') . "\n";
