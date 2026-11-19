<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdDetailSegment;

class DetailSegmentLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdDetailSegment::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'icon' => '',
        'enabled' => 1,
        'sort' => 0,
        'status' => 1,
    ];
}
