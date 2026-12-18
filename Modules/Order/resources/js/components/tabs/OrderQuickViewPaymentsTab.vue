<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Thanh toán trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewPaymentsTab`).
  =====================================================================

  Hiển thị 3 ô KPI công nợ đơn hàng (Tổng tiền, Đã thanh toán, Còn lại)
  và bảng lịch sử các phiếu thu / hoàn tiền gắn với đơn hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `order`, `payments`, `loading`.
  - OUTPUT: Render bảng giao dịch thanh toán của đơn hàng.
  =====================================================================
-->
<script setup>
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { formatCompactMoney } from '../../utils/orderQuickViewHelpers'

defineOptions({ name: 'OrderQuickViewPaymentsTab' })

const props = defineProps({
  order: { type: Object, required: true },
  payments: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
})

const { formatDateTime } = useSiteDateFormat()
</script>

<template>
  <div>
    <div class="d-flex flex-wrap gap-4 mb-4">
      <div class="order-qv-box px-4 py-3 rounded-lg flex-grow-1">
        <div class="text-caption text-medium-emphasis">
          Tổng tiền đơn
        </div>
        <div class="text-subtitle-1 font-weight-bold text-high-emphasis">
          {{ formatCompactMoney(props.order.total_amount) }}
        </div>
      </div>
      <div class="order-qv-box px-4 py-3 rounded-lg flex-grow-1">
        <div class="text-caption text-medium-emphasis">
          Đã thanh toán
        </div>
        <div class="text-subtitle-1 font-weight-bold text-success">
          {{ formatCompactMoney(props.order.paid_amount) }}
        </div>
      </div>
      <div class="order-qv-box px-4 py-3 rounded-lg flex-grow-1">
        <div class="text-caption text-medium-emphasis">
          Còn lại
        </div>
        <div class="text-subtitle-1 font-weight-bold text-error">
          {{ formatCompactMoney(props.order.remaining_amount) }}
        </div>
      </div>
    </div>

    <div class="order-qv-box rounded-lg overflow-hidden">
      <VProgressLinear
        v-if="props.loading"
        indeterminate
        height="2"
        color="primary"
      />
      <VTable density="comfortable">
        <thead>
          <tr>
            <th>Mã giao dịch</th>
            <th>Loại</th>
            <th>Phương thức</th>
            <th>Trạng thái</th>
            <th class="text-end">
              Số tiền
            </th>
            <th>Thời gian</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="p in props.payments"
            :key="p.id"
          >
            <td class="font-weight-semibold">
              {{ p.payment_code }}
            </td>
            <td>
              <VChip
                :color="p.transaction_type_color || 'primary'"
                variant="tonal"
                size="x-small"
                label
              >
                {{ p.transaction_type_label }}
              </VChip>
            </td>
            <td>{{ p.method_label }}</td>
            <td>
              <VChip
                :color="p.status_color || 'secondary'"
                variant="tonal"
                size="x-small"
                label
              >
                {{ p.status_label }}
              </VChip>
            </td>
            <td class="text-end font-weight-semibold">
              {{ formatCompactMoney(p.amount) }}
            </td>
            <td class="text-caption">
              {{ formatDateTime(p.paid_at || p.created_at) }}
            </td>
          </tr>
          <tr v-if="!props.payments.length">
            <td
              colspan="6"
              class="text-center py-6 text-medium-emphasis"
            >
              Chưa phát sinh giao dịch thanh toán cho đơn hàng này.
            </td>
          </tr>
        </tbody>
      </VTable>
    </div>
  </div>
</template>
