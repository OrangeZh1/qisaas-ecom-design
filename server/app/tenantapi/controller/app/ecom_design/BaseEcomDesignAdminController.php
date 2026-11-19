<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;
use app\common\service\JsonService;
use app\tenantapi\controller\BaseAdminController;

abstract class BaseEcomDesignAdminController extends BaseAdminController
{
    public function initialize()
    {
        parent::initialize();
        if (!AppDataLogic::checkAccess()) {
            JsonService::throw(AppDataLogic::getError() ?: 'AI电商设计未启用');
        }
    }
}
