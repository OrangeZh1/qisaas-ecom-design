<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\AnalysisTaskLists;
use app\tenantapi\logic\app\ecom_design\AnalysisTaskLogic;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class AnalysisTaskController extends BaseEcomDesignAdminController
{
    public function lists()
    {
        return $this->dataLists(new AnalysisTaskLists());
    }

    public function detail()
    {
        $params = (new BaseEdCrudValidate())->get()->goCheck('detail');
        return $this->data(AnalysisTaskLogic::detail($params));
    }

    public function delete()
    {
        $params = (new BaseEdCrudValidate())->post()->goCheck('delete');
        $result = AnalysisTaskLogic::delete($params);
        return true === $result ? $this->success('操作成功') : $this->fail(AnalysisTaskLogic::getError());
    }
}
