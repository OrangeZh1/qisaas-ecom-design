<?php
namespace app\tenantapi\validate\app\ecom_design;

class SkillValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'skill_type_code' => 'require|length:1,64',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'task_type' => 'require|length:1,64',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];
}
