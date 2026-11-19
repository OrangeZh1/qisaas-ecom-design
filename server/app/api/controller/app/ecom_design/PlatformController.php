<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;

class PlatformController extends BaseEcomDesignController
{
    public array $notNeedLogin = ['specs'];

    public function specs()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(AppDataLogic::platformSpecs($this->request->get()));
    }
}
