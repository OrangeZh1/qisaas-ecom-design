<?php
namespace app\tenantapi\validate\app\ecom_design;

use app\common\validate\BaseValidate;

class EmailConfigValidate extends BaseValidate
{
    protected $rule = [
        'password_recovery_enabled' => 'require|in:0,1',
        'enabled' => 'require|in:0,1',
        'host' => 'max:255',
        'port' => 'require|integer|between:1,65535',
        'encryption' => 'require|in:ssl,tls',
        'username' => 'max:255',
        'password' => 'max:255',
        'from_address' => 'max:255',
        'from_name' => 'max:128',
    ];

    protected $message = [
        'password_recovery_enabled.require' => '请选择是否允许找回密码',
        'password_recovery_enabled.in' => '找回密码开关状态无效',
        'enabled.require' => '请选择是否启用邮件服务',
        'enabled.in' => '邮件服务状态无效',
        'host.max' => 'SMTP 服务器不能超过255个字符',
        'port.require' => '请输入 SMTP 端口',
        'port.integer' => 'SMTP 端口必须为整数',
        'port.between' => 'SMTP 端口须在1-65535之间',
        'encryption.require' => '请选择加密方式',
        'encryption.in' => '加密方式无效',
        'username.max' => 'SMTP 账号不能超过255个字符',
        'password.max' => 'SMTP 密码不能超过255个字符',
        'from_address.max' => '发件邮箱不能超过255个字符',
        'from_name.max' => '发件人名称不能超过128个字符',
    ];
}
