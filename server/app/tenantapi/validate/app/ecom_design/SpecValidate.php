<?php
namespace app\tenantapi\validate\app\ecom_design;

use app\ecom_design\service\RatioService;

class SpecValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'kind' => 'require|in:image,video',
        'ratio' => 'require|length:1,32|checkRatio',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];

    protected $message = [
        'ratio.require' => '请填写输出比例',
        'ratio.length' => '输出比例长度为1-32个字符',
        'ratio.checkRatio' => '比例须为正数 a:b；详情切片仅支持图片规格',
    ];

    public function checkRatio($value, $rule, $data): bool
    {
        return RatioService::isValid($value, (string)($data['kind'] ?? 'image'));
    }
}
