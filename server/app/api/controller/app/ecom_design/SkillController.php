<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;

class SkillController extends BaseEcomDesignController
{
    public array $notNeedLogin = ['lists'];

    public function lists()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(AppDataLogic::skillLists($this->request->get()));
    }
}
