<?php
declare(strict_types=1);

namespace app\tenantapi\logic\app\ecom_design {
    class BaseEdCrudLogic
    {
    }
}

namespace {
    $projectRoot = dirname(__DIR__, 3);
    require_once $projectRoot . '/server/app/tenantapi/logic/app/ecom_design/AiSceneAssignmentLogic.php';

    $normalize = new ReflectionMethod(
        \app\tenantapi\logic\app\ecom_design\AiSceneAssignmentLogic::class,
        'normalizeModelCreditRule'
    );
    $normalize->setAccessible(true);
    $normalized = $normalize->invoke(null, [
        'base_credits' => 12,
        'unit' => 'task',
        'ratios' => [['value' => '1:1', 'credits' => 2]],
        'sizes' => [['value' => '1536x1536', 'credits' => 2]],
        'qualities' => [['value' => 'hd', 'credits' => 2]],
        'durations' => [['value' => '10', 'credits' => 2]],
        'modes' => [['value' => 'image_to_image', 'credits' => 1]],
        'video_credit_rules' => [['resolution' => '1080p', 'duration' => '10', 'credits' => 30]],
    ], 'image', ['name' => '测试图片模型'], 1, true);

    assertSame([
        'base_credits' => 12.0,
        'unit' => 'task',
    ], $normalized, '非视频场景保存后仍保留后台不可见的加价字段');

    $sceneEditor = file_get_contents(
        $projectRoot . '/tenant/ecom_design/views/ai-scene-assignment/index.vue'
    ) ?: '';
    assertContains(
        'var creditRule = isVideoScene.value',
        $sceneEditor,
        '租户场景页没有按视频/非视频拆分价格序列化'
    );
    assertContains(
        ": {\n                base_credits: Number(editor.base_credits || 0),",
        $sceneEditor,
        '租户场景页仍可能把非视频 legacy_rule 隐藏加价提交回服务端'
    );

    echo 'Non-video visible price contracts passed: canonical scene save and frontend serialization', PHP_EOL;

    function assertSame($expected, $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message . ' expected=' . var_export($expected, true)
                . ' actual=' . var_export($actual, true));
        }
    }

    function assertContains(string $needle, string $haystack, string $message): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException($message . ' missing=' . $needle);
        }
    }
}
