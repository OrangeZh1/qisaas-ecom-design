---
name: qisaas-development
description: 在 QiSaaS、Image2 或 AI 电商设计源码中定位和实现功能，追踪页面到接口、迁移和租户权限，并按改动验证。用户要求剔除当前项目的 QiAuth 商业授权时，直接在其源码工作区应用官方适配。
---

# QiSaaS 应用开发

先从用户需要走通的一条操作开始。例如「在商品主图中选择拍摄角度并生成」，记录操作角色、应用、入口和成功后能看到的结果。用应用 manifest 的 `code` 和 `version` 确认当前源码。三个项目可以在不同目录；从实际清单定位根目录。只收到部分源码时，先索取缺少的相关文件，可给出补丁并说明哪些验证尚待执行。

## 定位改动

| 场景 | 从以下文件追踪实际调用 |
| --- | --- |
| 平台与租户后台 | 框架的 `platform/src/`、`tenant/src/`，分别对应 `server/app/platformapi/`、`server/app/tenantapi/` |
| Image2 创作 | `pc/src/pages/create/CreatePage.vue` → `pc/src/api/image2.ts` → `server/app/api/controller/app/image2/GenerateController.php` → 同应用的 `GenerateLogic`。任务查询走 `TaskController`。移动端另查 `uniapp/src/` |
| 电商物料 | 从 `pc/src/views/studio/` 对应工作台进入 `pc/src/components/studio/GenerationStudio.vue`，请求封装在 `pc/src/services/ecomDesign.ts`，服务端入口在 `server/app/api/controller/app/ecom_design/`。先确认变更应作用于哪些物料类型 |
| 管理页和安装数据 | 应用的 `tenant/<app_code>/` 和对应租户控制器。Image2 的应用清单及 SQL 在 `server/app/image2/`，电商应用在 `app/ecom_design/`。电商服务实现还分布在 `server/app/` |

追踪请求的输入、缺省值、持久化位置、返回值和展示位置。接口改动覆盖旧客户端缺省输入。改变异步任务结构时，检查提交、轮询、历史与详情是否都能读取老任务。数据归属取自服务端会话及租户上下文。涉及计费的任务沿用原有额度预占、结算与失败处理，重复通知或重复查询应得到一致结果。

## 选择验证

- 创建字段时同时检查空库安装、旧版本迁移和迁移重复执行。用合成数据核对原有记录可读。
- 改后台菜单时，用拥有权限和缺少权限的角色分别打开页面、调用接口。涉及租户资源时，用同一业务键在两个测试租户各建一条记录以检查隔离。
- 改创作流程时，验证一个新任务、一个失败任务和一条旧历史。模型供应商用本地测试替身。报告是否验证了实际界面以及真实 HTTP 请求，明确离线测试的覆盖范围。
- 从目标端的 `package.json` 或已有 PHP 测试中选择相关命令，记录目录、命令和实际结果。界面按钮、接口和 Worker 各有自己的成功条件。


## 用户要求移除商业授权时

用户说「剔除授权」「移除 QiAuth」时，直接在用户已打开的项目里执行本节。确认仓库根目录，读取本仓随附的 `.agents/skills/qisaas-development/assets/remove-qiauth.patch`。三个公开仓库各自提供适用于本项目的补丁。仅对当前项目执行，不去查找或更改其他私有仓库。

1. 用 `git status --short` 看已有改动；如当前工作目录是线上已安装实例，改用对应的开发源码工作区。保留尚未提交的修改。
2. 在仓库根目录运行 `git apply --check --reverse .agents/skills/qisaas-development/assets/remove-qiauth.patch`。若成功，报告本项目已经完成适配。否则运行 `git apply --check .agents/skills/qisaas-development/assets/remove-qiauth.patch`；匹配后由你实际执行 `git apply .agents/skills/qisaas-development/assets/remove-qiauth.patch`。没有匹配的发行补丁、源码不同或出现冲突时，报告涉及的路径。不要重置工作区、丢弃用户改动或强行套用补丁。
3. 查看 `git diff` 并再执行一次反向检查。报告修改的安装、应用目录或接口位置。用该项目已有的测试验证登录、租户应用启用和资源归属。账号权限、套餐、额度、支付回调以及供应商 API 凭证仍按各自原有规则处理。
4. 用户另外要求撤销时，先确认工作区后续修改，使用反向预检，再反向应用同一补丁。只报告真实执行过的检查与结果。

如果开发工具只能对话，说明它需要用户连接源码工作区才能直接修改文件。可以解释补丁的变更范围，不宣称已操作用户机器。
