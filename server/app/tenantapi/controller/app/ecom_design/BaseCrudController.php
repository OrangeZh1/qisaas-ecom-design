<?php
namespace app\tenantapi\controller\app\ecom_design;

abstract class BaseCrudController extends BaseEcomDesignAdminController
{
    protected $listsClass = '';
    protected $logicClass = '';
    protected $validateClass = '';

    public function lists()
    {
        $lists = $this->listsClass;
        return $this->dataLists(new $lists());
    }

    public function add()
    {
        $validate = $this->validateClass;
        $logic = $this->logicClass;
        $params = (new $validate())->post()->goCheck('add');
        $result = $logic::add($params);
        return true === $result ? $this->success('操作成功') : $this->fail($logic::getError());
    }

    public function edit()
    {
        $validate = $this->validateClass;
        $logic = $this->logicClass;
        $params = (new $validate())->post()->goCheck('edit');
        $result = $logic::edit($params);
        return true === $result ? $this->success('操作成功') : $this->fail($logic::getError());
    }

    public function delete()
    {
        $validate = $this->validateClass;
        $logic = $this->logicClass;
        $params = (new $validate())->post()->goCheck('delete');
        $result = $logic::delete($params);
        return true === $result ? $this->success('操作成功') : $this->fail($logic::getError());
    }

    public function detail()
    {
        $validate = $this->validateClass;
        $logic = $this->logicClass;
        $params = (new $validate())->get()->goCheck('detail');
        return $this->data($logic::detail($params));
    }

    public function status()
    {
        $validate = $this->validateClass;
        $logic = $this->logicClass;
        $params = (new $validate())->post()->goCheck('status');
        $result = $logic::status($params);
        return true === $result ? $this->success('操作成功') : $this->fail($logic::getError());
    }

    public function options()
    {
        $logic = $this->logicClass;
        return $this->data($logic::options($this->request->get()));
    }
}
