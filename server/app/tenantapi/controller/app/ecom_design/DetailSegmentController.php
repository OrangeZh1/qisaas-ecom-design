<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\DetailSegmentLists;
use app\tenantapi\logic\app\ecom_design\DetailSegmentLogic;
use app\tenantapi\validate\app\ecom_design\DetailSegmentValidate;

class DetailSegmentController extends BaseCrudController
{
    protected $listsClass = DetailSegmentLists::class;
    protected $logicClass = DetailSegmentLogic::class;
    protected $validateClass = DetailSegmentValidate::class;
}
