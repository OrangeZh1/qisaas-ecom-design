<?php
namespace app\tenantapi\validate\app\ecom_design;

class DetailSegmentValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'enabled' => 'require|in:0,1',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];
}
