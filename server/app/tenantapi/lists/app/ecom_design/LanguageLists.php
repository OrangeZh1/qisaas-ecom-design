<?php
namespace app\tenantapi\lists\app\ecom_design;

use app\ecom_design\model\EdLanguage;

class LanguageLists extends BaseEdLists
{
    protected $modelClass = EdLanguage::class;
    protected bool $seedFromSystem = true;
}
