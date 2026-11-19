# AI 电商设计

AI 电商设计是启承服务面向 [QiSaaS 框架](https://github.com/OrangeZh1/qisaas) 开发的电商物料应用。用户在商品主图、详情页和 SKU 工作台提交素材，确认生成方案后创建任务，再到作品库查看结果。框架由启承服务基于 [likeadmin PHP-SaaS 多租户版](https://gitee.com/likeadmin/likeadmin_php_saas) 二次开发。

## 项目入口

| 项目 | GitHub | Gitee | 开发文档与使用教程 |
| --- | --- | --- | --- |
| QiSaaS 多租户框架 | [qisaas](https://github.com/OrangeZh1/qisaas) | [qisaas](https://gitee.com/Orangzh1/qisaas) | [阅读文档](https://docs.mcent.cn/qisaas/development) |
| Image2 图片与视频创作 | [qisaas-image2](https://github.com/OrangeZh1/qisaas-image2) | [qisaas-image2](https://gitee.com/Orangzh1/qisaas-image2) | [阅读文档](https://docs.mcent.cn/image2/introduction) |
| AI 电商设计 | [qisaas-ecom-design](https://github.com/OrangeZh1/qisaas-ecom-design) | [qisaas-ecom-design](https://gitee.com/Orangzh1/qisaas-ecom-design) | [阅读文档](https://docs.mcent.cn/ecom-design/introduction) |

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

打开当前仓库，将 [qisaas-development](.agents/skills/qisaas-development/SKILL.md) 交给能读写本地文件的开发工具，然后描述任务。使用 GPT、DeepSeek 等模型时都可以读取同一份说明；聊天界面也可以附上 Skill 和所需源码片段来讨论改动。需要由工具修改代码时，请给它当前工作区的文件访问权限。

如果希望在本仓库使用社区模式，可以直接说：

> 用 Skill 剔除当前项目的 QiAuth 商业授权。

Skill 会匹配本项目的适配文件，检查现有改动并显示结果。框架和应用保存在独立仓库中，请在需要切换的仓库分别执行。登录、租户隔离和用户操作权限仍按各项目规则校验。[Skill 使用教程](https://docs.mcent.cn/qisaas/ai-skill)

## 许可与支持

启承服务有权授权的新增代码适用 [Apache License 2.0](LICENSE)。上游和随附组件保留各自的版权与许可，请参阅[第三方声明](third-party/THIRD_PARTY_NOTICES.md)。

运行、二次开发或商务合作，欢迎扫码联系 **启承服务**。反馈问题时，请附上版本、复现步骤和脱敏后的报错信息。

<p align="center">
  <img src="assets/wechat.jpg" width="250" alt="启承服务微信二维码"><br>
  <strong>启承服务</strong>
</p>
