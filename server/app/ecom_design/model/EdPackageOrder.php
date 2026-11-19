<?php
namespace app\ecom_design\model;

use app\common\model\BaseModel;

class EdPackageOrder extends BaseModel
{
    protected $name = 'ed_package_order';

    protected $append = ['pay_status_text', 'pay_way_text'];

    public function getPayStatusTextAttr($value, $data): string
    {
        $text = [0 => '待支付', 1 => '已支付', 2 => '已退款', 3 => '已关闭'];
        if (intval($data['pay_status'] ?? 0) === 1 && (string)($data['fulfillment_status'] ?? '') === 'manual_review') {
            return '已支付待人工处理';
        }
        return $text[intval($data['pay_status'] ?? 0)] ?? '未知';
    }

    public function getPayWayTextAttr($value, $data): string
    {
        $text = [
            'balance' => '余额',
            'wechat' => '微信支付',
            'alipay' => '支付宝',
            'manual' => '后台录入',
            'card' => '卡密兑换',
        ];
        $payWay = trim((string)($data['pay_way'] ?? ''));
        return $text[$payWay] ?? ($payWay ?: '-');
    }
}
