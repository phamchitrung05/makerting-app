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
import { useOmniInboxStore } from '../stores/omniInbox'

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

const isEditMode = computed(() => Boolean(props.channel?.id))

const dialogSubtitle = computed(() => (
  isEditMode.value
    ? 'Cập nhật thông tin định danh, khóa xác thực Webhook và cấu hình AI của kênh'
    : 'Khai báo nền tảng, thông tin xác thực và chế độ AI mặc định cho kênh tương tác'
))

const form = reactive({
  name: '',
  code: '',
  platform: 'facebook_messenger',
  external_channel_id: '',
  default_ai_mode: 'ai_draft',
  default_writing_profile_id: null,
  default_visual_style_id: null,
  status: 'active',
  page_access_token: '',
  app_secret: '',
  verify_token: '',
  human_pause_minutes: 30,
})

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
    return fromApi.map(item => ({
      title: item.phase1_ready ? item.label : `${item.label} (Phase tiếp theo)`,
      value: item.value,
      disabled: !item.phase1_ready,
    }))
  }

  return [
    { title: 'Facebook Messenger', value: 'facebook_messenger', disabled: false },
    { title: 'Zalo OA (Phase tiếp theo)', value: 'zalo_oa', disabled: true },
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
  const globalDefaults = store.options?.defaults || {}
  if (props.channel) {
    form.name = props.channel.name || ''
    form.code = props.channel.code || ''
    form.platform = props.channel.platform || 'facebook_messenger'
    form.external_channel_id = props.channel.external_channel_id || ''
    form.default_ai_mode = props.channel.default_ai_mode || globalDefaults.default_ai_mode || 'ai_draft'
    form.default_writing_profile_id = props.channel.default_writing_profile_id ?? null
    form.default_visual_style_id = props.channel.default_visual_style_id ?? null
    form.status = props.channel.status || 'active'
    form.page_access_token = ''
    form.app_secret = ''
    form.verify_token = ''
    form.human_pause_minutes = Number(props.channel.settings_json?.human_pause_minutes || globalDefaults.human_pause_minutes || 30)
  } else {
    form.name = ''
    form.code = ''
    form.platform = 'facebook_messenger'
    form.external_channel_id = ''
    form.default_ai_mode = globalDefaults.default_ai_mode || 'ai_draft'
    form.default_writing_profile_id = null
    form.default_visual_style_id = null
    form.status = 'active'
    form.page_access_token = ''
    form.app_secret = ''
    form.verify_token = `omni_${Math.random().toString(36).slice(2, 10)}`
    form.human_pause_minutes = Number(globalDefaults.human_pause_minutes || 30)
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

/**
 * =====================================================================
 * CHỨC NĂNG: Kiểm tra validation và gửi API tạo mới hoặc cập nhật kênh.
 * INPUT: không (đọc từ reactive `form`).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.createChannel` / `store.updateChannel`, đóng dialog
 *              và emit `saved` khi thành công.
 * EXCEPTION: Bắt lỗi HTTP/422 vào `formErrors` và hiển thị snackbar.
 * =====================================================================
 */
async function handleSubmit() {
  formErrors.value = {}
  const validation = await formRef.value?.validate()
  if (validation && !validation.valid)
    return

  const credentials = {}
  if (form.page_access_token.trim())
    credentials.page_access_token = form.page_access_token.trim()
  if (form.app_secret.trim())
    credentials.app_secret = form.app_secret.trim()
  if (form.verify_token.trim())
    credentials.verify_token = form.verify_token.trim()

  const payload = {
    name: form.name.trim(),
    platform: form.platform,
    external_channel_id: form.external_channel_id.trim() || null,
    default_ai_mode: form.default_ai_mode,
    default_writing_profile_id: form.default_writing_profile_id || null,
    default_visual_style_id: form.default_visual_style_id || null,
    status: form.status,
    settings_json: {
      human_pause_minutes: Math.max(1, Number(form.human_pause_minutes || 30)),
    },
    ...(Object.keys(credentials).length ? { credentials } : {}),
  }

  if (!isEditMode.value && form.code.trim())
    payload.code = form.code.trim()

  try {
    const saved = isEditMode.value
      ? await store.updateChannel(props.channel.id, payload)
      : await store.createChannel(payload)

    snackbar.success(isEditMode.value ? 'Đã cập nhật kết nối nền tảng.' : 'Đã lưu kết nối nền tảng mới.')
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
                label="ID kênh trên nền tảng (Page ID / OA ID)"
                placeholder="Ví dụ: 123456789012345"
                hint="Bắt buộc nếu kết nối nhiều Page để khớp Webhook chính xác."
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
            Thông tin xác thực &amp; Webhook
          </div>

          <VRow class="mb-4">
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
            {{ isEditMode ? 'Cập nhật kết nối' : 'Lưu & Kết nối' }}
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
