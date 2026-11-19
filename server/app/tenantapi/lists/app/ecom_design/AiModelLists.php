<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdAiModel;

class AiModelLists extends BaseEdLists
{
    protected $modelClass = EdAiModel::class;
    protected $searchEquals = ['status', 'interface_code', 'model_type'];
    protected $searchLikes = ['name', 'code', 'model_name'];
    protected bool $seedFromSystem = true;
}
