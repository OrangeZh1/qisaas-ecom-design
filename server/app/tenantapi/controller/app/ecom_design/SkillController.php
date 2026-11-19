<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\SkillLists;
use app\tenantapi\logic\app\ecom_design\SkillLogic;
use app\tenantapi\validate\app\ecom_design\SkillValidate;

class SkillController extends BaseCrudController
{
    protected $listsClass = SkillLists::class;
    protected $logicClass = SkillLogic::class;
    protected $validateClass = SkillValidate::class;
}
