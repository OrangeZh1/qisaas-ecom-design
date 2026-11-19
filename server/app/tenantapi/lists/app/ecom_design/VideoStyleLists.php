<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdVideoStyle;

class VideoStyleLists extends BaseEdLists
{
    protected $modelClass = EdVideoStyle::class;
    protected $searchEquals = ['status', 'ratio'];
    protected bool $seedFromSystem = true;
}
