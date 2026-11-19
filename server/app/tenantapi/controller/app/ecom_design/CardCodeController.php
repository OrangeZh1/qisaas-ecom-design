<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\CardCodeLists;
use app\tenantapi\logic\app\ecom_design\CardCodeLogic;

class CardCodeController extends BaseEcomDesignAdminController
{
    public function lists()
    {
        return $this->dataLists(new CardCodeLists());
    }

    public function generate()
    {
        $result = CardCodeLogic::generate($this->request->post());
        return false === $result ? $this->fail(CardCodeLogic::getError()) : $this->success('生成成功', $result);
    }

    public function export()
    {
        $result = CardCodeLogic::export($this->request->get());
        return false === $result ? $this->fail(CardCodeLogic::getError()) : $this->success('获取成功', $result);
    }

    public function disable()
    {
        $result = CardCodeLogic::disable($this->request->post());
        return true === $result ? $this->success('操作成功') : $this->fail(CardCodeLogic::getError());
    }

    public function delete()
    {
        $result = CardCodeLogic::delete($this->request->post());
        return true === $result ? $this->success('删除成功') : $this->fail(CardCodeLogic::getError());
    }
}
