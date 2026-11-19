<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdReferenceAsset;

class ReferenceAssetLists extends BaseEdLists
{
    protected $modelClass = EdReferenceAsset::class;
    protected $searchEquals = ['status', 'source_type', 'platform_code', 'industry_code'];
    protected $searchLikes = ['title'];
}
