<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab danh sách Sản phẩm trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewItemsTab`).
  =====================================================================

  Hiển thị bảng chi tiết các dòng sản phẩm đã snapshot trong đơn hàng gồm
  tên sản phẩm, biến thể, dịch vụ kèm theo, quy cách, SKU, số lượng và thành tiền.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `items` (Array).
  - OUTPUT: Render bảng dòng sản phẩm đơn hàng.
  =====================================================================
-->
<script setup>
import { formatCompactMoney } from '../../utils/orderQuickViewHelpers'

defineOptions({ name: 'OrderQuickViewItemsTab' })

const props = defineProps({
  items: { type: Array, default: () => [] },
})
</script>

<template>
  <div class="order-qv-box rounded-lg overflow-hidden">
    <VTable density="comfortable">
      <thead>
        <tr>
          <th>#</th>
          <th>Sản phẩm / Quy cách</th>
          <th>SKU</th>
          <th class="text-end">
            Số lượng
          </th>
          <th class="text-end">
            Đơn giá
          </th>
          <th class="text-end">
            Thành tiền
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="(item, idx) in props.items"
          :key="item.id || idx"
        >
          <td>{{ idx + 1 }}</td>
          <td>
            <div class="font-weight-medium text-high-emphasis">
              {{ item.product_name }}
            </div>
            <div
              v-if="item.variant_name"
              class="text-caption text-medium-emphasis"
            >
              Biến thể: {{ item.variant_name }}
            </div>
            <div
              v-if="item.service_name"
              class="text-caption text-info"
            >
              Dịch vụ: {{ item.service_name }} ({{ formatCompactMoney(item.service_unit_price) }} × {{ item.quantity }})
            </div>
            <div
              v-if="item.specifications_note"
              class="text-caption text-primary"
            >
              Quy cách: {{ item.specifications_note }}
            </div>
          </td>
          <td class="text-caption">
            {{ item.sku || '-' }}
          </td>
          <td class="text-end">
            {{ item.quantity }} {{ item.unit || 'cái' }}
          </td>
          <td class="text-end">
            {{ formatCompactMoney(item.unit_price) }}
          </td>
          <td class="text-end font-weight-semibold">
            {{ formatCompactMoney(item.line_total) }}
          </td>
        </tr>
        <tr v-if="!props.items.length">
          <td
            colspan="6"
            class="text-center py-6 text-medium-emphasis"
          >
            Chưa có sản phẩm trong đơn hàng.
          </td>
        </tr>
      </tbody>
    </VTable>
  </div>
</template>
