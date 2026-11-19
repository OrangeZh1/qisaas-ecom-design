<?php
declare(strict_types=1);

$root = dirname(__DIR__, 3);
$service = normalizeSource((string)file_get_contents($root . '/server/app/ecom_design/service/TenantDefaultDataService.php'));
$resource = normalizeSource((string)file_get_contents($root . '/server/app/ecom_design/service/AiInterfaceResourceService.php'));
$execution = normalizeSource((string)file_get_contents($root . '/server/app/ecom_design/service/AiExecutionService.php'));
$sqlFiles = [
    'install.sql' => (string)file_get_contents($root . '/app/ecom_design/database/install.sql'),
    'update.sql' => (string)file_get_contents($root . '/app/ecom_design/database/update.sql'),
];

foreach ([
    '[EdAiInterface::class, [\'code\']]',
    '[EdAiModel::class, [\'code\']]',
    '[EdAiSceneAssignment::class, [\'code\']]',
    "'image' => 'builtin_image'",
    "'video' => 'builtin_video'",
    "'analysis' => 'viral_glm46v'",
    "'copywriting' => 'prompt_deepseek'",
    "'text' => 'prompt_deepseek'",
    "!self::activeTenantModelExists(\$tenantId, \$modelCode)",
    "->where('status', 1)",
    "->where('delete_time', 0)",
    "\$row['status'] = 1;",
    'private static function activateUnassignedDefaultScenes(int $tenantId): void',
] as $marker) {
    assertContainsInit($marker, $service, '运行时默认资源初始化契约缺失');
}
assertOrderedInit(
    "[EdAiInterface::class, ['code']]",
    "[EdAiModel::class, ['code']]",
    $service,
    '运行时初始化必须先接口后模型'
);
assertOrderedInit(
    "[EdAiModel::class, ['code']]",
    "[EdAiSceneAssignment::class, ['code']]",
    $service,
    '运行时初始化必须先模型后场景'
);
assertOrderedInit(
    'self::seedModel($model, $keyFields, $tenantId);',
    'self::repairVerifiedAiModelCapabilities($tenantId);',
    $service,
    '运行时必须先补种资源再定向修复已核验模型能力'
);
assertOrderedInit(
    'self::repairVerifiedAiModelCapabilities($tenantId);',
    'self::activateUnassignedDefaultScenes($tenantId);',
    $service,
    '运行时必须先修复已核验模型，再绑定尚未配置的场景'
);

$expectedInterfaces = [
    'deepseek_prompt_api',
    'glm46v_multimodal_api',
    'duomi_image_api',
    'duomi_seedance_api',
    'background_remove_api',
    'aliyun_wan_image_api',
    'volcengine_seedream_image_api',
    'volcengine_seedance_api',
    'aliyun_happyhorse_video_api',
    'duomi_banana_api',
    'duomi_midjourney_api',
    'duomi_veo_grok_api',
];
$expectedModels = [
    'prompt_deepseek',
    'viral_glm46v',
    'builtin_image',
    'builtin_video',
    'deepseek_v4_pro',
    'wan26_t2i',
    'wan25_t2i_preview',
    'seedream50_lite',
    'seedream45',
    'duomi_seedance_standard',
    'duomi_seedance_fast',
    'duomi_seedance_mini',
    'volc_seedance_standard',
    'volc_seedance_fast',
    'volc_seedance_mini',
    'happyhorse11',
    'happyhorse10',
    'banana3_pro_image',
    'banana31_flash_image',
    'banana25_flash_image',
    'midjourney_image',
    'veo31_pro',
    'grok_video',
    'grok_video15',
    'background_remove_model',
];
$inactiveInterfaces = [];
$inactiveModels = ['duomi_seedance_fast', 'duomi_seedance_mini'];
$expectedRoutes = [
    'builtin_image' => ['interface_code' => 'duomi_image_api', 'model_name' => 'gpt-image-2', 'model_type' => 'image'],
    'builtin_video' => ['interface_code' => 'duomi_veo_grok_api', 'model_name' => 'veo3.1-fast', 'model_type' => 'video'],
    'background_remove_model' => ['interface_code' => 'background_remove_api', 'model_name' => 'background-removal', 'model_type' => 'image'],
    'viral_glm46v' => ['interface_code' => 'glm46v_multimodal_api', 'model_name' => 'glm-4.6v', 'model_type' => 'multimodal'],
    'prompt_deepseek' => ['interface_code' => 'deepseek_prompt_api', 'model_name' => 'deepseek-v4-flash', 'model_type' => 'text'],
    'wan26_t2i' => ['interface_code' => 'aliyun_wan_image_api', 'model_name' => 'wan2.6-t2i', 'model_type' => 'image'],
    'wan25_t2i_preview' => ['interface_code' => 'aliyun_wan_image_api', 'model_name' => 'wan2.5-t2i-preview', 'model_type' => 'image'],
    'seedream50_lite' => ['interface_code' => 'volcengine_seedream_image_api', 'model_name' => 'doubao-seedream-5-0-260128', 'model_type' => 'image'],
    'seedream45' => ['interface_code' => 'volcengine_seedream_image_api', 'model_name' => 'doubao-seedream-4-5-251128', 'model_type' => 'image'],
    'happyhorse11' => ['interface_code' => 'aliyun_happyhorse_video_api', 'model_name' => 'happyhorse-1.1', 'model_type' => 'video'],
    'happyhorse10' => ['interface_code' => 'aliyun_happyhorse_video_api', 'model_name' => 'happyhorse-1.0', 'model_type' => 'video'],
];
$artifacts = [];
foreach ($sqlFiles as $label => $sql) {
    assertTrueInit($sql !== '', $label . ' 为空或不可读');
    $interfaceRows = insertValueRows($sql, 'ed_ai_interface');
    $modelRows = insertValueRows($sql, 'ed_ai_model');
    $artifacts[$label] = ['interfaces' => [], 'models' => []];

    foreach ($interfaceRows as $row) {
        validateJsonColumn($row, 'capabilities', $label . ' AI 接口 capabilities');
        validateJsonColumn($row, 'extra_config', $label . ' AI 接口 extra_config');
        if (($row['tenant_id'] ?? '') !== '0' || !in_array($row['code'] ?? '', $expectedInterfaces, true)) {
            continue;
        }
        assertSameInit('', $row['api_key'] ?? null, $label . ' 默认接口不得包含 API Key：' . ($row['code'] ?? ''));
        assertSameInit('', $row['secret_key'] ?? null, $label . ' 默认接口不得包含 Secret Key：' . ($row['code'] ?? ''));
        assertTrueInit(trim((string)($row['base_url'] ?? '')) !== '', $label . ' 默认接口缺少端点：' . ($row['code'] ?? ''));
        $expectedStatus = in_array($row['code'] ?? '', $inactiveInterfaces, true) ? '0' : '1';
        assertSameInit($expectedStatus, $row['status'] ?? null, $label . ' 默认接口 fail-closed 状态错误：' . ($row['code'] ?? ''));
        $artifacts[$label]['interfaces'][$row['code']] = stableRow($row);
    }

    foreach ($modelRows as $row) {
        validateJsonColumn($row, 'capabilities', $label . ' AI 模型 capabilities');
        validateJsonColumn($row, 'default_params', $label . ' AI 模型 default_params');
        if (($row['tenant_id'] ?? '') !== '0' || !in_array($row['code'] ?? '', $expectedModels, true)) {
            continue;
        }
        assertTrueInit(trim((string)($row['interface_code'] ?? '')) !== '', $label . ' 默认模型缺少接口绑定：' . ($row['code'] ?? ''));
        $expectedStatus = in_array($row['code'] ?? '', $inactiveModels, true) ? '0' : '1';
        assertSameInit($expectedStatus, $row['status'] ?? null, $label . ' 默认模型 fail-closed 状态错误：' . ($row['code'] ?? ''));
        $artifacts[$label]['models'][$row['code']] = stableRow($row);
    }

    assertSameInit($expectedInterfaces, array_keys($artifacts[$label]['interfaces']), $label . ' 12 个内置接口不完整或顺序错误');
    assertSameInit($expectedModels, array_keys($artifacts[$label]['models']), $label . ' 25 个内置模型能力不完整或顺序错误');
    assertSameInit(12, count($artifacts[$label]['interfaces']), $label . ' 内置接口数量错误');
    assertSameInit(25, count($artifacts[$label]['models']), $label . ' 内置模型能力数量错误');
    foreach ($expectedRoutes as $modelCode => $route) {
        foreach ($route as $column => $expected) {
            assertSameInit(
                $expected,
                $artifacts[$label]['models'][$modelCode][$column] ?? null,
                $label . ' 推荐默认路线错误：' . $modelCode . '.' . $column
            );
        }
    }

    foreach ([
        '仅给仍启用且从未绑定模型的场景补候选',
        'JOIN `ecom_v141_scene_model_candidate` AS candidate',
        'SET scenes.`model_code` = candidate.`model_code`',
        'WHERE scenes.`status` = 1',
        'AND BINARY scenes.`model_code` = BINARY \'\'',
        'AND BINARY scenes.`fallback_model_code` = BINARY \'\'',
        'AND BINARY candidate.`model_code` <> BINARY \'\'',
        '对仍启用且主/兜底均为空的场景补系统稳定默认模型',
        'JOIN `__PREFIX__ed_ai_model` AS tenant_model',
        'tenant_model.`status` = 1',
        'tenant_model.`delete_time` = 0',
        'SET scenes.`model_code` = tenant_model.`code`',
    ] as $marker) {
        assertContainsInit($marker, $sql, $label . ' 客户安全的空场景绑定链路不完整');
    }
    assertNotContainsInit('SET scenes.`fallback_model_code` = \'\', scenes.`update_time`', $sql, $label . ' 仍会清空客户兜底模型绑定');
    assertNoResourceReactivationInit($sql, $label);
    assertOrderedInit(
        'INSERT IGNORE INTO `__PREFIX__ed_ai_interface`',
        'INSERT IGNORE INTO `__PREFIX__ed_ai_model`',
        $sql,
        $label . ' SQL 必须先初始化接口再初始化模型'
    );
    assertOrderedInit(
        'INSERT IGNORE INTO `__PREFIX__ed_ai_model`',
        'INSERT IGNORE INTO `__PREFIX__ed_ai_scene_assignment`',
        $sql,
        $label . ' SQL 必须先初始化模型再初始化场景'
    );
}

assertSameInit($artifacts['install.sql'], $artifacts['update.sql'], 'install/update 默认接口或模型蓝图不一致');
assertContainsInit(
    "if (trim((string)(\$row['api_key'] ?? '')) === '')",
    $resource,
    '缺少 API Key 时没有形成“未配置”判定'
);
assertContainsInit(
    "return 'AI 接口尚未配置 API Key：' . \$name;",
    $resource,
    '缺少 API Key 的用户提示错误'
);
assertContainsInit(
    'AiInterfaceResourceService::assertConfigured($interface, intval($attempt[\'tenant_id\']));',
    $execution,
    '执行任务前没有严格拦截未配置 API Key 的接口'
);

assertNotContainsInit('activateBuiltInResources', $service, '运行时仍会强制复活客户主动停用的接口或模型');
$repair = methodBodyInit($service, 'private static function repairVerifiedAiModelCapabilities');
assertTrueInit(substr_count($repair, "->where('status', 1)") >= 2, '已停用接口或模型仍会被运行时能力迁移覆盖');
foreach ([
    "(new EdAiInterface())->withoutGlobalScope(['tenantId'])\n            ->where('tenant_id', \$tenantId)\n            ->where('status', 1)\n            ->where('delete_time', 0)",
    "(new EdAiModel())->withoutGlobalScope(['tenantId'])\n            ->where('tenant_id', \$tenantId)\n            ->where('status', 1)\n            ->where('delete_time', 0)",
    "->where('id', intval(\$model['id'] ?? 0))\n                ->where('tenant_id', \$tenantId)\n                ->where('delete_time', 0)",
] as $protectedQuery) {
    assertContainsInit($protectedQuery, $repair, '能力迁移没有保护真实读取或更新查询的软删除边界');
}
$sceneActivation = methodBodyInit($service, 'private static function activateUnassignedDefaultScenes');
assertContainsInit("->where('delete_time', 0)", $sceneActivation, '运行时恢复场景会复活软删除场景');
assertContainsInit("->where('status', 1)", $sceneActivation, '运行时会修改客户主动停用的系统场景');
assertNotContainsInit("'status' => 1", $sceneActivation, '运行时仍会把客户主动停用的场景重新开启');
assertContainsInit("->update(['model_code' => \$modelCode, 'update_time' => \$now])", $sceneActivation, '运行时空场景修复包含模型绑定之外的客户状态改写');

echo "Tenant default initialization contracts passed: 12 interfaces, 25 models, customer disable preservation, execution-only credential guard and SQL parity\n";

/** @return array<int, array<string, string>> */
function insertValueRows(string $sql, string $table): array
{
    $pattern = '~INSERT IGNORE INTO `__PREFIX__' . preg_quote($table, '~') . '`\s*\(([^)]*)\)\s*VALUES\s*(.*?);~su';
    preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER);
    $result = [];
    foreach ($matches as $match) {
        $columns = array_map(
            static fn(string $column): string => trim($column, " \t\r\n`"),
            explode(',', $match[1])
        );
        foreach (topLevelTuples($match[2]) as $tuple) {
            $values = tupleFields($tuple);
            assertSameInit(count($columns), count($values), $table . ' SQL 元组列数不匹配：' . substr($tuple, 0, 120));
            $result[] = array_combine($columns, $values);
        }
    }
    return $result;
}

/** @return array<int, string> */
function topLevelTuples(string $values): array
{
    $rows = [];
    $start = null;
    $depth = 0;
    $quoted = false;
    $length = strlen($values);
    for ($i = 0; $i < $length; $i++) {
        $char = $values[$i];
        if ($char === "'") {
            if ($quoted && $i + 1 < $length && $values[$i + 1] === "'") {
                $i++;
                continue;
            }
            $quoted = !$quoted;
            continue;
        }
        if ($quoted) continue;
        if ($char === '(') {
            if ($depth === 0) $start = $i;
            $depth++;
        } elseif ($char === ')') {
            $depth--;
            if ($depth === 0 && $start !== null) {
                $rows[] = substr($values, $start, $i - $start + 1);
                $start = null;
            }
        }
    }
    assertTrueInit(!$quoted && $depth === 0, 'SQL VALUES 引号或括号不平衡');
    return $rows;
}

/** @return array<int, string> */
function tupleFields(string $tuple): array
{
    $body = substr(trim($tuple), 1, -1);
    $fields = [];
    $buffer = '';
    $depth = 0;
    $quoted = false;
    $length = strlen($body);
    for ($i = 0; $i < $length; $i++) {
        $char = $body[$i];
        if ($char === "'") {
            if ($quoted && $i + 1 < $length && $body[$i + 1] === "'") {
                $buffer .= "''";
                $i++;
                continue;
            }
            $quoted = !$quoted;
            $buffer .= $char;
            continue;
        }
        if (!$quoted) {
            if ($char === '(') $depth++;
            if ($char === ')') $depth--;
            if ($char === ',' && $depth === 0) {
                $fields[] = decodeSqlInit($buffer);
                $buffer = '';
                continue;
            }
        }
        $buffer .= $char;
    }
    $fields[] = decodeSqlInit($buffer);
    return $fields;
}

function decodeSqlInit(string $value): string
{
    $value = trim($value);
    if (strlen($value) >= 2 && $value[0] === "'" && $value[strlen($value) - 1] === "'") {
        return str_replace("''", "'", substr($value, 1, -1));
    }
    return $value;
}

function validateJsonColumn(array $row, string $column, string $label): void
{
    $value = trim((string)($row[$column] ?? ''));
    if ($value === '') return;
    json_decode($value, true);
    assertSameInit(JSON_ERROR_NONE, json_last_error(), $label . ' 非法：' . ($row['code'] ?? ''));
}

function stableRow(array $row): array
{
    unset($row['create_time'], $row['update_time']);
    return $row;
}

function normalizeSource(string $source): string
{
    return str_replace(["\r\n", "\r"], "\n", $source);
}

function methodBodyInit(string $source, string $signature): string
{
    $start = strpos($source, $signature);
    assertTrueInit($start !== false, '找不到方法：' . $signature);
    $brace = strpos($source, '{', $start);
    assertTrueInit($brace !== false, '方法缺少左花括号：' . $signature);
    $depth = 0;
    $length = strlen($source);
    for ($i = $brace; $i < $length; $i++) {
        if ($source[$i] === '{') {
            $depth++;
        } elseif ($source[$i] === '}') {
            $depth--;
            if ($depth === 0) {
                return substr($source, $brace + 1, $i - $brace - 1);
            }
        }
    }
    throw new RuntimeException('方法花括号不平衡：' . $signature);
}

function assertNoResourceReactivationInit(string $sql, string $label): void
{
    foreach ([
        'ed_ai_interface' => '(?:interfaces\.)?`status`',
        'ed_ai_model' => '(?:models\.)?`status`',
        'ed_ai_scene_assignment' => '(?:scenes\.)?`status`',
    ] as $table => $statusColumn) {
        preg_match_all(
            '~UPDATE\s+`__PREFIX__' . preg_quote($table, '~') . '`[^;]*;~is',
            $sql,
            $matches
        );
        foreach ($matches[0] ?? [] as $statement) {
            $setPosition = stripos($statement, 'SET');
            if ($setPosition === false) continue;
            $wherePosition = stripos($statement, 'WHERE');
            $setEnd = $wherePosition !== false && $wherePosition > $setPosition ? $wherePosition : strlen($statement);
            $setClause = substr($statement, (int)$setPosition + 3, (int)$setEnd - (int)$setPosition - 3);
            assertTrueInit(
                preg_match('~' . $statusColumn . '\s*=\s*1\b~i', $setClause) !== 1,
                $label . ' 升级会重新启用客户已停用资源：' . $table
            );
        }
    }
}

function assertContainsInit(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertNotContainsInit(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' unexpected=' . $needle);
    }
}

function assertOrderedInit(string $first, string $second, string $haystack, string $message): void
{
    $firstOffset = strpos($haystack, $first);
    $secondOffset = strpos($haystack, $second);
    if ($firstOffset === false || $secondOffset === false || $firstOffset >= $secondOffset) {
        throw new RuntimeException($message);
    }
}

function assertSameInit(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
}

function assertTrueInit(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
