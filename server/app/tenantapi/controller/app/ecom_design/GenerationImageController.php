<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\GenerationImageLists;
use app\tenantapi\logic\app\ecom_design\GenerationTaskLogic;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class GenerationImageController extends BaseEcomDesignAdminController
{
    public function lists()
    {
        return $this->dataLists(new GenerationImageLists());
    }

    public function detail()
    {
        $params = (new BaseEdCrudValidate())->get()->goCheck('detail');
        return $this->data(GenerationTaskLogic::detail($params, 'image'));
    }

    public function delete()
    {
        $params = (new BaseEdCrudValidate())->post()->goCheck('delete');
        $result = GenerationTaskLogic::delete($params, 'image');
        return true === $result ? $this->success('操作成功') : $this->fail(GenerationTaskLogic::getError());
    }
}
