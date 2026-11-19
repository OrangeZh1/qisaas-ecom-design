<?php
namespace app\tenantapi\validate\app\ecom_design;

class AiSceneAssignmentValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64',
        'name' => 'require|length:1,128',
        'scene_type' => 'require|in:image,analysis,video,copywriting',
        // 内置 task_type 的 Skill 由逻辑层按系统场景规范化；自定义场景仍在逻辑层强制校验。
        'skill_code' => 'length:1,64',
        'task_type' => 'require|length:1,64',
        'model_code' => 'require|length:1,64',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];

    protected $message = [
        'scene_type.require' => '请选择场景类型',
        'scene_type.in' => '场景类型无效',
        'task_type.require' => '请选择业务场景',
        'model_code.require' => '请选择主模型',
    ];
}
