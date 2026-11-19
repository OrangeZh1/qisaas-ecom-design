<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\GenerationVideoLists;
use app\tenantapi\logic\app\ecom_design\GenerationTaskLogic;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class GenerationVideoController extends BaseEcomDesignAdminController
{
    public function lists()
    {
        return $this->dataLists(new GenerationVideoLists());
    }

    public function detail()
    {
        $params = (new BaseEdCrudValidate())->get()->goCheck('detail');
        return $this->data(GenerationTaskLogic::detail($params, 'video'));
    }

    public function delete()
    {
        $params = (new BaseEdCrudValidate())->post()->goCheck('delete');
        $result = GenerationTaskLogic::delete($params, 'video');
        return true === $result ? $this->success('操作成功') : $this->fail(GenerationTaskLogic::getError());
    }
}
