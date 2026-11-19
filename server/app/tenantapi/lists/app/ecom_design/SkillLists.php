<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdSkill;

class SkillLists extends BaseEdLists
{
    protected $modelClass = EdSkill::class;
    protected $searchEquals = ['status', 'skill_type_code'];
    protected bool $seedFromSystem = true;
}
