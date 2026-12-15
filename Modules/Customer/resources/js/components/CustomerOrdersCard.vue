<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel hiển thị lịch sử đơn hàng của một khách hàng
  (`1 Customer - nhiều Order`) trên màn hình Chi tiết / Chỉnh sửa khách.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'

const props = defineProps({
  customerId: { type: [Number, String], required: true },
  orders: { type: Array, default: () => [] },
  ordersCount: { type: Number, default: 0 },
  totalSpent: { type: Number, default: 0 },
})

defineOptions({ name: 'CustomerOrdersCard' })

const { formatDateTime } = useSiteDateFormat()

const orderList = computed(() => (Array.isArray(props.orders) ? props.orders : []))

function formatMoney(value) {
  const num = Number(value)
  if (!Number.isFinite(num))
    return '0 đ'

  return `${new Intl.NumberFormat('vi-VN').format(num)} đ`
}
</script>

<template>
  <VCard class="mt-6">
    <VCardItem>
      <template #title>
        Lịch sử đơn hàng ({{ ordersCount }})
      </template>
      <template #subtitle>
        Tổng doanh số hợp lệ: <strong class="text-high-emphasis">{{ formatMoney(totalSpent) }}</strong>
      </template>
      <template #append>
        <VBtn
          size="small"
          color="primary"
          variant="tonal"
          prepend-icon="tabler-plus"
          :to="{ name: 'admin-order-orders-create', query: { customer_id: customerId } }"
        >
          Tạo đơn mới
        </VBtn>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText
      v-if="!orderList.length"
      class="text-body-2 text-medium-emphasis py-8 text-center"
    >
      Khách hàng này chưa có đơn hàng nào.
    </VCardText>

    <VTable
      v-else
      density="comfortable"
      class="text-no-wrap"
    >
      <thead>
        <tr>
          <th>Mã đơn</th>
          <th>Số dòng SP</th>
          <th>Tổng tiền</th>
          <th>Đã thanh toán</th>
          <th>Trạng thái đơn</th>
          <th>Thanh toán</th>
          <th>Ngày tạo</th>
          <th class="text-end">
            Chi tiết
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="order in orderList"
          :key="order.id"
        >
          <td>
            <RouterLink
              :to="{ name: 'admin-order-orders-edit-id', params: { id: order.id } }"
              class="font-weight-semibold text-primary text-decoration-none"
            >
              {{ order.order_code }}
            </RouterLink>
          </td>
          <td>{{ order.items_count || 0 }}</td>
          <td class="font-weight-medium">
            {{ formatMoney(order.total_amount) }}
          </td>
          <td>{{ formatMoney(order.paid_amount) }}</td>
          <td>
            <VChip
              size="small"
              variant="tonal"
              :color="order.status_color || 'secondary'"
              label
            >
              {{ order.status_label || order.status }}
            </VChip>
          </td>
          <td>
            <VChip
              size="small"
              variant="tonal"
              :color="order.payment_status_color || 'secondary'"
              label
            >
              {{ order.payment_status_label || order.payment_status }}
            </VChip>
          </td>
          <td>{{ formatDateTime(order.created_at) }}</td>
          <td class="text-end">
            <IconBtn
              size="small"
              :to="{ name: 'admin-order-orders-edit-id', params: { id: order.id } }"
              aria-label="Xem chi tiết đơn hàng"
            >
              <VIcon icon="tabler-eye" />
            </IconBtn>
          </td>
        </tr>
      </tbody>
    </VTable>
  </VCard>
</template>
