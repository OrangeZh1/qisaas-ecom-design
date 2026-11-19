<?php
namespace app\ecom_design\service;

use app\ecom_design\model\EdAiExecutionAttempt;
use app\ecom_design\model\EdAiInterface;

class AiExecutionTraceService
{
    private const VISIBLE_FIELDS = [
        'id',
        'task_id',
        'attempt_no',
        'model_code',
        'interface_code',
        'template_code',
        'operation_region',
        'external_task_id',
        'status',
        'progress',
        'retry_count',
        'persist_retry_count',
        'poll_count',
        'error_code',
        'error_message',
        'create_time',
        'update_time',
        'finish_time',
    ];

    public static function decorateLists(array $rows, int $tenantId, string $taskKind): array
    {
        if (!$rows || $tenantId <= 0) {
            return $rows;
        }
        $taskIds = array_values(array_unique(array_filter(array_map(
            fn(array $row) => intval($row['id'] ?? 0),
            $rows
        ))));
        $latest = self::latestByTaskIds($tenantId, $taskKind, $taskIds);
        $interfaceCodes = [];
        foreach ($rows as $row) {
            $attempt = $latest[intval($row['id'] ?? 0)] ?? [];
            $interfaceCodes[] = trim((string)($attempt['interface_code'] ?? $row['interface_code'] ?? ''));
        }
        $interfaceNames = self::interfaceNames($tenantId, $interfaceCodes);
        $interfaceSecrets = self::interfaceSecrets($tenantId, $interfaceCodes);
        foreach ($rows as &$row) {
            $attempt = $latest[intval($row['id'] ?? 0)] ?? [];
            $interfaceCode = trim((string)($attempt['interface_code'] ?? $row['interface_code'] ?? ''));
            $interfaceName = (string)($interfaceNames[$interfaceCode] ?? '');
            if ($attempt) {
                $attempt = self::sanitizeAttempt($attempt, $interfaceSecrets[$interfaceCode] ?? []);
                $attempt['interface_name'] = $interfaceName;
            }
            $row['external_task_id'] = trim((string)($attempt['external_task_id'] ?? ''));
            $row['interface_code'] = $interfaceCode;
            $row['interface_name'] = $interfaceName;
            $row['execution_attempt'] = $attempt;
        }
        unset($row);
        return $rows;
    }

    public static function decorateDetail(array $task, int $tenantId, string $taskKind): array
    {
        if (!$task || $tenantId <= 0) {
            return $task;
        }
        $attempts = self::attempts($tenantId, $taskKind, intval($task['id'] ?? 0));
        $interfaceCodes = array_map(
            fn(array $attempt) => trim((string)($attempt['interface_code'] ?? '')),
            $attempts
        );
        $interfaceCodes[] = trim((string)($task['interface_code'] ?? ''));
        $interfaceNames = self::interfaceNames($tenantId, $interfaceCodes);
        $interfaceSecrets = self::interfaceSecrets($tenantId, $interfaceCodes);
        foreach ($attempts as &$attempt) {
            $interfaceCode = trim((string)($attempt['interface_code'] ?? ''));
            $attempt = self::sanitizeAttempt($attempt, $interfaceSecrets[$interfaceCode] ?? []);
            $attempt['interface_name'] = (string)($interfaceNames[$interfaceCode] ?? '');
        }
        unset($attempt);
        $latest = $attempts[0] ?? [];
        $interfaceCode = trim((string)($latest['interface_code'] ?? $task['interface_code'] ?? ''));
        $task['external_task_id'] = trim((string)($latest['external_task_id'] ?? ''));
        $task['interface_code'] = $interfaceCode;
        $task['interface_name'] = (string)($interfaceNames[$interfaceCode] ?? '');
        $task['execution_attempt'] = $latest;
        $task['execution_attempts'] = $attempts;
        return $task;
    }

    public static function matchingTaskIds(int $tenantId, string $taskKind, string $externalTaskId): ?array
    {
        $externalTaskId = trim($externalTaskId);
        if ($externalTaskId === '') {
            return null;
        }
        return array_values(array_unique(array_map('intval', EdAiExecutionAttempt::where([
            'tenant_id' => $tenantId,
            'task_kind' => self::taskKind($taskKind),
        ])->where('external_task_id', 'like', '%' . $externalTaskId . '%')->column('task_id'))));
    }

    private static function latestByTaskIds(int $tenantId, string $taskKind, array $taskIds): array
    {
        if (!$taskIds) {
            return [];
        }
        $rows = EdAiExecutionAttempt::where([
            'tenant_id' => $tenantId,
            'task_kind' => self::taskKind($taskKind),
        ])->whereIn('task_id', $taskIds)
            ->field(self::VISIBLE_FIELDS)
            ->order(['task_id' => 'asc', 'attempt_no' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $latest = [];
        foreach ($rows as $row) {
            $taskId = intval($row['task_id'] ?? 0);
            if ($taskId > 0 && !isset($latest[$taskId])) {
                $latest[$taskId] = $row;
            }
        }
        return $latest;
    }

    private static function attempts(int $tenantId, string $taskKind, int $taskId): array
    {
        if ($taskId <= 0) {
            return [];
        }
        return EdAiExecutionAttempt::where([
            'tenant_id' => $tenantId,
            'task_kind' => self::taskKind($taskKind),
            'task_id' => $taskId,
        ])->field(self::VISIBLE_FIELDS)
            ->order(['attempt_no' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
    }

    private static function taskKind(string $taskKind): string
    {
        return $taskKind === 'analysis' ? 'analysis' : 'generation';
    }

    private static function interfaceNames(int $tenantId, array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            fn($code) => trim((string)$code),
            $codes
        ))));
        if (!$codes) {
            return [];
        }
        $rows = EdAiInterface::withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->whereIn('code', $codes)
            ->where('delete_time', 0)
            ->field(['tenant_id', 'code', 'name'])
            ->order(['tenant_id' => 'asc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $names = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code !== '') {
                $names[$code] = trim((string)($row['name'] ?? ''));
            }
        }
        return $names;
    }

    /** @return array<string,array> */
    private static function interfaceSecrets(int $tenantId, array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            fn($code) => trim((string)$code),
            $codes
        ))));
        if (!$codes) return [];
        $rows = EdAiInterface::withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', array_values(array_unique([0, $tenantId])))
            ->whereIn('code', $codes)
            ->where('delete_time', 0)
            ->field(['tenant_id', 'code', 'base_url', 'api_key', 'secret_key', 'extra_config'])
            ->order(['tenant_id' => 'asc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $result = [];
        foreach ($rows as $row) {
            $code = trim((string)($row['code'] ?? ''));
            if ($code === '') continue;
            $extra = json_decode((string)($row['extra_config'] ?? ''), true);
            $extra = is_array($extra) ? $extra : [];
            $secrets = [$row['api_key'] ?? '', $row['secret_key'] ?? '', $extra['callback_secret'] ?? ''];
            foreach ((array)($extra['headers'] ?? []) as $value) $secrets[] = $value;
            foreach ([
                $row['base_url'] ?? '',
                $extra['edit_api_url'] ?? '',
                $extra['query_api_url'] ?? '',
                $extra['cancel_api_url'] ?? '',
            ] as $url) {
                array_push($secrets, ...self::urlQueryValues((string)$url));
            }
            $result[$code] = array_values(array_unique(array_filter(
                $secrets,
                static fn($value): bool => is_scalar($value) && strlen((string)$value) >= 4
            )));
        }
        return $result;
    }

    private static function urlQueryValues(string $url): array
    {
        $query = parse_url(trim($url), PHP_URL_QUERY);
        if (!is_string($query) || $query === '') return [];
        $values = [];
        foreach (preg_split('/[&;]/', $query) ?: [] as $pair) {
            $offset = strpos($pair, '=');
            if ($offset === false) continue;
            $raw = substr($pair, $offset + 1);
            foreach ([$raw, rawurldecode(str_replace('+', ' ', $raw))] as $value) {
                $value = trim((string)$value);
                if ($value !== '') $values[$value] = true;
            }
        }
        return array_keys($values);
    }

    private static function sanitizeAttempt(array $attempt, array $secrets): array
    {
        foreach (['external_task_id', 'error_message'] as $field) {
            $text = (string)($attempt[$field] ?? '');
            foreach ($secrets as $secret) $text = str_replace((string)$secret, '***', $text);
            $text = preg_replace('/([?&][^\s=&?#]+)=([^&#\s]*)/u', '$1=***', $text) ?? '';
            $attempt[$field] = $text;
        }
        return $attempt;
    }
}
