<?php
namespace app\tenantapi\validate\app\ecom_design;

use app\common\validate\BaseValidate;

class PackageOrderValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'require|integer',
    ];

    protected $message = [
        'id.require' => '订单ID不能为空',
    ];

    public function sceneDetail()
    {
        return $this->only(['id']);
    }
}
