<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\ExportLogic;

class ExportController extends BaseEcomDesignController
{
    public function create()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = ExportLogic::create($this->request->post(), $this->userId);
        return false === $result ? $this->fail(ExportLogic::getError()) : $this->data($result);
    }

    public function lists()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(ExportLogic::lists($this->request->get(), $this->userId));
    }

    public function stats()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(ExportLogic::stats($this->userId));
    }

    public function detail()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        return $this->data(ExportLogic::detail($this->request->get(), $this->userId));
    }

    public function repack()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = ExportLogic::repack($this->request->post(), $this->userId);
        return false === $result ? $this->fail(ExportLogic::getError()) : $this->data($result);
    }

    public function delete()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = ExportLogic::delete($this->request->post(), $this->userId);
        return true === $result ? $this->success('删除成功') : $this->fail(ExportLogic::getError());
    }

    public function clearExpired()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = ExportLogic::clearExpired($this->userId);
        return false === $result ? $this->fail(ExportLogic::getError()) : $this->data($result);
    }

    public function download()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $file = ExportLogic::downloadInfo($this->request->get(), $this->userId);
        if (false === $file) {
            return $this->fail(ExportLogic::getError());
        }
        if (!empty($file['url'])) {
            return redirect($file['url']);
        }
        return download($file['path'], $file['name']);
    }
}
