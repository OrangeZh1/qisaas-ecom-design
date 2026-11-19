<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\common\enum\user\UserTerminalEnum;
use app\common\model\user\User as FrameworkUser;
use app\ecom_design\model\EdAnalysisTask;
use app\ecom_design\model\EdCreditAccount;
use app\ecom_design\model\EdGenerationTask;
use app\ecom_design\model\EdPackage;
use app\ecom_design\model\EdUserPackage;
use app\tenantapi\lists\BaseAdminDataLists;

class UserLists extends BaseAdminDataLists
{
    use TenantScopedListsTrait;

    public function lists(): array
    {
        $tenantId = $this->currentTenantId();
        $query = $this->userQuery($tenantId);
        $rows = $query->limit($this->limitOffset, $this->limitLength)
            ->field('id,sn,nickname,account,mobile,email,avatar,channel,create_time,login_time,is_disable,user_money')
            ->order('id desc')
            ->select()
            ->toArray();

        if (empty($rows)) {
            return [];
        }

        $userIds = array_map(static fn ($row) => intval($row['id']), $rows);
        $packageRows = $this->userPackages($tenantId, $userIds);
        $creditAccounts = $this->creditAccounts($tenantId, $userIds);
        $packageMap = $this->packages($tenantId);
        $generationStats = $this->taskStats(EdGenerationTask::class, $tenantId, $userIds);
        $analysisStats = $this->taskStats(EdAnalysisTask::class, $tenantId, $userIds);

        foreach ($rows as &$row) {
            $userId = intval($row['id']);
            $assignment = $packageRows[$userId] ?? [];
            $packageCode = (string)($assignment['package_code'] ?? '');
            $package = $packageMap[$packageCode] ?? [];
            $creditAccount = $creditAccounts[$userId] ?? [];
            $generation = $generationStats[$userId] ?? ['total' => 0, 'last_time' => 0];
            $analysis = $analysisStats[$userId] ?? ['total' => 0, 'last_time' => 0];
            $lastTaskTime = max(intval($generation['last_time']), intval($analysis['last_time']));

            $row['channel_text'] = UserTerminalEnum::getTermInalDesc($row['channel']);
            $row['package_id'] = intval($assignment['id'] ?? 0);
            $row['package_code'] = $packageCode;
            $row['package_name'] = $package['name'] ?? ($packageCode === 'custom' ? '自定义额度' : ($packageCode ?: '未分配'));
            $row['package_status'] = intval($assignment['status'] ?? 0);
            $row['package_start_time'] = intval($assignment['start_time'] ?? 0);
            $row['package_end_time'] = intval($assignment['end_time'] ?? 0);
            $row['generation_quota'] = intval($assignment['generation_quota'] ?? 0);
            $row['generation_used'] = intval($assignment['generation_used'] ?? 0);
            $row['analysis_quota'] = intval($assignment['analysis_quota'] ?? 0);
            $row['analysis_used'] = intval($assignment['analysis_used'] ?? 0);
            $row['video_quota'] = intval($assignment['video_quota'] ?? 0);
            $row['video_used'] = intval($assignment['video_used'] ?? 0);
            $row['concurrent_limit'] = intval($assignment['concurrent_limit'] ?? 0);
            $row['credit_balance'] = intval($creditAccount['balance'] ?? 0);
            $row['credit_total_granted'] = intval($creditAccount['total_granted'] ?? 0);
            $row['credit_total_consumed'] = intval($creditAccount['total_consumed'] ?? 0);
            $row['generation_tasks'] = intval($generation['total']);
            $row['analysis_tasks'] = intval($analysis['total']);
            $row['last_task_time'] = $lastTaskTime ? date('Y-m-d H:i:s', $lastTaskTime) : '';
            $row['remark'] = $assignment['remark'] ?? '';
        }

        return $rows;
    }

    public function count(): int
    {
        return $this->userQuery($this->currentTenantId())->count();
    }

    private function userQuery(int $tenantId)
    {
        $query = (new FrameworkUser())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId);

        $keyword = trim((string)($this->params['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where('sn|nickname|mobile|email|account', 'like', '%' . $keyword . '%');
        }

        if (($this->params['account_status'] ?? '') !== '') {
            $query->where('is_disable', intval($this->params['account_status']));
        }

        $packageCode = trim((string)($this->params['package_code'] ?? ''));
        if ($packageCode !== '') {
            $userIds = (new EdUserPackage())->withoutGlobalScope(['tenantId'])
                ->where('tenant_id', $tenantId)
                ->where('package_code', $packageCode)
                ->column('user_id');
            if (empty($userIds)) {
                $query->where('id', 0);
            } else {
                $query->whereIn('id', $userIds);
            }
        }

        return $query;
    }

    private function userPackages(int $tenantId, array $userIds): array
    {
        $rows = (new EdUserPackage())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[intval($row['user_id'])] = $row;
        }
        return $map;
    }

    private function packages(int $tenantId): array
    {
        $rows = (new EdPackage())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->order(['tenant_id' => 'asc', 'sort' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[(string)$row['code']] = $row;
        }
        return $map;
    }

    private function creditAccounts(int $tenantId, array $userIds): array
    {
        $rows = (new EdCreditAccount())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[intval($row['user_id'])] = $row;
        }
        return $map;
    }

    private function taskStats(string $modelClass, int $tenantId, array $userIds): array
    {
        $rows = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->whereIn('user_id', $userIds)
            ->field('user_id,COUNT(*) AS total,MAX(create_time) AS last_time')
            ->group('user_id')
            ->select()
            ->toArray();
        $map = [];
        foreach ($rows as $row) {
            $map[intval($row['user_id'])] = [
                'total' => intval($row['total'] ?? 0),
                'last_time' => intval($row['last_time'] ?? 0),
            ];
        }
        return $map;
    }
}
