<?php
namespace app\api\controller\app\ecom_design;

use app\api\controller\BaseApiController;
use app\api\logic\app\ecom_design\AppDataLogic;

abstract class BaseEcomDesignController extends BaseApiController
{
    protected function checkApp()
    {
        if (!AppDataLogic::checkAccess()) {
            return $this->fail(AppDataLogic::getError() ?: '应用未启用');
        }
        return null;
    }
}
