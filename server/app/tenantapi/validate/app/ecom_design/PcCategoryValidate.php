<?php
namespace app\tenantapi\validate\app\ecom_design;

class PcCategoryValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'parent_code' => 'length:0,64',
        'industry_code' => 'length:0,64',
        'description' => 'length:0,255',
        'icon' => 'length:0,128',
        'cover' => 'length:0,1024',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];
}
