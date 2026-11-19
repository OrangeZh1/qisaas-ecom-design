<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\ShowcaseCaseLists;
use app\tenantapi\logic\app\ecom_design\ShowcaseCaseLogic;
use app\tenantapi\validate\app\ecom_design\ShowcaseCaseValidate;

class ShowcaseCaseController extends BaseCrudController
{
    protected $listsClass = ShowcaseCaseLists::class;
    protected $logicClass = ShowcaseCaseLogic::class;
    protected $validateClass = ShowcaseCaseValidate::class;
}
