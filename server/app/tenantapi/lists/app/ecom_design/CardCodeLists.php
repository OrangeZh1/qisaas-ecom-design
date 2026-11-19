<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdCardCode;
use app\tenantapi\lists\BaseAdminDataLists;

class CardCodeLists extends BaseAdminDataLists
{
    use TenantScopedListsTrait;

    public function lists(): array
    {
        $rows = $this->query()
            ->field('c.*,u.sn,u.nickname,u.account,u.mobile')
            ->limit($this->limitOffset, $this->limitLength)
            ->order('c.id', 'desc')
            ->select()
            ->toArray();

        foreach ($rows as &$row) {
            $row['status_text'] = self::statusText(intval($row['status'] ?? 0));
            $row['expire_time'] = self::formatTime($row['expire_time'] ?? 0);
            $row['use_time'] = self::formatTime($row['use_time'] ?? 0);
        }
        return $rows;
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    private function query()
    {
        $query = (new EdCardCode())->withoutGlobalScope(['tenantId'])
            ->alias('c')
            ->leftJoin('user u', 'u.id = c.use_user_id AND u.tenant_id = c.tenant_id')
            ->where('c.tenant_id', $this->currentTenantId());

        $code = trim((string)($this->params['code'] ?? ''));
        if ($code !== '') {
            $query->where('c.code', 'like', '%' . $code . '%');
        }

        $batchNo = trim((string)($this->params['batch_no'] ?? ''));
        if ($batchNo !== '') {
            $query->where('c.batch_no', 'like', '%' . $batchNo . '%');
        }

        $packageCode = trim((string)($this->params['package_code'] ?? ''));
        if ($packageCode !== '') {
            $query->where('c.package_code', $packageCode);
        }

        $status = $this->params['status'] ?? '';
        if ($status !== '' && $status !== null) {
            $query->where('c.status', intval($status));
        }

        return $query;
    }

    private static function statusText(int $status): string
    {
        return [0 => '未使用', 1 => '已使用', 2 => '已作废'][$status] ?? '未知';
    }

    private static function formatTime($value): string
    {
        if (!$value) {
            return '';
        }
        if (is_numeric($value)) {
            return date('Y-m-d H:i:s', intval($value));
        }
        return (string)$value;
    }
}
