<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\logic\app\ecom_design\EmailConfigLogic;
use app\tenantapi\validate\app\ecom_design\EmailConfigValidate;

class EmailConfigController extends BaseEcomDesignAdminController
{
    public function detail()
    {
        return $this->data(EmailConfigLogic::detail());
    }

    public function save()
    {
        $params = (new EmailConfigValidate())->post()->goCheck();
        $result = EmailConfigLogic::save($params);
        return true === $result ? $this->success('账号找回与邮箱配置已保存') : $this->fail(EmailConfigLogic::getError());
    }

    /** 查看SMTP密码（独立授权并记录安全审计） */
    public function viewSecret()
    {
        try {
            return $this->data(EmailConfigLogic::viewSecret());
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
