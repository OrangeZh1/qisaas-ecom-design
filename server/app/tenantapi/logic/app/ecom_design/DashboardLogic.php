<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\common\logic\BaseLogic;
use app\ecom_design\model\EdAiInterface;
use app\ecom_design\model\EdAiModel;
use app\ecom_design\model\EdAiSceneAssignment;
use app\ecom_design\model\EdAnalysisTask;
use app\ecom_design\model\EdGenerationTask;
use app\ecom_design\model\EdLanguage;
use app\ecom_design\model\EdPackageOrder;
use app\ecom_design\model\EdPcCategory;
use app\ecom_design\model\EdPlatform;
use app\ecom_design\model\EdScoreRule;
use app\ecom_design\model\EdSkill;
use app\ecom_design\model\EdSkillType;
use app\ecom_design\model\EdShowcaseCase;
use app\ecom_design\model\EdVideoStyle;
use app\ecom_design\model\EdUserPackage;
use app\common\model\user\User as FrameworkUser;

class DashboardLogic extends BaseLogic
{
    public static function summary(): array
    {
        $tenantId = self::currentTenantId();
        $status = [
            'pending' => '待处理',
            'queued' => '排队中',
            'running' => '处理中',
            'processing' => '处理中',
            'succeeded' => '成功',
            'success' => '成功',
            'failed' => '失败',
            'cancelled' => '已取消',
            'placeholder' => '占位',
        ];

        $config = [
            'platform' => self::configStat(EdPlatform::class, '电商平台', 'ecom-design-base/ecom-design-platform'),
            'pc_category' => self::configStat(EdPcCategory::class, '前台类目导航', 'ecom-design-content/ecom-design-pc-category'),
            'showcase_case' => self::configStat(EdShowcaseCase::class, '精选案例', 'ecom-design-content/ecom-design-showcase-case'),
            'language' => self::configStat(EdLanguage::class, '语言配置', 'ecom-design-base/ecom-design-language'),
            'video_style' => self::configStat(EdVideoStyle::class, '视觉风格', 'ecom-design-base/ecom-design-video-style'),
            'ai_interface' => self::configStat(EdAiInterface::class, 'AI 接口', 'ecom-design-ai-config/ecom-design-ai-interface'),
            'ai_model' => self::configStat(EdAiModel::class, '模型能力', 'ecom-design-ai-config/ecom-design-ai-model'),
            'scene_assignment' => self::configStat(EdAiSceneAssignment::class, '场景与计费', 'ecom-design-ai-config/ecom-design-ai-scene-assignment'),
            'skill_type' => self::configStat(EdSkillType::class, 'Skill 类型', 'ecom-design-skill-rules/ecom-design-skill-type'),
            'skill' => self::configStat(EdSkill::class, 'Skill 管理', 'ecom-design-skill-rules/ecom-design-skill'),
            'score_rule' => self::configStat(EdScoreRule::class, '分析能力', 'ecom-design-skill-rules/ecom-design-score-rule'),
        ];

        $analysis = self::taskStat(EdAnalysisTask::class);
        $imageGeneration = self::taskStat(EdGenerationTask::class, ['kind' => 'image']);
        $videoGeneration = self::taskStat(EdGenerationTask::class, ['kind' => 'video']);
        $generation = self::taskStat(EdGenerationTask::class);
        $pendingTotal = intval($analysis['pending'] ?? 0) + intval($generation['pending'] ?? 0);
        $runningTotal = intval($analysis['running'] ?? 0) + intval($generation['running'] ?? 0);
        $failedTotal = intval($analysis['failed'] ?? 0) + intval($generation['failed'] ?? 0);
        $readiness = [
            self::group('内容运营', [$config['pc_category'], $config['showcase_case']]),
            self::group('基础配置', [$config['platform'], $config['language'], $config['video_style']]),
            self::group('AI 配置', [$config['ai_interface'], $config['ai_model'], $config['scene_assignment']]),
            self::group('Skill 与规则', [$config['skill_type'], $config['skill'], $config['score_rule']]),
        ];
        $sceneLabels = self::sceneLabels($tenantId);
        $revenue = self::revenueSummary($tenantId);

        return [
            'cards' => [
                self::card('创作用户', self::tenantUserCount($tenantId), '已进入电商设计的用户', 'ecom-design-user-management/ecom-design-user', 'blue'),
                self::card('有效套餐', self::activeUserPackageCount($tenantId), '当前已分配套餐用户', 'ecom-design-package-management/ecom-design-package', 'teal'),
                self::card('图片任务', intval($imageGeneration['total'] ?? 0), '主图、详情与场景图', 'ecom-design-operations/ecom-design-generation-image', 'indigo'),
                self::card('视频任务', intval($videoGeneration['total'] ?? 0), '商品与营销视频', 'ecom-design-operations/ecom-design-generation-video', 'amber'),
                self::card('分析任务', intval($analysis['total'] ?? 0), '详情页与参考图分析', 'ecom-design-operations/ecom-design-analysis-task', 'violet'),
                self::card('异常任务', $failedTotal, '需要人工复核的任务', 'ecom-design-operations/ecom-design-analysis-task', $failedTotal > 0 ? 'red' : 'slate'),
            ],
            'headline' => [
                'config_ready' => array_sum(array_column($readiness, 'ready')),
                'config_total' => array_sum(array_column($readiness, 'total')),
                'pending_tasks' => $pendingTotal,
                'running_tasks' => $runningTotal,
                'pending_orders' => self::pendingOrderCount($tenantId),
            ],
            'revenue' => $revenue,
            'readiness' => $readiness,
            'tasks' => [
                'analysis' => array_merge(['label' => '分析任务'], $analysis),
                'generation' => array_merge(['label' => '生成任务'], $generation),
                'image' => array_merge(['label' => '图片任务'], $imageGeneration),
                'video' => array_merge(['label' => '视频任务'], $videoGeneration),
                'status_labels' => $status,
                'recent' => self::recentTasks($tenantId, $status, $sceneLabels),
            ],
        ];
    }

    private static function currentTenantId(): int
    {
        return intval(request()->tenantId ?? request()->tenant_id ?? 0);
    }

    private static function card(string $label, int $value, string $desc, string $path = '', string $tone = 'blue'): array
    {
        return [
            'label' => $label,
            'value' => $value,
            'desc' => $desc,
            'path' => $path,
            'tone' => $tone,
        ];
    }

    private static function group(string $label, array $items): array
    {
        $ready = 0;
        foreach ($items as $item) {
            if (($item['enabled'] ?? 0) > 0) {
                $ready++;
            }
        }
        return [
            'label' => $label,
            'ready' => $ready,
            'total' => count($items),
            'items' => $items,
        ];
    }

    private static function configStat(string $modelClass, string $label, string $path): array
    {
        $tenantId = self::currentTenantId();
        $rows = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->field('tenant_id,code,status')
            ->select()
            ->toArray();

        $merged = [];
        foreach ($rows as $row) {
            $key = trim((string)($row['code'] ?? '')) ?: 'id_' . count($merged);
            if (!isset($merged[$key]) || intval($row['tenant_id'] ?? 0) === $tenantId) {
                $merged[$key] = $row;
            }
        }

        $enabled = 0;
        foreach ($merged as $row) {
            if (intval($row['status'] ?? 0) === 1) {
                $enabled++;
            }
        }

        return [
            'label' => $label,
            'total' => count($merged),
            'enabled' => $enabled,
            'path' => $path,
        ];
    }

    private static function taskStat(string $modelClass, array $where = []): array
    {
        $tenantId = self::currentTenantId();
        $query = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId);
        foreach ($where as $field => $value) {
            $query->where($field, $value);
        }
        $rows = $query
            ->field('status,COUNT(*) AS total')
            ->group('status')
            ->select()
            ->toArray();

        $byStatus = [];
        $total = 0;
        foreach ($rows as $row) {
            $count = intval($row['total'] ?? 0);
            $status = trim((string)($row['status'] ?? '')) ?: 'placeholder';
            $byStatus[$status] = $count;
            $total += $count;
        }

        return [
            'total' => $total,
            'pending' => intval($byStatus['pending'] ?? 0) + intval($byStatus['queued'] ?? 0),
            'running' => intval($byStatus['running'] ?? 0) + intval($byStatus['processing'] ?? 0),
            'succeeded' => intval($byStatus['succeeded'] ?? 0) + intval($byStatus['success'] ?? 0),
            'failed' => $byStatus['failed'] ?? 0,
            'by_status' => $byStatus,
        ];
    }

    private static function tenantUserCount(int $tenantId): int
    {
        return intval((new FrameworkUser())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->count());
    }

    private static function activeUserPackageCount(int $tenantId): int
    {
        return intval((new EdUserPackage())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('status', 1)
            ->count());
    }

    private static function pendingOrderCount(int $tenantId): int
    {
        return intval((new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('pay_status', 0)
            ->count());
    }

    private static function revenueSummary(int $tenantId): array
    {
        $todayStart = strtotime(date('Y-m-d'));
        $monthStart = strtotime(date('Y-m-01'));
        $sevenDayStart = strtotime('-6 days', $todayStart);

        $totalRevenue = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('pay_status', 1)
            ->sum('pay_amount');
        $monthRevenue = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('pay_status', 1)
            ->where('pay_time', '>=', $monthStart)
            ->sum('pay_amount');
        $paidOrders = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('pay_status', 1)
            ->count();
        $pendingAmount = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('pay_status', 0)
            ->sum('order_amount');
        $recentRows = (new EdPackageOrder())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->where('pay_status', 1)
            ->where('pay_time', '>=', $sevenDayStart)
            ->field('pay_time,pay_amount')
            ->select()
            ->toArray();

        $daily = [];
        for ($offset = 0; $offset < 7; $offset++) {
            $timestamp = strtotime('+' . $offset . ' days', $sevenDayStart);
            $key = date('Y-m-d', $timestamp);
            $daily[$key] = [
                'date' => $key,
                'label' => date('m/d', $timestamp),
                'amount' => 0.0,
            ];
        }
        foreach ($recentRows as $row) {
            $payTime = intval($row['pay_time'] ?? 0);
            if ($payTime <= 0) {
                continue;
            }
            $key = date('Y-m-d', $payTime);
            if (isset($daily[$key])) {
                $daily[$key]['amount'] += max(0, floatval($row['pay_amount'] ?? 0));
            }
        }
        foreach ($daily as &$item) {
            $item['amount'] = round(floatval($item['amount']), 2);
        }
        unset($item);

        $todayKey = date('Y-m-d', $todayStart);
        return [
            'today' => round(floatval($daily[$todayKey]['amount'] ?? 0), 2),
            'month' => round(floatval($monthRevenue), 2),
            'total' => round(floatval($totalRevenue), 2),
            'paid_orders' => intval($paidOrders),
            'pending_amount' => round(floatval($pendingAmount), 2),
            'seven_days' => array_values($daily),
        ];
    }

    private static function recentTasks(int $tenantId, array $statusLabels, array $sceneLabels): array
    {
        $analysis = self::recentRows(EdAnalysisTask::class, $tenantId, '分析任务');
        $generation = self::recentGenerationRows($tenantId);
        $rows = array_merge($analysis, $generation);
        usort($rows, static fn ($a, $b) => intval($b['create_time'] ?? 0) <=> intval($a['create_time'] ?? 0));
        $rows = array_slice($rows, 0, 8);
        foreach ($rows as &$row) {
            $status = trim((string)($row['status'] ?? '')) ?: 'placeholder';
            $row['status_label'] = $statusLabels[$status] ?? $status;
            $sceneCode = trim((string)($row['task_type'] ?? ''));
            $row['task_type_label'] = ($sceneLabels[$sceneCode] ?? $sceneCode) ?: '-';
        }
        return $rows;
    }

    private static function sceneLabels(int $tenantId): array
    {
        $rows = (new EdAiSceneAssignment())->withoutGlobalScope(['tenantId'])
            ->whereIn('tenant_id', [0, $tenantId])
            ->field('tenant_id,task_type,name')
            ->order(['tenant_id' => 'asc', 'id' => 'asc'])
            ->select()
            ->toArray();

        $labels = [];
        foreach ($rows as $row) {
            $taskType = trim((string)($row['task_type'] ?? ''));
            $name = trim((string)($row['name'] ?? ''));
            if ($taskType !== '' && $name !== '') {
                $labels[$taskType] = $name;
            }
        }
        return $labels;
    }

    private static function recentRows(string $modelClass, int $tenantId, string $kind): array
    {
        $rows = (new $modelClass())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->field('id,task_no,task_type,status,create_time')
            ->order(['id' => 'desc'])
            ->limit(8)
            ->select()
            ->toArray();
        foreach ($rows as &$row) {
            $row['kind'] = $kind;
            $row['title'] = $row['task_no'] ?: ($kind . '#' . $row['id']);
        }
        return $rows;
    }

    private static function recentGenerationRows(int $tenantId): array
    {
        $labels = ['image' => '图片任务', 'video' => '视频任务', 'copywriting' => '文案任务'];
        $rows = (new EdGenerationTask())->withoutGlobalScope(['tenantId'])
            ->where('tenant_id', $tenantId)
            ->field('id,task_no,task_type,kind,status,create_time')
            ->order(['id' => 'desc'])
            ->limit(8)
            ->select()
            ->toArray();
        foreach ($rows as &$row) {
            $kind = trim((string)($row['kind'] ?? ''));
            $row['kind'] = $labels[$kind] ?? '生成任务';
            $row['title'] = $row['task_no'] ?: ($row['kind'] . '#' . $row['id']);
        }
        return $rows;
    }
}
