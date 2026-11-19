<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\ScoreRuleLists;
use app\tenantapi\logic\app\ecom_design\ScoreRuleLogic;
use app\tenantapi\validate\app\ecom_design\ScoreRuleValidate;

class ScoreRuleController extends BaseCrudController
{
    protected $listsClass = ScoreRuleLists::class;
    protected $logicClass = ScoreRuleLogic::class;
    protected $validateClass = ScoreRuleValidate::class;
}
