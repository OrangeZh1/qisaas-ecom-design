<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdCreditLog;
use app\tenantapi\lists\BaseAdminDataLists;

class CreditLogLists extends BaseAdminDataLists
{
    use TenantScopedListsTrait;

    private const CHANGE_TYPE_TEXT = [
        'package_grant' => '套餐发放',
        'purchase_grant' => '购买积分到账',
        'admin_package_grant' => '后台积分方案发放',
        'task_consume' => '任务消耗',
        'task_refund' => '任务退回',
        'admin_adjust' => '后台调整',
        'expire' => '到期失效',
    ];

    public function lists(): array
    {
        $rows = $this->query()
            ->field('cl.id,cl.log_no,cl.user_id,cl.action,cl.change_type,cl.scene_code,cl.source_type,cl.source_no,cl.change_amount,cl.before_credits,cl.after_credits,cl.remark,cl.create_time,u.sn,u.nickname,u.account,u.mobile,u.avatar')
            ->limit($this->limitOffset, $this->limitLength)
            ->order('cl.id', 'desc')
            ->select()
            ->toArray();

        foreach ($rows as &$row) {
            $row['change_type_text'] = self::CHANGE_TYPE_TEXT[$row['change_type'] ?? ''] ?? ($row['change_type'] ?? '-');
            $row['action_text'] = ($row['action'] ?? '') === 'inc' ? '增加' : '扣减';
            $row['signed_amount'] = (($row['action'] ?? '') === 'inc' ? '+' : '-') . intval($row['change_amount'] ?? 0);
        }
        return $rows;
    }

    public function count(): int
    {
        return $this->query()->count();
    }

    private function query()
    {
        $query = (new EdCreditLog())->withoutGlobalScope(['tenantId'])
            ->alias('cl')
            ->leftJoin('user u', 'u.id = cl.user_id AND u.tenant_id = cl.tenant_id')
            ->where('cl.tenant_id', $this->currentTenantId());

        $keyword = trim((string)($this->params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where('u.sn|u.nickname|u.account|u.mobile|cl.log_no|cl.source_no', 'like', '%' . $keyword . '%');
        }

        $action = trim((string)($this->params['action'] ?? ''));
        if (in_array($action, ['inc', 'dec'], true)) {
            $query->where('cl.action', $action);
        }

        $changeType = trim((string)($this->params['change_type'] ?? ''));
        if ($changeType !== '') {
            $query->where('cl.change_type', $changeType);
        }

        $sceneCode = trim((string)($this->params['scene_code'] ?? ''));
        if ($sceneCode !== '') {
            $query->where('cl.scene_code', $sceneCode);
        }

        $startTime = trim((string)($this->params['start_time'] ?? ''));
        if ($startTime !== '' && strtotime($startTime)) {
            $query->where('cl.create_time', '>=', strtotime($startTime));
        }

        $endTime = trim((string)($this->params['end_time'] ?? ''));
        if ($endTime !== '' && strtotime($endTime)) {
            $query->where('cl.create_time', '<=', strtotime($endTime . ' 23:59:59'));
        }

        return $query;
    }
}
