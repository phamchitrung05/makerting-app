<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 2 trong Dialog xuất hàng — Lịch sử phiếu thu & xác nhận.
  =====================================================================

  Hiển thị danh sách từng đợt xuất kèm phiếu thu (`PAY-...`), cho phép mở rộng
  xem 4 khoản tiền (Sản phẩm, Dịch vụ, Phí giao, Tổng tiền), xác nhận thu tiền
  và mở cửa sổ in phiếu thu.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `dispatchReceipts`, `busyReceiptId`.
  - OUTPUT: Emit `'confirm-receipt'` và `'print-receipt'`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { shallowRef } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { formatStockNumber } from '../../data/customerStockStaticData'
import { formatDispatchDateLines, formatStockMoney } from '../../utils/customerStockDispatchHelpers'

defineProps({
  dispatchReceipts: { type: Array, default: () => [] },
  busyReceiptId: { type: [Number, String], default: null },
})

const emit = defineEmits(['confirm-receipt', 'print-receipt'])

defineOptions({ name: 'CustomerStockDispatchPaymentsTab' })

const { formatDate } = useSiteDateFormat()
const expandedReceiptId = shallowRef(null)

function isExpanded(shipmentId) {
  return expandedReceiptId.value === shipmentId
}

function toggleExpanded(shipmentId) {
  expandedReceiptId.value = expandedReceiptId.value === shipmentId ? null : shipmentId
}
</script>

<template>
  <VSheet
    rounded="lg"
    border
    class="overflow-hidden"
  >
    <div
      v-if="!dispatchReceipts.length"
      class="text-center py-8 text-medium-emphasis"
    >
      Chưa có đợt xuất hàng / phiếu thu nào cho đơn hàng này.
    </div>

    <VTable
      v-else
      class="dispatch-payments-table"
    >
      <thead>
        <tr>
          <th class="dispatch-col-expand" />
          <th class="dispatch-col-stt">
            STT
          </th>
          <th>Mã phiếu thu</th>
          <th>Sản phẩm</th>
          <th>SKU</th>
          <th class="text-end">
            SL xuất
          </th>
          <th>Ngày thu</th>
          <th>Người thu</th>
          <th class="text-end">
            Thao tác
          </th>
        </tr>
      </thead>
      <tbody>
        <template
          v-for="row in dispatchReceipts"
          :key="row.shipment_id"
        >
          <tr>
            <td>
              <IconBtn
                size="small"
                variant="text"
                @click="toggleExpanded(row.shipment_id)"
              >
                <VIcon
                  icon="tabler-chevron-down"
                  class="dispatch-chevron"
                  :class="{ 'dispatch-chevron--open': isExpanded(row.shipment_id) }"
                />
              </IconBtn>
            </td>
            <td class="font-weight-medium">
              {{ row.stt }}
            </td>
            <td>
              <div class="font-weight-semibold text-high-emphasis">
                {{ row.payment_code || row.shipment_code }}
              </div>
              <div
                v-if="row.payment_code"
                class="text-caption text-medium-emphasis"
              >
                {{ row.shipment_code }}
              </div>
            </td>
            <td class="font-weight-medium">
              {{ row.product_summary }}
            </td>
            <td class="text-body-2">
              {{ row.sku_summary }}
            </td>
            <td class="text-end font-weight-semibold">
              {{ formatStockNumber(row.total_quantity) }}
            </td>
            <td>
              <template v-if="formatDispatchDateLines(row.collected_at, formatDate).date">
                <div class="font-weight-medium text-body-2">
                  {{ formatDispatchDateLines(row.collected_at, formatDate).date }}
                </div>
                <div
                  v-if="formatDispatchDateLines(row.collected_at, formatDate).time"
                  class="text-caption text-medium-emphasis"
                >
                  {{ formatDispatchDateLines(row.collected_at, formatDate).time }}
                </div>
              </template>
            </td>
            <td class="text-body-2">
              {{ row.collector_name || '—' }}
            </td>
            <td class="text-end">
              <div class="d-flex justify-end align-center gap-2">
                <VBtn
                  v-if="row.payment_status === 'confirmed'"
                  size="small"
                  color="success"
                  variant="tonal"
                  prepend-icon="tabler-circle-check"
                  class="dispatch-receipt-action-btn dispatch-receipt-action-btn--confirmed"
                  tabindex="-1"
                >
                  Đã thu tiền
                </VBtn>
                <VBtn
                  v-else
                  size="small"
                  color="success"
                  variant="flat"
                  prepend-icon="tabler-circle-check"
                  class="dispatch-receipt-action-btn"
                  :loading="busyReceiptId === row.shipment_id"
                  @click="emit('confirm-receipt', row)"
                >
                  Xác nhận thu tiền
                </VBtn>

                <VBtn
                  icon="tabler-printer"
                  size="small"
                  color="primary"
                  variant="tonal"
                  rounded="md"
                  title="In phiếu thu"
                  @click="emit('print-receipt', row)"
                />
              </div>
            </td>
          </tr>

          <tr class="dispatch-receipt-detail-row">
            <td
              colspan="9"
              class="pa-0 dispatch-receipt-detail-cell"
              :class="{ 'dispatch-receipt-detail-cell--open': isExpanded(row.shipment_id) }"
            >
              <VExpandTransition>
                <div v-show="isExpanded(row.shipment_id)">
                  <div class="pa-3">
                    <VRow dense>
                      <VCol
                        cols="12"
                        sm="3"
                      >
                        <VSheet
                          rounded="lg"
                          border
                          class="pa-3 dispatch-receipt-box"
                        >
                          <div class="text-caption text-medium-emphasis mb-1">
                            Tiền sản phẩm
                          </div>
                          <div class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                            {{ formatStockMoney(row.product_amount) }}
                          </div>
                        </VSheet>
                      </VCol>

                      <VCol
                        cols="12"
                        sm="3"
                      >
                        <VSheet
                          rounded="lg"
                          border
                          class="pa-3 dispatch-receipt-box dispatch-receipt-box--blue"
                        >
                          <div class="text-caption text-primary mb-1">
                            Tiền dịch vụ
                          </div>
                          <div class="text-subtitle-1 font-weight-semibold text-primary">
                            {{ formatStockMoney(row.service_fee) }}
                          </div>
                        </VSheet>
                      </VCol>

                      <VCol
                        cols="12"
                        sm="3"
                      >
                        <VSheet
                          rounded="lg"
                          border
                          class="pa-3 dispatch-receipt-box"
                        >
                          <div class="text-caption text-medium-emphasis mb-1">
                            Phí giao hàng
                          </div>
                          <div class="text-subtitle-1 font-weight-semibold text-high-emphasis">
                            {{ formatStockMoney(row.shipping_fee) }}
                          </div>
                        </VSheet>
                      </VCol>

                      <VCol
                        cols="12"
                        sm="3"
                      >
                        <VSheet
                          rounded="lg"
                          border
                          class="pa-3 dispatch-receipt-box dispatch-receipt-box--green"
                        >
                          <div class="text-caption text-success mb-1">
                            Số tiền
                          </div>
                          <div class="text-subtitle-1 font-weight-semibold text-success">
                            {{ formatStockMoney(row.total_amount) }}
                          </div>
                        </VSheet>
                      </VCol>
                    </VRow>
                  </div>
                </div>
              </VExpandTransition>
            </td>
          </tr>
        </template>
      </tbody>
    </VTable>
  </VSheet>
</template>

<style scoped>
.dispatch-col-expand {
  inline-size: 44px;
}

.dispatch-col-stt {
  inline-size: 56px;
}

.dispatch-payments-table thead th {
  font-size: 0.78rem;
  font-weight: 600;
  white-space: nowrap;
}

.dispatch-receipt-detail-row {
  background-color: rgba(var(--v-theme-on-surface), 0.015);
}

.dispatch-receipt-detail-cell {
  block-size: auto !important;
  padding: 0 !important;
  border-block-end: none !important;
}

.dispatch-receipt-detail-cell--open {
  border-block-end: thin solid rgba(var(--v-border-color), var(--v-border-opacity)) !important;
}

.dispatch-chevron {
  transition: transform 0.2s ease;
}

.dispatch-chevron--open {
  transform: rotate(180deg);
}

.dispatch-receipt-action-btn {
  min-inline-size: 160px;
}

.dispatch-receipt-action-btn--confirmed {
  pointer-events: none;
}

.dispatch-receipt-box {
  background-color: rgba(var(--v-theme-on-surface), 0.02);
}

.dispatch-receipt-box--blue {
  background-color: rgba(var(--v-theme-primary), 0.05);
  border-color: rgba(var(--v-theme-primary), 0.16) !important;
}

.dispatch-receipt-box--green {
  background-color: rgba(var(--v-theme-success), 0.06);
  border-color: rgba(var(--v-theme-success), 0.2) !important;
}
</style>
