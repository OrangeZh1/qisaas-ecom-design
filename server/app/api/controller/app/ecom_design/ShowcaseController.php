<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;

class ShowcaseController extends BaseEcomDesignController
{
    public array $notNeedLogin = ['lists', 'detail'];

    public function lists()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(AppDataLogic::showcaseLists($this->request->get()));
    }

    public function detail()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = AppDataLogic::showcaseDetail($this->request->get());
        return false === $result ? $this->fail(AppDataLogic::getError()) : $this->data($result);
    }
}
