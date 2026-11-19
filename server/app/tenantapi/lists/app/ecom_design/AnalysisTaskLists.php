<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdAnalysisTask;
use app\ecom_design\service\AiExecutionTraceService;

class AnalysisTaskLists extends BaseEdLists
{
    /**
     * The analysis table only needs these display and trace lookup fields.
     * Provider/request snapshots and quota bookkeeping are intentionally not
     * part of the tenant list response.
     */
    private const VISIBLE_FIELDS = [
        'id',
        'task_no',
        'interface_code',
        'task_type',
        'source_type',
        'platform_code',
        'score_rule_code',
        'status',
        'fail_reason',
        'create_time',
    ];

    protected $modelClass = EdAnalysisTask::class;
    protected $searchEquals = ['status', 'task_type', 'source_type', 'platform_code'];
    protected $searchLikes = ['task_no'];

    public function setSortFields(): array
    {
        return ['id' => 'id', 'create_time' => 'create_time'];
    }

    public function setDefaultOrder(): array
    {
        return ['id' => 'desc'];
    }

    public function lists(): array
    {
        $tenantId = $this->currentTenantId();
        $query = EdAnalysisTask::where('tenant_id', $tenantId)->where($this->searchWhere);
        $this->applyExternalTaskFilter($query, $tenantId);
        $rows = $query
            ->field(self::VISIBLE_FIELDS)
            ->limit($this->limitOffset, $this->limitLength)
            ->order($this->sortOrder)
            ->select()
            ->toArray();
        return AiExecutionTraceService::decorateLists($rows, $tenantId, 'analysis');
    }

    public function count(): int
    {
        $tenantId = $this->currentTenantId();
        $query = EdAnalysisTask::where('tenant_id', $tenantId)->where($this->searchWhere);
        $this->applyExternalTaskFilter($query, $tenantId);
        return $query->count();
    }

    private function applyExternalTaskFilter($query, int $tenantId): void
    {
        $taskIds = AiExecutionTraceService::matchingTaskIds(
            $tenantId,
            'analysis',
            (string)($this->params['external_task_id'] ?? '')
        );
        if ($taskIds !== null) {
            $query->whereIn('id', $taskIds ?: [0]);
        }
    }
}
