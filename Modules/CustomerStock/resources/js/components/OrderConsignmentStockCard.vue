<!--
  =====================================================================
  CHỨC NĂNG FILE: Card hiển thị danh sách lô kho ký gửi gắn với 1 Đơn hàng (`OrderEdit`).
  =====================================================================

  Hiển thị trạng thái nhập kho ký gửi cho các đơn có `order_type = consignment`:
  - Nếu đơn chưa `completed`: nhắc nhân viên chỉ khi chuyển đơn sang Hoàn thành
    thì hệ thống mới tự động nhập toàn bộ sản phẩm vào Kho ký gửi.
  - Nếu đơn đã có các lô `customer_stocks`: hiển thị bảng số lượng nhập/đã giao/còn lại
    và liên kết mở chi tiết lô hoặc sang trang Kho ký gửi.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadOrderStocks(): gọi `customerStockApi.list({ order_id })` khi là đơn ký gửi.
  - openAdjust(item): mở dialog kiểm kê cho từng lô ngay trên màn hình OrderEdit.
  - watcher props.orderId / props.orderStatus / props.orderType: tự động nạp lại khi đơn đổi trạng thái.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `orderId`, `orderStatus`, `orderType`.
  - OUTPUT: Hiển thị tồn kho ký gửi theo đơn và cho phép điều chỉnh kiểm kê.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { CUSTOMER_STOCK_STATUS_META, formatStockNumber } from '../data/customerStockStaticData'
import { customerStockApi } from '../services/customerStockApi'
import CustomerStockAdjustDialog from './dialogs/CustomerStockAdjustDialog.vue'

defineOptions({ name: 'OrderConsignmentStockCard' })

const props = defineProps({
  orderId: { type: [Number, String], required: true },
  orderStatus: { type: String, default: 'pending' },
  orderType: { type: String, default: 'one_time' },
})

const stocks = ref([])
const summary = ref(null)
const loading = shallowRef(false)
const accessDenied = shallowRef(false)
const adjustDialog = shallowRef(false)
const targetStock = ref(null)

let controller = null

const isConsignment = computed(() => props.orderType === 'consignment')

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp danh sách các lô hàng ký gửi đã sinh từ đơn hàng hiện tại.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `customerStockApi.list({ order_id, itemsPerPage: 50 })`, cập nhật `stocks` & `summary`.
 * =====================================================================
 */
async function loadOrderStocks() {
  if (!isConsignment.value || !props.orderId) {
    stocks.value = []
    summary.value = null

    return
  }

  if (controller)
    controller.abort()

  const current = new AbortController()

  controller = current
  loading.value = true
  accessDenied.value = false

  try {
    const res = await customerStockApi.list(
      { order_id: props.orderId, itemsPerPage: 50 },
      { signal: current.signal },
    )

    stocks.value = Array.isArray(res?.items) ? res.items : []
    summary.value = res?.summary_counts || null
  } catch (error) {
    if (error?.name === 'AbortError')
      return

    if (error?.status === 403)
      accessDenied.value = true

    stocks.value = []
  } finally {
    if (controller === current)
      loading.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog kiểm kê điều chỉnh nhanh cho một lô ký gửi của đơn.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Mở `adjustDialog`.
 * =====================================================================
 */
function openAdjust(item) {
  targetStock.value = item
  adjustDialog.value = true
}

watch(
  () => [props.orderId, props.orderStatus, props.orderType],
  () => loadOrderStocks(),
  { immediate: true },
)

onBeforeUnmount(() => {
  if (controller)
    controller.abort()
})
</script>

<template>
  <VCard
    v-if="isConsignment && !accessDenied"
    class="mt-6"
  >
    <VCardItem>
      <template #title>
        Kho hàng ký gửi của đơn này
      </template>
      <template #subtitle>
        <span v-if="stocks.length && summary">
          Tổng nhập: <strong>{{ formatStockNumber(summary.total_initial_qty) }}</strong> •
          Đã giao: <strong>{{ formatStockNumber(summary.total_delivered_qty) }}</strong> •
          Còn tại xưởng: <strong class="text-primary">{{ formatStockNumber(summary.total_remaining_qty) }}</strong>
        </span>
        <span v-else>
          Hàng hóa của đơn ký gửi sẽ tự động nhập vào kho khi đơn chuyển sang trạng thái Hoàn thành
        </span>
      </template>
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          color="primary"
          prepend-icon="tabler-packages"
          :to="{ name: 'admin-customer-stock-stocks-list' }"
        >
          Mở Kho ký gửi
        </VBtn>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText
      v-if="loading"
      class="d-flex justify-center py-6"
    >
      <VProgressCircular
        indeterminate
        color="primary"
        size="28"
      />
    </VCardText>

    <VCardText
      v-else-if="!stocks.length"
      class="py-5"
    >
      <VAlert
        type="info"
        variant="tonal"
      >
        <span v-if="orderStatus !== 'completed'">
          Đơn ký gửi đang ở trạng thái <strong>chưa hoàn thành</strong>. Sau khi in xong và chuyển đơn sang <strong>Hoàn thành</strong>, toàn bộ số lượng sản phẩm sẽ tự động đẩy vào Kho ký gửi để xuất giao nhiều đợt.
        </span>
        <span v-else>
          Chưa ghi nhận lô tồn kho ký gửi nào còn hiệu lực cho đơn hàng này.
        </span>
      </VAlert>
    </VCardText>

    <VTable
      v-else
      class="text-no-wrap"
    >
      <thead>
        <tr>
          <th>Mã lô</th>
          <th>Sản phẩm / SKU</th>
          <th class="text-end">
            SL nhập
          </th>
          <th class="text-end">
            Đã lấy
          </th>
          <th class="text-end">
            Còn lại
          </th>
          <th>Trạng thái</th>
          <th class="text-end">
            Thao tác
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="stock in stocks"
          :key="stock.id"
        >
          <td>
            <RouterLink
              :to="{ name: 'admin-customer-stock-stocks-detail-id', params: { id: stock.id } }"
              class="font-weight-medium text-primary text-decoration-none"
            >
              {{ stock.stock_code }}
            </RouterLink>
          </td>
          <td>
            <div class="text-body-2 font-weight-medium">
              {{ stock.product_name }}
            </div>
            <div
              v-if="stock.variant_name || stock.sku"
              class="text-caption text-medium-emphasis"
            >
              {{ [stock.variant_name, stock.sku ? `SKU: ${stock.sku}` : ''].filter(Boolean).join(' • ') }}
            </div>
          </td>
          <td class="text-end">
            {{ formatStockNumber(stock.initial_qty) }} {{ stock.unit }}
          </td>
          <td class="text-end">
            {{ formatStockNumber(stock.delivered_qty) }} {{ stock.unit }}
          </td>
          <td class="text-end font-weight-medium text-primary">
            {{ formatStockNumber(stock.remaining_qty) }} {{ stock.unit }}
          </td>
          <td>
            <VChip
              size="small"
              variant="tonal"
              :color="CUSTOMER_STOCK_STATUS_META[stock.status]?.color || stock.status_color"
              label
            >
              {{ CUSTOMER_STOCK_STATUS_META[stock.status]?.label || stock.status_label }}
            </VChip>
          </td>
          <td class="text-end">
            <div class="d-flex justify-end gap-1">
              <VBtn
                v-if="stock.status !== 'cancelled'"
                icon="tabler-adjustments"
                size="small"
                variant="text"
                color="warning"
                @click="openAdjust(stock)"
              />
              <VBtn
                icon="tabler-eye"
                size="small"
                variant="text"
                color="primary"
                :to="{ name: 'admin-customer-stock-stocks-detail-id', params: { id: stock.id } }"
              />
            </div>
          </td>
        </tr>
      </tbody>
    </VTable>

    <CustomerStockAdjustDialog
      v-model="adjustDialog"
      :stock="targetStock"
      @adjusted="loadOrderStocks"
    />
  </VCard>
</template>
