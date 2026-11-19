<?php
namespace app\tenantapi\validate\app\ecom_design;

class ScoreRuleValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'total_score' => 'require|integer',
        'dimensions' => 'require|array',
        'analysis_capability' => 'array',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];

    protected $message = [
        'total_score.require' => '总分不能为空',
        'total_score.integer' => '总分必须为整数',
        'dimensions.require' => '请配置评分维度',
        'dimensions.array' => '评分维度格式无效',
    ];
}
