<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối chọn Khách hàng, Loại phiếu & Đơn hàng nguồn (`ShippingSourceCard`).
  =====================================================================

  CÁC HÀM/EMIT TRONG FILE:
  - update-field: cập nhật trường trong `form` ở component cha.
  - update:customerSearch / update:orderSearch: từ khóa autocomplete.
  - customer-change / order-select: đồng bộ danh sách lô ký gửi hoặc sản phẩm đơn.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `form`, `isConsignment`, `isStockLocked`, `saving`, `errors`, danh sách gợi ý.
  - OUTPUT: Emit sự kiện thay đổi lên `ShippingForm`.
  =====================================================================
-->
<script setup>
defineOptions({ name: 'ShippingSourceCard' })

const props = defineProps({
  form: { type: Object, required: true },
  shipmentTypeOptions: { type: Array, default: () => [] },
  customerOptions: { type: Array, default: () => [] },
  customerSearch: { type: String, default: '' },
  loadingCustomers: { type: Boolean, default: false },
  orderOptions: { type: Array, default: () => [] },
  orderSearch: { type: String, default: '' },
  loadingOrders: { type: Boolean, default: false },
  isConsignment: { type: Boolean, default: true },
  isStockLocked: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits([
  'update-field',
  'update:customerSearch',
  'update:orderSearch',
  'customer-change',
  'order-select',
])
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <VCardTitle>Khách hàng & Nguồn xuất hàng</VCardTitle>
      <VCardSubtitle>
        Chọn xuất từ Kho hàng ký gửi (nhiều lô cùng khách) hoặc giao thẳng đơn lấy 1 lần
      </VCardSubtitle>
    </VCardItem>

    <VCardText>
      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <AppSelect
            :model-value="props.form.shipment_type"
            label="Loại phiếu giao"
            :items="props.shipmentTypeOptions"
            item-title="label"
            item-value="value"
            :disabled="props.saving || props.isStockLocked"
            :error-messages="props.errors.shipment_type"
            @update:model-value="val => emit('update-field', 'shipment_type', val)"
          />
        </VCol>

        <VCol
          cols="12"
          md="6"
        >
          <AppAutocomplete
            :model-value="props.form.customer_id"
            :search="props.customerSearch"
            label="Khách hàng"
            placeholder="Tìm tên hoặc SĐT khách..."
            :items="props.customerOptions"
            item-title="name"
            item-value="id"
            :loading="props.loadingCustomers"
            :disabled="props.saving || props.isStockLocked"
            :error-messages="props.errors.customer_id"
            clearable
            @update:search="val => emit('update:customerSearch', val || '')"
            @update:model-value="val => { emit('update-field', 'customer_id', val); emit('customer-change', val) }"
          >
            <template #item="{ props: itemProps, item }">
              <VListItem
                v-bind="itemProps"
                :subtitle="item.raw.phone || item.raw.address || ''"
              />
            </template>
          </AppAutocomplete>
        </VCol>

        <VCol
          v-if="!props.isConsignment"
          cols="12"
        >
          <AppAutocomplete
            :model-value="props.form.order_id"
            :search="props.orderSearch"
            label="Đơn hàng giao thẳng (tùy chọn)"
            placeholder="Chọn mã đơn ORD-... để nạp sẵn sản phẩm"
            :items="props.orderOptions"
            item-title="order_code"
            item-value="id"
            :loading="props.loadingOrders"
            :disabled="props.saving || props.isStockLocked"
            :error-messages="props.errors.order_id"
            clearable
            @update:search="val => emit('update:orderSearch', val || '')"
            @update:model-value="val => { emit('update-field', 'order_id', val); emit('order-select', val) }"
          >
            <template #item="{ props: itemProps, item }">
              <VListItem
                v-bind="itemProps"
                :subtitle="item.raw.customer?.name ? `${item.raw.customer.name} • ${item.raw.items?.length || 0} dòng` : ''"
              />
            </template>
          </AppAutocomplete>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
