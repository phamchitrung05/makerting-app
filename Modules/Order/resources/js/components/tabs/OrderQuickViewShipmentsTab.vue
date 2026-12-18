<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Giao hàng trong hộp thoại Xem nhanh đơn hàng (`OrderQuickViewShipmentsTab`).
  =====================================================================

  Hiển thị thông tin vận chuyển mặc định của đơn hàng (phương thức, tài xế,
  ngày dự kiến giao, mã vận đơn) cùng danh sách các phiếu giao hàng thực tế.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `order`, `shipments`, `loading`.
  - OUTPUT: Render thẻ thông tin vận chuyển & bảng phiếu giao hàng.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { resolveShippingMethodLabel } from '../../utils/orderQuickViewHelpers'

defineOptions({ name: 'OrderQuickViewShipmentsTab' })

const props = defineProps({
  order: { type: Object, required: true },
  shipments: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
})

const { formatDate, formatDateTime } = useSiteDateFormat()
const isConsignment = computed(() => props.order?.order_type === 'consignment')
</script>

<template>
  <div>
    <div class="order-qv-box pa-4 rounded-lg mb-4">
      <VRow class="text-body-2">
        <VCol
          cols="12"
          sm="3"
        >
          <div class="text-caption text-medium-emphasis">
            Phương thức vận chuyển
          </div>
          <div class="font-weight-semibold text-high-emphasis">
            {{ props.order.shipping_method_name || resolveShippingMethodLabel(props.order.shipping_method) }}
          </div>
        </VCol>
        <VCol
          cols="12"
          sm="3"
        >
          <div class="text-caption text-medium-emphasis">
            Tài xế / Nhà xe
          </div>
          <div class="font-weight-semibold text-high-emphasis">
            {{ props.order.driver_name || 'Chưa gán tài xế' }}
          </div>
          <div
            v-if="props.order.driver_phone"
            class="text-caption text-medium-emphasis"
          >
            {{ props.order.driver_phone }}
          </div>
        </VCol>
        <VCol
          cols="12"
          sm="3"
        >
          <div class="text-caption text-medium-emphasis">
            Ngày dự kiến giao
          </div>
          <div class="font-weight-semibold text-high-emphasis">
            {{ formatDate(props.order.expected_delivery_at) || 'Chưa hẹn ngày' }}
          </div>
        </VCol>
        <VCol
          cols="12"
          sm="3"
        >
          <div class="text-caption text-medium-emphasis">
            Mã vận đơn / Theo dõi
          </div>
          <div class="font-weight-semibold text-high-emphasis">
            {{ props.order.shipping_tracking_code || 'Chưa có mã vận đơn' }}
          </div>
        </VCol>
      </VRow>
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
            <th>Mã phiếu giao</th>
            <th>Loại giao</th>
            <th>Vận chuyển</th>
            <th class="text-end">
              Tổng SL
            </th>
            <th>Trạng thái</th>
            <th>Ngày tạo</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="s in props.shipments"
            :key="s.id"
          >
            <td class="font-weight-semibold">
              {{ s.shipment_code }}
            </td>
            <td>
              <VChip
                :color="s.shipment_type_color || 'primary'"
                variant="tonal"
                size="x-small"
                label
              >
                {{ s.shipment_type_label }}
              </VChip>
            </td>
            <td>
              <div class="font-weight-medium">
                {{ s.shipping_method_label }}
              </div>
              <div
                v-if="s.driver_name || s.driver_phone"
                class="text-caption text-medium-emphasis"
              >
                {{ [s.driver_name, s.driver_phone].filter(Boolean).join(' • ') }}
              </div>
            </td>
            <td class="text-end">
              {{ s.total_quantity }}
            </td>
            <td>
              <VChip
                :color="s.status_color || 'secondary'"
                variant="tonal"
                size="x-small"
                label
              >
                {{ s.status_label }}
              </VChip>
            </td>
            <td class="text-caption">
              {{ formatDateTime(s.delivered_at || s.dispatched_at || s.created_at) }}
            </td>
          </tr>
          <tr v-if="!props.shipments.length">
            <td
              colspan="6"
              class="text-center py-6 text-medium-emphasis"
            >
              {{ isConsignment ? 'Đơn ký gửi xuất kho theo từng đợt trong module Giao hàng / Kho ký gửi.' : 'Chưa có phiếu giao hàng nào được tạo.' }}
            </td>
          </tr>
        </tbody>
      </VTable>
    </div>
  </div>
</template>
