<?php
namespace app\tenantapi\validate\app\ecom_design;

use app\common\validate\BaseValidate;
use think\facade\Db;

class UserValidate extends BaseValidate
{
    protected $regex = [
        'account' => '/^[A-Za-z][A-Za-z0-9_]{2,31}$/',
        'password' => '/^(?![0-9]+$)(?![a-z]+$)(?![A-Z]+$).{6,20}$/',
        'money' => '/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/',
        'request_key' => '/^[A-Za-z0-9:_-]{8,64}$/',
    ];

    protected $rule = [
        'id' => 'require|integer|checkUser',
        'user_id' => 'require|integer',
        'account' => 'require|length:3,32|regex:account|checkAccount',
        'nickname' => 'require|length:1,32',
        'real_name' => 'max:32',
        'mobile' => 'max:32|checkMobile',
        'email' => 'max:255|checkEmail',
        'sex' => 'require|in:0,1,2',
        'password' => 'length:6,20|regex:password',
        'password_confirm' => 'requireWith:password|confirm',
        'is_disable' => 'require|in:0,1',
        'package_code' => 'require|length:1,64',
        'generation_quota' => 'integer|egt:0',
        'generation_used' => 'integer|egt:0',
        'original_generation_used' => 'integer|egt:0',
        'analysis_quota' => 'integer|egt:0',
        'analysis_used' => 'integer|egt:0',
        'original_analysis_used' => 'integer|egt:0',
        'video_quota' => 'integer|egt:0',
        'video_used' => 'integer|egt:0',
        'original_video_used' => 'integer|egt:0',
        'concurrent_limit' => 'integer|egt:1',
        'credit_balance' => 'integer|egt:0',
        'original_credit_balance' => 'integer|egt:0',
        'credit_amount' => 'integer|between:1,1000000000',
        'action' => 'require|integer|in:1,2',
        'num' => 'require|regex:money|gt:0',
        'request_key' => 'require|regex:request_key',
        'status' => 'require|in:0,1',
        'remark' => 'max:512',
    ];

    protected $message = [
        'id.require' => '用户ID不能为空',
        'id.checkUser' => '用户不存在',
        'user_id.require' => '用户ID不能为空',
        'account.require' => '请输入登录账号',
        'account.length' => '登录账号长度须为3-32位',
        'account.regex' => '登录账号须以字母开头，只能包含字母、数字和下划线',
        'account.checkAccount' => '登录账号已存在',
        'nickname.require' => '请输入用户昵称',
        'nickname.length' => '用户昵称长度须为1-32位',
        'real_name.max' => '真实姓名不能超过32位',
        'mobile.max' => '手机号码不能超过32位',
        'mobile.checkMobile' => '手机号码格式错误或已被当前租户使用',
        'email.max' => '邮箱不能超过255位',
        'email.checkEmail' => '邮箱格式错误或已被当前租户使用',
        'sex.require' => '请选择性别',
        'sex.in' => '性别值无效',
        'password.require' => '请输入登录密码',
        'password.length' => '登录密码长度须为6-20位',
        'password.regex' => '登录密码不能是纯数字或纯字母',
        'password_confirm.requireWith' => '请再次输入登录密码',
        'password_confirm.confirm' => '两次输入的密码不一致',
        'is_disable.require' => '请选择账号状态',
        'is_disable.in' => '账号状态值无效',
        'package_code.require' => '套餐不能为空',
        'package_code.length' => '套餐编码长度为1-64个字符',
        'status.require' => '状态不能为空',
        'status.in' => '状态值无效',
        'action.require' => '请选择余额调整方式',
        'action.in' => '余额调整方式无效',
        'num.require' => '请输入调整金额',
        'num.regex' => '调整金额最多8位整数、2位小数',
        'num.gt' => '调整金额必须大于0',
        'request_key.require' => '操作请求标识不能为空',
        'request_key.regex' => '操作请求标识无效，请重新打开弹窗',
    ];

    public function sceneDetail()
    {
        return $this->only(['id']);
    }

    public function sceneAdd()
    {
        return $this->only([
            'account', 'nickname', 'real_name', 'mobile', 'email', 'sex',
            'password', 'password_confirm', 'is_disable',
        ])->append('password', 'require|length:6,20|regex:password');
    }

    public function sceneEdit()
    {
        return $this->only([
            'id', 'account', 'nickname', 'real_name', 'mobile', 'email', 'sex',
            'password', 'password_confirm', 'is_disable',
        ]);
    }

    public function sceneDelete()
    {
        return $this->only(['id']);
    }

    public function sceneSavePackage()
    {
        return $this->only([
            'user_id',
            'package_code',
            'start_time',
            'end_time',
            'generation_quota',
            'generation_used',
            'original_generation_used',
            'analysis_quota',
            'analysis_used',
            'original_analysis_used',
            'video_quota',
            'video_used',
            'original_video_used',
            'concurrent_limit',
            'status',
            'remark',
        ])->append('user_id', 'require|integer')
            ->append('package_code', 'require|length:1,64')
            ->append('status', 'require|in:0,1');
    }

    public function sceneSaveQuota()
    {
        return $this->only([
            'user_id',
            'generation_quota',
            'analysis_quota',
            'video_quota',
            'concurrent_limit',
        ])->append('user_id', 'require|integer')
            ->append('generation_quota', 'require|integer|egt:0')
            ->append('analysis_quota', 'require|integer|egt:0')
            ->append('video_quota', 'require|integer|egt:0')
            ->append('concurrent_limit', 'require|integer|egt:1');
    }

    public function sceneGrantCredit()
    {
        return $this->only([
            'user_id',
            'package_code',
            'remark',
            'request_key',
        ])->append('user_id', 'require|integer')
            ->append('package_code', 'require|length:1,64')
            ->append('remark', 'require|max:128')
            ->append('request_key', 'require|regex:request_key');
    }

    public function sceneAdjustCredit()
    {
        return $this->only([
            'user_id',
            'action',
            'credit_amount',
            'remark',
            'request_key',
        ])->append('user_id', 'require|integer')
            ->append('action', 'require|integer|in:1,2')
            ->append('credit_amount', 'require|integer|between:1,1000000000')
            ->append('remark', 'require|max:128')
            ->append('request_key', 'require|regex:request_key');
    }

    public function sceneSaveBalance()
    {
        return $this->only([
            'user_id',
            'action',
            'num',
            'remark',
            'request_key',
        ])->append('user_id', 'require|integer')
            ->append('action', 'require|integer|in:1,2')
            ->append('num', 'require|regex:money|gt:0')
            ->append('remark', 'require|max:128')
            ->append('request_key', 'require|regex:request_key');
    }

    public function checkUser($value, $rule, $data)
    {
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        $exists = Db::name('user')
            ->where(['id' => intval($value), 'tenant_id' => $tenantId])
            ->whereNull('delete_time')
            ->find();
        return $exists ? true : '用户不存在';
    }

    public function checkAccount($value, $rule, $data)
    {
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        $query = Db::name('user')->where([
            'tenant_id' => $tenantId,
            'account' => trim((string)$value),
        ]);
        $id = intval($data['id'] ?? 0);
        if ($id > 0) {
            $query->where('id', '<>', $id);
        }
        return $query->find() ? '登录账号已存在' : true;
    }

    public function checkMobile($value, $rule, $data)
    {
        $mobile = trim((string)$value);
        if ($mobile === '') {
            return true;
        }
        if (!preg_match('/^1\d{10}$/', $mobile)) {
            return '手机号码格式错误';
        }
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        $query = Db::name('user')
            ->where(['tenant_id' => $tenantId, 'mobile' => $mobile])
            ->whereNull('delete_time');
        $id = intval($data['id'] ?? 0);
        if ($id > 0) {
            $query->where('id', '<>', $id);
        }
        return $query->find() ? '手机号码已被当前租户使用' : true;
    }

    public function checkEmail($value, $rule, $data)
    {
        $email = strtolower(trim((string)$value));
        if ($email === '') {
            return true;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return '邮箱格式错误';
        }
        $tenantId = intval(request()->tenantId ?? request()->tenant_id ?? 0);
        $query = Db::name('user')
            ->where(['tenant_id' => $tenantId, 'email' => $email])
            ->whereNull('delete_time');
        $id = intval($data['id'] ?? 0);
        if ($id > 0) {
            $query->where('id', '<>', $id);
        }
        return $query->find() ? '邮箱已被当前租户使用' : true;
    }
}
