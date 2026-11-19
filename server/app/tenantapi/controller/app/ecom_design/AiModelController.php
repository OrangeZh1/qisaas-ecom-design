<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\AiModelLists;
use app\tenantapi\logic\app\ecom_design\AiModelLogic;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class AiModelController extends BaseCrudController
{
    protected $listsClass = AiModelLists::class;
    protected $logicClass = AiModelLogic::class;
    protected $validateClass = BaseEdCrudValidate::class;
}
