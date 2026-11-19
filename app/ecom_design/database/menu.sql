-- AI电商设计 v1 后台菜单 SQL
-- 说明：
-- 1. 可重复执行：仅清理 tenant_id=0 的 ecom_design 模板菜单及本应用 app_menu 关联，不触碰存量租户菜单和角色授权。
-- 2. 当前后台按“电商工作台、基础配置、内容运营、AI配置、Skill与规则、运营任务、用户管理、套餐管理”组织。
-- 3. 基础配置包含：电商平台、语言配置、视觉风格、分析报告水印。
-- 4. 内容运营包含类目导航与精选案例；PC 首页装修挂载到框架“装修管理 > PC端”，组件由应用动态 chunk 提供。
-- 5. AI配置包含：AI 接口、模型能力、场景与模型。
-- 6. 运营任务只包含图片任务、视频任务和分析任务；任务使用的参考素材跟随任务保存，不单独提供菜单。
-- 7. 行业、规格、画面模块和提示标签作为内部运行字典；生成类型以“工具开关”形式开放租户级启停。
-- 8. Skill与规则对齐 PC 能力入口和分析报告：Skill 类型、Skill 管理、分析能力及评分维度可维护。
-- 9. 图片、视频和多模态模型分别维护自身支持的比例、尺寸、清晰度、时长和生成方式；接口可查询时优先读取真实能力，场景页只维护模型分配和内部成本权重。
-- 10. 电商工作台为应用独立顶级页面，授权角色看到该页面时由框架隐藏默认工作台；其他目录固定排在其后、应用管理(800)之前。
-- 11. 用户管理包含用户账户和积分流水，排序825；任务按套餐额度优先、积分兜底结算。
-- 12. 套餐管理独立成组，包含套餐列表、套餐订单和卡密管理，排序815。

INSERT IGNORE INTO `__PREFIX__app` (`name`, `code`, `icon`, `image`, `version`, `description`, `sort`, `status`, `create_time`, `update_time`) VALUES
('AI电商设计', 'ecom_design', 'resource/image/ecom_design/icon.png', 'resource/image/ecom_design/icon.png', '1.6.4', 'AI电商设计后台支持内容运营、AI配置、Skill规则、任务、用户与套餐管理', 0, 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

UPDATE `__PREFIX__app`
SET `name` = 'AI电商设计',
    `icon` = 'resource/image/ecom_design/icon.png',
    `image` = 'resource/image/ecom_design/icon.png',
    `version` = '1.6.4',
    `description` = 'AI电商设计后台支持内容运营、AI配置、Skill规则、任务、用户与套餐管理',
    `status` = 1,
    `update_time` = UNIX_TIMESTAMP()
WHERE `code` = 'ecom_design';

SET @ecom_design_app_id = (SELECT `id` FROM `__PREFIX__app` WHERE `code` = 'ecom_design' LIMIT 1);

DELETE FROM `__PREFIX__app_menu` WHERE `app_id` = @ecom_design_app_id;
DELETE scoped_menu
FROM `__PREFIX__tenant_system_menu` AS scoped_menu
LEFT JOIN `__PREFIX__tenant_system_menu` AS parent_menu
  ON parent_menu.`id` = scoped_menu.`pid`
 AND parent_menu.`tenant_id` = 0
WHERE scoped_menu.`tenant_id` = 0
  AND (
    scoped_menu.`perms` LIKE 'app.ecom_design%'
    OR scoped_menu.`component` LIKE 'app/ecom_design/%'
    OR scoped_menu.`paths` LIKE '/ecom-design%'
    OR scoped_menu.`paths` LIKE 'ecom-design%'
    OR (
      scoped_menu.`component` IN ('decoration/pc/index', 'app/ecom_design/pc-decoration/index')
      AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(scoped_menu.`params`, ''), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), '') LIKE '%"app_code":"ecom_design"%'
    )
    OR (
      scoped_menu.`perms` LIKE 'decorate.pc%'
      AND parent_menu.`component` IN ('decoration/pc/index', 'app/ecom_design/pc-decoration/index')
      AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(parent_menu.`params`, ''), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), '') LIKE '%"app_code":"ecom_design"%'
    )
);

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'C', '电商工作台', 'el-icon-DataBoard', 1000, 'app.ecom_design.dashboard/summary', 'ecom-design-dashboard', 'app/ecom_design/dashboard/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @dashboard_menu_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'M', '基础配置', 'el-icon-Setting', 950, '', 'ecom-design-base', '', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @ecom_base_dir_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @ecom_base_dir_id, 'C', '电商平台', 'el-icon-Grid', 300, 'app.ecom_design.platform/lists', 'ecom-design-platform', 'app/ecom_design/platform/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_base_dir_id, 'C', '语言配置', 'el-icon-Connection', 200, 'app.ecom_design.language/lists', 'ecom-design-language', 'app/ecom_design/language/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_base_dir_id, 'C', '视觉风格', 'el-icon-VideoCamera', 100, 'app.ecom_design.video_style/lists', 'ecom-design-video-style', 'app/ecom_design/video-style/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_base_dir_id, 'C', '分析报告水印', 'el-icon-Picture', 50, 'app.ecom_design.analysis_watermark/detail', 'ecom-design-analysis-watermark', 'app/ecom_design/analysis-watermark/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

SET @system_message_dir_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `paths` = 'message' LIMIT 1);
INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @system_message_dir_id, 'C', '邮箱配置', '', 70, 'app.ecom_design.email_config/detail', 'ecom-design-email-config', 'app/ecom_design/email-config/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE @system_message_dir_id IS NOT NULL;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'M', '内容运营', 'el-icon-Reading', 925, '', 'ecom-design-content', '', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @ecom_content_dir_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @ecom_content_dir_id, 'C', '类目导航', 'el-icon-Menu', 200, 'app.ecom_design.pc_category/lists', 'ecom-design-pc-category', 'app/ecom_design/pc-category/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_content_dir_id, 'C', '工具开关', 'el-icon-Switch', 150, 'app.ecom_design.material_type/lists', 'ecom-design-material-type', 'app/ecom_design/material-type/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_content_dir_id, 'C', '精选案例', 'el-icon-PictureRounded', 100, 'app.ecom_design.showcase_case/lists', 'ecom-design-showcase-case', 'app/ecom_design/showcase-case/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'M', 'AI配置', 'el-icon-Cpu', 900, '', 'ecom-design-ai-config', '', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @ecom_ai_dir_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @ecom_ai_dir_id, 'C', 'AI 接口', 'el-icon-Key', 300, 'app.ecom_design.ai_interface/lists', 'ecom-design-ai-interface', 'app/ecom_design/ai-interface/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_ai_dir_id, 'C', '模型能力', 'el-icon-SetUp', 200, 'app.ecom_design.ai_model/lists', 'ecom-design-ai-model', 'app/ecom_design/ai-model/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_ai_dir_id, 'C', '场景与模型', 'el-icon-Operation', 100, 'app.ecom_design.ai_scene_assignment/lists', 'ecom-design-ai-scene-assignment', 'app/ecom_design/ai-scene-assignment/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'M', 'Skill与规则', 'el-icon-Guide', 860, '', 'ecom-design-skill-rules', '', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @ecom_skill_dir_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @ecom_skill_dir_id, 'C', 'Skill 类型', 'el-icon-Menu', 300, 'app.ecom_design.skill_type/lists', 'ecom-design-skill-type', 'app/ecom_design/skill-type/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_skill_dir_id, 'C', 'Skill 管理', 'el-icon-MagicStick', 200, 'app.ecom_design.skill/lists', 'ecom-design-skill', 'app/ecom_design/skill/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_skill_dir_id, 'C', '分析能力', 'el-icon-DataAnalysis', 100, 'app.ecom_design.score_rule/lists', 'ecom-design-score-rule', 'app/ecom_design/score-rule/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'M', '运营任务', 'el-icon-Tickets', 850, '', 'ecom-design-operations', '', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @ecom_operations_dir_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @ecom_operations_dir_id, 'C', '图片任务', 'el-icon-Picture', 300, 'app.ecom_design.generation_image/lists', 'ecom-design-generation-image', 'app/ecom_design/generation-image/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_operations_dir_id, 'C', '视频任务', 'el-icon-VideoPlay', 200, 'app.ecom_design.generation_video/lists', 'ecom-design-generation-video', 'app/ecom_design/generation-video/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_operations_dir_id, 'C', '分析任务', 'el-icon-DataAnalysis', 100, 'app.ecom_design.analysis_task/lists', 'ecom-design-analysis-task', 'app/ecom_design/analysis-task/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'M', '用户管理', 'el-icon-User', 825, '', 'ecom-design-user-management', '', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @ecom_user_dir_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @ecom_user_dir_id, 'C', '用户账户', 'el-icon-UserFilled', 500, 'app.ecom_design.user/lists', 'ecom-design-user', 'app/ecom_design/user/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_user_dir_id, 'C', '积分流水', 'el-icon-Coin', 400, 'app.ecom_design.credit_log/lists', 'ecom-design-credit-log', 'app/ecom_design/credit-log/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, 0, 'M', '套餐管理', 'el-icon-Goods', 815, '', 'ecom-design-package-management', '', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());
SET @ecom_package_dir_id = LAST_INSERT_ID();

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @ecom_package_dir_id, 'C', '套餐列表', 'el-icon-Goods', 300, 'app.ecom_design.package/lists', 'ecom-design-package', 'app/ecom_design/user-package/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_package_dir_id, 'C', '套餐订单', 'el-icon-Document', 200, 'app.ecom_design.package_order/lists', 'ecom-design-package-order', 'app/ecom_design/package-order/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @ecom_package_dir_id, 'C', '卡密管理', 'el-icon-Ticket', 100, 'app.ecom_design.card_code/lists', 'ecom-design-card-code', 'app/ecom_design/card-code/index', '', '', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

-- 挂载到框架基础目录“装修管理”，不复制基础父菜单。
SET @framework_decoration_menu_id = (
  SELECT `id` FROM `__PREFIX__tenant_system_menu`
  WHERE `tenant_id` = 0 AND `type` = 'M'
    AND (`paths` IN ('decoration', '/decoration') OR (`name` = '装修管理' AND `pid` = 0))
  ORDER BY (`paths` IN ('decoration', '/decoration')) DESC, `id` ASC
  LIMIT 1
);

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @framework_decoration_menu_id, 'C', 'PC端', 'el-icon-Monitor', 700, 'decorate.pc/detail', 'pc', 'app/ecom_design/pc-decoration/index', '', '{"app_code":"ecom_design","type":20,"terminal":"pc"}', 1, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE @framework_decoration_menu_id IS NOT NULL;
SET @pc_decorate_menu_id = (
  SELECT `id` FROM `__PREFIX__tenant_system_menu`
  WHERE `tenant_id` = 0
    AND `component` = 'app/ecom_design/pc-decoration/index'
    AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`params`, ''), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), '') LIKE '%"app_code":"ecom_design"%'
  LIMIT 1
);

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @pc_decorate_menu_id, 'A', 'PC首页保存并生效', '', 1, 'decorate.pc/edit', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE @pc_decorate_menu_id IS NOT NULL;

SET @platform_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/platform/index' LIMIT 1);
SET @language_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/language/index' LIMIT 1);
SET @video_style_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/video-style/index' LIMIT 1);
SET @analysis_watermark_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/analysis-watermark/index' LIMIT 1);
SET @email_config_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/email-config/index' LIMIT 1);
SET @showcase_case_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/showcase-case/index' LIMIT 1);
SET @pc_category_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/pc-category/index' LIMIT 1);
SET @material_type_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/material-type/index' LIMIT 1);
SET @ai_interface_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/ai-interface/index' LIMIT 1);
SET @ai_model_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/ai-model/index' LIMIT 1);
SET @ai_scene_assignment_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/ai-scene-assignment/index' LIMIT 1);
SET @skill_type_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/skill-type/index' LIMIT 1);
SET @skill_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/skill/index' LIMIT 1);
SET @score_rule_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/score-rule/index' LIMIT 1);
SET @generation_image_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/generation-image/index' LIMIT 1);
SET @generation_video_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/generation-video/index' LIMIT 1);
SET @analysis_task_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/analysis-task/index' LIMIT 1);
SET @user_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/user/index' LIMIT 1);
SET @package_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/user-package/index' LIMIT 1);
SET @package_order_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/package-order/index' LIMIT 1);
SET @card_code_menu_id = (SELECT `id` FROM `__PREFIX__tenant_system_menu` WHERE `tenant_id` = 0 AND `component` = 'app/ecom_design/card-code/index' LIMIT 1);

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, menus.menu_id, 'A', CONCAT(menus.name, actions.name), '', actions.sort, CONCAT(menus.perms_prefix, '/', actions.code), '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT @platform_menu_id AS menu_id, '电商平台' AS name, 'app.ecom_design.platform' AS perms_prefix UNION ALL
    SELECT @language_menu_id, '语言配置', 'app.ecom_design.language' UNION ALL
    SELECT @video_style_menu_id, '视觉风格', 'app.ecom_design.video_style' UNION ALL
    SELECT @showcase_case_menu_id, '精选案例', 'app.ecom_design.showcase_case' UNION ALL
    SELECT @pc_category_menu_id, '类目导航', 'app.ecom_design.pc_category' UNION ALL
    SELECT @ai_interface_menu_id, 'AI 接口', 'app.ecom_design.ai_interface' UNION ALL
    SELECT @ai_model_menu_id, '模型能力', 'app.ecom_design.ai_model' UNION ALL
    SELECT @ai_scene_assignment_menu_id, '场景与模型', 'app.ecom_design.ai_scene_assignment' UNION ALL
    SELECT @skill_type_menu_id, 'Skill 类型', 'app.ecom_design.skill_type' UNION ALL
    SELECT @skill_menu_id, 'Skill 管理', 'app.ecom_design.skill' UNION ALL
    SELECT @score_rule_menu_id, '分析能力', 'app.ecom_design.score_rule' UNION ALL
    SELECT @package_menu_id, '套餐列表', 'app.ecom_design.package'
) AS menus
JOIN (
    SELECT 'add' AS code, '新增' AS name, 1 AS sort UNION ALL
    SELECT 'edit', '编辑', 2 UNION ALL
    SELECT 'delete', '删除', 3 UNION ALL
    SELECT 'detail', '详情', 4 UNION ALL
    SELECT 'status', '状态', 5 UNION ALL
    SELECT 'options', '选项', 6
) AS actions;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @ai_interface_menu_id, 'A', 'AI 接口运行环境', '', 7, 'app.ecom_design.ai_interface/config', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE @ai_interface_menu_id IS NOT NULL;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @ai_interface_menu_id, 'A', 'AI 接口运营模式保存', '', 8, 'app.ecom_design.ai_interface/operationRegionSave', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE @ai_interface_menu_id IS NOT NULL;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @ai_interface_menu_id, 'A', 'AI 接口凭据查看', '', 9, 'app.ecom_design.ai_interface/view_credential', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE @ai_interface_menu_id IS NOT NULL;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @email_config_menu_id, 'A', actions.`name`, '', actions.`sort`, actions.`perms`, '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT '邮箱配置查看' AS `name`, 0 AS `sort`, 'app.ecom_design.email_config/detail' AS `perms` UNION ALL
    SELECT '邮箱配置保存', 1, 'app.ecom_design.email_config/save' UNION ALL
    SELECT 'SMTP密码查看', 2, 'app.ecom_design.email_config/view_secret'
) AS actions
WHERE @email_config_menu_id IS NOT NULL;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @analysis_watermark_menu_id, 'A', actions.`name`, '', actions.`sort`, actions.`perms`, '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT '分析报告水印查看' AS `name`, 0 AS `sort`, 'app.ecom_design.analysis_watermark/detail' AS `perms` UNION ALL
    SELECT '分析报告水印保存', 1, 'app.ecom_design.analysis_watermark/save'
) AS actions
WHERE @analysis_watermark_menu_id IS NOT NULL;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @material_type_menu_id, 'A', '工具启用或停用', '', 1, 'app.ecom_design.material_type/status', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM DUAL
WHERE @material_type_menu_id IS NOT NULL;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`) VALUES
(0, @package_order_menu_id, 'A', '套餐订单列表', '', 0, 'app.ecom_design.package_order/lists', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @package_order_menu_id, 'A', '套餐订单详情', '', 1, 'app.ecom_design.package_order/detail', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @card_code_menu_id, 'A', '卡密管理列表', '', 0, 'app.ecom_design.card_code/lists', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @card_code_menu_id, 'A', '卡密批量生成', '', 1, 'app.ecom_design.card_code/generate', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @card_code_menu_id, 'A', '卡密导出复制', '', 2, 'app.ecom_design.card_code/export', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @card_code_menu_id, 'A', '卡密作废', '', 3, 'app.ecom_design.card_code/disable', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()),
(0, @card_code_menu_id, 'A', '卡密删除', '', 4, 'app.ecom_design.card_code/delete', '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP());

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, menus.menu_id, 'A', CONCAT(menus.name, actions.name), '', actions.sort, CONCAT(menus.perms_prefix, '/', actions.code), '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT @generation_image_menu_id AS menu_id, '图片任务' AS name, 'app.ecom_design.generation_image' AS perms_prefix UNION ALL
    SELECT @generation_video_menu_id, '视频任务', 'app.ecom_design.generation_video'
) AS menus
JOIN (
    SELECT 'lists' AS code, '列表' AS name, 0 AS sort UNION ALL
    SELECT 'detail', '详情', 4 UNION ALL
    SELECT 'delete', '删除', 3
) AS actions;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @user_menu_id, 'A', CONCAT('用户账户', actions.name), '', actions.sort, CONCAT('app.ecom_design.user/', actions.code), '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT 'add' AS code, '创建' AS name, 1 AS sort UNION ALL
    SELECT 'edit', '编辑', 2 UNION ALL
    SELECT 'delete', '删除', 3 UNION ALL
    SELECT 'detail', '详情', 4 UNION ALL
    SELECT 'save_package', '调整套餐', 5 UNION ALL
    SELECT 'save_quota', '调整额度', 6 UNION ALL
    SELECT 'grant_credit', '发放积分', 7 UNION ALL
    SELECT 'adjust_credit', '自定义调整积分', 8 UNION ALL
    SELECT 'save_balance', '调整余额', 9
) AS actions;

INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, @analysis_task_menu_id, 'A', CONCAT('分析任务', actions.name), '', actions.sort, CONCAT('app.ecom_design.analysis_task/', actions.code), '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT 'lists' AS code, '列表' AS name, 0 AS sort UNION ALL
    SELECT 'detail', '详情', 4 UNION ALL
    SELECT 'delete', '删除', 3
) AS actions;

-- 页面运行所需的跨资源只读选项权限；挂在实际消费页面下，普通角色可按最小权限授权。
INSERT INTO `__PREFIX__tenant_system_menu` (`tenant_id`, `pid`, `type`, `name`, `icon`, `sort`, `perms`, `paths`, `component`, `selected`, `params`, `is_show`, `is_cache`, `is_disable`, `create_time`, `update_time`)
SELECT 0, dependencies.`menu_id`, 'A', dependencies.`name`, '', dependencies.`sort`, dependencies.`perms`, '', '', '', '', 0, 0, 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
FROM (
    SELECT @ai_model_menu_id AS `menu_id`, '读取接口选项' AS `name`, 20 AS `sort`, 'app.ecom_design.ai_interface/options' AS `perms` UNION ALL
    SELECT @ai_scene_assignment_menu_id, '读取模型选项', 20, 'app.ecom_design.ai_model/options' UNION ALL
    SELECT @ai_scene_assignment_menu_id, '读取规格选项', 21, 'app.ecom_design.spec/options' UNION ALL
    SELECT @card_code_menu_id, '读取套餐选项', 20, 'app.ecom_design.package/options' UNION ALL
    SELECT @pc_category_menu_id, '读取行业选项', 20, 'app.ecom_design.industry/options' UNION ALL
    SELECT @pc_category_menu_id, '读取画面模块选项', 21, 'app.ecom_design.detail_segment/options' UNION ALL
    SELECT @score_rule_menu_id, '读取平台选项', 20, 'app.ecom_design.platform/options' UNION ALL
    SELECT @score_rule_menu_id, '读取行业选项', 21, 'app.ecom_design.industry/options' UNION ALL
    SELECT @score_rule_menu_id, '读取模型选项', 22, 'app.ecom_design.ai_model/options' UNION ALL
    SELECT @showcase_case_menu_id, '读取平台选项', 20, 'app.ecom_design.platform/options' UNION ALL
    SELECT @showcase_case_menu_id, '读取类目选项', 21, 'app.ecom_design.pc_category/options' UNION ALL
    SELECT @skill_menu_id, '读取 Skill 类型选项', 20, 'app.ecom_design.skill_type/options' UNION ALL
    SELECT @skill_menu_id, '读取生成类型选项', 21, 'app.ecom_design.material_type/options' UNION ALL
    SELECT @user_menu_id, '读取套餐选项', 20, 'app.ecom_design.package/options' UNION ALL
    SELECT @video_style_menu_id, '读取平台选项', 20, 'app.ecom_design.platform/options' UNION ALL
    SELECT @pc_decorate_menu_id, '读取类目选项', 20, 'app.ecom_design.pc_category/options' UNION ALL
    SELECT @pc_decorate_menu_id, '读取平台选项', 21, 'app.ecom_design.platform/options' UNION ALL
    SELECT @pc_decorate_menu_id, '读取生成类型选项', 22, 'app.ecom_design.material_type/options'
) AS dependencies
WHERE dependencies.`menu_id` IS NOT NULL;

INSERT IGNORE INTO `__PREFIX__app_menu` (`app_id`, `menu_id`)
SELECT @ecom_design_app_id, scoped_menu.`id`
FROM `__PREFIX__tenant_system_menu` AS scoped_menu
LEFT JOIN `__PREFIX__tenant_system_menu` AS parent_menu
  ON parent_menu.`id` = scoped_menu.`pid`
 AND parent_menu.`tenant_id` = 0
WHERE scoped_menu.`tenant_id` = 0
  AND (
    scoped_menu.`perms` LIKE 'app.ecom_design%'
    OR scoped_menu.`component` LIKE 'app/ecom_design/%'
    OR scoped_menu.`paths` LIKE '/ecom-design%'
    OR scoped_menu.`paths` LIKE 'ecom-design%'
    OR (
      scoped_menu.`component` IN ('decoration/pc/index', 'app/ecom_design/pc-decoration/index')
      AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(scoped_menu.`params`, ''), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), '') LIKE '%"app_code":"ecom_design"%'
    )
    OR (
      scoped_menu.`perms` LIKE 'decorate.pc%'
      AND parent_menu.`component` IN ('decoration/pc/index', 'app/ecom_design/pc-decoration/index')
      AND REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(parent_menu.`params`, ''), ' ', ''), CHAR(9), ''), CHAR(10), ''), CHAR(13), '') LIKE '%"app_code":"ecom_design"%'
    )
  );
