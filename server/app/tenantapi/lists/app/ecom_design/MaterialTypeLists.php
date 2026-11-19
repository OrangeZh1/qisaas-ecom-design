<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdMaterialType;

class MaterialTypeLists extends BaseEdLists
{
    protected $modelClass = EdMaterialType::class;
    protected $searchEquals = ['status', 'kind', 'route'];
    protected bool $seedFromSystem = true;
}
