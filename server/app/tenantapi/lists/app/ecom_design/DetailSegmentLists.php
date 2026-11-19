<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdDetailSegment;

class DetailSegmentLists extends BaseEdLists
{
    protected $modelClass = EdDetailSegment::class;
    protected $searchEquals = ['status', 'enabled'];
    protected bool $seedFromSystem = true;
}
