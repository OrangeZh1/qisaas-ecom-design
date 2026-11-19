<?php
namespace app\tenantapi\validate\app\ecom_design;

class AiInterfaceValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        // 新增时由服务端在配置锁内生成；旧客户端仍可提交 ai_key_* 作为稳定前缀。
        'code' => 'length:1,64',
        'name' => 'require|length:1,128',
        'api_key' => 'length:1,512',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];

    protected $message = [
        'code.require' => '编码不能为空',
        'code.length' => '编码长度为1-64个字符',
        'name.require' => '名称不能为空',
        'name.length' => '名称长度为1-128个字符',
        'api_key.require' => 'API Key 不能为空',
        'api_key.length' => 'API Key 长度为1-512个字符',
        'status.require' => '状态不能为空',
        'status.in' => '状态值无效',
    ];

    public function sceneEdit()
    {
        return parent::sceneEdit()->append('code', 'require');
    }

    /** 服务商连接向导只轮换凭据，不要求客户端回传整条接口配置。 */
    public function sceneCredentialRotation()
    {
        return $this->only(['id', 'api_key'])
            ->append('id', 'require|integer|gt:0')
            ->append('api_key', 'require|length:1,512');
    }
}
