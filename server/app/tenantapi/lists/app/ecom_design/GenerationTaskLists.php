<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdGenerationTask;
use app\ecom_design\service\AiExecutionTraceService;

abstract class GenerationTaskLists extends BaseEdLists
{
    /**
     * Keep list responses limited to fields consumed by the tenant task pages
     * and AiExecutionTraceService. Request/execution snapshots and billing
     * reservation metadata must remain server-side.
     */
    private const VISIBLE_FIELDS = [
        'id',
        'task_no',
        'skill_code',
        'scene_code',
        'model_code',
        'interface_code',
        'task_type',
        'platform_code',
        'ratio',
        'spec_code',
        'video_style_code',
        'generate_count',
        'status',
        'phase',
        'create_time',
    ];

    protected $modelClass = EdGenerationTask::class;
    protected $searchEquals = ['status', 'task_type', 'skill_code', 'platform_code'];
    protected $searchLikes = ['task_no'];
    protected string $taskKind = 'image';

    public function setSortFields(): array
    {
        return ['id' => 'id', 'create_time' => 'create_time', 'progress' => 'progress'];
    }

    public function setDefaultOrder(): array
    {
        return ['id' => 'desc'];
    }

    public function lists(): array
    {
        $tenantId = $this->currentTenantId();
        $query = EdGenerationTask::where('tenant_id', $tenantId)
            ->where('kind', $this->taskKind)
            ->where($this->searchWhere);
        $this->applyExternalTaskFilter($query, $tenantId);
        $rows = $query
            ->field(self::VISIBLE_FIELDS)
            ->limit($this->limitOffset, $this->limitLength)
            ->order($this->sortOrder)
            ->select()
            ->toArray();
        return AiExecutionTraceService::decorateLists($rows, $tenantId, 'generation');
    }

    public function count(): int
    {
        $tenantId = $this->currentTenantId();
        $query = EdGenerationTask::where('tenant_id', $tenantId)
            ->where('kind', $this->taskKind)
            ->where($this->searchWhere);
        $this->applyExternalTaskFilter($query, $tenantId);
        return $query->count();
    }

    private function applyExternalTaskFilter($query, int $tenantId): void
    {
        $taskIds = AiExecutionTraceService::matchingTaskIds(
            $tenantId,
            'generation',
            (string)($this->params['external_task_id'] ?? '')
        );
        if ($taskIds !== null) {
            $query->whereIn('id', $taskIds ?: [0]);
        }
    }
}
