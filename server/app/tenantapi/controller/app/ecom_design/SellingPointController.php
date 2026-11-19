<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\SellingPointLists;
use app\tenantapi\logic\app\ecom_design\SellingPointLogic;
use app\tenantapi\validate\app\ecom_design\SellingPointValidate;

class SellingPointController extends BaseCrudController
{
    protected $listsClass = SellingPointLists::class;
    protected $logicClass = SellingPointLogic::class;
    protected $validateClass = SellingPointValidate::class;
}
