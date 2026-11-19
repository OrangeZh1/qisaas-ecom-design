<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\SkillTypeLists;
use app\tenantapi\logic\app\ecom_design\SkillTypeLogic;
use app\tenantapi\validate\app\ecom_design\SkillTypeValidate;

class SkillTypeController extends BaseCrudController
{
    protected $listsClass = SkillTypeLists::class;
    protected $logicClass = SkillTypeLogic::class;
    protected $validateClass = SkillTypeValidate::class;
}
