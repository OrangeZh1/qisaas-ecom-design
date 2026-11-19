<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\service\FileService;
use app\ecom_design\model\EdAnalysisTask;
use app\ecom_design\model\EdAnalysisSource;
use app\ecom_design\model\EdAnalysisResult;
use app\ecom_design\service\AiExecutionTraceService;
use app\ecom_design\service\TaskDeletionService;

class AnalysisTaskLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdAnalysisTask::class;
    protected static $fields = [
        'task_no' => '',
        'task_type' => '',
        'source_type' => 'image_upload',
        'platform_code' => '',
        'industry_code' => '',
        'language_code' => '',
        'score_rule_code' => 'default_ecommerce_page_score',
        'status' => 'pending',
        'fail_reason' => '',
        'phase' => 'phase1_admin',
        'request_payload' => '',
        'result_summary' => '',
    ];

    public static function detail(array $params): array
    {
        $tenantId = static::currentTenantId();
        $task = EdAnalysisTask::where(['tenant_id' => $tenantId, 'id' => intval($params['id'] ?? 0)])->findOrEmpty()->toArray();
        if (!$task) {
            return [];
        }
        $sources = EdAnalysisSource::where(['tenant_id' => $tenantId, 'task_id' => $task['id']])->select()->toArray();
        $task['sources'] = array_map(static function (array $source): array {
            $uri = trim((string)($source['file_url'] ?? ''));
            $source['file_url'] = $uri === '' ? '' : FileService::getFileUrl($uri);
            return $source;
        }, $sources);
        $task['result'] = EdAnalysisResult::where(['tenant_id' => $tenantId, 'task_id' => $task['id']])->findOrEmpty()->toArray();
        return AiExecutionTraceService::decorateDetail($task, $tenantId, 'analysis');
    }

    public static function delete(array $params): bool
    {
        try {
            TaskDeletionService::deleteAnalysis(
                static::currentTenantId(),
                (array)($params['id'] ?? [])
            );
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }
}
