<template>
  <div class="pc-attr-section">
    <el-form v-if="widget?.content" label-position="top">
      <template v-if="widget.name === 'pc-sidebar'">
        <el-form-item label="显示侧边栏"><el-switch v-model="content.enabled" :active-value="1" :inactive-value="0" @change="changed" /></el-form-item>
        <el-form-item label="品牌图标"><material-picker v-model="content.brand_logo" :limit="1" @change="changed" /></el-form-item>
        <el-form-item label="浏览器图标">
          <material-picker v-model="content.browser_icon" :limit="1" @change="changed" />
          <div class="form-tips">用于浏览器标签页 favicon；留空时使用品牌图标，再留空则保留站点默认图标。</div>
        </el-form-item>
        <el-form-item label="品牌跳转">
          <link-picker class="full-width" :model-value="linkPickerModel(content.brand_link, 'PC 首页', '/', content.brand_link_meta)" @update:model-value="setContentLink('brand_link', $event, '/', 'PC 首页')" />
        </el-form-item>
        <el-form-item label="导航项目">
          <div class="setting-list">
            <div v-for="(item, index) in navItems" :key="index" class="setting-card">
              <div class="setting-card__header">
                <span>导航 {{ index + 1 }}</span>
                <div class="setting-card__actions">
                  <el-switch v-model="item.enabled" :active-value="1" :inactive-value="0" size="small" @change="changed" />
                  <el-button type="danger" link size="small" @click="removeNavItem(index)">删除</el-button>
                </div>
              </div>
              <el-input v-model="item.label" placeholder="导航名称" @input="changed" />
              <link-picker class="full-width" :model-value="linkPickerModel(item.link, item.label || `导航 ${index + 1}`, '', item.link_meta)" @update:model-value="setNavLink(item, $event)" />
              <div class="nav-badge-setting">
                <el-input v-model="item.badge" maxlength="8" clearable placeholder="角标（可选，如 NEW / 3）" @input="changed" />
                <div class="nav-badge-setting__color">
                  <span>颜色</span>
                  <el-color-picker v-model="item.badge_color" :predefine="navBadgeColorOptions" @change="changed" />
                </div>
              </div>
              <div class="nav-icon-picker">
                <span class="nav-icon-picker__preview" aria-hidden="true"><icon :name="navigationIconPreview(item.icon)" :size="18" /></span>
                <el-select v-model="item.icon" filterable placeholder="请选择图标" @change="changed">
                  <el-option v-for="option in availableNavigationIconOptions(item.icon)" :key="option.value" :label="option.label" :value="option.value">
                    <div class="nav-icon-option"><icon :name="option.preview" :size="18" /><span>{{ option.label }}</span></div>
                  </el-option>
                </el-select>
              </div>
            </div>
            <el-button type="primary" link @click="addNavItem">+ 添加导航</el-button>
          </div>
        </el-form-item>
        <el-form-item label="显示主题切换"><el-switch v-model="content.show_theme" :active-value="1" :inactive-value="0" @change="changed" /></el-form-item>
      </template>

      <template v-else-if="widget.name === 'pc-hero'">
        <div class="hero-badge-fields">
          <el-form-item label="角标前缀"><el-input v-model="content.badge_prefix" maxlength="8" clearable placeholder="如 NEW" @input="changed" /></el-form-item>
          <el-form-item label="标签文案"><el-input v-model="content.badge" @input="changed" /></el-form-item>
        </div>
        <el-form-item label="眉题"><el-input v-model="content.lead" @input="changed" /></el-form-item>
        <el-form-item label="主标题"><el-input v-model="content.title_prefix" @input="changed" /></el-form-item>
        <el-form-item label="轮播词">
          <el-input v-model="wordsText" type="textarea" :rows="3" placeholder="每行一个轮播词" @input="changed" />
        </el-form-item>
        <el-form-item label="副标题"><el-input v-model="content.description" type="textarea" :rows="3" @input="changed" /></el-form-item>
        <div class="field-grid">
          <el-form-item label="主按钮文案"><el-input v-model="content.primary_text" @input="changed" /></el-form-item>
          <el-form-item label="次按钮文案"><el-input v-model="content.secondary_text" @input="changed" /></el-form-item>
        </div>
      </template>

      <template v-else-if="widget.name === 'pc-stats'">
        <el-form-item label="显示指标">
          <el-checkbox-group v-model="content.metric_keys" @change="changed">
            <el-checkbox v-for="item in metricOptions" :key="item.value" :label="item.value">{{ item.label }}</el-checkbox>
          </el-checkbox-group>
        </el-form-item>
        <div v-if="visibleMetricOptions.length" class="setting-list metric-setting-list">
          <div v-for="item in visibleMetricOptions" :key="item.value" class="setting-card metric-setting-card">
            <div class="setting-card__header"><span>{{ item.label }}</span></div>
            <el-form-item label="显示标题" class="nested-form-item">
              <el-input v-model="metricSettings[item.value].label" maxlength="24" show-word-limit @input="changed" />
            </el-form-item>
            <el-form-item label="数量来源" class="nested-form-item">
              <el-select v-model="metricSettings[item.value].mode" @change="changed">
                <el-option label="自动统计" value="auto" />
                <el-option label="自定义数量" value="custom" />
              </el-select>
            </el-form-item>
            <el-form-item v-if="metricSettings[item.value].mode === 'custom'" label="显示数量" class="nested-form-item">
              <el-input-number
                v-model="metricSettings[item.value].value"
                :min="0"
                :max="999999999"
                :step="1"
                :precision="0"
                controls-position="right"
                class="full-width"
                @change="changed"
              />
            </el-form-item>
            <el-form-item label="数量单位" class="nested-form-item">
              <el-input v-model="metricSettings[item.value].unit" maxlength="8" clearable placeholder="可留空" @input="changed" />
            </el-form-item>
          </div>
        </div>
        <div class="tip metric-tip">每项可选择实时自动统计或手动输入展示数量；取消勾选即不在首页显示。</div>
      </template>

      <template v-else-if="widget.name === 'pc-category-nav'">
        <heading-fields />
        <el-form-item label="显示大类">
          <el-select v-model="content.category_codes" multiple filterable clearable placeholder="不选择则显示全部" @change="changed">
            <el-option v-for="item in categoryGroupChoices" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="每行数量"><el-slider v-model="content.columns" :min="3" :max="6" show-stops @change="changed" /></el-form-item>
        <div class="tip">类目名称、封面与子类目继续读取“内容运营 / 类目导航”。</div>
      </template>

      <template v-else-if="widget.name === 'pc-capability-grid'">
        <heading-fields />
        <el-form-item label="显示与排序">
          <el-select v-model="content.entry_keys" multiple placeholder="请选择能力入口" @change="changed">
            <el-option v-for="item in capabilityOptions" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </el-form-item>
        <div class="setting-list capability-settings">
          <div v-for="item in visibleCapabilityOptions" :key="item.value" class="setting-card">
            <div class="setting-card__header"><span>{{ item.label }}</span></div>
            <el-form-item label="卡片图片" class="nested-form-item">
              <material-picker v-model="capabilitySettings[item.value].image" :limit="1" @change="changed" />
            </el-form-item>
            <el-form-item label="目标商品类目" class="nested-form-item">
              <el-select v-model="capabilitySettings[item.value].category_code" filterable clearable placeholder="不预选类目" @change="changed">
                <el-option v-for="category in categoryLeafChoices" :key="category.value" :label="category.label" :value="category.value" />
              </el-select>
            </el-form-item>
          </div>
        </div>
        <el-form-item label="每行数量"><el-slider v-model="content.columns" :min="2" :max="4" show-stops @change="changed" /></el-form-item>
        <div class="tip">点击能力卡时会先选中这里配置的叶子类目，再进入对应工作区。</div>
      </template>

      <template v-else-if="widget.name === 'pc-creation-tools' || widget.name === 'pc-skill-tools'">
        <el-form-item label="显示与排序">
          <el-select v-model="content.tool_codes" multiple filterable clearable collapse-tags placeholder="不选择则显示全部创作工具" @change="changed">
            <el-option v-for="item in toolChoices" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="显示数量"><el-slider v-model="content.limit" :min="4" :max="16" @change="changed" /></el-form-item>
        <el-form-item label="每行数量"><el-slider v-model="content.columns" :min="4" :max="8" show-stops @change="changed" /></el-form-item>
        <el-form-item label="显示区块标题"><el-switch v-model="content.show_title" :active-value="1" :inactive-value="0" @change="changed" /></el-form-item>
        <div class="tip">这里选择的是独立业务功能入口；进入工作台后再由全局 Skill 提供底层生成能力。</div>
      </template>

      <template v-else-if="widget.name === 'pc-showcase'">
        <heading-fields />
        <el-form-item label="案例类型">
          <el-select :model-value="caseTypeSelection" multiple clearable placeholder="请选择案例类型" @change="setMultiSelection('case_types', $event)">
            <el-option label="全部" :value="ALL_SELECTION" />
            <el-option v-for="item in caseTypeOptions" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="平台筛选">
          <el-select :model-value="platformSelection" multiple filterable clearable placeholder="请选择平台" @change="setMultiSelection('platform_codes', $event)">
            <el-option label="全部" :value="ALL_SELECTION" />
            <el-option v-for="item in platformChoices" :key="item.value" :label="item.label" :value="item.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="展示模式">
          <el-radio-group v-model="content.display_mode" @change="changed">
            <el-radio-button value="normal">普通模式</el-radio-button>
            <el-radio-button value="waterfall">无限瀑布流</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="showcaseDisplayMode === 'normal'" label="显示数量"><el-slider v-model="content.limit" :min="4" :max="30" @change="changed" /></el-form-item>
        <el-form-item :label="showcaseDisplayMode === 'waterfall' ? '瀑布流列数' : '每行数量'"><el-slider v-model="content.columns" :min="3" :max="6" show-stops @change="changed" /></el-form-item>
        <div class="tip">普通模式按固定数量等高展示；无限瀑布流保留图片原比例，并在页面下滑时继续读取“内容运营 / 精选案例”。</div>
      </template>

      <template v-else-if="widget.name === 'pc-image-banner'">
        <el-form-item label="横幅图片"><material-picker v-model="content.image" :limit="1" @change="changed" /></el-form-item>
        <el-form-item label="标题"><el-input v-model="content.title" @input="changed" /></el-form-item>
        <el-form-item label="副标题"><el-input v-model="content.subtitle" type="textarea" :rows="2" @input="changed" /></el-form-item>
        <el-form-item label="跳转链接"><link-picker class="full-width" :model-value="linkPickerModel(content.link, content.title || '图片横幅', '', content.link_meta)" @update:model-value="setContentLink('link', $event, '', content.title || '图片横幅')" /></el-form-item>
        <el-form-item label="显示高度"><el-slider v-model="content.height" :min="180" :max="560" :step="20" @change="changed" /></el-form-item>
        <el-form-item label="遮罩强度"><el-slider v-model="content.overlay" :min="0" :max="80" :step="5" @change="changed" /></el-form-item>
      </template>

      <template v-else-if="widget.name === 'pc-image-text'">
        <el-form-item label="内容图片"><material-picker v-model="content.image" :limit="1" @change="changed" /></el-form-item>
        <el-form-item label="眉题"><el-input v-model="content.eyebrow" @input="changed" /></el-form-item>
        <el-form-item label="标题"><el-input v-model="content.title" @input="changed" /></el-form-item>
        <el-form-item label="说明"><el-input v-model="content.description" type="textarea" :rows="4" @input="changed" /></el-form-item>
        <el-form-item label="按钮文案"><el-input v-model="content.button_text" @input="changed" /></el-form-item>
        <el-form-item label="按钮链接"><link-picker class="full-width" :model-value="linkPickerModel(content.link, content.button_text || content.title || '图文内容', '', content.link_meta)" @update:model-value="setContentLink('link', $event, '', content.button_text || content.title || '图文内容')" /></el-form-item>
        <el-form-item label="图片位置"><el-radio-group v-model="content.image_position" @change="changed"><el-radio-button value="left">左侧</el-radio-button><el-radio-button value="right">右侧</el-radio-button></el-radio-group></el-form-item>
      </template>

      <template v-else-if="widget.name === 'pc-announcement'">
        <el-form-item label="显示公告"><el-switch v-model="content.enabled" :active-value="1" :inactive-value="0" @change="changed" /></el-form-item>
        <el-form-item label="自动轮播"><el-switch v-model="content.autoplay" :active-value="1" :inactive-value="0" @change="announcementChanged" /></el-form-item>
        <el-form-item v-if="announcementItems.length > 1 && Number(content.autoplay) === 1" label="轮播间隔">
          <el-slider v-model="content.interval" :min="3" :max="15" :step="1" show-input @change="announcementChanged" />
        </el-form-item>
        <div class="announcement-editor-heading">
          <span>公告内容</span>
          <span>{{ announcementItems.length }} / {{ MAX_ANNOUNCEMENTS }}</span>
        </div>
        <div class="setting-list announcement-setting-list">
          <div v-for="(entry, index) in announcementItems" :key="index" class="setting-card announcement-setting-card">
            <div class="setting-card__header">
              <span>公告 {{ String(index + 1).padStart(2, '0') }}</span>
              <div class="announcement-card-actions">
                <el-button link :disabled="index === 0" @click="moveAnnouncement(index, -1)">上移</el-button>
                <el-button link :disabled="index === announcementItems.length - 1" @click="moveAnnouncement(index, 1)">下移</el-button>
                <el-button link type="danger" :disabled="announcementItems.length === 1" @click="removeAnnouncement(index)">删除</el-button>
              </div>
            </div>
            <el-form-item label="公告标签"><el-input v-model="entry.badge" maxlength="12" show-word-limit placeholder="如 平台公告" @input="announcementChanged" /></el-form-item>
            <el-form-item label="公告标题"><el-input v-model="entry.title" maxlength="48" show-word-limit @input="announcementChanged" /></el-form-item>
            <el-form-item label="公告说明"><el-input v-model="entry.description" type="textarea" :rows="2" maxlength="160" show-word-limit @input="announcementChanged" /></el-form-item>
            <el-form-item label="按钮文案"><el-input v-model="entry.action_text" maxlength="12" clearable placeholder="留空则不显示按钮" @input="announcementChanged" /></el-form-item>
            <el-form-item label="公告跳转"><link-picker class="full-width" :model-value="linkPickerModel(entry.link, entry.action_text || entry.title || '公告详情', '', entry.link_meta)" @update:model-value="setAnnouncementLink(entry, $event)" /></el-form-item>
          </div>
        </div>
        <el-button class="full-width announcement-add-button" plain :disabled="announcementItems.length >= MAX_ANNOUNCEMENTS" @click="addAnnouncement">+ 添加一条公告</el-button>
        <div class="tip announcement-tip">最多 8 条，自动轮播并支持手动左右滑动；公告仅展示纯文本与安全跳转链接。</div>
      </template>

      <template v-else-if="widget.name === 'pc-section-title'">
        <heading-fields />
        <el-form-item label="对齐方式"><el-radio-group v-model="content.align" @change="changed"><el-radio-button value="left">左对齐</el-radio-button><el-radio-button value="center">居中</el-radio-button></el-radio-group></el-form-item>
      </template>

      <template v-else-if="widget.name === 'pc-spacer'">
        <el-form-item label="留白高度"><el-slider v-model="content.height" :min="24" :max="160" :step="8" show-input @change="changed" /></el-form-item>
      </template>

      <template v-else-if="widget.name === 'pc-footer'">
        <el-form-item label="显示底部品牌区"><el-switch v-model="content.enabled" :active-value="1" :inactive-value="0" @change="changed" /></el-form-item>
        <el-form-item label="品牌图标"><material-picker v-model="content.brand_logo" :limit="1" @change="changed" /></el-form-item>
        <el-form-item label="品牌标题"><el-input v-model="content.brand_title" @input="changed" /></el-form-item>
        <el-form-item label="品牌说明"><el-input v-model="content.description" type="textarea" :rows="3" @input="changed" /></el-form-item>
        <el-form-item label="版权主体"><el-input v-model="content.copyright" @input="changed" /></el-form-item>
        <el-form-item label="水印文字"><el-input v-model="content.watermark" maxlength="24" show-word-limit @input="changed" /></el-form-item>
        <el-form-item label="显示水印"><el-switch v-model="content.show_watermark" :active-value="1" :inactive-value="0" @change="changed" /></el-form-item>
      </template>
    </el-form>
  </div>
</template>

<script lang="ts" setup>
import { computed, h, onMounted, ref, resolveComponent } from 'vue'
import { materialTypeOptions, pcCategoryOptions, platformOptions } from '../../api/ecom_design'

const props = defineProps({ widget: { type: Object, default: () => ({}) } })
const emit = defineEmits<{ (event: 'change'): void }>()
const widget = computed(() => props.widget || {})
const content = computed(() => {
  if (!widget.value.content) widget.value.content = {}
  return widget.value.content
})
const changed = () => emit('change')

const wordsText = computed({
  get: () => Array.isArray(content.value.words) ? content.value.words.join('\n') : '',
  set: (value: string) => { content.value.words = value.split(/\r?\n/).map((item) => item.trim()).filter(Boolean).slice(0, 12) }
})

const metricOptions = [
  { label: '今日创作', value: 'today_tasks', unit: '项' }, { label: '创作用户', value: 'creator_users', unit: '人' },
  { label: '启用平台', value: 'platforms', unit: '个' }, { label: '可用 Skill', value: 'skills', unit: '个' }
]
const metricSettingDefaults = Object.fromEntries(metricOptions.map((item) => [
  item.value,
  { mode: 'auto', label: item.label, value: 0, unit: item.unit }
]))
const metricSettings = computed<Record<string, any>>(() => {
  if (!content.value.metric_settings || typeof content.value.metric_settings !== 'object' || Array.isArray(content.value.metric_settings)) {
    content.value.metric_settings = {}
  }
  metricOptions.forEach((item) => {
    const current = content.value.metric_settings[item.value]
    if (!current || typeof current !== 'object' || Array.isArray(current)) {
      content.value.metric_settings[item.value] = { ...metricSettingDefaults[item.value] }
      return
    }
    current.mode = current.mode === 'custom' ? 'custom' : 'auto'
    current.label = String(current.label || item.label).slice(0, 24)
    const value = Number(current.value)
    current.value = Number.isFinite(value) ? Math.max(0, Math.min(999999999, Math.round(value))) : 0
    current.unit = typeof current.unit === 'string' ? current.unit.slice(0, 8) : item.unit
  })
  return content.value.metric_settings
})
const visibleMetricOptions = computed(() => {
  const selected = Array.isArray(content.value.metric_keys)
    ? content.value.metric_keys.map(String)
    : metricOptions.map((item) => item.value)
  return metricOptions.filter((item) => selected.includes(item.value))
})
const navBadgeColorOptions = ['#ef4444', '#f97316', '#f59e0b', '#22c55e', '#3b82f6', '#6366f1', '#a855f7', '#111827']
const capabilityOptions = [
  { label: 'AI 主图', value: 'main' }, { label: 'AI 详情页', value: 'detail' },
  { label: '页面分析打分', value: 'analysis' }, { label: 'AI 竞品复刻', value: 'replica' }
]
const capabilityDefaults: Record<string, { image: string; category_code: string }> = {
  main: { image: '/pc/ecom_design/home/entries/main.png', category_code: '' },
  detail: { image: '/pc/ecom_design/home/entries/detail.png', category_code: '' },
  analysis: { image: '/pc/ecom_design/home/entries/analysis.png', category_code: '' },
  replica: { image: '/pc/ecom_design/home/entries/replica.png', category_code: '' }
}
const caseTypeOptions = [
  { label: '商品主图', value: 'main' }, { label: '详情页', value: 'detail' }, { label: '营销海报', value: 'poster' },
  { label: 'Banner', value: 'banner' }, { label: '社媒配图', value: 'social' }, { label: '视频封面', value: 'video_cover' }
]

const ALL_SELECTION = '__all__'
const selectedValues = (field: string) => {
  const values = content.value[field]
  return Array.isArray(values) && values.length ? values : [ALL_SELECTION]
}
const caseTypeSelection = computed(() => selectedValues('case_types'))
const platformSelection = computed(() => selectedValues('platform_codes'))
const showcaseDisplayMode = computed(() => content.value.display_mode === 'waterfall' ? 'waterfall' : 'normal')
const setMultiSelection = (field: string, values: string[]) => {
  const next = Array.isArray(values) ? values.filter(Boolean) : []
  const current = Array.isArray(content.value[field]) ? content.value[field] : []
  if (next.includes(ALL_SELECTION)) {
    content.value[field] = current.length === 0 && next.length > 1
      ? next.filter((value) => value !== ALL_SELECTION)
      : []
  } else {
    content.value[field] = next
  }
  changed()
}

const navigationIconOptions = [
  { label: '首页', value: 'i-lucide-house', preview: 'el-icon-HomeFilled' },
  { label: '类目网格', value: 'i-lucide-grid-2x2', preview: 'el-icon-Grid' },
  { label: 'AI 工具', value: 'i-lucide-sparkles', preview: 'el-icon-MagicStick' },
  { label: '页面分析', value: 'i-lucide-scan-search', preview: 'el-icon-DataAnalysis' },
  { label: '生成历史', value: 'i-lucide-clock', preview: 'el-icon-Clock' },
  { label: '链接入口', value: 'i-lucide-link', preview: 'el-icon-Link' },
  { label: '用户中心', value: 'i-lucide-user', preview: 'el-icon-User' },
  { label: '图片内容', value: 'i-lucide-image', preview: 'el-icon-Picture' },
  { label: '视频内容', value: 'i-lucide-video', preview: 'el-icon-VideoCamera' },
  { label: '搜索发现', value: 'i-lucide-search', preview: 'el-icon-Search' },
  { label: '文档说明', value: 'i-lucide-file-text', preview: 'el-icon-Document' },
  { label: '设置管理', value: 'i-lucide-settings', preview: 'el-icon-Setting' },
  { label: '帮助说明', value: 'i-lucide-circle-question-mark', preview: 'el-icon-QuestionFilled' },
  { label: '商品商城', value: 'i-lucide-shopping-bag', preview: 'el-icon-ShoppingBag' },
  { label: '标签分类', value: 'i-lucide-tags', preview: 'el-icon-CollectionTag' }
]
const legacyIconPreview = {
  'i-heroicons-home': 'el-icon-HomeFilled',
  'i-heroicons-squares-2x2': 'el-icon-Grid',
  'i-heroicons-sparkles': 'el-icon-MagicStick',
  'i-heroicons-clock': 'el-icon-Clock',
  'i-heroicons-link': 'el-icon-Link'
}
const navigationIconPreview = (value: string) => navigationIconOptions.find((item) => item.value === value)?.preview || legacyIconPreview[value] || 'el-icon-Link'
const availableNavigationIconOptions = (value: string) => navigationIconOptions.some((item) => item.value === value) || !value
  ? navigationIconOptions
  : [{ label: '当前图标', value, preview: navigationIconPreview(value) }, ...navigationIconOptions]

const getLinkPath = (link: any) => {
  if (!link || typeof link !== 'object') return ''
  if (link.type === 'custom') return String(link.query?.url || link.url || '')
  if (link.type === 'mini_program') return String(link.query?.path || link.path || link.url || '')
  return String(link.path || link.url || '')
}
const normalizedLinkMeta = (link, target, fallbackName = '') => {
  if (!target) return null
  if (!link || typeof link !== 'object' || !link.type) {
    return { path: target, url: target, name: fallbackName || target, type: 'shop', app_code: 'ecom_design' }
  }
  const meta = {
    path: String(link.path || target),
    url: String(link.url || ''),
    name: String(link.name || fallbackName || target),
    type: String(link.type),
    app_code: String(link.app_code || '')
  }
  if (link.query && typeof link.query === 'object') meta.query = { ...link.query }
  if (link.appId || link.appid) meta.appId = String(link.appId || link.appid)
  return meta
}
const linkPickerModel = (value, name, defaultValue = '', savedMeta = null) => {
  const path = String(value || defaultValue || '').trim()
  if (savedMeta && typeof savedMeta === 'object' && getLinkPath(savedMeta) === path) {
    return { ...savedMeta, name: savedMeta.name || name }
  }
  if (/^https?:\/\//i.test(path)) {
    return { path: '/pages/webview/webview', url: path, name: path, query: { url: path }, type: 'custom' }
  }
  return { path, url: path, name: path ? name : '', type: 'shop', app_code: 'ecom_design' }
}
const setContentLink = (field, link, defaultValue = '', fallbackName = '') => {
  const target = getLinkPath(link) || defaultValue
  content.value[field] = target
  content.value[`${field}_meta`] = normalizedLinkMeta(link, target, fallbackName)
  changed()
}
const MAX_ANNOUNCEMENTS = 8
const createAnnouncementItem = (source = {}) => ({
  badge: String(source.badge || '平台公告'),
  title: String(source.title || '重要功能与服务动态'),
  description: String(source.description || ''),
  action_text: String(source.action_text || ''),
  link: String(source.link || ''),
  link_meta: source.link_meta && typeof source.link_meta === 'object' ? { ...source.link_meta } : null
})
const ensureAnnouncementItems = () => {
  const source = Array.isArray(content.value.items) && content.value.items.length
    ? content.value.items
    : [createAnnouncementItem(content.value)]
  content.value.items = source.slice(0, MAX_ANNOUNCEMENTS).map((entry) => createAnnouncementItem(entry))
  content.value.autoplay = Number(content.value.autoplay ?? 1) === 0 ? 0 : 1
  content.value.interval = Math.max(3, Math.min(15, Number(content.value.interval || 5)))
  delete content.value.tone
  return content.value.items
}
const announcementItems = computed(() => (
  Array.isArray(content.value.items) && content.value.items.length
    ? content.value.items
    : ensureAnnouncementItems()
))
const syncAnnouncementLegacy = () => {
  const first = announcementItems.value[0] || createAnnouncementItem()
  ;['badge', 'title', 'description', 'action_text', 'link', 'link_meta'].forEach((field) => {
    content.value[field] = first[field]
  })
  delete content.value.tone
}
const announcementChanged = () => {
  syncAnnouncementLegacy()
  changed()
}
const addAnnouncement = () => {
  if (announcementItems.value.length >= MAX_ANNOUNCEMENTS) return
  announcementItems.value.push(createAnnouncementItem({
    badge: '平台动态',
    title: `新公告 ${announcementItems.value.length + 1}`,
    description: '填写需要向用户说明的内容。'
  }))
  announcementChanged()
}
const removeAnnouncement = (index) => {
  if (announcementItems.value.length <= 1) return
  announcementItems.value.splice(index, 1)
  announcementChanged()
}
const moveAnnouncement = (index, step) => {
  const target = index + step
  if (target < 0 || target >= announcementItems.value.length) return
  const [entry] = announcementItems.value.splice(index, 1)
  announcementItems.value.splice(target, 0, entry)
  announcementChanged()
}
const setAnnouncementLink = (entry, link) => {
  const target = getLinkPath(link)
  entry.link = target
  entry.link_meta = normalizedLinkMeta(link, target, entry.action_text || entry.title || '公告详情')
  announcementChanged()
}
const setNavLink = (item, link) => {
  const target = getLinkPath(link)
  item.link = target
  item.link_meta = normalizedLinkMeta(link, target, item.label || '导航')
  changed()
}

const categoryChoices = ref<any[]>([])
const platformChoices = ref<any[]>([])
const toolChoices = ref<any[]>([])
const toOptions = (source: any) => {
  const list = Array.isArray(source) ? source : (source?.lists || source?.options || [])
  return list.map((item: any) => ({
    label: item.name || item.label || item.title || item.code,
    value: item.code || item.value || String(item.id)
  })).filter((item: any) => item.value)
}
const toCategoryOptions = (source: any) => {
  const list = Array.isArray(source) ? source : (source?.lists || source?.options || [])
  return list.map((item: any) => ({
    label: item.parent_code ? `${item.name || item.code}（${item.parent_code}）` : (item.name || item.code),
    value: item.code || String(item.id),
    parent_code: String(item.parent_code || '')
  })).filter((item: any) => item.value)
}
const categoryGroupChoices = computed(() => categoryChoices.value.filter((item) => !item.parent_code))
const categoryLeafChoices = computed(() => categoryChoices.value.filter((item) => item.parent_code))
const visibleCapabilityOptions = computed(() => {
  const selected = Array.isArray(content.value.entry_keys) && content.value.entry_keys.length
    ? content.value.entry_keys
    : capabilityOptions.map((item) => item.value)
  return selected.map((key: string) => capabilityOptions.find((item) => item.value === key)).filter(Boolean)
})
const capabilitySettings = computed<Record<string, any>>(() => {
  if (!content.value.entry_settings || typeof content.value.entry_settings !== 'object') content.value.entry_settings = {}
  capabilityOptions.forEach((item) => {
    if (!content.value.entry_settings[item.value] || typeof content.value.entry_settings[item.value] !== 'object') {
      content.value.entry_settings[item.value] = { ...capabilityDefaults[item.value] }
    } else {
      content.value.entry_settings[item.value].image ??= capabilityDefaults[item.value].image
      content.value.entry_settings[item.value].category_code ??= ''
    }
  })
  return content.value.entry_settings
})
const navItems = computed<any[]>(() => {
  if (!Array.isArray(content.value.nav_items)) content.value.nav_items = []
  content.value.nav_items.forEach((item) => {
    if (item && typeof item === 'object' && !String(item.badge_color || '').trim()) item.badge_color = '#ef4444'
  })
  return content.value.nav_items
})
const addNavItem = () => {
  navItems.value.push({ label: '新导航', link: '/', icon: 'i-lucide-link', badge: '', badge_color: '#ef4444', enabled: 1 })
  changed()
}
const removeNavItem = (index: number) => {
  navItems.value.splice(index, 1)
  changed()
}

const HeadingFields = () => h('div', { class: 'heading-fields' }, [
  h('div', { class: 'el-form-item' }, [h('label', { class: 'el-form-item__label' }, '眉题'), h(resolveComponent('el-input'), { modelValue: content.value.eyebrow, 'onUpdate:modelValue': (v: string) => { content.value.eyebrow = v; changed() } })]),
  h('div', { class: 'el-form-item' }, [h('label', { class: 'el-form-item__label' }, '标题'), h(resolveComponent('el-input'), { modelValue: content.value.title, 'onUpdate:modelValue': (v: string) => { content.value.title = v; changed() } })]),
  h('div', { class: 'el-form-item' }, [h('label', { class: 'el-form-item__label' }, '说明'), h(resolveComponent('el-input'), { modelValue: content.value.description, type: 'textarea', rows: 2, 'onUpdate:modelValue': (v: string) => { content.value.description = v; changed() } })])
])

onMounted(async () => {
  if (widget.value?.name === 'pc-sidebar') delete content.value.show_login
  if (widget.value?.name === 'pc-hero' && content.value.badge_prefix === undefined) content.value.badge_prefix = 'NEW'
  if (widget.value?.name === 'pc-stats') {
    if (!Array.isArray(content.value.metric_keys)) content.value.metric_keys = metricOptions.map((item) => item.value)
    void metricSettings.value
  }
  if (widget.value?.name === 'pc-showcase' && !['normal', 'waterfall'].includes(String(content.value.display_mode || ''))) {
    content.value.display_mode = 'normal'
  }
  if (widget.value?.name === 'pc-announcement') {
    const needsMigration = widget.value.title !== '公告栏'
      || Object.prototype.hasOwnProperty.call(content.value, 'tone')
      || (Array.isArray(content.value.items) && content.value.items.some((entry) => (
        entry && typeof entry === 'object' && Object.prototype.hasOwnProperty.call(entry, 'tone')
      )))
    if (widget.value.title !== '公告栏') widget.value.title = '公告栏'
    ensureAnnouncementItems()
    syncAnnouncementLegacy()
    if (needsMigration) changed()
  }
  if (widget.value?.name === 'pc-skill-tools') {
    content.value.tool_codes = []
    delete content.value.skill_codes
  }
  const results = await Promise.allSettled([
    pcCategoryOptions({ status: 1 }), platformOptions({ status: 1 }), materialTypeOptions({ status: 1 })
  ])
  if (results[0].status === 'fulfilled') categoryChoices.value = toCategoryOptions(results[0].value)
  if (results[1].status === 'fulfilled') platformChoices.value = toOptions(results[1].value)
  if (results[2].status === 'fulfilled') toolChoices.value = toOptions(results[2].value)
})
</script>

<style lang="scss" scoped>
.pc-attr-section { padding: 16px; }
.pc-attr-section :deep(.el-form-item) { margin-bottom: 16px; }
.pc-attr-section :deep(.el-select) { width: 100%; }
.full-width { width: 100%; }
.field-grid { display: grid; grid-template-columns: 1fr; }
.hero-badge-fields { display: grid; grid-template-columns: minmax(88px, 0.45fr) minmax(0, 1fr); gap: 10px; }
.field-tip { width: 100%; margin-top: 6px; color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.5; }
.tip { margin: -4px 0 14px; color: var(--el-text-color-secondary); font-size: 12px; line-height: 1.6; }
.announcement-editor-heading { display: flex; align-items: center; justify-content: space-between; margin: 4px 0 10px; color: var(--el-text-color-primary); font-size: 13px; font-weight: 600; }
.announcement-editor-heading span:last-child { color: var(--el-text-color-secondary); font-size: 12px; font-weight: 400; }
.announcement-setting-list { margin-bottom: 12px; }
.announcement-setting-card { padding: 14px; border-radius: 12px; background: var(--el-fill-color-extra-light); }
.announcement-setting-card :deep(.el-form-item:last-child) { margin-bottom: 0; }
.announcement-card-actions { display: flex; align-items: center; gap: 2px; }
.announcement-card-actions :deep(.el-button + .el-button) { margin-left: 0; }
.announcement-add-button { border-style: dashed; }
.announcement-tip { margin: 10px 0 14px; }
.setting-list { display: grid; width: 100%; gap: 12px; }
.setting-card { display: grid; gap: 10px; padding: 12px; border: 1px solid var(--el-border-color-lighter); border-radius: 8px; background: var(--el-fill-color-blank); }
.setting-card__header { display: flex; align-items: center; justify-content: space-between; color: var(--el-text-color-primary); font-size: 13px; font-weight: 600; }
.setting-card__actions { display: flex; align-items: center; gap: 8px; }
.nav-badge-setting { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 10px; align-items: center; }
.nav-badge-setting__color { display: inline-flex; align-items: center; gap: 6px; color: var(--el-text-color-secondary); font-size: 12px; white-space: nowrap; }
.nav-icon-picker { display: grid; grid-template-columns: 38px minmax(0, 1fr); gap: 10px; width: 100%; }
.nav-icon-picker__preview { display: inline-flex; width: 38px; height: 32px; align-items: center; justify-content: center; border: 1px solid var(--el-border-color); border-radius: 6px; background: var(--el-fill-color-lighter); color: var(--el-color-primary); }
.nav-icon-picker__preview :deep(.el-icon),
.nav-icon-option :deep(.el-icon) { filter: none !important; text-shadow: none !important; box-shadow: none !important; }
.nav-icon-option { display: flex; align-items: center; gap: 9px; color: var(--el-text-color-primary); }
.nav-icon-option :deep(.el-icon) { color: var(--el-color-primary); }
.capability-settings { margin-bottom: 16px; }
.metric-setting-list { margin-bottom: 16px; }
.metric-setting-card { gap: 14px; }
.metric-setting-card :deep(.el-input-number) { width: 100%; }
.metric-tip { margin-top: 0; }
.nested-form-item { margin-bottom: 0 !important; }
</style>
