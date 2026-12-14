<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Kết nối & Xác thực" trong `ChannelConnectDialog.vue`.
  =====================================================================

  Hiển thị đúng giao diện xác thực theo nền tảng đang chọn:
  - `zalo_personal`: nhúng `ZaloPersonalQrPanel` (quét QR, trạng thái phiên,
  khôi phục hoặc ngắt kết nối).
  - `zalo_oa`: thông báo Callback URL OAuth v4 + các trường App ID, App Secret,
  OA Secret Key (+ checkbox xóa khóa cũ), Access Token và Refresh Token.
  - `facebook_messenger` / khác: Page Access Token, App Secret, Verify Token.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `form`, `formErrors`, `channel`, `activeChannel`, `dialogOpen`,
  `isEditMode`, `isZaloPersonal`, `isZaloOa`, `zaloCallbackPreview`.
  - OUTPUT: Emit `update-field(key, value)`, `qr-channel-updated(channel)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import ZaloPersonalQrPanel from '../ZaloPersonalQrPanel.vue'

defineProps({
  form: { type: Object, required: true },
  formErrors: { type: Object, default: () => ({}) },
  channel: { type: Object, default: null },
  activeChannel: { type: Object, default: null },
  dialogOpen: { type: Boolean, default: false },
  isEditMode: { type: Boolean, default: false },
  isZaloPersonal: { type: Boolean, default: false },
  isZaloOa: { type: Boolean, default: false },
  zaloCallbackPreview: { type: String, default: '' },
})

const emit = defineEmits(['updateField', 'qrChannelUpdated'])

/**
 * CHỨC NĂNG: Phát cập nhật 1 trường xác thực lên `ChannelConnectDialog`.
 * INPUT: key (string), value (any). OUTPUT: void.
 */
function updateField(key, value) {
  emit('updateField', key, value)
}
</script>

<template>
  <div v-if="isZaloPersonal">
    <ZaloPersonalQrPanel
      :channel="activeChannel"
      :active="dialogOpen"
      @channel-updated="ch => emit('qrChannelUpdated', ch)"
    />
  </div>

  <div v-else-if="isZaloOa">
    <VAlert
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

    <VRow>
      <VCol cols="12">
        <AppTextField
          :model-value="form.app_id"
          :label="isEditMode ? 'Zalo App ID (để trống nếu giữ nguyên)' : 'Zalo App ID *'"
          :placeholder="channel?.app_id || 'Ví dụ: 1145680233810014809'"
          :error-messages="formErrors['credentials.app_id']"
          :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập Zalo App ID']"
          @update:model-value="val => updateField('app_id', val)"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          :model-value="form.app_secret"
          :label="isEditMode ? 'App Secret Key — OAuth v4 (để trống nếu giữ nguyên)' : 'App Secret Key (OAuth v4) *'"
          :placeholder="channel?.credentials_masked?.app_secret ? `Đang lưu: ${channel.credentials_masked.app_secret}` : 'Khóa bí mật của ứng dụng'"
          hint="Zalo Developers → Cài đặt → Thông tin ứng dụng (đổi & làm mới OAuth token)."
          persistent-hint
          type="password"
          :error-messages="formErrors['credentials.app_secret']"
          :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập App Secret Key từ Zalo Developers']"
          @update:model-value="val => updateField('app_secret', val)"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          :model-value="form.oa_secret_key"
          :label="isEditMode ? 'OA Secret Key — Webhook (để trống nếu giữ nguyên)' : 'OA Secret Key — Webhook (có thể bổ sung sau)'"
          :placeholder="channel?.credentials_masked?.oa_secret_key ? `Đang lưu: ${channel.credentials_masked.oa_secret_key}` : 'Khóa bí mật Webhook OA (không bắt buộc khi mới tạo)'"
          hint="Zalo Developers → Webhook → OA Secret Key. Nếu chưa có, có thể bỏ trống để webhook tạm trả 200 rồi bổ sung sau."
          persistent-hint
          type="password"
          :error-messages="formErrors['credentials.oa_secret_key']"
          :rules="[]"
          @update:model-value="val => { updateField('oa_secret_key', val); if (val?.trim()) updateField('clear_oa_secret_key', false) }"
        />
        <VCheckbox
          v-if="isEditMode && channel?.credentials_masked?.oa_secret_key"
          :model-value="form.clear_oa_secret_key"
          class="mt-1"
          density="compact"
          hide-details
          label="Xóa OA Secret Key hiện tại (quay về chế độ chờ HTTP 200 để thiết lập Webhook URL)"
          @update:model-value="val => updateField('clear_oa_secret_key', Boolean(val))"
        />
      </VCol>

      <VCol cols="12">
        <AppTextarea
          :model-value="form.access_token"
          label="OA Access Token (tùy chọn — bỏ trống nếu bấm Ủy quyền Zalo OAuth sau khi lưu)"
          :placeholder="channel?.credentials_masked?.access_token ? `Đang lưu: ${channel.credentials_masked.access_token}` : 'Dán Access Token hiện có hoặc để trống để ủy quyền qua OAuth v4'"
          rows="2"
          @update:model-value="val => updateField('access_token', val)"
        />
      </VCol>

      <VCol cols="12">
        <AppTextField
          :model-value="form.refresh_token"
          label="Refresh Token (tùy chọn)"
          :placeholder="channel?.credentials_masked?.refresh_token ? `Đang lưu: ${channel.credentials_masked.refresh_token}` : 'Tự động cấp khi ủy quyền Zalo OA OAuth v4'"
          type="password"
          @update:model-value="val => updateField('refresh_token', val)"
        />
      </VCol>
    </VRow>
  </div>

  <VRow v-else>
    <VCol cols="12">
      <AppTextarea
        :model-value="form.page_access_token"
        :label="isEditMode ? 'Access Token (để trống nếu giữ nguyên)' : 'Access Token *'"
        :placeholder="channel?.credentials_masked?.page_access_token ? `Đang lưu: ${channel.credentials_masked.page_access_token}` : 'Dán Page Access Token từ Developer Dashboard...'"
        rows="2"
        :error-messages="formErrors['credentials.page_access_token']"
        :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập Access Token']"
        @update:model-value="val => updateField('page_access_token', val)"
      />
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <AppTextField
        :model-value="form.app_secret"
        :label="isEditMode ? 'App Secret (để trống nếu giữ nguyên)' : 'App Secret *'"
        :placeholder="channel?.credentials_masked?.app_secret ? `Đang lưu: ${channel.credentials_masked.app_secret}` : 'Dùng xác thực chữ ký Webhook'"
        type="password"
        :error-messages="formErrors['credentials.app_secret']"
        :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập App Secret để xác thực Webhook']"
        @update:model-value="val => updateField('app_secret', val)"
      />
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <AppTextField
        :model-value="form.verify_token"
        :label="isEditMode ? 'Webhook Verify Token (để trống nếu giữ nguyên)' : 'Webhook Verify Token *'"
        :placeholder="channel?.credentials_masked?.verify_token ? `Đang lưu: ${channel.credentials_masked.verify_token}` : 'Chuỗi tự đặt để khớp khi verify Webhook'"
        :error-messages="formErrors['credentials.verify_token']"
        :rules="isEditMode ? [] : [v => !!v?.trim() || 'Vui lòng nhập Verify Token']"
        @update:model-value="val => updateField('verify_token', val)"
      />
    </VCol>
  </VRow>
</template>
