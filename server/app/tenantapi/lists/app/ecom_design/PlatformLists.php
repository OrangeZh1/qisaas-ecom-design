<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdPlatform;

class PlatformLists extends BaseEdLists
{
    protected $modelClass = EdPlatform::class;
    protected $searchEquals = ['status', 'market'];
    protected bool $seedFromSystem = true;
}
