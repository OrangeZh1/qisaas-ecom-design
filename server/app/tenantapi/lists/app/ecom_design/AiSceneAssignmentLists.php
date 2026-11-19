<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdAiSceneAssignment;

class AiSceneAssignmentLists extends BaseEdLists
{
    protected $modelClass = EdAiSceneAssignment::class;
    protected $searchEquals = ['status', 'scene_type', 'skill_code', 'task_type', 'material_type', 'platform_code', 'model_code'];
    protected $searchLikes = ['name', 'code'];
    protected bool $seedFromSystem = true;
}
