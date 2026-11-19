<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\AppDataLogic;
use app\ecom_design\service\AiExecutionService;

class TaskController extends BaseEcomDesignController
{
    public function lists()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(AppDataLogic::taskLists($this->request->get(), $this->userId));
    }

    public function detail()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(AppDataLogic::taskDetail($this->request->get(), $this->userId));
    }

    public function cancel()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        $result = AiExecutionService::cancel(intval($this->request->tenantId ?? 0), $this->userId, $this->request->post());
        return $result ? $this->success('任务已取消') : $this->fail('任务不存在或当前状态不可取消');
    }

    public function delete()
    {
        $deny = $this->checkApp();
        if ($deny) return $deny;
        try {
            AppDataLogic::deleteGenerationTask($this->request->post(), $this->userId);
            return $this->success('作品已删除');
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
