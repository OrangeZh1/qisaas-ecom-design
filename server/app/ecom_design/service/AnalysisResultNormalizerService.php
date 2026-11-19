<?php
namespace app\ecom_design\service;

use RuntimeException;

class AnalysisResultNormalizerService
{
    public static function normalize(array $data, array $rule, array $dimensions, string $fallbackText = ''): array
    {
        $ruleCode = trim((string)($rule['code'] ?? ''));
        $configuredTotal = max(1, intval($rule['total_score'] ?? 100));
        $configuredDimensions = self::configuredDimensions($dimensions);
        $configuredWeight = array_sum(array_column($configuredDimensions, 'weight'));
        if (!$configuredDimensions || $configuredWeight !== $configuredTotal) {
            throw new RuntimeException('评分规则维度权重合计必须等于规则总分，当前规则无法生成可信报告');
        }

        $providerDimensions = self::providerDimensions($data['dimension_scores'] ?? $data['dimensions'] ?? []);
        $used = [];
        $missing = [];
        $insufficientEvidence = [];
        $validationErrors = [];
        $normalizedDimensions = [];

        foreach ($configuredDimensions as $configured) {
            [$provider, $providerIndex, $matchedBy] = self::matchDimension($configured, $providerDimensions, $used);
            if ($providerIndex >= 0) {
                $used[$providerIndex] = true;
            } else {
                $missing[] = $configured['code'];
                $validationErrors[] = '缺少维度：' . $configured['code'];
            }

            $rawScore = $provider['score'] ?? null;
            $scoreIsNumeric = is_int($rawScore) || is_float($rawScore) || (is_string($rawScore) && is_numeric(trim($rawScore)));
            $score = $scoreIsNumeric ? floatval($rawScore) : 0.0;
            if (!$scoreIsNumeric && $providerIndex >= 0) {
                $validationErrors[] = '维度分数不是数字：' . $configured['code'];
            }
            if ($score < 0 || $score > $configured['weight']) {
                $validationErrors[] = '维度分数越界：' . $configured['code'];
            }
            $score = round(max(0, min($configured['weight'], $score)), 2);

            $providerCode = trim((string)($provider['code'] ?? ''));
            $providerName = trim((string)($provider['name'] ?? ''));
            $providerWeight = $provider['weight'] ?? null;
            if ($providerIndex >= 0 && ($matchedBy !== 'code' || $providerCode !== $configured['code'])) {
                $validationErrors[] = '维度编码未按规则返回：' . $configured['code'];
            }
            if ($providerIndex >= 0 && $providerName !== $configured['name']) {
                $validationErrors[] = '维度名称未按规则返回：' . $configured['code'];
            }
            if ($providerIndex >= 0 && (!is_numeric($providerWeight) || intval($providerWeight) !== $configured['weight'])) {
                $validationErrors[] = '维度权重未按规则返回：' . $configured['code'];
            }

            $evidence = self::textList($provider['evidence'] ?? $provider['visible_evidence'] ?? $provider['observation'] ?? []);
            if ($providerIndex >= 0 && !$evidence) {
                $validationErrors[] = '维度缺少可见证据：' . $configured['code'];
            }
            $judgment = self::text($provider['judgment'] ?? $provider['comment'] ?? $provider['summary'] ?? $provider['advice'] ?? '');
            $confidence = self::confidence($provider['confidence'] ?? '');
            if (self::notObservable(implode('；', $evidence) . ' ' . $judgment)) {
                $insufficientEvidence[] = $configured['code'];
                $confidence = 'low';
                if ($judgment !== '' && !str_contains($judgment, '无法确认')) {
                    $judgment = '当前画面信息不足，以下判断需补充素材后复核：' . $judgment;
                }
            }

            $normalizedDimensions[] = [
                'code' => $configured['code'],
                'name' => $configured['name'],
                'score' => $score,
                'weight' => $configured['weight'],
                'evidence' => $evidence,
                'judgment' => $judgment,
                'confidence' => $confidence ?: ($evidence ? 'medium' : 'low'),
            ];
        }

        $ignored = [];
        foreach ($providerDimensions as $index => $provider) {
            if (!isset($used[$index])) {
                $ignored[] = trim((string)($provider['code'] ?? $provider['name'] ?? ('dimension_' . ($index + 1))));
            }
        }
        if ($ignored) {
            $validationErrors[] = '包含规则外维度：' . implode('、', $ignored);
        }

        $calculatedTotal = round(array_sum(array_column($normalizedDimensions, 'score')), 2);
        $providerTotal = is_numeric($data['total_score'] ?? null) ? floatval($data['total_score']) : null;
        $providerTotalMatches = $providerTotal !== null && abs($providerTotal - $calculatedTotal) < 0.001;
        $validationErrors = array_values(array_unique($validationErrors));
        $insufficientEvidence = array_values(array_unique($insufficientEvidence));
        $trusted = !$validationErrors && !$insufficientEvidence;
        $status = $trusted
            ? 'trusted_weighted'
            : ($validationErrors ? 'invalid_provider_schema' : 'insufficient_evidence');
        $scoreMeta = [
            'schema_version' => 2,
            'trusted' => $trusted,
            'status' => $status,
            'score_source' => 'server_calculated',
            'rule_code' => $ruleCode,
            'rule_name' => trim((string)($rule['name'] ?? $ruleCode)),
            'configured_total' => $configuredTotal,
            'calculated_total' => $calculatedTotal,
            'provider_total' => $providerTotal,
            'provider_total_matches' => $providerTotalMatches,
            'dimension_count' => count($configuredDimensions),
            'missing_dimensions' => $missing,
            'ignored_dimensions' => array_values(array_filter($ignored)),
            'insufficient_evidence_dimensions' => $insufficientEvidence,
            'validation_errors' => $validationErrors,
            'notice' => $trusted
                ? ($providerTotalMatches
                    ? '总分由服务端按任务提交时锁定的评分规则重算，返回结构、维度权重与算术结果一致。'
                    : '模型总分与维度合计不一致，页面展示的是服务端按任务提交时锁定规则重算后的总分。')
                : ($insufficientEvidence && !$validationErrors
                    ? '至少一个必选维度无法从当前画面判断，综合分与维度排名不展示；请补充对应素材后重新分析。'
                    : '模型结果未完整满足当前评分规则，综合分与维度排名不展示；请优先查看可见证据与行动建议。'),
        ];

        $structures = self::structures($data['structure_summary'] ?? $fallbackText);
        $actions = self::actions($data['optimization_advice'] ?? []);
        $risks = self::risks($data['risk_summary'] ?? []);

        return [
            'total_score' => $calculatedTotal,
            'dimension_scores' => $normalizedDimensions,
            'structure_summary' => $structures,
            'optimization_advice' => $actions,
            'clone_prompt' => self::text($data['clone_prompt'] ?? ''),
            'negative_prompt' => self::text($data['negative_prompt'] ?? ''),
            'risk_summary' => $risks,
            'score_meta' => $scoreMeta,
        ];
    }

    private static function configuredDimensions(array $dimensions): array
    {
        $result = [];
        foreach ($dimensions as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = trim((string)($row['code'] ?? ''));
            $name = trim((string)($row['name'] ?? $code));
            $weight = intval($row['weight'] ?? 0);
            if ($code !== '' && $name !== '' && $weight > 0 && !isset($result[$code])) {
                $result[$code] = ['code' => $code, 'name' => $name, 'weight' => $weight];
            }
        }
        return array_values($result);
    }

    private static function providerDimensions($value): array
    {
        $value = self::decoded($value);
        if (!is_array($value)) {
            return [];
        }
        $result = [];
        $isList = array_is_list($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $row = $item;
                if (!$isList && trim((string)($row['name'] ?? '')) === '') {
                    $row['name'] = (string)$key;
                }
            } else {
                $row = ['name' => $isList ? '' : (string)$key, 'score' => $item];
            }
            $result[] = $row;
        }
        return $result;
    }

    private static function matchDimension(array $configured, array $providers, array $used): array
    {
        foreach ($providers as $index => $provider) {
            if (!isset($used[$index]) && trim((string)($provider['code'] ?? '')) === $configured['code']) {
                return [$provider, $index, 'code'];
            }
        }
        foreach ($providers as $index => $provider) {
            if (!isset($used[$index]) && trim((string)($provider['name'] ?? '')) === $configured['name']) {
                return [$provider, $index, 'name'];
            }
        }
        return [[], -1, ''];
    }

    private static function structures($value): array
    {
        $rows = self::rows($value);
        $result = [];
        foreach ($rows as $index => $item) {
            if (is_array($item)) {
                $title = self::text($item['section'] ?? $item['title'] ?? $item['name'] ?? '');
                $evidence = self::text($item['visible_evidence'] ?? $item['evidence'] ?? $item['observation'] ?? '');
                $assessment = self::text($item['assessment'] ?? $item['judgment'] ?? $item['summary'] ?? $item['description'] ?? $item['text'] ?? '');
                if (self::absoluteAbsence($assessment . ' ' . $evidence)) {
                    $assessment = '当前提供素材中未见对应内容，不能据此确认完整素材或对应内容不存在；原始观察需结合完整素材或对应内容复核。';
                }
                if ($title !== '' || $evidence !== '' || $assessment !== '') {
                    $result[] = [
                        'section' => $title ?: '内容结构 ' . ($index + 1),
                        'visible_evidence' => $evidence,
                        'assessment' => $assessment ?: $evidence,
                        'confidence' => self::notObservable($evidence . ' ' . $assessment) ? 'low' : (self::confidence($item['confidence'] ?? '') ?: 'medium'),
                    ];
                }
                continue;
            }
            foreach (self::textList($item) as $text) {
                $result[] = [
                    'section' => '结构概览',
                    'visible_evidence' => '',
                    'assessment' => self::absoluteAbsence($text)
                        ? '当前提供素材中未见对应内容，不能据此确认完整素材或对应内容不存在；原始观察需结合完整素材或对应内容复核。'
                        : $text,
                    'confidence' => 'low',
                ];
            }
        }
        return $result;
    }

    private static function actions($value): array
    {
        $rows = self::rows($value);
        $result = [];
        foreach ($rows as $index => $item) {
            if (!is_array($item)) {
                foreach (self::textList($item) as $text) {
                    $requiresVerification = self::unsupportedClaim($text) || self::absoluteAbsence($text);
                    $result[] = [
                        'priority' => count($result) + 1,
                        'title' => '',
                        'dimension_code' => '',
                        'issue' => '',
                        'evidence' => '',
                        'action' => $text,
                        'verification' => $requiresVerification ? '需结合完整素材或对应内容并核实建议中的数据、参数、评价或认证后再使用。' : '',
                        'requires_verification' => $requiresVerification,
                    ];
                }
                continue;
            }
            $action = self::text($item['action'] ?? $item['suggestion'] ?? $item['advice'] ?? $item['recommendation'] ?? $item['text'] ?? $item['content'] ?? '');
            $issue = self::text($item['issue'] ?? $item['problem'] ?? $item['judgment'] ?? '');
            $evidence = self::text($item['visible_evidence'] ?? $item['evidence'] ?? $item['observation'] ?? '');
            if ($action === '' && $issue === '' && $evidence === '') {
                continue;
            }
            [$derivedTitle, $action] = self::splitTitle($action);
            $verification = self::text($item['verification'] ?? $item['data_requirement'] ?? $item['requires_data'] ?? '');
            $unknown = self::notObservable($issue . ' ' . $evidence . ' ' . $action);
            $absoluteAbsence = self::absoluteAbsence($issue . ' ' . $evidence);
            $claim = self::unsupportedClaim($issue . ' ' . $action);
            $requiresVerification = self::boolean($item['requires_verification'] ?? false)
                || $claim
                || $unknown
                || $absoluteAbsence
                || ($verification !== '' && !preg_match('/^(?:无需|不需要)/u', $verification));
            if ($absoluteAbsence) {
                $issue = '当前提供素材中未见对应内容，不能据此确认完整素材或对应内容不存在。';
                $evidence = '原始结果包含绝对缺失判断，需结合完整素材或对应内容复核。';
            }
            if ($requiresVerification) {
                $verificationRequirements = [];
                if ($verification !== '' && !preg_match('/^(?:无需|不需要)/u', $verification)) {
                    $verificationRequirements[] = $verification;
                }
                if ($unknown || $absoluteAbsence) {
                    $verificationRequirements[] = '需核实：请补充完整素材、对应内容或必要的补充画面';
                }
                if ($claim) {
                    $verificationRequirements[] = '需核实：量化结果、产品参数、评价、认证或品牌事实必须提供真实依据';
                }
                if (!$verificationRequirements) {
                    $verificationRequirements[] = '需核实建议中的事实后再使用';
                }
                $verification = implode('；', array_values(array_unique($verificationRequirements))) . '。';
            }
            $priority = max(1, intval($item['priority'] ?? $item['order'] ?? ($index + 1)));
            $result[] = [
                'priority' => $priority,
                'title' => self::text($item['title'] ?? $item['dimension_name'] ?? $derivedTitle),
                'dimension_code' => self::text($item['dimension_code'] ?? $item['dimensionCode'] ?? $item['code'] ?? ''),
                'issue' => $issue,
                'evidence' => $evidence,
                'action' => $action ?: $issue,
                'verification' => $verification,
                'requires_verification' => $requiresVerification,
            ];
        }
        usort($result, static fn(array $left, array $right): int => intval($left['priority']) <=> intval($right['priority']));
        return $result;
    }

    private static function risks($value): array
    {
        $rows = self::rows($value);
        $result = [];
        foreach ($rows as $item) {
            if (is_array($item)) {
                $issue = self::text($item['issue'] ?? $item['risk'] ?? $item['title'] ?? $item['summary'] ?? $item['text'] ?? '');
                $evidence = self::text($item['visible_evidence'] ?? $item['evidence'] ?? $item['observation'] ?? '');
                if ($issue !== '' || $evidence !== '') {
                    if (self::absoluteAbsence($issue . ' ' . $evidence)) {
                        $issue = '当前提供素材中未见对应风险内容，不能据此确认完整素材或对应内容不存在。';
                        $evidence = '原始结果包含绝对缺失判断，需结合完整素材或对应内容复核。';
                    }
                    $result[] = ['level' => self::riskLevel($item['level'] ?? $item['severity'] ?? ''), 'issue' => $issue ?: $evidence, 'evidence' => $evidence];
                }
                continue;
            }
            foreach (self::textList($item) as $text) {
                $result[] = [
                    'level' => '',
                    'issue' => self::absoluteAbsence($text)
                        ? '当前提供素材中未见对应风险内容，不能据此确认完整素材或对应内容不存在。'
                        : $text,
                    'evidence' => self::absoluteAbsence($text) ? '原始结果包含绝对缺失判断，需结合完整素材或对应内容复核。' : '',
                ];
            }
        }
        return $result;
    }

    private static function rows($value): array
    {
        $value = self::decoded($value);
        if (!is_array($value)) {
            return $value === null || $value === '' ? [] : [$value];
        }
        if (array_is_list($value)) {
            return $value;
        }
        $known = ['section', 'title', 'name', 'visible_evidence', 'evidence', 'assessment', 'judgment', 'suggestion', 'action', 'advice', 'issue', 'risk', 'level'];
        foreach ($known as $key) {
            if (array_key_exists($key, $value)) {
                return [$value];
            }
        }
        return array_values($value);
    }

    private static function decoded($value)
    {
        if (!is_string($value)) {
            return $value;
        }
        $text = trim($value);
        if ($text === '') {
            return '';
        }
        $decoded = json_decode($text, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : $text;
    }

    private static function textList($value): array
    {
        $value = self::decoded($value);
        $items = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                $items = array_merge($items, self::textList($item));
            }
        } else {
            $items = preg_split('/\r?\n|[；;]/u', trim((string)$value)) ?: [];
        }
        $result = [];
        foreach ($items as $item) {
            $text = trim(preg_replace('/^\s*(?:[-*•]|\d+[.)、])\s*/u', '', (string)$item));
            if ($text !== '' && !preg_match('/^(?:\d+|[一二三四五六七八九十]+)[.)、]?$/u', $text)) {
                $result[$text] = true;
            }
        }
        return array_keys($result);
    }

    private static function text($value): string
    {
        return implode('；', self::textList($value));
    }

    private static function splitTitle(string $action): array
    {
        if (preg_match('/^([^：:\n]{2,16})[：:]\s*(.+)$/u', $action, $matches)) {
            return [trim($matches[1]), trim($matches[2])];
        }
        return ['', $action];
    }

    private static function unsupportedClaim(string $text): bool
    {
        return (bool)preg_match('/\d+(?:\.\d+)?\s*%|\d[\d,.]*\+?\s*(?:名)?(?:用户|评价|好评|销量)|ISO\s*\d+|(?:成立|创立)于?\s*\d{4}|专注[^，。；]{0,12}\d+\s*年|(?:转化率|点击率|CTR|销量)[^，。；]{0,16}(?:提升|增长|降低|下降)|竞品\s*[A-Z0-9]|(?:PBT|DPI|轴体|续航|认证)[^，。；]{0,20}(?:\d|Pro|ISO)/iu', $text);
    }

    private static function notObservable(string $text): bool
    {
        return (bool)preg_match('/无法(?:从|根据|确认|判断|评估)|画面(?:中)?未覆盖|未提供(?:对应|完整|移动端)|桌面端截图[^，。；]{0,20}移动端|假设存在|当前画面信息不足/iu', $text);
    }

    private static function absoluteAbsence(string $text): bool
    {
        return (bool)preg_match('/(?:页面|画面|首屏|模块|详情页)?(?:中)?(?:未展示|未提供|未设置|未包含|不存在|没有|缺乏|缺失)(?:任何)?/u', $text);
    }

    private static function confidence($value): string
    {
        $value = strtolower(trim((string)$value));
        if (in_array($value, ['high', '高'], true)) {
            return 'high';
        }
        if (in_array($value, ['medium', '中'], true)) {
            return 'medium';
        }
        if (in_array($value, ['low', '低'], true)) {
            return 'low';
        }
        return '';
    }

    private static function riskLevel($value): string
    {
        $value = strtolower(trim((string)$value));
        if (in_array($value, ['high', '高', '严重'], true)) {
            return 'high';
        }
        if (in_array($value, ['medium', '中', '一般'], true)) {
            return 'medium';
        }
        if (in_array($value, ['low', '低', '轻微'], true)) {
            return 'low';
        }
        return '';
    }

    private static function boolean($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', '是'], true);
    }
}
