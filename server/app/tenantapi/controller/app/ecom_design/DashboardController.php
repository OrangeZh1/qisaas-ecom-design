<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\logic\app\ecom_design\DashboardLogic;

class DashboardController extends BaseEcomDesignAdminController
{
    public function summary()
    {
        return $this->data(DashboardLogic::summary());
    }
}
