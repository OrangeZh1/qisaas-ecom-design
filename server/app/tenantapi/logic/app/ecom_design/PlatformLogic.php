<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdPlatform;

class PlatformLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdPlatform::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'market' => 'domestic',
        'color' => '#2563eb',
        'note' => '',
        'image_specs' => '',
        'video_specs' => '',
        'score_rule_code' => 'default_ecommerce_page_score',
        'sort' => 0,
        'status' => 1,
    ];
}
