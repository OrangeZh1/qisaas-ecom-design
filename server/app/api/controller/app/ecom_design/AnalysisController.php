<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;

class AnalysisController extends BaseEcomDesignController
{
    public function create()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = AppDataLogic::createAnalysis($this->request->post(), $this->userId);
        return false === $result ? $this->fail(AppDataLogic::getError()) : $this->data($result);
    }
}
