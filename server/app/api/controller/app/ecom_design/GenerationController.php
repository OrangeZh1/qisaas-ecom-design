<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;

class GenerationController extends BaseEcomDesignController
{
    public array $notNeedLogin = ['preview'];

    public function preview()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = AppDataLogic::previewGeneration($this->request->post());
        return false === $result ? $this->fail(AppDataLogic::getError()) : $this->data($result);
    }

    public function create()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = AppDataLogic::createGeneration($this->request->post(), $this->userId);
        return false === $result ? $this->fail(AppDataLogic::getError()) : $this->data($result);
    }
}
