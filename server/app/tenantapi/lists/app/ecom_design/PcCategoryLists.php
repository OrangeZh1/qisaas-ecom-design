<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdPcCategory;

class PcCategoryLists extends BaseEdLists
{
    protected $modelClass = EdPcCategory::class;
    protected $searchEquals = ['status', 'parent_code', 'industry_code'];
    protected bool $seedFromSystem = true;
}
