<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab "Thông tin chung" trong `ChannelConnectDialog.vue`.
  =====================================================================

  Hiển thị và chỉnh sửa nhóm trường định danh cốt lõi của kênh kết nối:
  - Tên kênh hiển thị (`name`), Nền tảng (`platform`), Trạng thái (`status`).
  - ID kênh trên nền tảng (`external_channel_id`) và Mã định danh Webhook (`code`).

  CÁC HÀM/COMPUTED TRONG FILE:
  - updateField(key, value): phát sự kiện `update-field` lên dialog cha.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `form`, `formErrors`, `isEditMode`, `isZaloPersonal`,
  `isZaloOa`, `platformItems`, `statusItems`.
  - OUTPUT: Emit `update-field(key, value)`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */

defineProps({
  form: { type: Object, required: true },
  formErrors: { type: Object, default: () => ({}) },
  isEditMode: { type: Boolean, default: false },
  isZaloPersonal: { type: Boolean, default: false },
  isZaloOa: { type: Boolean, default: false },
  platformItems: { type: Array, default: () => [] },
  statusItems: { type: Array, default: () => [] },
})

const emit = defineEmits(['updateField'])

/**
 * CHỨC NĂNG: Phát cập nhật 1 trường form lên `ChannelConnectDialog` (giữ one-way data flow).
 * INPUT: key (string), value (any). OUTPUT: void.
 */
function updateField(key, value) {
  emit('updateField', key, value)
}
</script>

<template>
  <VRow>
    <VCol
      cols="12"
      md="6"
    >
      <AppTextField
        :model-value="form.name"
        label="Tên kênh hiển thị *"
        placeholder="Ví dụ: Fanpage Xưởng In Bao Bì"
        :rules="[v => !!v?.trim() || 'Vui lòng nhập tên kênh']"
        :error-messages="formErrors.name"
        @update:model-value="val => updateField('name', val)"
      />
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <AppSelect
        :model-value="form.platform"
        label="Nền tảng *"
        :items="platformItems"
        item-title="title"
        item-value="value"
        :item-props="item => ({ disabled: item.disabled })"
        :disabled="isEditMode"
        @update:model-value="val => updateField('platform', val)"
      />
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <AppSelect
        :model-value="form.status"
        label="Trạng thái kênh"
        :items="statusItems"
        item-title="title"
        item-value="value"
        :error-messages="formErrors.status"
        @update:model-value="val => updateField('status', val)"
      />
    </VCol>

    <VCol
      cols="12"
      md="6"
    >
      <AppTextField
        :model-value="form.code"
        label="Mã định danh Webhook (tùy chọn)"
        placeholder="Bỏ trống để hệ thống tự sinh"
        :disabled="isEditMode"
        :error-messages="formErrors.code"
        @update:model-value="val => updateField('code', val)"
      />
    </VCol>

    <VCol cols="12">
      <AppTextField
        :model-value="form.external_channel_id"
        :label="isZaloPersonal ? 'UID Zalo Cá nhân (tự điền sau khi quét QR)' : (isZaloOa ? 'OA ID trên Zalo (không phải App ID)' : 'ID kênh trên nền tảng (Page ID / OA ID)')"
        :placeholder="isZaloPersonal ? 'Tự động cập nhật khi quét QR thành công' : (isZaloOa ? 'Ví dụ: 579745863508352884 (recipient.id)' : 'Ví dụ: 123456789012345')"
        :hint="isZaloPersonal ? 'UID tài khoản Zalo phụ sẽ tự động đồng bộ sau khi đăng nhập QR.' : (isZaloOa ? 'Điền OA ID (recipient.id trong Webhook), hoặc để trống nếu chỉ dùng 1 OA. KHÔNG điền App ID.' : 'Bắt buộc nếu kết nối nhiều Page để khớp Webhook chính xác.')"
        :disabled="isZaloPersonal"
        :error-messages="formErrors.external_channel_id"
        persistent-hint
        @update:model-value="val => updateField('external_channel_id', val)"
      />
    </VCol>
  </VRow>
</template>
