<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdScoreRule;
use app\ecom_design\model\EdScoreDimension;
use app\ecom_design\model\EdAiSceneAssignment;

class ScoreRuleLists extends BaseEdLists
{
    protected $modelClass = EdScoreRule::class;
    protected $searchEquals = ['status', 'platform_code', 'industry_code'];
    protected bool $seedFromSystem = true;

    public function lists(): array
    {
        $rows = parent::lists();
        if (empty($rows)) {
            return [];
        }
        $codes = array_column($rows, 'code');
        $dimensions = EdScoreDimension::where('tenant_id', $this->currentTenantId())
            ->whereIn('rule_code', $codes)
            ->where('status', 1)
            ->order(['sort' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $summary = [];
        foreach ($dimensions as $dimension) {
            $code = (string)$dimension['rule_code'];
            if (!isset($summary[$code])) {
                $summary[$code] = ['count' => 0, 'weight' => 0, 'preview' => []];
            }
            $summary[$code]['count']++;
            $summary[$code]['weight'] += intval($dimension['weight'] ?? 0);
            $summary[$code]['preview'][] = [
                'code' => (string)($dimension['code'] ?? ''),
                'name' => (string)($dimension['name'] ?? ''),
                'weight' => intval($dimension['weight'] ?? 0),
            ];
        }
        $capabilities = [];
        $scenes = EdAiSceneAssignment::where('tenant_id', $this->currentTenantId())
            ->where('scene_type', 'analysis')
            ->where('delete_time', 0)
            ->select()
            ->toArray();
        foreach ($scenes as $scene) {
            $extra = json_decode((string)($scene['extra_config'] ?? ''), true);
            $extra = is_array($extra) ? $extra : [];
            $ruleCode = trim((string)($extra['score_rule_code'] ?? ''));
            if ($ruleCode === '') {
                continue;
            }
            $presentation = is_array($extra['analysis_presentation'] ?? null) ? $extra['analysis_presentation'] : [];
            $capabilities[$ruleCode] = [
                'analysis_ready' => intval($scene['status'] ?? 0) === 1 ? 1 : 0,
                'analysis_name' => trim((string)($presentation['name'] ?? $scene['name'] ?? '')),
                'analysis_skill_code' => trim((string)($scene['skill_code'] ?? '')),
            ];
        }
        foreach ($rows as &$row) {
            $item = $summary[(string)$row['code']] ?? ['count' => 0, 'weight' => 0, 'preview' => []];
            $row['dimension_count'] = $item['count'];
            $row['dimension_weight'] = $item['weight'];
            $row['dimension_preview'] = $item['preview'];
            $capability = $capabilities[(string)$row['code']] ?? [];
            $row['analysis_ready'] = intval($capability['analysis_ready'] ?? 0);
            $row['analysis_name'] = (string)($capability['analysis_name'] ?? '');
            $row['analysis_skill_code'] = (string)($capability['analysis_skill_code'] ?? '');
        }
        unset($row);
        return $rows;
    }

    protected function ensureTenantDefaults(): void
    {
        parent::ensureTenantDefaults();
    }
}
