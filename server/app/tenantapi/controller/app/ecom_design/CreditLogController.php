<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\CreditLogLists;

class CreditLogController extends BaseEcomDesignAdminController
{
    public function lists()
    {
        return $this->dataLists(new CreditLogLists());
    }
}
