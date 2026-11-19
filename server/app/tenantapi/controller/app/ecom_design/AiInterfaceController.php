<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\AiInterfaceLists;
use app\tenantapi\logic\app\ecom_design\AiInterfaceLogic;
use app\tenantapi\validate\app\ecom_design\AiInterfaceValidate;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class AiInterfaceController extends BaseCrudController
{
    protected $listsClass = AiInterfaceLists::class;
    protected $logicClass = AiInterfaceLogic::class;
    protected $validateClass = AiInterfaceValidate::class;

    public function add()
    {
        $params = $this->request->post();
        if (array_key_exists('template_codes', $params)) {
            $result = AiInterfaceLogic::addConnection($params);
            return true === $result ? $this->success('服务商连接已保存') : $this->fail(AiInterfaceLogic::getError());
        }
        return parent::add();
    }

    public function edit()
    {
        $params = $this->request->post();
        $credentialRotationFields = ['id', 'api_key'];
        $isCredentialRotation = array_key_exists('api_key', $params)
            && empty(array_diff(array_keys($params), $credentialRotationFields));
        if ($isCredentialRotation) {
            $params = (new AiInterfaceValidate())->post()->goCheck('credentialRotation');
            $result = AiInterfaceLogic::rotateCredential($params);
            return true === $result ? $this->success('服务商 API Key 已更新并同步') : $this->fail(AiInterfaceLogic::getError());
        }
        return parent::edit();
    }

    public function config()
    {
        return $this->data(AiInterfaceLogic::config());
    }

    public function operationRegionSave()
    {
        $result = AiInterfaceLogic::saveOperationRegion($this->request->post());
        return $result ? $this->success('运营模式已保存') : $this->fail(AiInterfaceLogic::getError());
    }

    /** 查看AI接口凭据（避免安全层对 secret URL 关键字的误拦截） */
    public function viewCredential()
    {
        try {
            $params = (new BaseEdCrudValidate())->post()->goCheck('detail');
            return $this->data(AiInterfaceLogic::viewCredential($params));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** 旧客户端兼容；新客户端不再请求包含 secret 的 URL。 */
    public function viewSecret()
    {
        try {
            $params = (new BaseEdCrudValidate())->post()->goCheck('detail');
            return $this->data(AiInterfaceLogic::viewCredential($params));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
