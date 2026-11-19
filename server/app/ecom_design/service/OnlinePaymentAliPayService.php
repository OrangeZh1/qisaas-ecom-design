<?php
namespace app\ecom_design\service;

use app\common\service\pay\AliPayService;

/**
 * 电商套餐支付只补充框架支付宝服务尚未公开的关单能力。
 * 查询和签名配置仍完全复用框架 AliPayService。
 */
class OnlinePaymentAliPayService extends AliPayService
{
    public function closePay(string $orderNo)
    {
        return $this->pay->common()->close($orderNo);
    }
}
