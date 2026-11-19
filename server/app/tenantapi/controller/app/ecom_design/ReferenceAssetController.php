<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\ReferenceAssetLists;
use app\tenantapi\logic\app\ecom_design\ReferenceAssetLogic;
use app\tenantapi\validate\app\ecom_design\ReferenceAssetValidate;

class ReferenceAssetController extends BaseCrudController
{
    protected $listsClass = ReferenceAssetLists::class;
    protected $logicClass = ReferenceAssetLogic::class;
    protected $validateClass = ReferenceAssetValidate::class;
}
