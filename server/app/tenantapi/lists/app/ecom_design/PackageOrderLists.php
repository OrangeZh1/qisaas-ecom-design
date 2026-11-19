<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdPackageOrder;
use app\tenantapi\lists\BaseAdminDataLists;

class PackageOrderLists extends BaseAdminDataLists
{
    use TenantScopedListsTrait;

    /**
     * Shared by list and detail output. Deliberately excludes fulfillment and
     * prepay snapshots, idempotency keys, gateway identifiers and tenant/user
     * credential columns.
     */
    private const VISIBLE_FIELDS = [
        'id',
        'order_no',
        'user_id',
        'package_code',
        'package_name',
        'product_type',
        'credit_amount',
        'order_amount',
        'pay_amount',
        'pay_way',
        'pay_status',
        'source',
        'pay_time',
        'refund_time',
        'remark',
        'create_time',
        'sn',
        'nickname',
        'account',
        'mobile',
    ];

    private const QUERY_FIELDS = [
        'o.id',
        'o.order_no',
        'o.user_id',
        'o.package_code',
        'o.package_name',
        'o.product_type',
        'o.credit_amount',
        'o.order_amount',
        'o.pay_amount',
        'o.pay_way',
        'o.pay_status',
        'o.source',
        'o.pay_time',
        'o.refund_time',
        'o.remark',
        'o.create_time',
        'u.sn',
        'u.nickname',
        'u.account',
        'u.mobile',
    ];

    public function lists(): array
    {
        $rows = $this->query()
            ->field(self::QUERY_FIELDS)
            ->limit($this->limitOffset, $this->limitLength)
            ->order('o.id', 'desc')
            ->select()
            ->toArray();

        foreach ($rows as &$row) {
            $row = self::formatRow($row);
        }
        return $rows;
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    public static function formatRow(array $row): array
    {
        $statusText = [0 => '待支付', 1 => '已支付', 2 => '已退款', 3 => '已关闭'];
        $payWayText = [
            'balance' => '余额',
            'wechat' => '微信支付',
            'alipay' => '支付宝',
            'manual' => '后台录入',
            'card' => '卡密兑换',
        ];
        $row = array_intersect_key($row, array_flip(self::VISIBLE_FIELDS));
        $payWay = trim((string)($row['pay_way'] ?? ''));
        $row['pay_status_text'] = $statusText[intval($row['pay_status'] ?? 0)] ?? '未知';
        $row['pay_way_text'] = $payWayText[$payWay] ?? ($payWay ?: '-');
        $row['pay_time'] = self::formatTime($row['pay_time'] ?? 0);
        $row['refund_time'] = self::formatTime($row['refund_time'] ?? 0);
        return $row;
    }

    private function query()
    {
        $query = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->alias('o')
            ->leftJoin('user u', 'u.id = o.user_id AND u.tenant_id = o.tenant_id')
            ->where('o.tenant_id', $this->currentTenantId());

        $keyword = trim((string)($this->params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where('o.order_no|o.package_name|o.package_code|u.sn|u.nickname|u.account|u.mobile', 'like', '%' . $keyword . '%');
        }

        $payStatus = $this->params['pay_status'] ?? '';
        if ($payStatus !== '' && $payStatus !== null) {
            $query->where('o.pay_status', intval($payStatus));
        }

        $payWay = trim((string)($this->params['pay_way'] ?? ''));
        if ($payWay !== '') {
            $query->where('o.pay_way', $payWay);
        }

        $startTime = trim((string)($this->params['start_time'] ?? ''));
        if ($startTime !== '' && strtotime($startTime)) {
            $query->where('o.create_time', '>=', strtotime($startTime));
        }

        $endTime = trim((string)($this->params['end_time'] ?? ''));
        if ($endTime !== '' && strtotime($endTime)) {
            $query->where('o.create_time', '<=', strtotime($endTime . ' 23:59:59'));
        }

        return $query;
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
