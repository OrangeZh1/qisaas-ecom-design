<?php
namespace app\tenantapi\validate\app\ecom_design;

class SellingPointValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'label' => 'require|length:1,128',
        'prompt_instruction' => 'length:0,1000',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];
}
