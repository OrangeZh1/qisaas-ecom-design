<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\ecom_design\model\EdPackageOrder;
use app\tenantapi\lists\app\ecom_design\PackageOrderLists;

class PackageOrderLogic extends BaseLogic
{
    public static function detail(array $params): array
    {
        $row = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->alias('o')
            ->leftJoin('user u', 'u.id = o.user_id AND u.tenant_id = o.tenant_id')
            ->where('o.tenant_id', self::currentTenantId())
            ->where('o.id', intval($params['id'] ?? 0))
            ->field('o.*,u.sn,u.nickname,u.account,u.mobile,u.avatar')
            ->findOrEmpty()
            ->toArray();
        return $row ? PackageOrderLists::formatRow($row) : [];
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }
}
