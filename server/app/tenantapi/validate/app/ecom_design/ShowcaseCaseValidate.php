<?php
namespace app\tenantapi\validate\app\ecom_design;

class ShowcaseCaseValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'code' => 'require|length:1,64|regex:/^[A-Za-z0-9_-]+$/',
        'title' => 'require|length:1,255',
        'case_type' => 'require|in:main,detail,poster,banner,social,video_cover',
        'image_url' => 'require|length:1,1024',
        'platform_code' => 'length:0,64',
        'category_code' => 'length:0,64',
        'target_path' => 'require|in:/studio/image,/studio/detail,/studio/sku,/studio/promo,/studio/banner,/studio/video,/studio/replica',
        'prompt' => 'require|length:1,4000',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];

    protected $message = [
        'code.require' => '案例编码不能为空',
        'code.length' => '案例编码长度为1-64个字符',
        'code.regex' => '案例编码仅支持英文、数字、下划线和短横线',
        'title.require' => '案例标题不能为空',
        'title.length' => '案例标题长度为1-255个字符',
        'case_type.require' => '案例类型不能为空',
        'case_type.in' => '案例类型无效',
        'image_url.require' => '请上传案例图片',
        'image_url.length' => '案例图片地址过长',
        'platform_code.length' => '平台编码长度不能超过64个字符',
        'category_code.length' => '关联类目编码长度不能超过64个字符',
        'target_path.require' => '请选择案例跳转工作台',
        'target_path.in' => '案例跳转路径无效',
        'prompt.require' => '案例提示词不能为空',
        'prompt.length' => '案例提示词长度为1-4000个字符',
        'status.require' => '状态不能为空',
        'status.in' => '状态值无效',
    ];
}
