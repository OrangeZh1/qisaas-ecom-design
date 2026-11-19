<?php
namespace app\tenantapi\validate\app\ecom_design;

class PackageValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'product_type' => 'require|in:package,credit',
        'icon' => 'max:1024',
        'tag' => 'max:32',
        'tag_color' => 'max:32',
        'price' => 'float|egt:0',
        'credit_amount' => 'integer|egt:0|elt:1000000000',
        'billing_cycle' => 'require|in:trial,monthly,quarterly,yearly,lifetime,one_time',
        'duration_days' => 'integer|egt:0',
        'generation_quota' => 'integer|egt:0|elt:1000000000',
        'analysis_quota' => 'integer|egt:0|elt:1000000000',
        'video_quota' => 'integer|egt:0|elt:1000000000',
        'concurrent_limit' => 'integer|egt:1',
        'features' => 'max:4000',
        'desc' => 'max:512',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];
}
