<?php

declare(strict_types=1);

$projectRoot = dirname(__DIR__, 3);
$sqlFiles = [];
foreach (['install.sql', 'update.sql', 'menu.sql'] as $name) {
    $path = $projectRoot . '/app/ecom_design/database/' . $name;
    $sql = file_get_contents($path);
    if (!is_string($sql) || $sql === '') {
        throw new RuntimeException('SQL 不存在或为空：' . $name);
    }
    $sqlFiles[$name] = $sql;
}

foreach ($sqlFiles as $name => $sql) {
    assertNotMatches('/\bJSON_[A-Z0-9_]+\s*\(/i', $sql, $name . ' 仍调用 MySQL 5.7+ JSON SQL 函数');
    assertNotMatches('/`[A-Za-z0-9_]+`\s+JSON\b/i', $sql, $name . ' 仍声明 MySQL 5.7+ JSON 列类型');
    assertNotMatches('/utf8mb4_0900_[A-Za-z0-9_]+/i', $sql, $name . ' 仍使用 MySQL 8.0 专属排序规则');
    assertConditionalInsertSelectsHaveSource($sql, $name);
}

foreach (['install.sql', 'update.sql'] as $name) {
    assertLegacyInnoDbIndexesFit($sqlFiles[$name], $name);
}

$exactAppCodeMarker = "LIKE '%\"app_code\":\"ecom_design\"%'";
assertContains($exactAppCodeMarker, $sqlFiles['update.sql'], 'update.sql 菜单归属缺少 MySQL 5.6 文本键值边界');
assertContains($exactAppCodeMarker, $sqlFiles['menu.sql'], 'menu.sql 菜单清理缺少 MySQL 5.6 文本键值边界');
assertContains(
    'BINARY scenes.`extra_config` = BINARY @ecom_product_video_legacy_extra_config',
    $sqlFiles['update.sql'],
    'update.sql 视频配置迁移未使用完整旧种子指纹'
);
assertContains(
    'BINARY dirty.`extra_config` = BINARY @ecom_koukoutu_wan_mismatch_extra_config',
    $sqlFiles['update.sql'],
    'update.sql 抠图错配清理未使用完整旧种子指纹'
);
assertContains(
    '`data` NOT REGEXP \'"name"[[:space:]]*:[[:space:]]*"pc-sidebar"\'',
    $sqlFiles['update.sql'],
    'update.sql PC 装修组件识别仍依赖无空白 JSON 文本'
);
assertContains(
    'LOCATE(\'"nav_items"\', `data`)',
    $sqlFiles['update.sql'],
    'update.sql 页面分析入口未使用 MySQL 5.6 文本数组定位'
);
assertContains(
    'models.`default_params` REGEXP \'[}][[:space:]]*,[[:space:]]*"extra"',
    $sqlFiles['update.sql'],
    'update.sql gpt-image-2 未保守限定到顶层空 extra 系统配置'
);
assertNotContains(
    'WHEN LOCATE(\'"extra":\'',
    $sqlFiles['update.sql'],
    'update.sql 仍可能把嵌套 extra 误截为顶层扩展'
);
assertContains(
    'REGEXP \'"reference_videos"[[:space:]]*:[[:space:]]*[{][^}]*"supported"',
    $sqlFiles['update.sql'],
    'update.sql 参考视频能力识别仍依赖 supported 的固定键顺序'
);

echo 'MySQL 5.6 migration compatibility contracts passed: conditional inserts have FROM, no JSON SQL dependency, no 8.0 collation, legacy indexes <= 767 bytes', PHP_EOL;

function assertConditionalInsertSelectsHaveSource(string $sql, string $name): void
{
    $statementNumber = 0;
    foreach (topLevelStatementWords($sql) as $words) {
        $statementNumber++;
        $insert = array_search('INSERT', $words, true);
        $select = array_search('SELECT', $words, true);
        $where = array_search('WHERE', $words, true);
        if ($insert === false || $select === false || $where === false || !($insert < $select && $select < $where)) {
            continue;
        }

        $betweenSelectAndWhere = array_slice($words, $select + 1, $where - $select - 1);
        if (in_array('FROM', $betweenSelectAndWhere, true)) {
            continue;
        }

        throw new RuntimeException(sprintf(
            '%s 第 %d 条语句含 MySQL 5.6 不兼容的 INSERT ... SELECT ... WHERE；常量 SELECT 必须补 FROM DUAL',
            $name,
            $statementNumber
        ));
    }
}

/** @return list<list<string>> */
function topLevelStatementWords(string $sql): array
{
    $statements = [];
    $words = [];
    $word = '';
    $depth = 0;
    $quote = null;
    $lineComment = false;
    $blockComment = false;
    $length = strlen($sql);

    $flushWord = static function () use (&$words, &$word): void {
        if ($word !== '') {
            $words[] = strtoupper($word);
            $word = '';
        }
    };
    $flushStatement = static function () use (&$statements, &$words, $flushWord): void {
        $flushWord();
        if ($words !== []) {
            $statements[] = $words;
            $words = [];
        }
    };

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $next = $i + 1 < $length ? $sql[$i + 1] : '';

        if ($lineComment) {
            if ($char === "\n") {
                $lineComment = false;
            }
            continue;
        }
        if ($blockComment) {
            if ($char === '*' && $next === '/') {
                $blockComment = false;
                $i++;
            }
            continue;
        }
        if ($quote !== null) {
            if ($char === $quote && !sqlCharacterIsEscaped($sql, $i)) {
                if ($next === $quote) {
                    $i++;
                } else {
                    $quote = null;
                }
            }
            continue;
        }
        if ($char === '#' || ($char === '-' && $next === '-')) {
            $flushWord();
            $lineComment = true;
            $i += $char === '-' ? 1 : 0;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $flushWord();
            $blockComment = true;
            $i++;
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') {
            $flushWord();
            $quote = $char;
            continue;
        }
        if ($char === '(') {
            $flushWord();
            $depth++;
            continue;
        }
        if ($char === ')') {
            $flushWord();
            $depth = max(0, $depth - 1);
            continue;
        }
        if ($depth === 0 && (ctype_alpha($char) || $char === '_')) {
            $word .= $char;
            continue;
        }
        if ($depth === 0 && $char === ';') {
            $flushStatement();
            continue;
        }
        $flushWord();
    }
    $flushStatement();

    return $statements;
}

function sqlCharacterIsEscaped(string $sql, int $position): bool
{
    $backslashes = 0;
    for ($i = $position - 1; $i >= 0 && $sql[$i] === '\\'; $i--) {
        $backslashes++;
    }
    return $backslashes % 2 === 1;
}

function assertLegacyInnoDbIndexesFit(string $sql, string $name): void
{
    preg_match_all(
        '/CREATE\s+(?:TEMPORARY\s+)?TABLE(?:\s+IF\s+NOT\s+EXISTS)?\s+`([^`]+)`\s*\((.*?)\)\s*ENGINE\s*=\s*([A-Za-z0-9_]+)(.*?);/is',
        $sql,
        $tables,
        PREG_SET_ORDER
    );

    foreach ($tables as $table) {
        $tableName = (string)$table[1];
        $body = (string)$table[2];
        $engine = strtolower((string)$table[3]);
        $options = (string)$table[4];
        if ($engine !== 'innodb') {
            continue;
        }

        $charset = 'utf8mb4';
        if (preg_match('/(?:DEFAULT\s+)?CHARSET\s*=\s*([A-Za-z0-9_]+)/i', $options, $charsetMatch) === 1) {
            $charset = strtolower((string)$charsetMatch[1]);
        }
        $charsetBytes = match ($charset) {
            'utf8mb4' => 4,
            'utf8', 'utf8mb3' => 3,
            'ucs2' => 2,
            default => 1,
        };

        $columns = [];
        preg_match_all(
            '/^\s*`([^`]+)`\s+([A-Za-z]+)(?:\(([^)]*)\))?([^,\r\n]*)/mi',
            $body,
            $columnMatches,
            PREG_SET_ORDER
        );
        foreach ($columnMatches as $column) {
            $columns[(string)$column[1]] = [
                'type' => strtolower((string)$column[2]),
                'size' => trim((string)($column[3] ?? '')),
            ];
        }

        preg_match_all(
            '/^\s*(PRIMARY\s+KEY|(?:UNIQUE\s+)?KEY\s+`([^`]+)`)\s*\((.+)\)\s*,?\s*$/mi',
            $body,
            $indexes,
            PREG_SET_ORDER
        );
        foreach ($indexes as $index) {
            $indexName = str_starts_with(strtoupper((string)$index[1]), 'PRIMARY')
                ? 'PRIMARY'
                : (string)$index[2];
            $bytes = indexBytes((string)$index[3], $columns, $charsetBytes);
            if ($bytes > 767) {
                throw new RuntimeException(sprintf(
                    '%s 的 %s.%s 估算索引长度 %d 字节，超过 MySQL 5.6 旧 InnoDB 767 字节上限',
                    $name,
                    $tableName,
                    $indexName,
                    $bytes
                ));
            }
        }
    }
}

/**
 * @param array<string, array{type:string,size:string}> $columns
 */
function indexBytes(string $definition, array $columns, int $charsetBytes): int
{
    preg_match_all('/`([^`]+)`(?:\((\d+)\))?/', $definition, $parts, PREG_SET_ORDER);
    $total = 0;
    foreach ($parts as $part) {
        $columnName = (string)$part[1];
        if (!isset($columns[$columnName])) {
            continue;
        }
        $column = $columns[$columnName];
        $prefix = isset($part[2]) && $part[2] !== '' ? (int)$part[2] : null;
        $total += columnBytes($column['type'], $column['size'], $prefix, $charsetBytes);
    }
    return $total;
}

function columnBytes(string $type, string $size, ?int $prefix, int $charsetBytes): int
{
    $length = (int)explode(',', $size)[0];
    return match ($type) {
        'char', 'varchar' => ($prefix ?? $length) * $charsetBytes,
        'tinytext', 'text', 'mediumtext', 'longtext' => ($prefix ?? 0) * $charsetBytes,
        'binary', 'varbinary' => $prefix ?? $length,
        'tinyint', 'bool', 'boolean' => 1,
        'smallint' => 2,
        'mediumint' => 3,
        'int', 'integer', 'float', 'timestamp' => 4,
        'bigint', 'double', 'datetime' => 8,
        'date', 'time' => 3,
        'year' => 1,
        'decimal', 'numeric' => (int)ceil(max(1, $length) / 2) + 1,
        'enum', 'set' => 2,
        default => 0,
    };
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' missing=' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ' unexpected=' . $needle);
    }
}

function assertNotMatches(string $pattern, string $haystack, string $message): void
{
    if (preg_match($pattern, $haystack) === 1) {
        throw new RuntimeException($message);
    }
}
