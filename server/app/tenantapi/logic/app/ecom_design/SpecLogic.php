<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdSpec;

class SpecLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdSpec::class;
    protected static $optionFields = 'id,code,name,kind,ratio,scene,sizes';
    protected static $fields = [
        'code' => '',
        'name' => '',
        'kind' => 'image',
        'ratio' => '1:1',
        'scene' => '',
        'sizes' => '',
        'sort' => 0,
        'status' => 1,
    ];
}
