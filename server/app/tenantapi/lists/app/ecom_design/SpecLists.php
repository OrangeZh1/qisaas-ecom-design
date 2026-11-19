<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdSpec;

class SpecLists extends BaseEdLists
{
    protected $modelClass = EdSpec::class;
    protected $searchEquals = ['status', 'kind', 'ratio'];
    protected bool $seedFromSystem = true;
}
