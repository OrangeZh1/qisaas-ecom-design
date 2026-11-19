<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdShowcaseCase;

class ShowcaseCaseLists extends BaseEdLists
{
    protected $modelClass = EdShowcaseCase::class;
    protected $searchEquals = ['status', 'case_type', 'platform_code', 'category_code'];
    protected $searchLikes = ['title', 'code'];
    protected bool $seedFromSystem = true;
}
