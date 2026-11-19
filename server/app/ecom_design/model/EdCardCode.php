<?php
namespace app\ecom_design\model;

use app\common\model\BaseModel;

class EdCardCode extends BaseModel
{
    protected $name = 'ed_card_code';

    protected $append = ['status_text'];

    public function getStatusTextAttr($value, $data): string
    {
        $text = [0 => '未使用', 1 => '已使用', 2 => '已作废'];
        return $text[intval($data['status'] ?? 0)] ?? '未知';
    }

    public function getExpireTimeAttr($value): string
    {
        return intval($value) > 0 ? date('Y-m-d H:i:s', intval($value)) : '';
    }

    public function getUseTimeAttr($value): string
    {
        return intval($value) > 0 ? date('Y-m-d H:i:s', intval($value)) : '';
    }
}
