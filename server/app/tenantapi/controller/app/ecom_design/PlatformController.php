<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\PlatformLists;
use app\tenantapi\logic\app\ecom_design\PlatformLogic;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class PlatformController extends BaseCrudController
{
    protected $listsClass = PlatformLists::class;
    protected $logicClass = PlatformLogic::class;
    protected $validateClass = BaseEdCrudValidate::class;
}
