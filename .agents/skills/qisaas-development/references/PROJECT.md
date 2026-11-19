# AI E-commerce Design application development

Paths below start at the e-commerce application repository root. The module code is `ecom_design`. Its install manifest and SQL live under `app/ecom_design/`; its PHP implementation lives under `server/app/`. The tenant admin screens live in `tenant/ecom_design/`.

| Change | First files to open |
| --- | --- |
| Product-image workspace | `pc/src/views/studio/ImageStudioView.vue` selects the material types. `pc/src/components/studio/GenerationStudio.vue` builds the form and request. |
| Quote and create a task | `pc/src/services/ecomDesign.ts`, `server/app/api/controller/app/ecom_design/GenerationController.php` and `server/app/api/logic/app/ecom_design/AppDataLogic.php` |
| Resolve model, scene and billing | `server/app/ecom_design/service/SkillResolverService.php`, `server/app/ecom_design/service/TaskBillingService.php` and `server/app/ecom_design/service/EntitlementService.php` |
| Execute a task and read its result | `server/app/ecom_design/command/AiWorker.php` and `server/app/api/controller/app/ecom_design/TaskController.php` |

## Worked change — optional camera angle for a product hero image

The simple product-image workspace uses `simpleMainImage` inside the shared studio. Add an optional angle control under that condition. Build one effective prompt when assembling the existing payload and pass that payload through both `previewGeneration(payload)` and `createGenerationTask(payload, auth.token)`.

```ts
const angle = simpleMainImage.value ? selectedAngle.value.trim() : '';
const effectivePrompt = [prompt.value.trim(), angle ? `Camera angle: ${angle}` : '']
  .filter(Boolean)
  .join('\n');
```

Here `selectedAngle` is the new form state. With the input `White ceramic cup` and the selection `top-down`, the existing `prompt` field carries `White ceramic cup\nCamera angle: top-down`. Leaving the selection empty preserves the previous payload. Scope or reset the selection when switching to another workspace.

`POST /api/app.ecom_design.generation/preview` validates the current scene and returns fields such as `interface_ready`, `billing_unit`, `unit_credits` and `estimated_credits`. `POST /api/app.ecom_design.generation/create` uses the logged-in user and can reserve package quota or credits. Read `task_id` and `task_no` from its response. Fetch a saved generation with `GET /api/app.ecom_design.task/detail?type=generation&id=<task_id>`, retaining the same tenant context and session.

## Boundaries and checks

- `AppDataLogic::checkAccess()` checks that the tenant exists and has access to the enabled application. Application access, the user's task ownership and billing quota are distinct checks. Here `EntitlementService` manages customer package limits and concurrent tasks.
- Persisting a new searchable value requires both a fresh-install definition and an upgrade path in `app/ecom_design/database/`. The install flow applies `menu.sql` before `install.sql` because menu setup registers the app. For the prompt-only change above, the existing task snapshot carries the effective prompt.
- From `pc/`, run `npm run test:generation-inputs`, `npm run test:generation-billing` and `npm run type-check`. Verify that preview and create receive identical generation parameters, an existing client's payload still works, and the SKU and video flows keep their own prompts. For a worker or billing change, inspect `server/tests/ecom_design/BillingConcurrencyModeContractTest.php` and `CallbackStateMachineTest.php` in that same directory.
