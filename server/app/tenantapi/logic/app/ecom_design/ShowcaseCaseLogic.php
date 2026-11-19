<?php
namespace app\tenantapi\logic\app\ecom_design;

use app\ecom_design\model\EdShowcaseCase;

class ShowcaseCaseLogic extends BaseEdCrudLogic
{
    private const CASE_TYPES = ['main', 'detail', 'poster', 'banner', 'social', 'video_cover'];
    private const CASE_TARGETS = [
        'main' => '/studio/image',
        'detail' => '/studio/detail',
        'poster' => '/studio/promo',
        'banner' => '/studio/banner',
        'social' => '/studio/promo',
        'video_cover' => '/studio/video',
    ];
    private const ALLOWED_TARGETS = [
        '/studio/image',
        '/studio/detail',
        '/studio/sku',
        '/studio/promo',
        '/studio/banner',
        '/studio/video',
        '/studio/replica',
    ];

    protected static $modelClass = EdShowcaseCase::class;
    protected static $fields = [
        'code' => '',
        'title' => '',
        'case_type' => 'detail',
        'image_url' => '',
        'platform_code' => '',
        'category_code' => '',
        'target_path' => '/studio/image',
        'prompt' => '',
        'sort' => 0,
        'status' => 1,
    ];

    protected static function pickData(array $params): array
    {
        $data = parent::pickData($params);
        $data['code'] = trim((string)$data['code']);
        $data['title'] = trim((string)$data['title']);
        $data['image_url'] = trim((string)$data['image_url']);
        $data['platform_code'] = trim((string)$data['platform_code']);
        $data['category_code'] = trim((string)$data['category_code']);
        if ($data['title'] === '') {
            throw new \Exception('案例标题不能为空');
        }
        if ($data['image_url'] === '') {
            throw new \Exception('请上传案例图片');
        }
        $data['case_type'] = in_array($data['case_type'], self::CASE_TYPES, true) ? $data['case_type'] : 'main';
        $targetPath = trim((string)$data['target_path']);
        $data['target_path'] = in_array($targetPath, self::ALLOWED_TARGETS, true)
            ? $targetPath
            : self::CASE_TARGETS[$data['case_type']];
        $data['prompt'] = trim((string)$data['prompt']);
        if ($data['prompt'] === '') {
            throw new \Exception('案例提示词不能为空');
        }
        return $data;
    }
}
