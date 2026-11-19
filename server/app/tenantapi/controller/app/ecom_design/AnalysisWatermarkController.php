<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\logic\app\ecom_design\AnalysisWatermarkLogic;
use app\tenantapi\validate\app\ecom_design\AnalysisWatermarkValidate;

class AnalysisWatermarkController extends BaseEcomDesignAdminController
{
    public function detail()
    {
        return $this->data(AnalysisWatermarkLogic::detail());
    }

    public function save()
    {
        $params = (new AnalysisWatermarkValidate())->post()->goCheck();
        $result = AnalysisWatermarkLogic::save($params);
        return true === $result
            ? $this->success('分析报告水印配置已保存')
            : $this->fail(AnalysisWatermarkLogic::getError());
    }
}
