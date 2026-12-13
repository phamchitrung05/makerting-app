<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog "Kết nối nền tảng" chuẩn 3 vùng AppDialogLayout
  phục vụ thêm mới hoặc chỉnh sửa cấu hình kênh chat OmniInbox.
  =====================================================================

  Tuân thủ chuẩn Mục 4 & 7.4 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - Header cố định dùng `VCardItem` qua props `title` & `subtitle` của
  `AppDialogLayout` (nút đóng `DialogCloseBtn` nổi ở góc phải).
  - Body duy nhất cuộn bọc `<VCardText>` + `<VForm :id="formId">`.
  - Footer cố định dùng `<VCardActions class="justify-end">` và nút submit
  `type="submit" :form="formId"` để hỗ trợ nhấn Enter gửi form.
  - Chỉ dọn dẹp state ở `@after-leave="resetAfterLeave"`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - platformItems / aiModeItems / statusItems: danh sách option chuẩn hóa.
  - dialogSubtitle: mô tả động theo trạng thái thêm mới hoặc chỉnh sửa.
  - hydrateFormFromChannel(): nạp dữ liệu kênh vào form khi mở dialog.
  - resetAfterLeave(): xóa dữ liệu tạm sau khi hiệu ứng đóng dialog hoàn tất.
  - requestClose(): đóng dialog an toàn khi không đang lưu.
  - handleSubmit(): validate form và gọi store tạo mới hoặc cập nhật kênh.
  - watcher isOpen: nạp form mỗi khi mở dialog.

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
import ZaloPersonalGroupSettings from '../ZaloPersonalGroupSettings.vue'
import ZaloPersonalQrPanel from '../ZaloPersonalQrPanel.vue'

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
const formId = useId()
const createdChannel = ref(null)

const activeChannel = computed(() => createdChannel.value || props.channel)
const isEditMode = computed(() => Boolean(activeChannel.value?.id))
const isZaloOa = computed(() => form.platform === 'zalo_oa')
const isZaloPersonal = computed(() => form.platform === 'zalo_personal')
const zaloCallbackPreview = computed(() => activeChannel.value?.oauth_callback_url || `${window.location.origin}/api/v1/admin/omni-inbox/channels/oauth/zalo_oa/callback`)

const dialogSubtitle = computed(() => (
  isEditMode.value
    ? 'Cập nhật thông tin định danh, khóa xác thực Webhook và cấu hình AI của kênh'
    : 'Khai báo nền tảng, thông tin xác thực và chế độ AI mặc định cho kênh tương tác'
))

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
  human_pause_minutes: 30,
  ai_persona_name: '',
  ai_split_bubbles: true,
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
    { title: 'Tạm dừng', value: 'paused' },
    { title: 'Ngắt kết nối', value: 'disconnected' },
  ]
})

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp dữ liệu kênh (chế độ sửa) hoặc giá trị mặc định (chế độ tạo).
 * INPUT: không (đọc từ props.channel).
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật reactive `form` và xóa `formErrors`.
 * =====================================================================
 */
function hydrateFormFromChannel() {
  formErrors.value = {}
  createdChannel.value = null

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
    form.human_pause_minutes = Number(props.channel.settings_json?.human_pause_minutes || globalDefaults.human_pause_minutes || 30)
    form.ai_persona_name = props.channel.settings_json?.ai_persona_name || ''
    form.ai_split_bubbles = props.channel.settings_json?.ai_split_bubbles === undefined ? true : Boolean(props.channel.settings_json.ai_split_bubbles)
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
    form.human_pause_minutes = Number(globalDefaults.human_pause_minutes || 30)
    form.ai_persona_name = ''
    form.ai_split_bubbles = true
    form.zalo_settings = defaultZaloSettings()
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Dọn state form sau khi animation đóng dialog hoàn tất.
 * INPUT: không.
 * OUTPUT: void.
 * SIDE EFFECT: Reset validation & dữ liệu form khi `!isOpen.value`.
 * =====================================================================
 */
function resetAfterLeave() {
  if (isOpen.value)
    return

  createdChannel.value = null
  formErrors.value = {}
  formRef.value?.resetValidation()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng dialog an toàn khi không có thao tác lưu đang chạy.
 * INPUT: không.
 * OUTPUT: void.
 * =====================================================================
 */
function requestClose() {
  if (!store.channelSaving)
    isOpen.value = false
}

watch(isOpen, open => {
  if (open)
    hydrateFormFromChannel()
})

watch(() => form.platform, platform => {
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
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra validation và gửi API tạo mới hoặc cập nhật kênh.
 * INPUT: không (đọc từ reactive `form`).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.createChannel` / `store.updateChannel`, đóng dialog
 *              và emit `saved` khi thành công (riêng Zalo Cá nhân mới tạo sẽ
 *              giữ dialog mở để quét QR ngay lập tức).
 * EXCEPTION: Bắt lỗi HTTP/422 vào `formErrors` và hiển thị snackbar.
 * =====================================================================
 */
async function handleSubmit() {
  formErrors.value = {}

  const validation = await formRef.value?.validate()
  if (validation && !validation.valid)
    return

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

  const nextSettings = {
    ...(activeChannel.value?.settings_json || {}),
    human_pause_minutes: Math.max(1, Number(form.human_pause_minutes || 30)),
    ai_persona_name: String(form.ai_persona_name || '').trim() || null,
    ai_split_bubbles: Boolean(form.ai_split_bubbles),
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
      snackbar.success('Đã tạo kênh Zalo Cá nhân! Hãy bấm "Tạo mã QR đăng nhập" để quét.')
      emit('saved', saved)

      return
    }

    snackbar.success(wasEditMode ? 'Đã cập nhật kết nối nền tảng.' : 'Đã lưu kết nối nền tảng mới.')
    isOpen.value = false
    emit('saved', saved)
  } catch (err) {
    formErrors.value = fieldErrors(err)
    snackbar.error(firstErrorMessage(err) || 'Không thể lưu cấu hình kết nối nền tảng.')
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="720"
    scrollable
    :persistent="store.channelSaving"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Kết nối nền tảng"
      :subtitle="dialogSubtitle"
      :close-disabled="store.channelSaving"
      close-label="Đóng hộp thoại Kết nối nền tảng"
      @close="requestClose"
    >
      <VCardText>
        <VForm
          :id="formId"
          ref="formRef"
          @submit.prevent="handleSubmit"
        >
          <div class="text-subtitle-1 font-weight-medium mb-3">
            Thông tin định danh kênh
          </div>

          <VRow class="mb-4">
            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.name"
                label="Tên kênh hiển thị *"
                placeholder="Ví dụ: Fanpage Xưởng In Bao Bì"
                :rules="[v => !!v?.trim() || 'Vui lòng nhập tên kênh']"
                :error-messages="formErrors.name"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.platform"
                label="Nền tảng *"
                :items="platformItems"
                item-title="title"
                item-value="value"
                :item-props="item => ({ disabled: item.disabled })"
                :disabled="isEditMode"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.external_channel_id"
                :label="isZaloPersonal ? 'UID Zalo Cá nhân (tự điền sau khi quét QR)' : (isZaloOa ? 'OA ID trên Zalo (không phải App ID)' : 'ID kênh trên nền tảng (Page ID / OA ID)')"
                :placeholder="isZaloPersonal ? 'Tự động cập nhật khi quét QR thành công' : (isZaloOa ? 'Ví dụ: 579745863508352884 (recipient.id)' : 'Ví dụ: 123456789012345')"
                :hint="isZaloPersonal ? 'UID tài khoản Zalo phụ sẽ tự động đồng bộ sau khi đăng nhập QR.' : (isZaloOa ? 'Điền OA ID (recipient.id trong Webhook), hoặc để trống nếu chỉ dùng 1 OA. KHÔNG điền App ID.' : 'Bắt buộc nếu kết nối nhiều Page để khớp Webhook chính xác.')"
                :disabled="isZaloPersonal"
                persistent-hint
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.code"
                label="Mã định danh Webhook (tùy chọn)"
                placeholder="Bỏ trống để hệ thống tự sinh"
                :disabled="isEditMode"
                :error-messages="formErrors.code"
              />
            </VCol>
          </VRow>

          <VDivider class="mb-4" />

          <div class="text-subtitle-1 font-weight-medium mb-3">
            {{ isZaloPersonal ? 'Đăng nhập phiên QR Zalo Cá nhân' : (isZaloOa ? 'Thông tin xác thực Zalo OA & OAuth v4' : 'Thông tin xác thực & Webhook') }}
          </div>

          <template v-if="isZaloPersonal">
            <ZaloPersonalQrPanel
              :channel="activeChannel"
              :active="isOpen"
              @channel-updated="onQrChannelUpdated"
            />

            <VDivider class="mb-4" />

            <ZaloPersonalGroupSettings v-model="form.zalo_settings" />
          </template>

          <VAlert
            v-if="isZaloOa"
            type="info"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            <div class="text-body-2">
              Callback URL khai báo trong <strong>Zalo Developers &rarr; Đăng nhập Zalo &rarr; Official Account</strong>:
              <br>
              <code class="text-caption">{{ zaloCallbackPreview }}</code>
            </div>
          </VAlert>

          <VRow
            v-if="isZaloOa"
            class="mb-4"
          >
            <VCol cols="12">
              <AppTextField
                v-model="form.app_id"
                :label="isEditMode ? 'Zalo App ID (để trống nếu giữ nguyên)' : 'Zalo App ID *'"
                :placeholder="channel?.app_id || 'Ví dụ: 1145680233810014809'"
                :error-messages="formErrors['credentials.app_id']"
                :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập Zalo App ID']"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.app_secret"
                :label="isEditMode ? 'App Secret Key — OAuth v4 (để trống nếu giữ nguyên)' : 'App Secret Key (OAuth v4) *'"
                :placeholder="channel?.credentials_masked?.app_secret ? `Đang lưu: ${channel.credentials_masked.app_secret}` : 'Khóa bí mật của ứng dụng'"
                hint="Zalo Developers → Cài đặt → Thông tin ứng dụng (đổi & làm mới OAuth token)."
                persistent-hint
                type="password"
                :error-messages="formErrors['credentials.app_secret']"
                :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập App Secret Key từ Zalo Developers']"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.oa_secret_key"
                :label="isEditMode ? 'OA Secret Key — Webhook (để trống nếu giữ nguyên)' : 'OA Secret Key — Webhook (có thể bổ sung sau)'"
                :placeholder="channel?.credentials_masked?.oa_secret_key ? `Đang lưu: ${channel.credentials_masked.oa_secret_key}` : 'Khóa bí mật Webhook OA (không bắt buộc khi mới tạo)'"
                hint="Zalo Developers → Webhook → OA Secret Key. Nếu chưa có, có thể bỏ trống để webhook tạm trả 200 (chưa lưu tin nhắn) rồi bổ sung sau."
                persistent-hint
                type="password"
                :error-messages="formErrors['credentials.oa_secret_key']"
                :rules="[]"
                @update:model-value="val => { if (val?.trim()) form.clear_oa_secret_key = false }"
              />
              <VCheckbox
                v-if="isEditMode && channel?.credentials_masked?.oa_secret_key"
                v-model="form.clear_oa_secret_key"
                class="mt-1"
                density="compact"
                hide-details
                label="Xóa OA Secret Key hiện tại (quay về chế độ chờ HTTP 200 để thiết lập Webhook URL)"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.access_token"
                label="OA Access Token (tùy chọn — bỏ trống nếu bấm Ủy quyền Zalo OAuth sau khi lưu)"
                :placeholder="channel?.credentials_masked?.access_token ? `Đang lưu: ${channel.credentials_masked.access_token}` : 'Dán Access Token hiện có hoặc để trống để ủy quyền qua OAuth v4'"
                rows="2"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="form.refresh_token"
                label="Refresh Token (tùy chọn)"
                :placeholder="channel?.credentials_masked?.refresh_token ? `Đang lưu: ${channel.credentials_masked.refresh_token}` : 'Tự động cấp khi ủy quyền Zalo OA OAuth v4'"
                type="password"
              />
            </VCol>
          </VRow>

          <VRow
            v-else-if="!isZaloPersonal"
            class="mb-4"
          >
            <VCol cols="12">
              <AppTextarea
                v-model="form.page_access_token"
                :label="isEditMode ? 'Access Token (để trống nếu giữ nguyên)' : 'Access Token *'"
                :placeholder="channel?.credentials_masked?.page_access_token ? `Đang lưu: ${channel.credentials_masked.page_access_token}` : 'Dán Page Access Token từ Developer Dashboard...'"
                rows="2"
                :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập Access Token']"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.app_secret"
                :label="isEditMode ? 'App Secret (để trống nếu giữ nguyên)' : 'App Secret *'"
                :placeholder="channel?.credentials_masked?.app_secret ? `Đang lưu: ${channel.credentials_masked.app_secret}` : 'Dùng xác thực chữ ký Webhook'"
                type="password"
                :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập App Secret để xác thực Webhook']"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppTextField
                v-model="form.verify_token"
                :label="isEditMode ? 'Webhook Verify Token (để trống nếu giữ nguyên)' : 'Webhook Verify Token *'"
                :placeholder="channel?.credentials_masked?.verify_token ? `Đang lưu: ${channel.credentials_masked.verify_token}` : 'Chuỗi tự đặt để khớp khi verify Webhook'"
                :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập Verify Token']"
              />
            </VCol>
          </VRow>

          <VDivider class="mb-4" />

          <div class="text-subtitle-1 font-weight-medium mb-3">
            Cấu hình điều phối AI
          </div>

          <VRow>
            <VCol
              cols="12"
              md="4"
            >
              <AppSelect
                v-model="form.default_ai_mode"
                label="Chế độ AI mặc định"
                :items="aiModeItems"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <AppTextField
                v-model.number="form.human_pause_minutes"
                label="Tạm dừng AI khi nhân viên chat (phút)"
                type="number"
                min="1"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <AppSelect
                v-model="form.status"
                label="Trạng thái"
                :items="statusItems"
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.default_writing_profile_id"
                label="Writing Style riêng cho kênh (tùy chọn)"
                :items="writingProfileItems"
                item-title="title"
                item-value="value"
                clearable
              />
            </VCol>

            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="form.default_visual_style_id"
                label="Visual Style riêng cho kênh (tùy chọn)"
                :items="visualStyleItems"
                item-title="title"
                item-value="value"
                clearable
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="form.ai_persona_name"
                label="Tên xưng hô Trợ lý AI trên kênh (tùy chọn)"
                placeholder="Ví dụ: Hoa, Thảo Nhi, Trợ lý Xưởng In..."
                hint="AI sẽ dùng tên này khi chào, giới thiệu hoặc ký tên trên kênh này (giữ nguyên đại từ của Writing Style); trong nhóm chat hỗ trợ gọi @Tên_này. Bỏ trống nếu không đặt tên riêng."
                persistent-hint
                clearable
                :maxlength="60"
                :error-messages="formErrors['settings_json.ai_persona_name']"
              />
            </VCol>

            <VCol cols="12">
              <VSwitch
                v-model="form.ai_split_bubbles"
                label="Tự tách câu trả lời AI thành 2–3 tin nhắn ngắn liên tiếp (chỉ gọi AI 1 lần)"
                color="primary"
                hint="Khi AI trả lời nhiều ý cách nhau bằng dòng trống, hệ thống tự gửi nối tiếp từng bong bóng gọn (tối đa 3 tin) giống nhịp chat tự nhiên."
                persistent-hint
              />
            </VCol>
          </VRow>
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
