<?php
namespace app\tenantapi\validate\app\ecom_design;

use app\common\validate\BaseValidate;

class AnalysisWatermarkValidate extends BaseValidate
{
    protected $rule = [
        'enabled' => 'require|in:0,1',
        'mode' => 'require|in:text,image,both',
        'text_content' => 'max:64',
        'text_opacity' => 'require|integer|between:0,100',
        'text_position' => 'require|in:top-left,top-center,top-right,middle-left,middle-center,middle-right,bottom-left,bottom-center,bottom-right',
        'image_url' => 'max:2048',
        'image_opacity' => 'require|integer|between:0,100',
        'image_position' => 'require|in:top-left,top-center,top-right,middle-left,middle-center,middle-right,bottom-left,bottom-center,bottom-right',
    ];

    protected $message = [
        'enabled.require' => '请选择是否启用报告水印',
        'enabled.in' => '报告水印开关状态无效',
        'mode.require' => '请选择水印模式',
        'mode.in' => '水印模式无效',
        'text_content.max' => '水印文字不能超过64个字符',
        'text_opacity.require' => '请设置文字水印透明度',
        'text_opacity.integer' => '文字水印透明度必须为整数',
        'text_opacity.between' => '文字水印透明度必须在0-100之间',
        'text_position.require' => '请选择文字水印位置',
        'text_position.in' => '文字水印位置无效',
        'image_url.max' => '水印图片地址过长',
        'image_opacity.require' => '请设置图片水印透明度',
        'image_opacity.integer' => '图片水印透明度必须为整数',
        'image_opacity.between' => '图片水印透明度必须在0-100之间',
        'image_position.require' => '请选择图片水印位置',
        'image_position.in' => '图片水印位置无效',
    ];
}
