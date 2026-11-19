<?php
namespace app\tenantapi\validate\app\ecom_design;

use app\common\validate\BaseValidate;

class BaseEdCrudValidate extends BaseValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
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
    ];

    public function sceneAdd()
    {
        return $this->remove('id', true);
    }

    public function sceneEdit()
    {
        return $this->append('id', 'require');
    }

    public function sceneDelete()
    {
        return $this->only(['id'])->append('id', 'require');
    }

    public function sceneDetail()
    {
        return $this->only(['id'])->append('id', 'require');
    }

    public function sceneStatus()
    {
        return $this->only(['id', 'status'])
            ->append('id', 'require')
            ->append('status', 'require|in:0,1');
    }
}
