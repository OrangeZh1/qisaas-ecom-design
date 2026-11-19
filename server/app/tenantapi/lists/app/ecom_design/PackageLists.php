<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdPackage;

class PackageLists extends BaseEdLists
{
    protected $modelClass = EdPackage::class;
    protected $searchEquals = ['status', 'billing_cycle', 'product_type'];
    protected $searchLikes = ['name', 'code'];
    protected bool $seedFromSystem = true;
}
