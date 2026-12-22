<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Thông tin chung trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewGeneralTab`).
  =====================================================================

  Hiển thị 3 thẻ tổng quan: Thông tin khách hàng, Thông tin đơn hàng và
  Bảng tổng kết chi phí (Tiền sản phẩm, Tiền dịch vụ, Giảm giá, Phí ship, Tổng cộng).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `order` (Object).
  - OUTPUT: Render lưới 3 cột thông tin chung của đơn hàng.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import {
  ORDER_DELIVERY_STATUS_META,
  ORDER_PAYMENT_STATUS_META,
  ORDER_STATUS_META,
} from '../../data/orderStaticData'
import { formatCompactMoney, getCustomerInitials } from '../../utils/orderQuickViewHelpers'
import OrderStatusChip from '../OrderStatusChip.vue'

defineOptions({ name: 'OrderQuickViewGeneralTab' })

const props = defineProps({
  order: { type: Object, required: true },
})

const { formatDateTime } = useSiteDateFormat()

const isCancelled = computed(() => props.order?.status === 'cancelled')

const customerInfo = computed(() => {
  const ord = props.order
  const cust = ord?.customer || {}

  return {
    name: cust.name || ord?.customer_name || 'Khách lẻ',
    phone: cust.phone || ord?.customer_phone || 'Chưa có số điện thoại',
    address: cust.address || ord?.customer_address || 'Chưa có địa chỉ',
    isActive: cust.is_active !== false,
  }
})
</script>

<template>
  <VRow>
    <!-- Card 1: Thông tin khách hàng -->
    <VCol
      cols="12"
      md="4"
    >
      <div class="order-qv-box order-qv-card--primary pa-5 rounded-lg h-100">
        <div class="d-flex align-center gap-2 mb-4">
          <VAvatar
            color="primary"
            variant="tonal"
            size="30"
            rounded="md"
          >
            <VIcon
              icon="tabler-user"
              size="17"
            />
          </VAvatar>
          <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
            Thông tin khách hàng
          </span>
        </div>

        <div class="d-flex align-center gap-3 mb-4">
          <VAvatar
            color="primary"
            variant="tonal"
            size="46"
          >
            <span class="font-weight-bold text-body-1">
              {{ getCustomerInitials(customerInfo.name) }}
            </span>
          </VAvatar>
          <div>
            <div class="text-body-1 font-weight-semibold text-high-emphasis">
              {{ customerInfo.name }}
            </div>
            <OrderStatusChip
              :color="customerInfo.isActive ? 'success' : 'secondary'"
              size="x-small"
              dot
              class="mt-1"
              :label="customerInfo.isActive ? 'Đang hoạt động' : 'Ngừng hoạt động'"
            />
          </div>
        </div>

        <div class="d-flex align-center gap-2 text-body-2 text-medium-emphasis mb-3">
          <VAvatar
            color="primary"
            variant="tonal"
            size="24"
            rounded="sm"
          >
            <VIcon
              icon="tabler-phone"
              size="14"
            />
          </VAvatar>
          <span class="font-weight-medium text-high-emphasis">{{ customerInfo.phone }}</span>
        </div>
        <div class="d-flex align-start gap-2 text-body-2 text-medium-emphasis">
          <VAvatar
            color="info"
            variant="tonal"
            size="24"
            rounded="sm"
            class="flex-shrink-0"
          >
            <VIcon
              icon="tabler-map-pin"
              size="14"
            />
          </VAvatar>
          <span>{{ customerInfo.address }}</span>
        </div>
      </div>
    </VCol>

    <!-- Card 2: Thông tin đơn hàng -->
    <VCol
      cols="12"
      md="4"
    >
      <div class="order-qv-box order-qv-card--info pa-5 rounded-lg h-100">
        <div class="d-flex align-center gap-2 mb-4">
          <VAvatar
            color="info"
            variant="tonal"
            size="30"
            rounded="md"
          >
            <VIcon
              icon="tabler-file-description"
              size="17"
            />
          </VAvatar>
          <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
            Thông tin đơn hàng
          </span>
        </div>

        <div class="order-qv-kv-list text-body-2">
          <div class="order-qv-kv">
            <span class="text-medium-emphasis">Mã đơn hàng</span>
            <span class="font-weight-bold text-primary">#{{ props.order.order_code }}</span>
          </div>
          <div class="order-qv-kv">
            <span class="text-medium-emphasis">Ngày tạo</span>
            <span class="font-weight-semibold text-high-emphasis">{{ formatDateTime(props.order.created_at) || '-' }}</span>
          </div>
          <div class="order-qv-kv">
            <span class="text-medium-emphasis">Trạng thái</span>
            <OrderStatusChip
              :color="ORDER_STATUS_META[props.order.status]?.color || props.order.status_color || 'primary'"
              :icon="ORDER_STATUS_META[props.order.status]?.icon || ''"
              :muted="isCancelled"
              size="x-small"
              :label="ORDER_STATUS_META[props.order.status]?.label || props.order.status_label"
            />
          </div>
          <div class="order-qv-kv">
            <span class="text-medium-emphasis">Giao hàng</span>
            <OrderStatusChip
              :color="ORDER_DELIVERY_STATUS_META[props.order.delivery_status]?.color || props.order.delivery_status_color || 'warning'"
              :icon="ORDER_DELIVERY_STATUS_META[props.order.delivery_status]?.icon || 'tabler-clock'"
              :muted="isCancelled"
              size="x-small"
              :label="props.order.delivery_status_label || ORDER_DELIVERY_STATUS_META[props.order.delivery_status]?.label || 'Chưa giao'"
            />
          </div>
          <div class="order-qv-kv">
            <span class="text-medium-emphasis">Thanh toán</span>
            <OrderStatusChip
              :color="ORDER_PAYMENT_STATUS_META[props.order.payment_status]?.color || props.order.payment_status_color || 'warning'"
              :muted="isCancelled"
              dot
              size="x-small"
              :label="ORDER_PAYMENT_STATUS_META[props.order.payment_status]?.label || props.order.payment_status_label"
            />
          </div>
        </div>
      </div>
    </VCol>

    <!-- Card 3: Tổng tiền -->
    <VCol
      cols="12"
      md="4"
    >
      <div class="order-qv-box order-qv-card--warning pa-5 rounded-lg h-100 d-flex flex-column justify-space-between">
        <div>
          <div class="d-flex align-center gap-2 mb-4">
            <VAvatar
              color="warning"
              variant="tonal"
              size="30"
              rounded="md"
            >
              <VIcon
                icon="tabler-coin"
                size="17"
              />
            </VAvatar>
            <span class="text-subtitle-1 font-weight-semibold text-high-emphasis">
              Tổng tiền
            </span>
          </div>

          <div class="order-qv-kv-list text-body-2">
            <div class="order-qv-kv">
              <span class="text-medium-emphasis">Tiền sản phẩm</span>
              <span class="font-weight-semibold text-high-emphasis">{{ formatCompactMoney(props.order.subtotal) }}</span>
            </div>
            <div class="order-qv-kv">
              <span class="text-medium-emphasis">Tiền dịch vụ</span>
              <span class="font-weight-semibold text-info">{{ formatCompactMoney(props.order.service_fee) }}</span>
            </div>
            <div class="order-qv-kv">
              <span class="text-medium-emphasis">Giảm giá</span>
              <span
                class="font-weight-semibold"
                :class="Number(props.order.discount_amount || 0) > 0 ? 'text-success' : 'text-high-emphasis'"
              >
                {{ formatCompactMoney(props.order.discount_amount) }}
              </span>
            </div>
            <div class="order-qv-kv">
              <span class="text-medium-emphasis">Phí vận chuyển</span>
              <span class="font-weight-semibold text-high-emphasis">{{ formatCompactMoney(props.order.shipping_fee) }}</span>
            </div>
          </div>
        </div>

        <div>
          <VDivider class="my-3" />
          <div class="order-qv-total-pill d-flex justify-space-between align-center pa-3 rounded-lg">
            <span class="text-body-1 font-weight-bold text-high-emphasis">Tổng cộng</span>
            <span class="text-h6 font-weight-bold text-primary">{{ formatCompactMoney(props.order.total_amount) }}</span>
          </div>
        </div>
      </div>
    </VCol>
  </VRow>
</template>

<style scoped lang="scss">
.order-qv-total-pill {
  background: rgba(var(--v-theme-primary), 0.08);
  border: 1px solid rgba(var(--v-theme-primary), 0.18);
}

.order-qv-kv-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.order-qv-kv {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}
</style>
