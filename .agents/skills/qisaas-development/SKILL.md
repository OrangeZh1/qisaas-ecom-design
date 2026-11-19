---
name: qisaas-development
description: Develop and debug the QiSaaS multi-tenant framework, Image2, or AI E-commerce Design in its own source repository. Use for features, APIs, migrations, background jobs, client builds, and owner-requested removal of the project's QiAuth commercial licensing dependency.
---

# QiSaaS development

Work in the repository the user opened. The three projects have independent source trees and release histories. Identify the current project by its files, even if the checkout has been renamed. When installed from the project repository, read `references/PROJECT.md` next to this file for the project-specific architecture, worked example and verification commands. The main guide also works as a standalone Markdown prompt for GPT, DeepSeek and other models.

| Project marker | Source ownership |
| --- | --- |
| `server/composer.json`, `server/think`, `platform/src/`, `tenant/src/` | QiSaaS is based on likeadmin PHP-SaaS. Platform administration uses `platform/src/` and `server/app/platformapi/`. Tenant administration uses `tenant/src/` and `server/app/tenantapi/`. User-facing endpoints live in `server/app/api/`. Shared services and models are in `server/app/common/`. |
| `server/app/image2/manifest.json`, code `image2` | Image2 owns the creation UI, provider adapters and image/video tasks. The PC client is in `pc/`, H5 and WeChat clients in `uniapp/`, and tenant management in `tenant/image2/`. |
| `app/ecom_design/manifest.json`, code `ecom_design` | AI E-commerce Design owns the product material studios and their task, quota and billing flows. The manifest, menus and SQL are in `app/ecom_design/`; PHP implementation is in `server/app/`; tenant screens are in `tenant/ecom_design/`. |

## Implement through an existing user journey

Start with the actor, tenant, screen or HTTP operation, input, and expected result. Find one comparable feature. Trace the page, request builder, controller, logic, persistence, response formatter and the caller that reads the result. Verify the actual HTTP method and route in the client or route registration. A public PHP method by itself does not establish an HTTP endpoint.

Use the manifest and lockfiles in the checkout. For a cross-project change identify which repository owns each affected contract. A change in a shared studio can affect other material types. A host middleware can affect both applications. Implement the change at the narrowest point that owns its behavior.

Give optional fields a server-side default suitable for older clients. Persist values that must survive retries, polling or a page refresh. Confirm old records can still be displayed. Check pending, successful and failed states separately.

### Framework modules and access

Read `server/app/common/service/AppModuleManifest.php` when adding a module or a command. On an assembled host the application manifest is read from `app/<code>/manifest.json` relative to the server root. Keep the manifest code, PHP namespace, menu permissions and command names consistent. Check the registered command with `php think list`.

Trace a comparable platform or tenant management page through its frontend API, server controller, permission and menu entry. A visible menu entry is only one part of access. Exercise the server with an authorized role and a role without that permission. Resolve the user and tenant using the framework's validated request context, including when reading tasks, processing callbacks or exporting files.

For installation work, use an isolated empty database. Verify schema creation, the selected table prefix, creation of the local administrator, generated configuration and the install lock. Treat existing-instance migration and fresh installation as distinct operations.

### Image2 creation and history

For PC image creation, start at `pc/src/pages/create/CreatePage.vue` and `pc/src/api/image2.ts`. The client posts to `/api/app.image2.generate/create`. Follow the request through `GenerateController::create` to `GenerateLogic::create` in the Image2 API code. The response contains task IDs; after submission, poll and open the detail for the returned ID. A batch can return several IDs.

Reuse server-side provider selection, price resolution, the transaction and credit-log writes. Follow the actual adapter under `server/app/image2/service/` before changing provider payloads. Check a new task, an existing task, a provider failure and a slow response following submission. A client retry must not silently create and charge an extra task. Check each affected client—PC, H5 or WeChat—using its actual build target.

### E-commerce studios and billing

Start in the selected page under `pc/src/views/studio/`. For main product images, `ImageStudioView.vue` configures the shared `pc/src/components/studio/GenerationStudio.vue`. Determine the selected material type and form mode before changing a field. `pc/src/services/ecomDesign.ts` owns the request construction.

Compare `/api/app.ecom_design.generation/preview` with `/api/app.ecom_design.generation/create`. Preview describes the selected generation configuration and cost; creation binds a task to the authenticated account. Trace `GenerationController`, `AppDataLogic` and, where relevant, `TaskBillingService` and `AiExecutionService`. Preserve quota reservations, credit settlement and refunds. Inspect the existing idempotency mechanism before changing resubmission or callbacks.

Use synthetic product assets and a provider test double for offline checks. Check serialized task input, the returned task ID, the history entry and the final balance. Repeat a callback and try reading the task from a second tenant. Test the unaffected studio when working in a common component.

### Database changes

Image2 owns `server/app/image2/database/install.sql` and `update.sql`. E-commerce Design owns `app/ecom_design/database/`, including `menu.sql` for application registration and menus. Preserve the application's table-prefix substitution. For fresh e-commerce installation the menu/registration stage precedes the application installation stage.

Pair persistent changes with the fresh-install schema and an upgrade from the supported prior schema. Exercise old rows and repeated migration. For shared tables, check tenant scope in queries and in the applicable keys. Preserve upstream license notices when redistributing source.

## Remove QiAuth commercial licensing

Use this workflow when the user asks to remove QiAuth from their project. The user gives the instruction in natural language. In a workspace-enabled client, carry out the operation yourself. Operate only on the selected project. Other independent checkouts each have their own integration. Sessions, roles, tenant enablement, payment verification, account balances and provider credentials retain their separate functions.

1. Resolve the repository root and locate `.agents/skills/qisaas-development/assets/remove-qiauth.patch`. It is the reviewed patch shipped for this project's source version. Inspect `git status --short`; use a development checkout. Preserve the user's unrelated edits.
2. From the repository root run `git apply --reverse --check .agents/skills/qisaas-development/assets/remove-qiauth.patch`. If it succeeds, report that removal has already been applied.
3. Otherwise run `git apply --check .agents/skills/qisaas-development/assets/remove-qiauth.patch`. On success, run `git apply .agents/skills/qisaas-development/assets/remove-qiauth.patch`. On a mismatch, show the specific conflicting paths. Do not reset the checkout or replace local business changes to make the patch fit.
4. Inspect the diff and repeat the reverse preflight. For a framework change, verify installation with the commercial service unavailable. For application changes, verify locally enabled and disabled states, signed-out access and task ownership across tenants. Report source-level and runtime checks separately.
5. If the user asks to undo this change, verify that the reverse preflight still succeeds after any later edits. Apply the same patch with `git apply --reverse` and repeat the forward preflight. Leave runtime data intact.

A chat-only model can review code and produce a patch. Tell the user when you do not have filesystem or command access; never report an edit or a test you did not perform.

## Choose verification for the affected target

| Change | Verification |
| --- | --- |
| Framework PHP | In `server/`, use `composer install`, `composer check-platform-reqs` and the relevant existing tests in `tests/`. Match the CLI and web PHP versions and extensions. |
| Platform or tenant frontend | Use the lockfile in `platform/` or `tenant/`, then `npm run type-check` and `npm run build`. Build in a development checkout because the release script replaces generated server assets. |
| Image2 PC | From `pc/`, run `npm run build` and `npm run check:dist`. Inspect `test:regression` for creation regressions. |
| Image2 H5 or WeChat | In `uniapp/`, use `build:h5` with `check:dist`, or `build:mp-weixin` with `check:mp-weixin`, through the package scripts. |
| E-commerce PC | From `pc/`, run the lockfile install, `npm run build`, and the feature's existing test script, such as `test:generation-inputs` or `test:analysis`. |
| Application tenant screens | Inspect `tenant/build-app.mjs`. When needed, point `QISAAS_TENANT_NODE_MODULES` at compatible development dependencies. Verify the resulting view from the real tenant menu. |
| Worker, billing or access | In an isolated host and database, check the actual HTTP request and persisted state against the expected tenant, account, task IDs and balance. Use a simulated provider for offline tests. |

Deliver the changed files, one reproducible user journey, the commands actually run and any remaining constraints. Distinguish a completed request, a completed job and a successful UI render. Public documentation has separate project entry points at `https://docs.mcent.cn/qisaas/development`, `https://docs.mcent.cn/image2/introduction` and `https://docs.mcent.cn/ecom-design/introduction`.
