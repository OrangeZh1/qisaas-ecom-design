<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\AiSceneAssignmentLists;
use app\tenantapi\logic\app\ecom_design\AiSceneAssignmentLogic;
use app\tenantapi\validate\app\ecom_design\AiSceneAssignmentValidate;

class AiSceneAssignmentController extends BaseCrudController
{
    protected $listsClass = AiSceneAssignmentLists::class;
    protected $logicClass = AiSceneAssignmentLogic::class;
    protected $validateClass = AiSceneAssignmentValidate::class;
}
