<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdSellingPoint;

class SellingPointLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdSellingPoint::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'label' => '',
        'prompt_instruction' => '',
        'sort' => 0,
        'status' => 1,
    ];
}
