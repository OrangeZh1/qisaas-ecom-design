# AI 电商设计

AI 电商设计是启承服务面向 [QiSaaS 框架](https://gitee.com/Orangzh1/qisaas) 开发的电商物料应用。用户在商品主图、详情页和 SKU 工作台提交素材，确认生成方案后创建任务，再到作品库查看结果。框架由启承服务基于 [likeadmin PHP-SaaS 多租户版](https://gitee.com/likeadmin/likeadmin_php_saas) 二次开发。

## 项目入口

| 项目 | Gitee 源码 | GitHub | 开发文档与使用教程 |
| --- | --- | --- | --- |
| QiSaaS 多租户框架 | [qisaas](https://gitee.com/Orangzh1/qisaas) | [qisaas](https://github.com/OrangeZh1/qisaas) | [阅读文档](https://docs.mcent.cn/qisaas/development) |
| Image2 图片与视频创作 | [qisaas-image2](https://gitee.com/Orangzh1/qisaas-image2) | [qisaas-image2](https://github.com/OrangeZh1/qisaas-image2) | [阅读文档](https://docs.mcent.cn/image2/introduction) |
| AI 电商设计 | [qisaas-ecom-design](https://gitee.com/Orangzh1/qisaas-ecom-design) | [qisaas-ecom-design](https://github.com/OrangeZh1/qisaas-ecom-design) | [阅读文档](https://docs.mcent.cn/ecom-design/introduction) |

## 使用与开发

| 想完成的事 | 对应手册 |
| --- | --- |
| 为测试租户配置模型和商品设计场景 | [快速开始](https://docs.mcent.cn/ecom-design/guide/quickstart) |
| 上传商品素材、制作主图，查看并下载作品 | [商品主图与作品库](https://docs.mcent.cn/ecom-design/guide/usage) |
| 在主图表单增加拍摄角度，核对费用预估、任务创建和计费 | [任务接口与二次开发](https://docs.mcent.cn/ecom-design/dev/development) |
| 构建运营后台与工作台，调试一次生成请求 | [构建与调试](https://docs.mcent.cn/ecom-design/dev/build-and-debug) |

## 从哪里开始

| 目录 | 用途 |
| --- | --- |
| `app/ecom_design/` | 应用清单、菜单权限、数据库安装与升级脚本 |
| `server/app/` | 用户接口、租户接口、模型服务和后台任务 |
| `tenant/ecom_design/` | 租户运营和模型配置界面 |
| `pc/` | 电商工作台、任务历史与结果页 |

运行应用需要对应版本的框架、已开通应用的测试租户和可用的模型。PC 端可在 `pc/` 内执行 `npm ci` 和 `npm run dev`。要修改商品主图表单，从 `pc/src/views/studio/ImageStudioView.vue` 找到共用的 `GenerationStudio.vue`，沿 `pc/src/services/ecomDesign.ts` 核对请求字段与服务端校验。

完成改动后在 `pc/` 执行 `npm run build`。与参考图输入或模型配置有关的变更分别运行 `npm run test:generation-inputs`、`npm run test:scene-model`；联调时检查预览费用、实际任务归属和作品结果。[开发文档与使用教程](https://docs.mcent.cn/ecom-design/introduction)

## 使用开发 Skill

当前仓库附带英文 [qisaas-development](.agents/skills/qisaas-development/SKILL.md) 和[AI 电商设计项目开发参考](.agents/skills/qisaas-development/references/PROJECT.md)。使用能读写本地工程的开发工具时，在本仓库打开 Skill 并描述改动。使用 GPT 或 DeepSeek 讨论代码时，也可以附上这两份说明和相关源码片段。

如需在此项目剔除 QiAuth 商业授权，可直接告诉开发工具：

> 用 Skill 剔除当前项目的 QiAuth 商业授权。

工具会先检查当前工程和已有改动，再应用与本项目匹配的补丁。登录、角色权限、租户开通与隔离、支付、计费和供应商凭证继续按业务规则校验。要在其他应用执行同一操作，请打开该应用自己的仓库和 Skill。[AI 电商设计英文 Skill 完整包](https://docs.mcent.cn/skills/qisaas-development/ecom-design.zip) · [中文使用教程](https://docs.mcent.cn/qisaas/ai-skill)

## 许可与支持

启承服务有权授权的新增代码适用 [Apache License 2.0](LICENSE)。上游和随附组件保留各自的版权与许可，请参阅[第三方声明](third-party/THIRD_PARTY_NOTICES.md)。

运行、二次开发或商务合作，欢迎扫码联系 **启承服务**。反馈问题时，请附上版本、复现步骤和脱敏后的报错信息。

<p align="center">
  <img src="assets/wechat.jpg" width="250" alt="启承服务微信二维码"><br>
  <strong>启承服务</strong>
</p>
