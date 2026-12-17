<!--
  =====================================================================
  CHỨC NĂNG FILE: Form tạo và chỉnh sửa phiếu xuất kho / giao hàng (`ShippingForm`).
  =====================================================================

  Điều phối layout 2 cột gồm các card chuyên biệt (`ShippingSourceCard`,
  `ShippingItemsCard`, `ShippingRecipientCard`, `MediaAttachmentListField` và
  `ShippingMetaCard`), dựa trên state và handlers từ `useShippingForm()`.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Sử dụng `useShippingForm(props, emit)` và `defineExpose({ submit })`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `mode`, `initialData`, `prefillContext`, `shipmentTypeOptions`,
            `statusOptions`, `methodOptions`, `saving`, `errors`.
  - OUTPUT: Emit `'submit'` payload JSON và expose `{ submit }`.
  =====================================================================
-->
<script setup>
import MediaAttachmentListField from '@modules/Media/resources/js/components/MediaAttachmentListField.vue'
import { useShippingForm } from '../composables/useShippingForm'
import ShippingItemsCard from './ShippingItemsCard.vue'
import ShippingMetaCard from './ShippingMetaCard.vue'
import ShippingRecipientCard from './ShippingRecipientCard.vue'
import ShippingSourceCard from './ShippingSourceCard.vue'

defineOptions({ name: 'ShippingForm' })

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  prefillContext: { type: Object, default: null },
  shipmentTypeOptions: { type: Array, default: () => [] },
  statusOptions: { type: Array, default: () => [] },
  methodOptions: { type: Array, default: () => [] },
  driverOptions: { type: Array, default: () => [] },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit'])

const {
  formRef,
  form,
  customerOptions,
  customerSearch,
  loadingCustomers,
  selectedCustomer,
  orderOptions,
  orderSearch,
  loadingOrders,
  loadingStocks,
  pickStockId,
  isEdit,
  isStockLocked,
  isConsignment,
  totalQty,
  selectableStatuses,
  unusedStocks,
  updateFormField,
  updateItem,
  handleCustomerChange,
  copyCustomerToRecipient,
  pickStockById,
  addAllAvailableStocks,
  addManualItem,
  handleOrderSelect,
  removeItem,
  submit,
} = useShippingForm(props, emit)

defineExpose({ submit })
</script>

<template>
  <VForm
    ref="formRef"
    @submit.prevent="submit"
  >
    <VAlert
      v-if="isStockLocked"
      color="info"
      variant="tonal"
      icon="tabler-lock"
      class="mb-6"
    >
      Phiếu này đã trừ tồn kho ký gửi (<span class="font-weight-medium">is_stock_deducted</span>). Danh sách hàng hóa và khách hàng đã được khóa để giữ khớp sổ cái; bạn vẫn có thể cập nhật vận đơn, cước phí, người nhận, ảnh ký nhận hoặc chuyển trạng thái Hoàn/Hủy để hoàn kho.
    </VAlert>

    <VRow>
      <!-- Cột trái: Khách hàng, Hàng hóa, Người nhận & Ảnh bằng chứng -->
      <VCol
        cols="12"
        md="8"
      >
        <ShippingSourceCard
          v-model:customer-search="customerSearch"
          v-model:order-search="orderSearch"
          :form="form"
          :shipment-type-options="props.shipmentTypeOptions"
          :customer-options="customerOptions"
          :loading-customers="loadingCustomers"
          :order-options="orderOptions"
          :loading-orders="loadingOrders"
          :is-consignment="isConsignment"
          :is-stock-locked="isStockLocked"
          :saving="props.saving"
          :errors="props.errors"
          @update-field="updateFormField"
          @customer-change="handleCustomerChange"
          @order-select="handleOrderSelect"
        />

        <ShippingItemsCard
          v-model:pick-stock-id="pickStockId"
          :items="form.items"
          :customer-id="form.customer_id"
          :unused-stocks="unusedStocks"
          :loading-stocks="loadingStocks"
          :is-consignment="isConsignment"
          :is-stock-locked="isStockLocked"
          :total-qty="totalQty"
          :saving="props.saving"
          :errors="props.errors"
          @pick-stock="pickStockById"
          @add-all-stocks="addAllAvailableStocks"
          @add-manual-item="addManualItem"
          @update-item="updateItem"
          @remove-item="removeItem"
        />

        <ShippingRecipientCard
          :form="form"
          :selected-customer="selectedCustomer"
          :saving="props.saving"
          :errors="props.errors"
          @update-field="updateFormField"
          @copy-customer="copyCustomerToRecipient"
        />

        <MediaAttachmentListField
          v-model="form.proof_media_ids"
          slot-name="shipping.proofs"
          title="Ảnh kiện hàng & biên bản ký nhận"
          subtitle="Lưu ảnh đóng gói, tem vận đơn hoặc phiếu ký nhận của chuyến giao"
          folder="shipping"
          :disabled="props.saving"
          :error-messages="props.errors.proof_media_ids"
        />
      </VCol>

      <!-- Cột phải: Vận chuyển, Trạng thái, Cước phí chuyến & Ghi chú -->
      <VCol
        cols="12"
        md="4"
      >
        <ShippingMetaCard
          :form="form"
          :is-edit="isEdit"
          :selectable-statuses="selectableStatuses"
          :method-options="props.methodOptions"
          :driver-options="props.driverOptions"
          :saving="props.saving"
          :errors="props.errors"
          @update-field="updateFormField"
        />
      </VCol>
    </VRow>
  </VForm>
</template>
