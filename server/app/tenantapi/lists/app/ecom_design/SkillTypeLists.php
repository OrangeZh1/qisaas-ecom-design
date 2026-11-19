<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdSkillType;

class SkillTypeLists extends BaseEdLists
{
    protected $modelClass = EdSkillType::class;
    protected $searchEquals = ['status', 'task_kind'];
    protected bool $seedFromSystem = true;
}
