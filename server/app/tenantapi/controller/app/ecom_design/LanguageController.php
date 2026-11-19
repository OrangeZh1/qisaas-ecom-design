<?php
namespace app\tenantapi\controller\app\ecom_design;

use app\tenantapi\lists\app\ecom_design\LanguageLists;
use app\tenantapi\logic\app\ecom_design\LanguageLogic;
use app\tenantapi\validate\app\ecom_design\BaseEdCrudValidate;

class LanguageController extends BaseCrudController
{
    protected $listsClass = LanguageLists::class;
    protected $logicClass = LanguageLogic::class;
    protected $validateClass = BaseEdCrudValidate::class;
}
