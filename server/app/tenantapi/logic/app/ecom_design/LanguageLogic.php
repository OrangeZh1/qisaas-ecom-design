<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdLanguage;

class LanguageLogic extends BaseEdCrudLogic
{
    protected static $modelClass = EdLanguage::class;
    protected static $fields = [
        'code' => '',
        'name' => '',
        'native_name' => '',
        'english_name' => '',
        'flag' => '',
        'locale' => '',
        'prompt_locale' => '',
        'rtl' => 0,
        'is_default' => 0,
        'sort' => 0,
        'status' => 1,
    ];
}
