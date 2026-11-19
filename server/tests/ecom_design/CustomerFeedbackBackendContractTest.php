<?php
declare(strict_types=1);

use app\ecom_design\service\AiInterfaceResourceService;

$serverRoot = dirname(__DIR__, 2);
require_once $serverRoot . '/app/ecom_design/service/AiInterfaceResourceService.php';

assertSame(
    'ai_key_catalog_2',
    AiInterfaceResourceService::allocateInterfaceCode(
        ['code' => 'ai_key_catalog', 'name' => 'Catalog'],
        ['ai_key_catalog']
    ),
    '旧客户端的 ai_key_* 冲突后未分配兼容后缀'
);
assertSame(
    'ai_key_catalog_4',
    AiInterfaceResourceService::allocateInterfaceCode(
        ['code' => 'AI KEY Catalog'],
        ['ai_key_catalog', 'AI_KEY_CATALOG_2', 'ai_key_catalog_3']
    ),
    '接口编码未按数据库常见大小写不敏感语义去重'
);
assertSame(
    'ai_key_duomi_image2',
    AiInterfaceResourceService::allocateInterfaceCode(
        ['name' => '多米图片接口', 'template_code' => 'duomi_image2'],
        []
    ),
    '无客户端编码时未生成稳定的服务端接口编码'
);
$maxLengthCode = AiInterfaceResourceService::allocateInterfaceCode(
    ['code' => str_repeat('a', 64)],
    [str_repeat('a', 64)]
);
assertSame(64, strlen($maxLengthCode), '冲突后缀导致接口编码超过数据库长度');
assertSame('_2', substr($maxLengthCode, -2), '长接口编码冲突后缀不正确');
assertSame(
    'background_remove_api',
    AiInterfaceResourceService::allocateInterfaceCode(
        ['code' => 'client_can_not_override', 'template_code' => 'koukoutu_background_removal'],
        []
    ),
    '抠抠图通用模板未绑定背景移除模型使用的稳定接口编码'
);
$duplicateKoukoutuRejected = false;
try {
    AiInterfaceResourceService::allocateInterfaceCode(
        ['template_code' => 'koukoutu_background_removal'],
        ['BACKGROUND_REMOVE_API']
    );
} catch (RuntimeException $exception) {
    $duplicateKoukoutuRejected = str_contains($exception->getMessage(), '已存在');
}
assertSame(true, $duplicateKoukoutuRejected, '抠抠图通用模板仍可创建与固定模型脱节的重复接口');
$reservedCodeRejected = false;
try {
    AiInterfaceResourceService::allocateInterfaceCode(
        ['code' => 'background_remove_api', 'template_code' => 'custom_openai'],
        []
    );
} catch (RuntimeException $exception) {
    $reservedCodeRejected = str_contains($exception->getMessage(), '保留编码');
}
assertSame(true, $reservedCodeRejected, '普通模板仍可占用抠抠图保留编码');
assertSame(
    'background_remove_api',
    AiInterfaceResourceService::resolveInterfaceCodeForEdit(
        ['code' => 'client_can_not_override', 'template_code' => 'koukoutu_background_removal'],
        ['code' => 'legacy_koukoutu', 'template_code' => 'koukoutu_background_removal'],
        []
    ),
    '编辑抠抠图模板时未在服务端恢复稳定接口编码'
);
$duplicateEditRejected = false;
try {
    AiInterfaceResourceService::resolveInterfaceCodeForEdit(
        ['code' => 'DUPLICATE_CODE', 'template_code' => 'custom_openai'],
        ['code' => 'old_code', 'template_code' => 'custom_openai'],
        ['duplicate_code']
    );
} catch (RuntimeException $exception) {
    $duplicateEditRejected = str_contains($exception->getMessage(), '已存在');
}
assertSame(true, $duplicateEditRejected, '编辑接口仍可改成同租户已有编码');
$reservedEditRejected = false;
try {
    AiInterfaceResourceService::resolveInterfaceCodeForEdit(
        ['code' => 'ordinary_code', 'template_code' => 'custom_openai'],
        ['code' => 'background_remove_api', 'template_code' => 'koukoutu_background_removal'],
        []
    );
} catch (RuntimeException $exception) {
    $reservedEditRejected = str_contains($exception->getMessage(), '不能改作其他接口');
}
assertSame(true, $reservedEditRejected, '抠抠图保留编码仍可通过编辑改作其他模板');

$interfaceLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiInterfaceLogic.php') ?: '';
$interfaceController = file_get_contents($serverRoot . '/app/tenantapi/controller/app/ecom_design/AiInterfaceController.php') ?: '';
$interfaceValidate = file_get_contents($serverRoot . '/app/tenantapi/validate/app/ecom_design/AiInterfaceValidate.php') ?: '';
$interfaceAdd = methodSection($interfaceLogic, 'public static function add');
$interfaceEdit = methodSection($interfaceLogic, 'public static function edit');
assertContains('protected $validateClass = AiInterfaceValidate::class;', $interfaceController, '接口新增仍使用要求客户端编码的通用验证器');
assertContains("'code' => 'length:1,64'", $interfaceValidate, '接口新增仍在服务端分配前强制客户端编码');
assertContains("append('code', 'require')", $interfaceValidate, '接口编辑未继续要求既有不可变编码');
assertContains('withConfigurationLock($tenantId', $interfaceAdd, '接口编码分配未处于租户配置锁内');
assertContains('AiInterfaceResourceService::allocateInterfaceCode(', $interfaceAdd, '接口新增未使用服务端编码分配器');
assertContains("Db::name('ed_ai_interface')->where('tenant_id', \$tenantId)->column('code')", $interfaceAdd, '接口编码查询未限定当前租户或未覆盖全部行');
assertNotContains("where('delete_time', 0)", $interfaceAdd, '接口编码分配错误忽略软删除占用行');
assertOrdered('withConfigurationLock($tenantId', 'allocateInterfaceCode(', $interfaceAdd, '接口编码必须取得配置锁后再分配');
assertContains('withConfigurationLock($tenantId', $interfaceEdit, '接口编辑未处于租户配置锁内');
assertContains('AiInterfaceResourceService::resolveInterfaceCodeForEdit(', $interfaceEdit, '接口编辑未使用服务端编码解析器');
assertContains("->where('id', '<>', intval(\$current['id']))", $interfaceEdit, '接口编辑查重未排除当前记录');
$interfaceCodeQueryStart = strpos($interfaceEdit, "Db::name('ed_ai_interface')");
$interfaceCodeQueryEnd = strpos($interfaceEdit, "->column('code')", $interfaceCodeQueryStart === false ? 0 : $interfaceCodeQueryStart);
if ($interfaceCodeQueryStart === false || $interfaceCodeQueryEnd === false) {
    throw new RuntimeException('无法定位接口编辑编码查重查询');
}
$interfaceCodeQuery = substr($interfaceEdit, $interfaceCodeQueryStart, $interfaceCodeQueryEnd - $interfaceCodeQueryStart);
assertNotContains("where('delete_time', 0)", $interfaceCodeQuery, '接口编辑查重错误忽略软删除占用行');
assertContains("->where('delete_time', 0)", $interfaceEdit, '接口编辑仍可命中已删除的当前记录');
assertOrdered('withConfigurationLock($tenantId', 'resolveInterfaceCodeForEdit(', $interfaceEdit, '接口编辑必须取得配置锁后再解析编码');

$assignmentLogic = file_get_contents($serverRoot . '/app/tenantapi/logic/app/ecom_design/AiSceneAssignmentLogic.php') ?: '';
$assignmentValidate = file_get_contents($serverRoot . '/app/tenantapi/validate/app/ecom_design/AiSceneAssignmentValidate.php') ?: '';
assertContains("'skill_code' => 'length:1,64'", $assignmentValidate, 'Validate 仍在逻辑规范化前强制 Skill');
assertNotContains("'skill_code' => 'require|", $assignmentValidate, 'Validate 仍会阻止旧内置场景编辑');
assertContains('$builtInSkillCode = self::builtInSkillCode($taskType);', $assignmentLogic, '内置 task_type 未规范化 Skill');
assertContains("if (\$taskType === '')", $assignmentLogic, '纯空白 task_type 规范化后未拒绝');
assertContains("\$params['task_type'] = \$taskType;", $assignmentLogic, 'task_type 去除首尾空白后未写回，可能导致后续精确解析失配');
assertOrdered("\$params['task_type'] = \$taskType;", '$builtInSkillCode = self::builtInSkillCode($taskType);', $assignmentLogic, 'task_type 必须先规范化落库值再解析内置 Skill');
assertContains('if ($builtInSkillCode !== null)', $assignmentLogic, '直连内置场景的空 Skill 仍会被误判为自定义场景');
assertContains("->where('tenant_id', 0)", $assignmentLogic, '内置 Skill 不是从系统场景定义解析');
assertContains("return count(\$codes) === 1 ? \$codes[0] : null;", $assignmentLogic, '多义 task_type 被错误当成内置场景');
$builtInSkill = methodSection($assignmentLogic, 'private static function builtInSkillCode');
assertNotContains('array_filter(', $builtInSkill, '内置直连场景的规范空 Skill 被过滤，兜底模型仍无法编辑');
assertContains('自定义业务场景必须选择真实可用的执行 Skill', $assignmentLogic, '自定义 task_type 缺少必选 Skill 保护');
assertContains("[EdSkill::class, 'skill_code'", $assignmentLogic, '规范化后的 Skill 未执行真实引用校验');

$appData = file_get_contents($serverRoot . '/app/api/logic/app/ecom_design/AppDataLogic.php') ?: '';
$preview = methodSection($appData, 'public static function previewGeneration');
$publicModels = methodSection($appData, 'private static function aiModels');
assertContains("'model_name' => (string)\$resolved['model']['name']", $preview, '预检响应缺少友好模型名');
assertContains('GenerationReferenceImageService::canonicalizeParams($params)', $preview, '预检未先统一参考图别名与数量');
assertContains('self::anonymizePreviewReferences($params)', $preview, '未登录预检仍可能把用户素材路径交给本地文件能力校验');
assertOrdered('self::anonymizePreviewReferences($params)', 'SkillResolverService::resolve(', $preview, '预检必须在模型解析前匿名化素材路径');
assertNotContains('model_service_name', $preview, '预检响应仍泄露供应商模型名');
assertContains("'name' => (string)\$row['name']", $publicModels, '公开模型列表缺少友好模型名');
assertNotContains("\$row['model_name']", $publicModels, '公开模型列表仍泄露供应商模型名');
assertNotContains("'video_styles'", $appData, '公开配置仍暴露无后台来源的视频风格');
assertContains("unset(\$params['video_style_code'], \$params['video_style']);", $appData, '服务端未丢弃历史客户端提交的视频风格');

$promptAssistant = file_get_contents($serverRoot . '/app/ecom_design/service/PromptAssistantService.php') ?: '';
assertNotContains('model_service_name', $promptAssistant, '提示词助手响应仍泄露供应商模型名');
assertContains("\$context['model_name'] = (string)(\$model['model_name'] ?? '');", $promptAssistant, '内部供应商请求误删真实模型名');
$modelCapability = file_get_contents($serverRoot . '/app/ecom_design/service/AiModelCapabilityService.php') ?: '';
assertContains("preg_match('#^https?://#i', trim(\$image))", $modelCapability, '外部参考图 URL 仍可能被映射为本站 public 路径形成文件探测');

echo 'Customer feedback backend contracts passed: unique interface codes, canonical Skills, public model aliases', PHP_EOL;

function methodSection(string $source, string $method): string
{
    $startAt = strpos($source, $method);
    if ($startAt === false) {
        throw new RuntimeException('缺少方法：' . $method);
    }
    $nextPublic = strpos($source, "\n    public static function ", $startAt + strlen($method));
    $nextPrivate = strpos($source, "\n    private static function ", $startAt + strlen($method));
    $nextProtected = strpos($source, "\n    protected static function ", $startAt + strlen($method));
    $ends = array_values(array_filter([$nextPublic, $nextPrivate, $nextProtected], static fn($value): bool => $value !== false));
    $endAt = $ends ? min($ends) : strlen($source);
    return substr($source, $startAt, $endAt - $startAt);
}

function assertContains(string $needle, string $haystack, string $message): void
{
    if (!str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertNotContains(string $needle, string $haystack, string $message): void
{
    if (str_contains($haystack, $needle)) {
        throw new RuntimeException($message . ': ' . $needle);
    }
}

function assertOrdered(string $first, string $second, string $haystack, string $message): void
{
    $firstAt = strpos($haystack, $first);
    $secondAt = strpos($haystack, $second);
    if ($firstAt === false || $secondAt === false || $firstAt >= $secondAt) {
        throw new RuntimeException($message);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected=' . var_export($expected, true) . ', actual=' . var_export($actual, true));
    }
}
