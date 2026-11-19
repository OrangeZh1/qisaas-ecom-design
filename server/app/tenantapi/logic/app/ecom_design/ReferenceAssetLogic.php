<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdReferenceAsset;

class ReferenceAssetLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdReferenceAsset::class;
    protected static $fields = [
        'title' => '',
        'source_type' => 'image_upload',
        'source_url' => '',
        'file_url' => '',
        'platform_code' => '',
        'industry_code' => '',
        'language_code' => '',
        'material_type' => '',
        'risk_flags' => '',
        'sort' => 0,
        'status' => 1,
    ];
}
