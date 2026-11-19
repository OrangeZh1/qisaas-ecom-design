<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\MaterialTypeLists;
use app\tenantapi\logic\app\ecom_design\MaterialTypeLogic;
use app\tenantapi\validate\app\ecom_design\MaterialTypeValidate;

class MaterialTypeController extends BaseCrudController
{
    protected $listsClass = MaterialTypeLists::class;
    protected $logicClass = MaterialTypeLogic::class;
    protected $validateClass = MaterialTypeValidate::class;
}
