<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\PcCategoryLists;
use app\tenantapi\logic\app\ecom_design\PcCategoryLogic;
use app\tenantapi\validate\app\ecom_design\PcCategoryValidate;

class PcCategoryController extends BaseCrudController
{
    protected $listsClass = PcCategoryLists::class;
    protected $logicClass = PcCategoryLogic::class;
    protected $validateClass = PcCategoryValidate::class;
}
