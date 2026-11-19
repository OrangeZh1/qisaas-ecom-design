<?php
namespace app\tenantapi\lists\app\ecom_design;

trait TenantScopedListsTrait
{
    protected function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }
}
