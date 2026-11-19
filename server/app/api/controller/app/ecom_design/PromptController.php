<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;

class PromptController extends BaseEcomDesignController
{
    public function polish()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        $params = $this->request->post();
        $params['_client_ip'] = (string)$this->request->ip();
        $result = AppDataLogic::polishPrompt($params, $this->userId);
        return false === $result ? $this->fail(AppDataLogic::getError()) : $this->data($result);
    }

    public function viralClone()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        $params = $this->request->post();
        $params['_client_ip'] = (string)$this->request->ip();
        $result = AppDataLogic::viralPromptClone($params, $this->userId);
        return false === $result ? $this->fail(AppDataLogic::getError()) : $this->data($result);
    }
}
