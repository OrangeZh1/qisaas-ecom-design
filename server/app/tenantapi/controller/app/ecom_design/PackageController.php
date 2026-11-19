<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\PackageLists;
use app\tenantapi\logic\app\ecom_design\PackageLogic;
use app\tenantapi\validate\app\ecom_design\PackageValidate;

class PackageController extends BaseCrudController
{
    protected $listsClass = PackageLists::class;
    protected $logicClass = PackageLogic::class;
    protected $validateClass = PackageValidate::class;
}
