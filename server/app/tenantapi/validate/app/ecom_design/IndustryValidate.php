<?php
namespace app\tenantapi\validate\app\ecom_design;

class IndustryValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'parent_id' => 'integer',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];
}
