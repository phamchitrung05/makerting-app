<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình vận chuyển, trạng thái & cước phí (`ShippingMetaCard`).
  =====================================================================

  CÁC HÀM/EMIT TRONG FILE:
  - update-field: cập nhật `shipment_code`, `status`, `shipping_method`,
    `carrier_name`, `tracking_code`, `shipping_fee`, `expected_at`, `note`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `form`, `isEdit`, `selectableStatuses`, `methodOptions`, `saving`, `errors`.
  - OUTPUT: Emit sự kiện cập nhật trường lên `ShippingForm`.
  =====================================================================
-->
<script setup>
import { formatShippingMoney } from '../data/shippingStaticData'

defineOptions({ name: 'ShippingMetaCard' })

const props = defineProps({
  form: { type: Object, required: true },
  isEdit: { type: Boolean, default: false },
  selectableStatuses: { type: Array, default: () => [] },
  methodOptions: { type: Array, default: () => [] },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['update-field'])
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <VCardTitle>Vận chuyển & Trạng thái</VCardTitle>
    </VCardItem>

    <VCardText>
      <VRow>
        <VCol
          v-if="!props.isEdit"
          cols="12"
        >
          <AppTextField
            :model-value="props.form.shipment_code"
            label="Mã phiếu giao (bỏ trống tự sinh)"
            placeholder="VD: SHIP-161226-001"
            :disabled="props.saving"
            :error-messages="props.errors.shipment_code"
            @update:model-value="val => emit('update-field', 'shipment_code', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppSelect
            :model-value="props.form.status"
            label="Trạng thái phiếu"
            :items="props.selectableStatuses"
            item-title="label"
            item-value="value"
            :disabled="props.saving"
            :error-messages="props.errors.status"
            @update:model-value="val => emit('update-field', 'status', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppSelect
            :model-value="props.form.shipping_method"
            label="Hình thức vận chuyển"
            :items="props.methodOptions"
            item-title="label"
            item-value="value"
            :disabled="props.saving"
            :error-messages="props.errors.shipping_method"
            @update:model-value="val => emit('update-field', 'shipping_method', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppTextField
            :model-value="props.form.carrier_name"
            label="Đơn vị vận chuyển / Chành xe"
            placeholder="VD: Giao Hàng Nhanh, Xe Thành Bưởi..."
            :disabled="props.saving"
            :error-messages="props.errors.carrier_name"
            @update:model-value="val => emit('update-field', 'carrier_name', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppTextField
            :model-value="props.form.tracking_code"
            label="Mã vận đơn / Số xe"
            placeholder="Nhập mã vận đơn..."
            :disabled="props.saving"
            :error-messages="props.errors.tracking_code"
            @update:model-value="val => emit('update-field', 'tracking_code', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppTextField
            :model-value="props.form.shipping_fee"
            type="number"
            min="0"
            label="Cước phí chuyến giao này (₫)"
            hint="Lưu riêng cho từng đợt, không làm thay đổi tổng tiền đơn đã chốt"
            persistent-hint
            :disabled="props.saving"
            :error-messages="props.errors.shipping_fee"
            @update:model-value="val => emit('update-field', 'shipping_fee', Number(val) || 0)"
          />
          <div class="text-caption text-medium-emphasis mt-1">
            Hiển thị: <span class="font-weight-medium">{{ formatShippingMoney(props.form.shipping_fee) }}</span>
          </div>
        </VCol>

        <VCol cols="12">
          <AppTextField
            :model-value="props.form.expected_at"
            type="datetime-local"
            label="Dự kiến giao"
            :disabled="props.saving"
            :error-messages="props.errors.expected_at"
            @update:model-value="val => emit('update-field', 'expected_at', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppTextarea
            :model-value="props.form.note"
            label="Ghi chú nội bộ đợt xuất"
            rows="3"
            placeholder="VD: Khách dặn giao buổi sáng, gọi trước 30 phút..."
            :disabled="props.saving"
            :error-messages="props.errors.note"
            @update:model-value="val => emit('update-field', 'note', val)"
          />
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
