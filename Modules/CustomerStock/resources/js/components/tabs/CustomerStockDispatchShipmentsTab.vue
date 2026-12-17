<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 3 trong Dialog xuất hàng — Lịch sử các đợt xuất kho.
  =====================================================================

  Hiển thị bảng tổng hợp các phiếu xuất kho (`SHIP-...`) theo thứ tự mới nhất:
  ngày xuất, sản phẩm, SKU, số lượng, tiền SP, tiền dịch vụ, giảm giá, điều chỉnh,
  phí giao hàng, tổng phiếu và người xuất.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `shipmentHistoryRows`.
  - OUTPUT: Render bảng lịch sử xuất hàng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { formatStockNumber } from '../../data/customerStockStaticData'
import { formatDispatchDateLines, formatStockMoney } from '../../utils/customerStockDispatchHelpers'

defineProps({
  shipmentHistoryRows: { type: Array, default: () => [] },
})

defineOptions({ name: 'CustomerStockDispatchShipmentsTab' })

const { formatDate } = useSiteDateFormat()
</script>

<template>
  <VSheet
    rounded="lg"
    border
    class="overflow-x-auto"
  >
    <div
      v-if="!shipmentHistoryRows.length"
      class="text-center py-8 text-medium-emphasis"
    >
      Chưa có đợt xuất hàng nào.
    </div>
    <VTable
      v-else
      class="dispatch-shipments-table text-no-wrap"
    >
      <thead>
        <tr>
          <th>Mã phiếu</th>
          <th>Ngày xuất</th>
          <th>Sản phẩm</th>
          <th>SKU</th>
          <th class="text-end">
            Số lượng
          </th>
          <th class="text-end">
            Tiền SP
          </th>
          <th class="text-end">
            Tiền DV
          </th>
          <th class="text-end">
            Giảm giá
          </th>
          <th class="text-end">
            Điều chỉnh
          </th>
          <th class="text-end">
            Phí giao hàng
          </th>
          <th class="text-end">
            Tổng phiếu
          </th>
          <th>Người xuất</th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="row in shipmentHistoryRows"
          :key="row.shipment_id"
        >
          <td class="font-weight-semibold text-high-emphasis">
            {{ row.shipment_code }}
          </td>
          <td>
            <div class="font-weight-medium text-body-2">
              {{ formatDispatchDateLines(row.dispatched_at, formatDate).date }}
            </div>
            <div
              v-if="formatDispatchDateLines(row.dispatched_at, formatDate).time"
              class="text-caption text-medium-emphasis"
            >
              {{ formatDispatchDateLines(row.dispatched_at, formatDate).time }}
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
          <td class="text-end font-weight-medium">
            {{ formatStockMoney(row.product_amount) }}
          </td>
          <td class="text-end font-weight-semibold text-primary">
            {{ formatStockMoney(row.service_fee) }}
          </td>
          <td class="text-end font-weight-medium text-error">
            -{{ formatStockMoney(row.discount_amount || 0) }}
          </td>
          <td class="text-end text-medium-emphasis">
            {{ formatStockMoney(row.adjustment_amount || 0) }}
          </td>
          <td class="text-end font-weight-medium">
            {{ formatStockMoney(row.shipping_fee) }}
          </td>
          <td class="text-end font-weight-semibold text-high-emphasis">
            {{ formatStockMoney(row.total_amount) }}
          </td>
          <td class="text-body-2">
            {{ row.dispatcher_name || '—' }}
          </td>
        </tr>
      </tbody>
    </VTable>
  </VSheet>
</template>

<style scoped>
.dispatch-shipments-table thead th {
  font-size: 0.78rem;
  font-weight: 600;
  white-space: nowrap;
}
</style>
