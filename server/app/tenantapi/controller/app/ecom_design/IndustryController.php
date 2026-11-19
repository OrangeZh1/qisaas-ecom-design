<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\IndustryLists;
use app\tenantapi\logic\app\ecom_design\IndustryLogic;
use app\tenantapi\validate\app\ecom_design\IndustryValidate;

class IndustryController extends BaseCrudController
{
    protected $listsClass = IndustryLists::class;
    protected $logicClass = IndustryLogic::class;
    protected $validateClass = IndustryValidate::class;
}
