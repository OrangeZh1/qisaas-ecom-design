<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\VideoStyleLists;
use app\tenantapi\logic\app\ecom_design\VideoStyleLogic;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class VideoStyleController extends BaseCrudController
{
    protected $listsClass = VideoStyleLists::class;
    protected $logicClass = VideoStyleLogic::class;
    protected $validateClass = BaseEdCrudValidate::class;
}
