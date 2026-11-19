<?php
namespace app\tenantapi\validate\app\ecom_design;

class SkillTypeValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'task_kind' => 'require|in:image,analysis,video,copywriting',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];
}
