<?php
namespace app\tenantapi\validate\app\ecom_design;

class ReferenceAssetValidate extends BaseEdCrudValidate
{
    protected $rule = [
        'id' => 'require',
        'title' => 'require|length:1,255',
        'source_type' => 'require|in:image_upload,public_url',
        'status' => 'require|in:0,1',
        'sort' => 'integer',
    ];

    protected $message = [
        'title.require' => '标题不能为空',
        'title.length' => '标题长度为1-255个字符',
        'source_type.require' => '来源类型不能为空',
        'source_type.in' => '来源类型无效',
    ];
}
