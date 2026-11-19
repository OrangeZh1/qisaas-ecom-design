<?php
namespace app\tenantapi\validate\app\ecom_design;

class MaterialTypeValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'kind' => 'require|in:image,video',
        'route' => 'require|in:/studio/image,/studio/detail,/studio/sku,/studio/promo,/studio/banner,/studio/video,/studio/replica,/analysis,/tools/background-remove,/tools/ai-fashion',
        'default_ratio' => 'require|length:1,32',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];

    protected $message = [
        'code.require' => '编码不能为空',
        'code.length' => '编码长度为1-64个字符',
        'name.require' => '名称不能为空',
        'name.length' => '名称长度为1-128个字符',
        'status.require' => '状态不能为空',
        'status.in' => '状态值无效',
        'route.require' => '请选择 PC 创作工作台',
        'route.in' => '请选择 PC 端实际存在的创作工作台',
    ];
}
