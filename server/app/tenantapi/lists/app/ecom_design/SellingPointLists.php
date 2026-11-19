<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdSellingPoint;

class SellingPointLists extends BaseEdLists
{
    protected $modelClass = EdSellingPoint::class;
    protected $searchEquals = ['status'];
    protected $keywordFields = ['name', 'code', 'label'];
    protected bool $seedFromSystem = true;
}
