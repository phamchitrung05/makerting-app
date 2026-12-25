<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog "Kết nối nền tảng" chuẩn 3 vùng AppDialogLayout
  với bố cục chia nhiều Tab rõ ràng cho thêm mới / chỉnh sửa kênh OmniInbox.
  =====================================================================

  Tuân thủ chuẩn Mục 4 & 7.4 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` và
  `FRONTEND_FOLDER_NAMING_STANDARD.md`:
  - Header cố định dùng `VCardItem` + thanh `<VTabs>` phân 3–4 tab (`Chung`,
  `Kết nối`, `AI & Văn phong`, và `Nhóm & Zalo` khi là `zalo_personal`).
  - Body duy nhất cuộn bọc `<VForm :id="formId">` + `<VWindow>` (dùng `eager`
  trên mọi `<VWindowItem>` để validate đủ cả tab đang ẩn).
  - Footer cố định chứa nút Hủy và submit `type="submit" :form="formId"`.
  - Tách 3 tab UI sang `components/tabs/ChannelConnect*Tab.vue`, tái sử dụng
  `ZaloPersonalGroupSettings.vue` cho tab thứ 4.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - tabsList / tabHasError()     : cấu hình tab theo nền tảng & cảnh báo tab có lỗi.
  - hydrateFormFromChannel()     : nạp dữ liệu kênh vào form & đặt tab mặc định.
  - resetAfterLeave()            : dọn state tạm sau khi đóng dialog hoàn tất.
  - resolveFirstErrorTab()       : xác định tab đầu tiên có lỗi client/422 để nhảy tới.
  - handleSubmit()               : validate form và gửi tạo mới / cập nhật kênh.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), prop `channel` (Object|null).
  - OUTPUT: Emit `update:modelValue`, `saved(channel)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, ref, useId, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import { useOmniInboxStore } from '../../stores/omniInbox'
import ChannelConnectAiTab from '../tabs/ChannelConnectAiTab.vue'
import ChannelConnectAuthTab from '../tabs/ChannelConnectAuthTab.vue'
import ChannelConnectGeneralTab from '../tabs/ChannelConnectGeneralTab.vue'
import ZaloPersonalGroupSettings from '../ZaloPersonalGroupSettings.vue'

const props = defineProps({
  channel: {
    type: Object,
    default: null,
  },
})

const emit = defineEmits(['saved'])

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useOmniInboxStore()
const formRef = ref(null)
const formErrors = ref({})
const clientErrorTabs = ref(new Set())
const formId = useId()
const createdChannel = ref(null)
const activeTab = ref('general')

const activeChannel = computed(() => createdChannel.value || props.channel)
const isEditMode = computed(() => Boolean(activeChannel.value?.id))
const isZaloOa = computed(() => form.platform === 'zalo_oa')
const isZaloPersonal = computed(() => form.platform === 'zalo_personal')
const zaloCallbackPreview = computed(() => activeChannel.value?.oauth_callback_url || `${window.location.origin}/api/v1/admin/omni-inbox/channels/oauth/zalo_oa/callback`)

const dialogTitle = computed(() => (
  isEditMode.value && activeChannel.value?.name
    ? `Cấu hình kênh: ${activeChannel.value.name}`
    : 'Kết nối nền tảng'
))

const dialogSubtitle = computed(() => (
  isEditMode.value
    ? 'Chỉnh sửa định danh, xác thực kết nối và hành vi AI của kênh theo từng nhóm'
    : 'Khai báo nền tảng, thông tin xác thực và chế độ AI mặc định cho kênh mới'
))

const tabsList = computed(() => {
  const items = [
    {
      value: 'general',
      label: 'Thông tin chung',
      icon: 'tabler-id-badge-2',
    },
    {
      value: 'connection',
      label: isZaloPersonal.value ? 'Phiên QR Zalo' : 'Xác thực & Webhook',
      icon: isZaloPersonal.value ? 'tabler-qrcode' : 'tabler-key',
    },
    {
      value: 'ai',
      label: 'AI & Văn phong',
      icon: 'tabler-sparkles',
    },
  ]

  if (isZaloPersonal.value) {
    items.push({
      value: 'zalo_group',
      label: 'Nhóm & Zalo',
      icon: 'tabler-users-group',
    })
  }

  return items
})

const form = reactive({
  name: '',
  code: '',
  platform: 'facebook_messenger',
  auth_type: 'token',
  external_channel_id: '',
  default_ai_mode: 'ai_draft',
  default_writing_profile_id: null,
  default_visual_style_id: null,
  status: 'active',
  page_access_token: '',
  access_token: '',
  refresh_token: '',
  app_id: '',
  app_secret: '',
  oa_secret_key: '',
  clear_oa_secret_key: false,
  verify_token: '',
  debounce_seconds: null,
  human_pause_minutes: 30,
  ai_agent_preset_key: null,
  ai_workflow_id: null,
  ai_workflow_mode: 'live',
  ai_persona_name: '',
  ai_split_bubbles: true,
  is_executive_channel: false,
  executive_admin_user_id: null,
  zalo_settings: defaultZaloSettings(),
})

function defaultZaloSettings(settings = {}) {
  const ownerUids = Array.isArray(settings.owner_zalo_uids)
    ? settings.owner_zalo_uids.join(', ')
    : String(settings.owner_zalo_uids || '')

  const keywords = Array.isArray(settings.mention_keywords)
    ? settings.mention_keywords.join(', ')
    : String(settings.mention_keywords || '@Trợ lý, @AI')

  return {
    group_enabled: settings.group_enabled === undefined ? true : Boolean(settings.group_enabled),
    allow_direct_1on1: settings.allow_direct_1on1 === undefined ? true : Boolean(settings.allow_direct_1on1),
    group_reply_mode: settings.group_reply_mode || 'away_auto',
    group_tag_customer_mode: settings.group_tag_customer_mode || 'when_mentioned',
    group_grace_seconds: Number(settings.group_grace_seconds || 35),
    owner_pause_minutes: Number(settings.owner_pause_minutes || 20),
    owner_zalo_uids_text: ownerUids,
    mention_keywords_text: keywords,
    after_hours_start: settings.after_hours_window?.start || '21:00',
    after_hours_end: settings.after_hours_window?.end || '08:00',
  }
}

function parseListText(text, separatorRegex) {
  return [...new Set(
    String(text || '')
      .split(separatorRegex)
      .map(s => s.trim())
      .filter(Boolean),
  )]
}

function clampNumber(val, min, max, fallback) {
  const num = Number(val)
  if (!Number.isFinite(num))
    return fallback

  return Math.max(min, Math.min(max, Math.round(num)))
}

const globalDebounceSeconds = computed(() => Number(store.options?.defaults?.debounce_seconds || 4))

const writingProfileItems = computed(() => [
  { title: '— Kế thừa cài đặt OmniInbox mặc định —', value: null },
  ...((store.options?.writing_profiles || []).map(p => ({
    title: p.content_type ? `${p.name} (${p.content_type})` : p.name,
    value: p.id,
  }))),
])

const visualStyleItems = computed(() => [
  { title: '— Kế thừa cài đặt OmniInbox mặc định —', value: null },
  ...((store.options?.visual_styles || []).map(v => ({
    title: v.name,
    value: v.id,
  }))),
])

const executiveAgentCode = computed(() => store.options?.executive_agent?.code || 'studio.central_assistant')

const executiveAgentOption = computed(() => {
  const exec = store.options?.executive_agent
  const code = exec?.code || 'studio.central_assistant'
  const name = exec?.name || 'Trợ lý Điều hành Trung tâm (Center Agent)'

  return {
    title: `${name} (${code})`,
    value: code,
  }
})

const aiAgentItems = computed(() => {
  const base = [
    { title: '— Kế thừa cài đặt OmniInbox mặc định —', value: null },
    ...((store.options?.ai_agents || []).map(a => ({
      title: a.is_system === false ? `${a.name} (${a.code}) [Tùy chỉnh]` : `${a.name} (${a.code})`,
      value: a.code,
    }))),
  ]

  if (form.is_executive_channel)
    return [executiveAgentOption.value, ...base]

  return base
})

const aiWorkflowItems = computed(() => [
  { title: '— Tắt Workflow (Chạy AI Agent tự do mặc định) —', value: null },
  ...((store.options?.ai_workflows || []).map(wf => ({
    title: wf.published_version ? `${wf.name} (v${wf.published_version})` : wf.name,
    value: Number(wf.id),
  }))),
])

const adminUserItems = computed(() => [
  { title: '— Mặc định theo Admin cập nhật / tạo kênh —', value: null },
  ...((store.options?.admin_users || []).map(u => ({
    title: u.email ? `${u.name} (${u.email})` : u.name,
    value: u.id,
  }))),
])

const platformItems = computed(() => {
  const fromApi = store.options?.platforms
  if (Array.isArray(fromApi) && fromApi.length) {
    return fromApi.map(item => {
      const ready = Boolean(item.is_ready ?? item.phase1_ready)

      return {
        title: ready ? item.label : `${item.label} (Phase tiếp theo)`,
        value: item.value,
        disabled: !ready,
      }
    })
  }

  return [
    { title: 'Facebook Messenger', value: 'facebook_messenger', disabled: false },
    { title: 'Zalo OA', value: 'zalo_oa', disabled: false },
    { title: 'Zalo Cá nhân', value: 'zalo_personal', disabled: false },
    { title: 'Website Chat (Phase tiếp theo)', value: 'web_widget', disabled: true },
  ]
})

const aiModeItems = computed(() => {
  const fromApi = store.options?.ai_modes
  if (Array.isArray(fromApi) && fromApi.length)
    return fromApi.map(item => ({ title: item.label, value: item.value }))

  return [
    { title: 'AI Soạn nháp (Duyệt gửi)', value: 'ai_draft' },
    { title: 'AI Tự động 24/7', value: 'ai_auto' },
    { title: 'Nhân viên tiếp quản', value: 'human_takeover' },
  ]
})

const statusItems = computed(() => {
  const fromApi = store.options?.channel_statuses
  if (Array.isArray(fromApi) && fromApi.length)
    return fromApi.map(item => ({ title: item.label, value: item.value }))

  return [
    { title: 'Đang hoạt động', value: 'active' },
    { title: 'Ngắt kết nối', value: 'disconnected' },
    { title: 'Token hết hạn', value: 'token_expired' },
    { title: 'Tạm dừng', value: 'paused' },
  ]
})

/**
 * CHỨC NĂNG: Cập nhật 1 trường form từ các component Tab con.
 * INPUT: key (string), value (any). OUTPUT: void.
 */
function handleFieldUpdate(key, value) {
  if (Object.prototype.hasOwnProperty.call(form, key))
    form[key] = value
}

/**
 * CHỨC NĂNG: Kiểm tra 1 tab hiện có đang chứa lỗi validation client hoặc lỗi 422 từ API không.
 * INPUT: tabKey (string). OUTPUT: boolean.
 */
function tabHasError(tabKey) {
  if (clientErrorTabs.value.has(tabKey))
    return true

  const keys = Object.keys(formErrors.value || {})
  if (!keys.length)
    return false

  if (tabKey === 'general')
    return keys.some(k => ['name', 'platform', 'status', 'code', 'external_channel_id'].includes(k))

  if (tabKey === 'connection')
    return keys.some(k => k.startsWith('credentials'))

  if (tabKey === 'ai')
    return keys.some(k => k === 'default_ai_mode' || k.startsWith('default_') || k.includes('ai_agent_preset_key') || k.includes('ai_workflow_id') || k.includes('ai_persona_name') || k.includes('debounce_seconds') || k.includes('human_pause_minutes') || k.includes('executive_'))

  if (tabKey === 'zalo_group')
    return keys.some(k => k.startsWith('settings_json.group_') || k.includes('owner_zalo_uids') || k.includes('mention_keywords'))

  return false
}

/**
 * CHỨC NĂNG: Tự nhận diện tab đầu tiên có trường lỗi bắt buộc để đưa người dùng về đúng tab khi bấm Lưu.
 * INPUT: không. OUTPUT: string|null.
 */
function resolveFirstClientErrorTab() {
  const failedTabs = new Set()

  if (!form.name?.trim())
    failedTabs.add('general')

  if (!isEditMode.value && !isZaloPersonal.value) {
    const missingAuth = isZaloOa.value
      ? (!form.app_id?.trim() || !form.app_secret?.trim())
      : (!form.page_access_token?.trim() || !form.app_secret?.trim() || !form.verify_token?.trim())

    if (missingAuth)
      failedTabs.add('connection')
  }

  clientErrorTabs.value = failedTabs

  return tabsList.value.find(t => failedTabs.has(t.value))?.value || null
}

/**
 * CHỨC NĂNG: Nạp dữ liệu kênh (chế độ sửa) hoặc giá trị mặc định (chế độ tạo).
 * INPUT: không (đọc từ props.channel). OUTPUT: void.
 */
function hydrateFormFromChannel() {
  formErrors.value = {}
  clientErrorTabs.value = new Set()
  createdChannel.value = null
  activeTab.value = 'general'

  const globalDefaults = store.options?.defaults || {}
  if (props.channel) {
    form.name = props.channel.name || ''
    form.code = props.channel.code || ''
    form.platform = props.channel.platform || 'facebook_messenger'
    form.auth_type = props.channel.auth_type || (form.platform === 'zalo_oa' ? 'oauth' : (form.platform === 'zalo_personal' ? 'qr_session' : 'token'))
    form.external_channel_id = props.channel.external_channel_id || ''
    form.default_ai_mode = props.channel.default_ai_mode || globalDefaults.default_ai_mode || 'ai_draft'
    form.default_writing_profile_id = props.channel.default_writing_profile_id ?? null
    form.default_visual_style_id = props.channel.default_visual_style_id ?? null
    form.status = props.channel.status || 'active'
    form.page_access_token = ''
    form.access_token = ''
    form.refresh_token = ''
    form.app_id = props.channel.app_id || ''
    form.app_secret = ''
    form.oa_secret_key = ''
    form.clear_oa_secret_key = false
    form.verify_token = ''
    form.debounce_seconds = (props.channel.settings_json?.debounce_seconds !== undefined && props.channel.settings_json?.debounce_seconds !== null && props.channel.settings_json?.debounce_seconds !== '')
      ? Number(props.channel.settings_json.debounce_seconds)
      : null
    form.human_pause_minutes = Number(props.channel.settings_json?.human_pause_minutes || globalDefaults.human_pause_minutes || 30)
    form.ai_agent_preset_key = props.channel.settings_json?.ai_agent_preset_key || null
    form.ai_workflow_id = props.channel.settings_json?.ai_workflow_id ? Number(props.channel.settings_json.ai_workflow_id) : null
    form.ai_workflow_mode = props.channel.settings_json?.ai_workflow_mode === 'shadow' ? 'shadow' : 'live'
    form.ai_persona_name = props.channel.settings_json?.ai_persona_name || ''
    form.ai_split_bubbles = props.channel.settings_json?.ai_split_bubbles === undefined ? true : Boolean(props.channel.settings_json.ai_split_bubbles)
    form.is_executive_channel = Boolean(props.channel.settings_json?.is_executive_channel)
    form.executive_admin_user_id = props.channel.settings_json?.executive_admin_user_id ?? null
    form.zalo_settings = defaultZaloSettings(props.channel.settings_json || {})
  } else {
    form.name = ''
    form.code = ''
    form.platform = 'facebook_messenger'
    form.auth_type = 'token'
    form.external_channel_id = ''
    form.default_ai_mode = globalDefaults.default_ai_mode || 'ai_draft'
    form.default_writing_profile_id = null
    form.default_visual_style_id = null
    form.status = 'active'
    form.page_access_token = ''
    form.access_token = ''
    form.refresh_token = ''
    form.app_id = ''
    form.app_secret = ''
    form.oa_secret_key = ''
    form.clear_oa_secret_key = false
    form.verify_token = `omni_${Math.random().toString(36).slice(2, 10)}`
    form.debounce_seconds = null
    form.human_pause_minutes = Number(globalDefaults.human_pause_minutes || 30)
    form.ai_agent_preset_key = null
    form.ai_workflow_id = null
    form.ai_workflow_mode = 'live'
    form.ai_persona_name = ''
    form.ai_split_bubbles = true
    form.is_executive_channel = false
    form.executive_admin_user_id = null
    form.zalo_settings = defaultZaloSettings()
  }
}

/**
 * CHỨC NĂNG: Dọn state form sau khi animation đóng dialog hoàn tất.
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  createdChannel.value = null
  formErrors.value = {}
  clientErrorTabs.value = new Set()
  activeTab.value = 'general'
  formRef.value?.resetValidation()
}

/**
 * CHỨC NĂNG: Đóng dialog an toàn khi không có thao tác lưu đang chạy.
 */
function requestClose() {
  if (!store.channelSaving)
    isOpen.value = false
}

watch(isOpen, open => {
  if (!open)
    return

  if (!store.options)
    store.fetchOptions(true).catch(() => {})

  hydrateFormFromChannel()
})

watch(() => form.platform, platform => {
  if (platform !== 'zalo_personal' && activeTab.value === 'zalo_group')
    activeTab.value = 'general'

  if (isEditMode.value)
    return

  if (platform === 'zalo_personal') {
    form.auth_type = 'qr_session'
    form.status = 'disconnected'
  } else if (platform === 'zalo_oa') {
    form.auth_type = 'oauth'
    form.status = 'active'
  } else {
    form.auth_type = 'token'
    form.status = 'active'
  }
})

/**
 * CHỨC NĂNG: Đồng bộ trạng thái khi `ZaloPersonalQrPanel` quét QR / khôi phục / ngắt kết nối thành công.
 */
function onQrChannelUpdated(updatedChannel) {
  if (!updatedChannel?.id)
    return

  if (createdChannel.value?.id === updatedChannel.id)
    createdChannel.value = updatedChannel

  if (updatedChannel.external_channel_id)
    form.external_channel_id = updatedChannel.external_channel_id

  if (updatedChannel.status)
    form.status = updatedChannel.status

  emit('saved', updatedChannel)
}

/**
 * CHỨC NĂNG: Kiểm tra validation tất cả tab và gửi API tạo mới / cập nhật kênh.
 */
async function handleSubmit() {
  formErrors.value = {}
  clientErrorTabs.value = new Set()

  const validation = await formRef.value?.validate()
  if (validation && !validation.valid) {
    const errorTab = resolveFirstClientErrorTab()
    if (errorTab)
      activeTab.value = errorTab

    return
  }

  const credentials = {}
  if (isZaloOa.value) {
    if (form.app_id.trim())
      credentials.app_id = form.app_id.trim()
    if (form.app_secret.trim())
      credentials.app_secret = form.app_secret.trim()
    if (form.clear_oa_secret_key && !form.oa_secret_key.trim())
      credentials.oa_secret_key = null
    else if (form.oa_secret_key.trim())
      credentials.oa_secret_key = form.oa_secret_key.trim()
    if (form.access_token.trim())
      credentials.access_token = form.access_token.trim()
    if (form.refresh_token.trim())
      credentials.refresh_token = form.refresh_token.trim()
  } else if (!isZaloPersonal.value) {
    if (form.page_access_token.trim())
      credentials.page_access_token = form.page_access_token.trim()
    if (form.app_secret.trim())
      credentials.app_secret = form.app_secret.trim()
    if (form.verify_token.trim())
      credentials.verify_token = form.verify_token.trim()
  }

  const rawDebounce = form.debounce_seconds

  const normalizedDebounce = (rawDebounce !== null && rawDebounce !== '' && Number.isFinite(Number(rawDebounce)))
    ? clampNumber(rawDebounce, 1, 30, null)
    : null

  const nextSettings = {
    ...(activeChannel.value?.settings_json || {}),
    debounce_seconds: isZaloPersonal.value ? normalizedDebounce : null,
    human_pause_minutes: Math.max(1, Number(form.human_pause_minutes || 30)),
    ai_agent_preset_key: form.is_executive_channel ? null : (form.ai_agent_preset_key || null),
    ai_workflow_id: form.is_executive_channel ? null : (form.ai_workflow_id ? Number(form.ai_workflow_id) : null),
    ai_workflow_mode: (form.is_executive_channel || !form.ai_workflow_id) ? 'live' : (form.ai_workflow_mode === 'shadow' ? 'shadow' : 'live'),
    ai_persona_name: String(form.ai_persona_name || '').trim() || null,
    ai_split_bubbles: Boolean(form.ai_split_bubbles),
    is_executive_channel: isZaloPersonal.value ? Boolean(form.is_executive_channel) : false,
    executive_admin_user_id: isZaloPersonal.value && form.is_executive_channel
      ? (form.executive_admin_user_id || null)
      : null,
  }

  if (isZaloPersonal.value) {
    const mentionKeywords = parseListText(form.zalo_settings.mention_keywords_text, /[,;\n]+/)

    nextSettings.group_enabled = Boolean(form.zalo_settings.group_enabled)
    nextSettings.allow_direct_1on1 = Boolean(form.zalo_settings.allow_direct_1on1)
    nextSettings.group_reply_mode = form.zalo_settings.group_reply_mode || 'away_auto'
    nextSettings.group_tag_customer_mode = form.zalo_settings.group_tag_customer_mode || 'when_mentioned'
    nextSettings.group_grace_seconds = clampNumber(form.zalo_settings.group_grace_seconds, 5, 300, 35)
    nextSettings.owner_pause_minutes = clampNumber(form.zalo_settings.owner_pause_minutes, 1, 1440, 20)
    nextSettings.owner_zalo_uids = parseListText(form.zalo_settings.owner_zalo_uids_text, /[\s,;]+/)
    nextSettings.mention_keywords = mentionKeywords.length ? mentionKeywords : ['@Trợ lý', '@AI']
    nextSettings.after_hours_window = {
      start: String(form.zalo_settings.after_hours_start || '21:00').trim() || '21:00',
      end: String(form.zalo_settings.after_hours_end || '08:00').trim() || '08:00',
    }
  }

  const wasEditMode = isEditMode.value
  const targetChannelId = activeChannel.value?.id

  const payload = {
    name: form.name.trim(),
    platform: form.platform,
    auth_type: isZaloPersonal.value ? 'qr_session' : (isZaloOa.value ? 'oauth' : (form.auth_type || 'token')),
    external_channel_id: form.external_channel_id.trim() || null,
    default_ai_mode: form.default_ai_mode,
    default_writing_profile_id: form.default_writing_profile_id || null,
    default_visual_style_id: form.default_visual_style_id || null,
    status: form.status,
    settings_json: nextSettings,
    ...(Object.keys(credentials).length ? { credentials } : {}),
  }

  if (!wasEditMode && form.code.trim())
    payload.code = form.code.trim()

  try {
    const saved = wasEditMode
      ? await store.updateChannel(targetChannelId, payload)
      : await store.createChannel(payload)

    if (!wasEditMode && isZaloPersonal.value && saved?.id) {
      createdChannel.value = saved
      activeTab.value = 'connection'
      snackbar.success('Đã tạo kênh Zalo Cá nhân! Hãy quét mã QR đăng nhập ở tab Phiên QR Zalo.')
      emit('saved', saved)

      return
    }

    snackbar.success(wasEditMode ? 'Đã cập nhật kết nối nền tảng.' : 'Đã lưu kết nối nền tảng mới.')
    isOpen.value = false
    emit('saved', saved)
  } catch (err) {
    formErrors.value = fieldErrors(err)

    const serverErrorTab = tabsList.value.find(t => tabHasError(t.value))?.value
    if (serverErrorTab)
      activeTab.value = serverErrorTab

    snackbar.error(firstErrorMessage(err) || 'Không thể lưu cấu hình kết nối nền tảng.')
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="780"
    scrollable
    :persistent="store.channelSaving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :close-disabled="store.channelSaving"
      close-label="Đóng hộp thoại Kết nối nền tảng"
      @close="requestClose"
    >
      <template #header>
        <VCardItem
          :title="dialogTitle"
          :subtitle="dialogSubtitle"
        />
        <VTabs
          v-model="activeTab"
          class="px-6"
          show-arrows
        >
          <VTab
            v-for="tab in tabsList"
            :key="tab.value"
            :value="tab.value"
          >
            <VIcon
              :icon="tab.icon"
              size="18"
              class="me-2"
            />
            <span>{{ tab.label }}</span>
            <VIcon
              v-if="tabHasError(tab.value)"
              icon="tabler-alert-circle-filled"
              size="15"
              color="error"
              class="ms-1"
            />
          </VTab>
        </VTabs>
      </template>

      <VCardText>
        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <VWindow
            v-model="activeTab"
            :touch="false"
          >
            <VWindowItem
              value="general"
              eager
            >
              <ChannelConnectGeneralTab
                :form="form"
                :form-errors="formErrors"
                :is-edit-mode="isEditMode"
                :is-zalo-personal="isZaloPersonal"
                :is-zalo-oa="isZaloOa"
                :platform-items="platformItems"
                :status-items="statusItems"
                @update-field="handleFieldUpdate"
              />
            </VWindowItem>

            <VWindowItem
              value="connection"
              eager
            >
              <ChannelConnectAuthTab
                :form="form"
                :form-errors="formErrors"
                :channel="channel"
                :active-channel="activeChannel"
                :dialog-open="isOpen"
                :is-edit-mode="isEditMode"
                :is-zalo-personal="isZaloPersonal"
                :is-zalo-oa="isZaloOa"
                :zalo-callback-preview="zaloCallbackPreview"
                @update-field="handleFieldUpdate"
                @qr-channel-updated="onQrChannelUpdated"
              />
            </VWindowItem>

            <VWindowItem
              value="ai"
              eager
            >
              <ChannelConnectAiTab
                :form="form"
                :form-errors="formErrors"
                :is-zalo-personal="isZaloPersonal"
                :global-debounce-seconds="globalDebounceSeconds"
                :ai-agent-items="aiAgentItems"
                :ai-workflow-items="aiWorkflowItems"
                :executive-agent-code="executiveAgentCode"
                :admin-user-items="adminUserItems"
                :ai-mode-items="aiModeItems"
                :writing-profile-items="writingProfileItems"
                :visual-style-items="visualStyleItems"
                @update-field="handleFieldUpdate"
              />
            </VWindowItem>

            <VWindowItem
              v-if="isZaloPersonal"
              value="zalo_group"
              eager
            >
              <ZaloPersonalGroupSettings v-model="form.zalo_settings" />
            </VWindowItem>
          </VWindow>
        </VForm>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="store.channelSaving"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="submit"
            :form="formId"
            variant="flat"
            color="primary"
            prepend-icon="tabler-device-floppy"
            :loading="store.channelSaving"
          >
            {{ isEditMode ? 'Cập nhật kết nối' : (isZaloPersonal ? 'Lưu & Mở khung quét QR' : 'Lưu & Kết nối') }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
