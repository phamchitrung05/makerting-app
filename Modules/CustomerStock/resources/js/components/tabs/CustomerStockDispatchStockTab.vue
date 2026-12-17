<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 1 trong Dialog xuất hàng — Danh sách hàng còn tồn & form chuyến giao.
  =====================================================================

  Hiển thị từng dòng lô ký gửi của đơn nguồn để nhập số lượng `Xuất lần này`,
  tạm tính tiền sản phẩm + tiền dịch vụ dự kiến và nhập thông tin vận chuyển.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `stockRows`, `dispatchMeta`, `totalDispatchQty`, `estimatedProductAmount`,
            `estimatedServiceAmount`, `estimatedSubtotal`, `submitting`.
  - OUTPUT: Emit `'update-qty'` khi chỉnh số lượng `Xuất lần này`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { formatStockNumber } from '../../data/customerStockStaticData'
import { formatStockMoney } from '../../utils/customerStockDispatchHelpers'

defineProps({
  stockRows: { type: Array, default: () => [] },
  totalDispatchQty: { type: Number, default: 0 },
  estimatedProductAmount: { type: Number, default: 0 },
  estimatedServiceAmount: { type: Number, default: 0 },
  estimatedSubtotal: { type: Number, default: 0 },
  submitting: { type: Boolean, default: false },
})

const emit = defineEmits(['update-qty'])

defineOptions({ name: 'CustomerStockDispatchStockTab' })
</script>

<template>
  <div>
    <VSheet
      rounded="lg"
      border
      class="overflow-hidden"
    >
      <VTable class="dispatch-stock-table">
        <thead>
          <tr>
            <th>Sản phẩm</th>
            <th>SKU</th>
            <th>ĐVT</th>
            <th class="text-end">
              Nhập kho
            </th>
            <th class="text-end">
              Đã xuất
            </th>
            <th class="text-end">
              Còn lại
            </th>
            <th>Dịch vụ</th>
            <th class="text-end">
              Phí DV còn lại
            </th>
            <th class="dispatch-qty-col">
              Xuất lần này
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in stockRows"
            :key="row.id"
          >
            <td class="py-3">
              <div class="font-weight-semibold text-high-emphasis">
                {{ row.product_name }}
              </div>
              <div
                v-if="row.variant_name"
                class="text-caption text-medium-emphasis"
              >
                {{ row.variant_name }}
              </div>
            </td>
            <td class="text-body-2">
              {{ row.sku || '—' }}
            </td>
            <td class="text-body-2">
              {{ row.unit }}
            </td>
            <td class="text-end font-weight-medium">
              {{ formatStockNumber(row.initial_qty) }}
            </td>
            <td class="text-end font-weight-medium">
              {{ formatStockNumber(row.delivered_qty) }}
            </td>
            <td class="text-end font-weight-semibold text-high-emphasis">
              {{ formatStockNumber(row.remaining_qty) }}
            </td>
            <td>
              <template v-if="row.service_fee_per_unit > 0">
                <div class="text-primary font-weight-medium text-body-2">
                  {{ row.specifications_note || 'Dịch vụ in ly' }}
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ formatStockNumber(row.service_fee_per_unit) }}đ/SP
                </div>
              </template>
              <span
                v-else
                class="text-medium-emphasis"
              >—</span>
            </td>
            <td class="text-end font-weight-semibold text-primary">
              {{ formatStockMoney(row.remaining_service_fee) }}
            </td>
            <td class="py-2">
              <AppTextField
                :model-value="row.dispatch_qty"
                type="number"
                :min="0"
                :max="row.remaining_qty"
                :disabled="row.remaining_qty <= 0 || submitting"
                @update:model-value="val => emit('update-qty', row, val)"
              />
            </td>
          </tr>
        </tbody>
      </VTable>
    </VSheet>

    <!-- Tạm tính tiền sản phẩm & dịch vụ -->
    <VSheet
      rounded="lg"
      border
      class="pa-4 mt-4 dispatch-estimate-bar"
    >
      <VRow>
        <VCol
          cols="12"
          sm="4"
        >
          <div class="text-caption text-medium-emphasis mb-1">
            Tiền sản phẩm dự kiến
          </div>
          <div class="text-h6 font-weight-semibold text-high-emphasis">
            {{ formatStockMoney(estimatedProductAmount) }}
          </div>
        </VCol>

        <VCol
          cols="12"
          sm="4"
        >
          <div class="text-caption text-medium-emphasis mb-1">
            Tiền dịch vụ dự kiến
          </div>
          <div class="text-h6 font-weight-semibold text-primary">
            {{ formatStockMoney(estimatedServiceAmount) }}
          </div>
        </VCol>

        <VCol
          cols="12"
          sm="4"
        >
          <div class="text-caption text-medium-emphasis mb-1">
            Tạm tính trước phân bổ
          </div>
          <div class="text-h6 font-weight-semibold text-high-emphasis">
            {{ formatStockMoney(estimatedSubtotal) }}
          </div>
        </VCol>
      </VRow>
    </VSheet>
  </div>
</template>

<style scoped>
.dispatch-qty-col {
  inline-size: 140px;
}

.dispatch-estimate-bar {
  background-color: rgba(var(--v-theme-on-surface), 0.03);
}

.dispatch-stock-table thead th {
  font-size: 0.78rem;
  font-weight: 600;
  white-space: nowrap;
}
</style>
