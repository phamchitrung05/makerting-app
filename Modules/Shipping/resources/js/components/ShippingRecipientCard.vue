<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối thông tin người nhận riêng cho đợt giao (`ShippingRecipientCard`).
  =====================================================================

  CÁC HÀM/EMIT TRONG FILE:
  - update-field: cập nhật `recipient_name`, `recipient_phone`, `shipping_address`.
  - copy-customer: sao chép nhanh thông tin từ hồ sơ `Customer` đang chọn.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `form`, `selectedCustomer`, `saving`, `errors`.
  - OUTPUT: Emit sự kiện cập nhật lên `ShippingForm`.
  =====================================================================
-->
<script setup>
defineOptions({ name: 'ShippingRecipientCard' })

const props = defineProps({
  form: { type: Object, required: true },
  selectedCustomer: { type: Object, default: null },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['update-field', 'copy-customer'])
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <VCardTitle>Thông tin người nhận chuyến này</VCardTitle>
      <VCardSubtitle>
        Gợi ý từ hồ sơ Khách hàng, có thể chỉnh riêng nếu giao tới chi nhánh hoặc kho khác
      </VCardSubtitle>

      <template #append>
        <VBtn
          v-if="props.selectedCustomer"
          size="small"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-copy"
          :disabled="props.saving"
          @click="emit('copy-customer')"
        >
          Lấy lại từ hồ sơ khách
        </VBtn>
      </template>
    </VCardItem>

    <VCardText>
      <VRow>
        <VCol
          cols="12"
          sm="6"
        >
          <AppTextField
            :model-value="props.form.recipient_name"
            label="Tên người nhận"
            placeholder="Tên người nhận hàng..."
            :disabled="props.saving"
            :error-messages="props.errors.recipient_name"
            @update:model-value="val => emit('update-field', 'recipient_name', val)"
          />
        </VCol>

        <VCol
          cols="12"
          sm="6"
        >
          <AppTextField
            :model-value="props.form.recipient_phone"
            label="SĐT người nhận"
            placeholder="09xx..."
            :disabled="props.saving"
            :error-messages="props.errors.recipient_phone"
            @update:model-value="val => emit('update-field', 'recipient_phone', val)"
          />
        </VCol>

        <VCol cols="12">
          <AppTextarea
            :model-value="props.form.shipping_address"
            label="Địa chỉ giao nhận chi tiết"
            rows="2"
            placeholder="Số nhà, đường, phường/xã, quận/huyện, tỉnh/thành hoặc tên chành xe..."
            :disabled="props.saving"
            :error-messages="props.errors.shipping_address"
            @update:model-value="val => emit('update-field', 'shipping_address', val)"
          />
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
