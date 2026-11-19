<?php
namespace app\api\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\ecom_design\model\EdNotification;
use RuntimeException;
use Throwable;

class NotificationLogic extends BaseLogic
{
    public static function lists(array $params, int $userId = 0)
    {
        try {
            [$tenantId, $userId] = self::identity($userId);
            $pageNo = max(1, intval($params['page_no'] ?? $params['page'] ?? 1));
            $pageSize = max(1, min(100, intval($params['page_size'] ?? $params['limit'] ?? 30)));
            $unreadOnly = intval($params['unread_only'] ?? 0) === 1;

            $countQuery = self::ownedQuery($tenantId, $userId);
            if ($unreadOnly) {
                $countQuery->where('read_time', 0);
            }
            $count = intval($countQuery->count());

            $listQuery = self::ownedQuery($tenantId, $userId);
            if ($unreadOnly) {
                $listQuery->where('read_time', 0);
            }
            $rows = $listQuery
                ->order('id', 'desc')
                ->limit(($pageNo - 1) * $pageSize, $pageSize)
                ->select()
                ->toArray();

            return [
                'lists' => array_map(fn(array $row) => self::format($row), $rows),
                'count' => $count,
                'unread_count' => self::unreadValue($tenantId, $userId),
                'page_no' => $pageNo,
                'page_size' => $pageSize,
                'more' => $pageNo * $pageSize < $count,
            ];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function unreadCount(int $userId = 0)
    {
        try {
            [$tenantId, $userId] = self::identity($userId);
            return ['count' => self::unreadValue($tenantId, $userId)];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function markRead(array $params, int $userId = 0)
    {
        try {
            [$tenantId, $userId] = self::identity($userId);
            $id = self::positiveId($params['id'] ?? 0);
            $record = self::ownedQuery($tenantId, $userId)->where('id', $id)->find();
            if (!$record) {
                throw new RuntimeException('通知不存在');
            }
            if (self::timestamp($record['read_time'] ?? 0) === 0) {
                self::ownedQuery($tenantId, $userId)
                    ->where('id', $id)
                    ->where('read_time', 0)
                    ->update(['read_time' => time(), 'update_time' => time()]);
            }
            return ['count' => self::unreadValue($tenantId, $userId)];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    public static function markAllRead(int $userId = 0)
    {
        try {
            [$tenantId, $userId] = self::identity($userId);
            $now = time();
            $count = intval(self::ownedQuery($tenantId, $userId)
                ->where('read_time', 0)
                ->update(['read_time' => $now, 'update_time' => $now]));
            return [
                'count' => $count,
                'unread_count' => self::unreadValue($tenantId, $userId),
            ];
        } catch (Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function ownedQuery(int $tenantId, int $userId)
    {
        return (new EdNotification())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('delete_time', 0);
    }

    private static function unreadValue(int $tenantId, int $userId): int
    {
        return intval(self::ownedQuery($tenantId, $userId)->where('read_time', 0)->count());
    }

    private static function format(array $row): array
    {
        $createTime = self::timestamp($row['create_time'] ?? 0);
        $readTime = self::timestamp($row['read_time'] ?? 0);
        return [
            'id' => intval($row['id'] ?? 0),
            'type' => in_array((string)($row['type'] ?? ''), ['success', 'info', 'warning', 'error'], true)
                ? (string)$row['type'] : 'info',
            'title' => (string)($row['title'] ?? ''),
            'content' => (string)($row['content'] ?? ''),
            'action_url' => (string)($row['action_url'] ?? ''),
            'source_type' => (string)($row['source_type'] ?? ''),
            'source_id' => intval($row['source_id'] ?? 0),
            'event' => (string)($row['event'] ?? ''),
            'read' => $readTime > 0,
            'read_time' => $readTime,
            'create_time' => $createTime,
            'created_at' => $createTime > 0 ? date('Y-m-d H:i:s', $createTime) : '',
        ];
    }

    private static function identity(int $userId): array
    {
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        if ($tenantId <= 0) {
            throw new RuntimeException('租户不存在');
        }
        if ($userId <= 0) {
            throw new RuntimeException('请先登录后再查看通知');
        }
        return [$tenantId, $userId];
    }

    private static function positiveId($value): int
    {
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || intval($value) <= 0) {
            throw new RuntimeException('通知ID无效');
        }
        return intval($value);
    }

    private static function timestamp($value): int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return max(0, intval($value));
        }
        return max(0, intval(strtotime(trim((string)$value)) ?: 0));
    }
}
