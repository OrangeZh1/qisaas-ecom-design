<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdIndustry;

class IndustryLists extends BaseEdLists
{
    protected $modelClass = EdIndustry::class;
    protected $searchEquals = ['status', 'parent_id'];
    protected bool $seedFromSystem = true;
}
