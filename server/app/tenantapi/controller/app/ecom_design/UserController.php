<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\UserLists;
use app\tenantapi\logic\app\ecom_design\UserLogic;
use app\tenantapi\validate\app\ecom_design\UserValidate;

class UserController extends BaseEcomDesignAdminController
{
    public function lists()
    {
        return $this->dataLists(new UserLists());
    }

    public function detail()
    {
        $params = (new UserValidate())->get()->goCheck('detail');
        return $this->data(UserLogic::detail($params));
    }

    public function add()
    {
        $params = (new UserValidate())->post()->goCheck('add');
        $result = UserLogic::add($params);
        return true === $result ? $this->success('创建成功') : $this->fail(UserLogic::getError());
    }

    public function edit()
    {
        $params = (new UserValidate())->post()->goCheck('edit');
        $result = UserLogic::edit($params);
        return true === $result ? $this->success('保存成功') : $this->fail(UserLogic::getError());
    }

    public function delete()
    {
        $params = (new UserValidate())->post()->goCheck('delete');
        $result = UserLogic::delete($params);
        return true === $result ? $this->success('删除成功') : $this->fail(UserLogic::getError());
    }

    public function save_package()
    {
        $params = (new UserValidate())->post()->goCheck('savePackage');
        $result = UserLogic::savePackage($params);
        return true === $result ? $this->success('操作成功') : $this->fail(UserLogic::getError());
    }

    public function save_quota()
    {
        $params = (new UserValidate())->post()->goCheck('saveQuota');
        $result = UserLogic::saveQuota($params);
        return true === $result ? $this->success('额度已更新') : $this->fail(UserLogic::getError());
    }

    public function grant_credit()
    {
        $params = (new UserValidate())->post()->goCheck('grantCredit');
        $result = UserLogic::grantCredit($params);
        return true === $result ? $this->success('积分已发放') : $this->fail(UserLogic::getError());
    }

    public function adjust_credit()
    {
        $params = (new UserValidate())->post()->goCheck('adjustCredit');
        $result = UserLogic::adjustCredit($params);
        return true === $result ? $this->success('积分已调整') : $this->fail(UserLogic::getError());
    }

    public function save_balance()
    {
        $params = (new UserValidate())->post()->goCheck('saveBalance');
        $result = UserLogic::saveBalance($params);
        return true === $result ? $this->success('账户余额已更新') : $this->fail(UserLogic::getError());
    }
}
