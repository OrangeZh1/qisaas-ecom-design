<?php
namespace app\api\controller\app\ecom_design;

use app\api\logic\app\ecom_design\NotificationLogic;

class NotificationController extends BaseEcomDesignController
{
    public function lists()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = NotificationLogic::lists($this->request->get(), $this->userId);
        return false === $result ? $this->fail(NotificationLogic::getError()) : $this->data($result);
    }

    public function unreadCount()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = NotificationLogic::unreadCount($this->userId);
        return false === $result ? $this->fail(NotificationLogic::getError()) : $this->data($result);
    }

    public function markRead()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = NotificationLogic::markRead($this->request->post(), $this->userId);
        return false === $result ? $this->fail(NotificationLogic::getError()) : $this->data($result);
    }

    public function markAllRead()
    {
        $deny = $this->checkApp();
        if ($deny) {
            return $deny;
        }
        $result = NotificationLogic::markAllRead($this->userId);
        return false === $result ? $this->fail(NotificationLogic::getError()) : $this->data($result);
    }
}
