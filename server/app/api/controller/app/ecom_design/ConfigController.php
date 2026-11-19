<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;

class ConfigController extends BaseEcomDesignController
{
    public array $notNeedLogin = ['init'];

    public function init()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(AppDataLogic::initConfig());
    }
}
