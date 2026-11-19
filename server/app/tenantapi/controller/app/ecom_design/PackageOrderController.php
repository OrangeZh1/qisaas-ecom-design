<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\PackageOrderLists;
use app\tenantapi\logic\app\ecom_design\PackageOrderLogic;
use app\tenantapi\validate\app\ecom_design\PackageOrderValidate;

class PackageOrderController extends BaseEcomDesignAdminController
{
    public function lists()
    {
        return $this->dataLists(new PackageOrderLists());
    }

    public function detail()
    {
        $params = (new PackageOrderValidate())->get()->goCheck('detail');
        return $this->data(PackageOrderLogic::detail($params));
    }
}
