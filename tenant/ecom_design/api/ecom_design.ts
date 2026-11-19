import request from '@/utils/request'

const base = '/app.ecom_design'

export function dashboardSummary() {
    return request.get({ url: `${base}.dashboard/summary` })
}

export function emailConfigDetail() {
    return request.get({ url: `${base}.email_config/detail` })
}
export function emailConfigSave(params: any) {
    return request.post({ url: `${base}.email_config/save`, params })
}
export function emailConfigViewSecret() {
    return request.post({ url: `${base}.email_config/view_secret` })
}

export function analysisWatermarkDetail() {
    return request.get({ url: `${base}.analysis_watermark/detail` })
}
export function analysisWatermarkSave(params: any) {
    return request.post({ url: `${base}.analysis_watermark/save`, params })
}

export function userLists(params: any) {
    return request.get({ url: `${base}.user/lists`, params })
}
export function userDetail(params: any) {
    return request.get({ url: `${base}.user/detail`, params })
}
export function userAdd(params: any) {
    return request.post({ url: `${base}.user/add`, params })
}
export function userEdit(params: any) {
    return request.post({ url: `${base}.user/edit`, params })
}
export function userDelete(params: any) {
    return request.post({ url: `${base}.user/delete`, params })
}
export function userSavePackage(params: any) {
    return request.post({ url: `${base}.user/save_package`, params })
}
export function userSaveQuota(params: any) {
    return request.post({ url: `${base}.user/save_quota`, params })
}
export function userGrantCredit(params: any) {
    return request.post({ url: `${base}.user/grant_credit`, params })
}
export function userAdjustCredit(params: any) {
    return request.post({ url: `${base}.user/adjust_credit`, params })
}
export function userSaveBalance(params: any) {
    return request.post({ url: `${base}.user/save_balance`, params })
}

export function creditLogLists(params: any) {
    return request.get({ url: `${base}.credit_log/lists`, params })
}

export function packageLists(params: any) {
    return request.get({ url: `${base}.package/lists`, params })
}
export function packageDetail(params: any) {
    return request.get({ url: `${base}.package/detail`, params })
}
export function packageAdd(params: any) {
    return request.post({ url: `${base}.package/add`, params })
}
export function packageEdit(params: any) {
    return request.post({ url: `${base}.package/edit`, params })
}
export function packageDelete(params: any) {
    return request.post({ url: `${base}.package/delete`, params })
}
export function packageStatus(params: any) {
    return request.post({ url: `${base}.package/status`, params })
}
export function packageOptions(params: any) {
    return request.get({ url: `${base}.package/options`, params })
}

export function packageOrderLists(params: any) {
    return request.get({ url: `${base}.package_order/lists`, params })
}
export function packageOrderDetail(params: any) {
    return request.get({ url: `${base}.package_order/detail`, params })
}

export function cardCodeLists(params: any) {
    return request.get({ url: `${base}.card_code/lists`, params })
}
export function cardCodeGenerate(params: any) {
    return request.post({ url: `${base}.card_code/generate`, params })
}
export function cardCodeExport(params: any) {
    return request.get({ url: `${base}.card_code/export`, params })
}
export function cardCodeDisable(params: any) {
    return request.post({ url: `${base}.card_code/disable`, params })
}
export function cardCodeDelete(params: any) {
    return request.post({ url: `${base}.card_code/delete`, params })
}

export function platformLists(params: any) {
    return request.get({ url: `${base}.platform/lists`, params })
}
export function platformAdd(params: any) {
    return request.post({ url: `${base}.platform/add`, params })
}
export function platformEdit(params: any) {
    return request.post({ url: `${base}.platform/edit`, params })
}
export function platformDelete(params: any) {
    return request.post({ url: `${base}.platform/delete`, params })
}
export function platformStatus(params: any) {
    return request.post({ url: `${base}.platform/status`, params })
}

export function languageLists(params: any) {
    return request.get({ url: `${base}.language/lists`, params })
}
export function languageAdd(params: any) {
    return request.post({ url: `${base}.language/add`, params })
}
export function languageEdit(params: any) {
    return request.post({ url: `${base}.language/edit`, params })
}
export function languageDelete(params: any) {
    return request.post({ url: `${base}.language/delete`, params })
}
export function languageStatus(params: any) {
    return request.post({ url: `${base}.language/status`, params })
}
export function languageOptions(params: any) {
    return request.get({ url: `${base}.language/options`, params })
}

export function industryLists(params: any) {
    return request.get({ url: `${base}.industry/lists`, params })
}
export function industryAdd(params: any) {
    return request.post({ url: `${base}.industry/add`, params })
}
export function industryEdit(params: any) {
    return request.post({ url: `${base}.industry/edit`, params })
}
export function industryDelete(params: any) {
    return request.post({ url: `${base}.industry/delete`, params })
}
export function industryStatus(params: any) {
    return request.post({ url: `${base}.industry/status`, params })
}
export function industryOptions(params: any) {
    return request.get({ url: `${base}.industry/options`, params })
}

export function pcCategoryLists(params: any) {
    return request.get({ url: `${base}.pc_category/lists`, params })
}
export function pcCategoryAdd(params: any) {
    return request.post({ url: `${base}.pc_category/add`, params })
}
export function pcCategoryEdit(params: any) {
    return request.post({ url: `${base}.pc_category/edit`, params })
}
export function pcCategoryDelete(params: any) {
    return request.post({ url: `${base}.pc_category/delete`, params })
}
export function pcCategoryStatus(params: any) {
    return request.post({ url: `${base}.pc_category/status`, params })
}
export function pcCategoryOptions(params: any) {
    return request.get({ url: `${base}.pc_category/options`, params })
}

export function materialTypeLists(params: any) {
    return request.get({ url: `${base}.material_type/lists`, params })
}
export function materialTypeAdd(params: any) {
    return request.post({ url: `${base}.material_type/add`, params })
}
export function materialTypeEdit(params: any) {
    return request.post({ url: `${base}.material_type/edit`, params })
}
export function materialTypeDelete(params: any) {
    return request.post({ url: `${base}.material_type/delete`, params })
}
export function materialTypeStatus(params: any) {
    return request.post({ url: `${base}.material_type/status`, params })
}
export function materialTypeOptions(params: any) {
    return request.get({ url: `${base}.material_type/options`, params })
}

export function specLists(params: any) {
    return request.get({ url: `${base}.spec/lists`, params })
}
export function specAdd(params: any) {
    return request.post({ url: `${base}.spec/add`, params })
}
export function specEdit(params: any) {
    return request.post({ url: `${base}.spec/edit`, params })
}
export function specDelete(params: any) {
    return request.post({ url: `${base}.spec/delete`, params })
}
export function specStatus(params: any) {
    return request.post({ url: `${base}.spec/status`, params })
}
export function specOptions(params: any) {
    return request.get({ url: `${base}.spec/options`, params })
}

export function detailSegmentLists(params: any) {
    return request.get({ url: `${base}.detail_segment/lists`, params })
}
export function detailSegmentAdd(params: any) {
    return request.post({ url: `${base}.detail_segment/add`, params })
}
export function detailSegmentEdit(params: any) {
    return request.post({ url: `${base}.detail_segment/edit`, params })
}
export function detailSegmentDelete(params: any) {
    return request.post({ url: `${base}.detail_segment/delete`, params })
}
export function detailSegmentStatus(params: any) {
    return request.post({ url: `${base}.detail_segment/status`, params })
}
export function detailSegmentOptions(params: any) {
    return request.get({ url: `${base}.detail_segment/options`, params })
}

export function sellingPointLists(params: any) {
    return request.get({ url: `${base}.selling_point/lists`, params })
}
export function sellingPointAdd(params: any) {
    return request.post({ url: `${base}.selling_point/add`, params })
}
export function sellingPointEdit(params: any) {
    return request.post({ url: `${base}.selling_point/edit`, params })
}
export function sellingPointDelete(params: any) {
    return request.post({ url: `${base}.selling_point/delete`, params })
}
export function sellingPointStatus(params: any) {
    return request.post({ url: `${base}.selling_point/status`, params })
}

export function videoStyleLists(params: any) {
    return request.get({ url: `${base}.video_style/lists`, params })
}
export function videoStyleAdd(params: any) {
    return request.post({ url: `${base}.video_style/add`, params })
}
export function videoStyleEdit(params: any) {
    return request.post({ url: `${base}.video_style/edit`, params })
}
export function videoStyleDelete(params: any) {
    return request.post({ url: `${base}.video_style/delete`, params })
}
export function videoStyleStatus(params: any) {
    return request.post({ url: `${base}.video_style/status`, params })
}

export function platformOptions(params: any) {
    return request.get({ url: `${base}.platform/options`, params })
}

export function aiInterfaceLists(params: any) {
    return request.get({ url: `${base}.ai_interface/lists`, params })
}
export function aiInterfaceAdd(params: any) {
    return request.post({ url: `${base}.ai_interface/add`, params })
}
export function aiInterfaceEdit(params: any) {
    return request.post({ url: `${base}.ai_interface/edit`, params })
}
export function aiInterfaceDelete(params: any) {
    return request.post({ url: `${base}.ai_interface/delete`, params })
}
export function aiInterfaceStatus(params: any) {
    return request.post({ url: `${base}.ai_interface/status`, params })
}
export function aiInterfaceViewSecret(params: any) {
    return request.post({ url: `${base}.ai_interface/view_secret`, params })
}
export function aiInterfaceViewCredential(params: any) {
    return request.post({ url: `${base}.ai_interface/view_credential`, params })
}
export function aiInterfaceOptions(params: any) {
    return request.get({ url: `${base}.ai_interface/options`, params })
}
export function aiInterfaceConfig() {
    return request.get({ url: `${base}.ai_interface/config` })
}
export function aiInterfaceOperationRegionSave(params: any) {
    return request.post({ url: `${base}.ai_interface/operationRegionSave`, params })
}

export function aiModelLists(params: any) {
    return request.get({ url: `${base}.ai_model/lists`, params })
}
export function aiModelAdd(params: any) {
    return request.post({ url: `${base}.ai_model/add`, params })
}
export function aiModelEdit(params: any) {
    return request.post({ url: `${base}.ai_model/edit`, params })
}
export function aiModelDelete(params: any) {
    return request.post({ url: `${base}.ai_model/delete`, params })
}
export function aiModelStatus(params: any) {
    return request.post({ url: `${base}.ai_model/status`, params })
}
export function aiModelOptions(params: any) {
    return request.get({ url: `${base}.ai_model/options`, params })
}

export function aiSceneAssignmentLists(params: any) {
    return request.get({ url: `${base}.ai_scene_assignment/lists`, params })
}
export function aiSceneAssignmentAdd(params: any) {
    return request.post({ url: `${base}.ai_scene_assignment/add`, params })
}
export function aiSceneAssignmentEdit(params: any) {
    return request.post({ url: `${base}.ai_scene_assignment/edit`, params })
}
export function aiSceneAssignmentDelete(params: any) {
    return request.post({ url: `${base}.ai_scene_assignment/delete`, params })
}
export function aiSceneAssignmentStatus(params: any) {
    return request.post({ url: `${base}.ai_scene_assignment/status`, params })
}

export function skillTypeLists(params: any) {
    return request.get({ url: `${base}.skill_type/lists`, params })
}
export function skillTypeAdd(params: any) {
    return request.post({ url: `${base}.skill_type/add`, params })
}
export function skillTypeEdit(params: any) {
    return request.post({ url: `${base}.skill_type/edit`, params })
}
export function skillTypeDelete(params: any) {
    return request.post({ url: `${base}.skill_type/delete`, params })
}
export function skillTypeStatus(params: any) {
    return request.post({ url: `${base}.skill_type/status`, params })
}
export function skillTypeOptions(params: any) {
    return request.get({ url: `${base}.skill_type/options`, params })
}

export function skillLists(params: any) {
    return request.get({ url: `${base}.skill/lists`, params })
}
export function skillAdd(params: any) {
    return request.post({ url: `${base}.skill/add`, params })
}
export function skillEdit(params: any) {
    return request.post({ url: `${base}.skill/edit`, params })
}
export function skillDelete(params: any) {
    return request.post({ url: `${base}.skill/delete`, params })
}
export function skillStatus(params: any) {
    return request.post({ url: `${base}.skill/status`, params })
}
export function skillOptions(params: any) {
    return request.get({ url: `${base}.skill/options`, params })
}

export function scoreRuleLists(params: any) {
    return request.get({ url: `${base}.score_rule/lists`, params })
}
export function scoreRuleDetail(params: any) {
    return request.get({ url: `${base}.score_rule/detail`, params })
}
export function scoreRuleAdd(params: any) {
    return request.post({ url: `${base}.score_rule/add`, params })
}
export function scoreRuleEdit(params: any) {
    return request.post({ url: `${base}.score_rule/edit`, params })
}
export function scoreRuleDelete(params: any) {
    return request.post({ url: `${base}.score_rule/delete`, params })
}
export function scoreRuleStatus(params: any) {
    return request.post({ url: `${base}.score_rule/status`, params })
}

export function referenceAssetLists(params: any) {
    return request.get({ url: `${base}.reference_asset/lists`, params })
}
export function referenceAssetAdd(params: any) {
    return request.post({ url: `${base}.reference_asset/add`, params })
}
export function referenceAssetEdit(params: any) {
    return request.post({ url: `${base}.reference_asset/edit`, params })
}
export function referenceAssetDelete(params: any) {
    return request.post({ url: `${base}.reference_asset/delete`, params })
}
export function referenceAssetStatus(params: any) {
    return request.post({ url: `${base}.reference_asset/status`, params })
}

export function showcaseCaseLists(params: any) {
    return request.get({ url: `${base}.showcase_case/lists`, params })
}
export function showcaseCaseAdd(params: any) {
    return request.post({ url: `${base}.showcase_case/add`, params })
}
export function showcaseCaseEdit(params: any) {
    return request.post({ url: `${base}.showcase_case/edit`, params })
}
export function showcaseCaseDelete(params: any) {
    return request.post({ url: `${base}.showcase_case/delete`, params })
}
export function showcaseCaseStatus(params: any) {
    return request.post({ url: `${base}.showcase_case/status`, params })
}

export function generationImageLists(params: any) {
    return request.get({ url: `${base}.generation_image/lists`, params })
}
export function generationImageDetail(params: any) {
    return request.get({ url: `${base}.generation_image/detail`, params })
}
export function generationImageDelete(params: any) {
    return request.post({ url: `${base}.generation_image/delete`, params })
}

export function generationVideoLists(params: any) {
    return request.get({ url: `${base}.generation_video/lists`, params })
}
export function generationVideoDetail(params: any) {
    return request.get({ url: `${base}.generation_video/detail`, params })
}
export function generationVideoDelete(params: any) {
    return request.post({ url: `${base}.generation_video/delete`, params })
}

export function analysisTaskLists(params: any) {
    return request.get({ url: `${base}.analysis_task/lists`, params })
}
export function analysisTaskDetail(params: any) {
    return request.get({ url: `${base}.analysis_task/detail`, params })
}
export function analysisTaskDelete(params: any) {
    return request.post({ url: `${base}.analysis_task/delete`, params })
}

export function getPcDecorateDetail(params = {}) {
    return request.get({
        url: '/decorate.pc/detail',
        params: { app_code: 'ecom_design', type: 20, terminal: 'pc', ...params }
    }, { ignoreCancelToken: true })
}

export function editPcDecoratePage(params) {
    return request.post({
        url: '/decorate.pc/edit',
        params: { app_code: 'ecom_design', type: 20, terminal: 'pc', ...params }
    })
}
