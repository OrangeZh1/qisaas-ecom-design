<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdMaterialType;

class MaterialTypeLogic extends BaseEdCrudLogic
{
    private const ALLOWED_ROUTES = [
        '/studio/image',
        '/studio/detail',
        '/studio/sku',
        '/studio/promo',
        '/studio/banner',
        '/studio/video',
        '/studio/replica',
        '/analysis',
        '/tools/background-remove',
        '/tools/ai-fashion',
    ];

    protected static $modelClass = EdMaterialType::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'desc' => '',
        'icon' => '',
        'kind' => 'image',
        'route' => '/studio/image',
        'default_ratio' => '1:1',
        'sort' => 0,
        'status' => 1,
    ];

    protected static function pickData(array $params): array
    {
        $data = parent::pickData($params);
        $route = trim((string)($data['route'] ?? ''));
        $data['route'] = in_array($route, self::ALLOWED_ROUTES, true) ? $route : '/studio/image';
        return $data;
    }
}
