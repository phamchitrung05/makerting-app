<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột phải trang Tạo khách hàng (Trạng thái, Lịch sử
  đơn hàng gần nhất và Ảnh đại diện).
  =====================================================================

  Hiển thị 2 thẻ VCard chuẩn Vuexy bên cột phụ (`md="4"`):
  1. Trạng thái khách hàng & Lịch sử đơn hàng gần nhất (`is_active`, `last_order`).
  2. `CustomerAvatarCard` (tải lên / chọn từ Media Library, nối API `avatar_media_id`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - statusOptionByValue(value): lấy metadata màu sắc hiển thị theo cờ `is_active`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `errors`, `disabled`; models `form` (`defineModel('form')`) và `pendingFile`.
  - OUTPUT: cập nhật `form.is_active`, `form.last_order`, `form.avatar_media_id`, `pendingFile`.
  =====================================================================
-->
<script setup>
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { CUSTOMER_STATUS_OPTIONS } from '../data/customerStaticData'
import CustomerAvatarCard from './CustomerAvatarCard.vue'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const { flatpickrDateFormat } = useSiteDateFormat()

const form = defineModel('form', { type: Object, required: true })
const pendingFile = defineModel('pendingFile', { type: Object, default: null })

/**
 * CHỨC NĂNG: Tìm cấu hình màu sắc Vuetify tương ứng giá trị `is_active`.
 * INPUT: value (boolean). OUTPUT: Object.
 */
function statusOptionByValue(value) {
  return CUSTOMER_STATUS_OPTIONS.find(opt => opt.value === Boolean(value)) || CUSTOMER_STATUS_OPTIONS[0]
}
</script>

<template>
  <div>
    <!-- Card 1: Trạng thái khách hàng & Lịch sử đơn hàng gần nhất -->
    <VCard
      title="Trạng thái & Đơn hàng"
      class="mb-6"
    >
      <VCardText class="d-flex flex-column gap-4">
        <AppSelect
          v-model="form.is_active"
          label="Trạng thái khách hàng"
          :items="CUSTOMER_STATUS_OPTIONS"
          :disabled="props.disabled"
          :error-messages="props.errors.is_active"
        >
          <template #selection="{ item }">
            <div class="d-flex align-center gap-2">
              <VBadge
                dot
                inline
                :color="statusOptionByValue(item.value).color"
              />
              <span class="text-body-2 text-high-emphasis">
                {{ item.title }}
              </span>
            </div>
          </template>
        </AppSelect>

        <AppDateTimePicker
          v-model="form.last_order"
          label="Lịch sử đơn hàng gần nhất"
          placeholder="Chưa có lịch sử đơn hàng"
          :config="{ dateFormat: flatpickrDateFormat }"
          readonly
          :error-messages="props.errors.last_order"
        />
      </VCardText>
    </VCard>

    <!-- Card 2: Ảnh đại diện (nối API Media + slot customer.avatar) -->
    <CustomerAvatarCard
      v-model="form.avatar_media_id"
      v-model:pending-file="pendingFile"
      :preview-url="form.avatar_url"
      :error-message="props.errors.avatar_media_id"
      :disabled="props.disabled"
    />
  </div>
</template>
