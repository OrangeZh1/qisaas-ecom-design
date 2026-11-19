<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdVideoStyle;

class VideoStyleLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdVideoStyle::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'ratio' => '9:16',
        'resolution' => '',
        'duration' => 15,
        'camera' => '',
        'platforms' => '',
        'sort' => 0,
        'status' => 1,
    ];
}
