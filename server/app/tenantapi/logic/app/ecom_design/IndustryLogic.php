<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdIndustry;

class IndustryLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdIndustry::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'icon' => '',
        'parent_id' => 0,
        'detail_module_config' => '',
        'dimension_config' => '',
        'sort' => 0,
        'status' => 1,
    ];
}
