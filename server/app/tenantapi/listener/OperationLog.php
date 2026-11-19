<?php

namespace app\tenantapi\listener;

use ReflectionClass;
use think\Exception;

/** Tenant administrator operation log with recursive credential redaction. */
class OperationLog
{
    public function handle($response)
    {
        $request = request();
        if (!$request->controllerObject->isNotNeedLogin() && empty($request->adminInfo)) {
            return;
        }
        if (strtolower(str_replace('.', '\\', $request->controller())) === 'setting\\system\\log') {
            return;
        }

        $notes = '';
        try {
            $reflection = new ReflectionClass($request->controllerObject);
            $doc = $reflection->getMethod($request->action())->getDocComment();
            if (empty($doc)) {
                throw new Exception('请给控制器方法注释');
            }
            preg_match('/\s(\w+)/u', $doc, $values);
            $notes = $values[0] ?? '';
        } catch (\Throwable) {
            $notes = $notes ?: '无法获取操作名称，请给控制器方法注释';
        }

        $params = self::sanitizeValue((array)$request->param());
        if (isset($params['export']) && intval($params['export']) === 2) {
            $notes .= '-数据导出';
        }
        $result = self::sanitizeResponseContent((string)$response->getContent());

        $systemLog = new \app\common\model\OperationLog();
        $systemLog->admin_id = $request->adminInfo['admin_id'] ?? 0;
        $systemLog->admin_name = $request->adminInfo['name'] ?? '';
        $systemLog->action = $notes;
        $systemLog->account = $request->adminInfo['account'] ?? '';
        $systemLog->url = self::sanitizeText((string)$request->url(true));
        $systemLog->type = $request->isGet() ? 'GET' : 'POST';
        $systemLog->params = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $systemLog->ip = $request->ip();
        $systemLog->result = $result;
        return $systemLog->save();
    }

    private static function sanitizeResponseContent(string $content): string
    {
        $decoded = json_decode($content, true);
        if (is_array($decoded)) {
            return (string)json_encode(
                self::sanitizeValue($decoded),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        return self::sanitizeText($content);
    }

    private static function sanitizeValue(array $value): array
    {
        foreach ($value as $key => $item) {
            if (self::isSensitiveKey((string)$key)) {
                $value[$key] = '******';
                continue;
            }
            if (is_array($item)) {
                $value[$key] = self::sanitizeValue($item);
            } elseif (is_string($item)) {
                $value[$key] = self::sanitizeText($item);
            }
        }
        return $value;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $key = strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', trim($key)));
        if (in_array($key, ['headers', 'extra_config', 'password', 'password_confirm', 'app_secret'], true)) {
            return true;
        }
        return preg_match('/(?:^|_)(?:api_?key|secret(?:_key)?|client_?secret|access_?token|token|authorization|credential|password|passwd|passphrase|private_?key|signing_?key|cookie|session)(?:_|$)/i', $key) === 1;
    }

    private static function sanitizeText(string $text): string
    {
        $text = preg_replace_callback(
            '~https?://[^\s<>"\']+~iu',
            static fn(array $match): string => self::sanitizeUrlQuery((string)$match[0]),
            $text
        ) ?? '';
        // Also cover relative, malformed or embedded query strings which
        // parse_url cannot safely reconstruct.
        $text = self::sanitizeQueryPairs($text);
        $text = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=:-]{4,}/i', '$1 ******', $text) ?? '';
        return preg_replace('/(\b(?:authorization|proxy-authorization|x-goog-api-key|x-api-key|api[-_ ]?key|client[-_ ]?secret|access[-_ ]?token|private[-_ ]?key|signing[-_ ]?key|signature|credential|password|passwd|passphrase|cookie|session)\s*[:=]\s*)([^\s,;&"}]+)/i', '$1******', $text) ?? '';
    }

    private static function sanitizeUrlQuery(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return self::sanitizeQueryPairs($url);
        }
        if (!array_key_exists('query', $parts)) {
            return $url;
        }

        $queryStart = strpos($url, '?');
        if ($queryStart === false) return self::sanitizeQueryPairs($url);
        $fragmentStart = strpos($url, '#', $queryStart + 1);
        $query = substr(
            $url,
            $queryStart + 1,
            $fragmentStart === false ? null : $fragmentStart - $queryStart - 1
        );
        $segments = preg_split('/([&;])/', (string)$query, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($segments as $index => $segment) {
            if ($segment === '&' || $segment === ';') continue;
            $equals = strpos($segment, '=');
            if ($equals === false) continue;
            $rawName = substr($segment, 0, $equals);
            if (substr($segment, $equals + 1) !== '') {
                $segments[$index] = $rawName . '=******';
            }
        }
        $suffix = $fragmentStart === false ? '' : substr($url, $fragmentStart);
        return substr($url, 0, $queryStart + 1) . implode('', $segments) . $suffix;
    }

    private static function sanitizeQueryPairs(string $text): string
    {
        return preg_replace_callback(
            '/([?&;])([^=&#;\s]+)=([^&#;\s]*)/u',
            static function (array $match): string {
                if ((string)$match[3] === '') {
                    return (string)$match[0];
                }
                return (string)$match[1] . (string)$match[2] . '=******';
            },
            $text
        ) ?? '';
    }

}
