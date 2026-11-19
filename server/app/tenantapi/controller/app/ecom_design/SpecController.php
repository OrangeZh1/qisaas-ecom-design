<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\SpecLists;
use app\tenantapi\logic\app\ecom_design\SpecLogic;
use app\tenantapi\validate\app\ecom_design\SpecValidate;

class SpecController extends BaseCrudController
{
    protected $listsClass = SpecLists::class;
    protected $logicClass = SpecLogic::class;
    protected $validateClass = SpecValidate::class;
}
