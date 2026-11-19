<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\common\service\FileService;
use app\ecom_design\model\EdGenerationResult;
use app\ecom_design\model\EdGenerationTask;
use app\ecom_design\service\AiExecutionTraceService;
use app\ecom_design\service\GenerationReferenceImageService;
use app\ecom_design\service\TaskDeletionService;

class GenerationTaskLogic extends BaseLogic
{
    public static function detail(array $params, string $kind): array
    {
        $tenantId = self::currentTenantId();
        $task = EdGenerationTask::where([
            'tenant_id' => $tenantId,
            'id' => intval($params['id'] ?? 0),
            'kind' => $kind,
        ])->findOrEmpty()->toArray();
        if (!$task) {
            return [];
        }
        $results = EdGenerationResult::where([
            'tenant_id' => $tenantId,
            'task_id' => intval($task['id']),
        ])->select()->toArray();
        $task['results'] = array_map(static function (array $result): array {
            foreach (['file_url', 'thumb_url'] as $field) {
                $uri = trim((string)($result[$field] ?? ''));
                $result[$field] = $uri === '' ? '' : FileService::getFileUrl($uri);
            }
            $meta = json_decode((string)($result['placeholder_meta'] ?? ''), true);
            if (!is_array($meta)) {
                $meta = [];
            }
            $result['role'] = (string)($meta['role'] ?? '');
            $result['segment_code'] = (string)($meta['segment_code'] ?? '');
            $result['segment_name'] = (string)($meta['segment_name'] ?? '');
            $result['segment_index'] = intval($meta['segment_index'] ?? 0);
            $result['segment_count'] = intval($meta['segment_count'] ?? 0);
            unset($result['placeholder_meta']);
            return $result;
        }, $results);
        $task['reference_images'] = GenerationReferenceImageService::fromPayload($task['request_payload'] ?? '');
        return AiExecutionTraceService::decorateDetail($task, $tenantId, 'generation');
    }

    public static function delete(array $params, string $kind): bool
    {
        try {
            $ids = array_values(array_filter(array_map('intval', (array)($params['id'] ?? []))));
            if (!$ids) {
                self::setError('请选择要删除的任务');
                return false;
            }
            TaskDeletionService::deleteGeneration(self::currentTenantId(), $ids, $kind);
            return true;
        } catch (\Throwable $e) {
            self::setError($e->getMessage());
            return false;
        }
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }
}
