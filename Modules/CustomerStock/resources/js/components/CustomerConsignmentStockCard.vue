<!--
  =====================================================================
  CHỨC NĂNG FILE: Card hiển thị toàn bộ hàng ký gửi của 1 Khách hàng (`CustomerEdit`).
  =====================================================================

  Cho phép nhân viên bán hàng hoặc thủ kho xem ngay trên hồ sơ Khách hàng
  những lô hàng in sẵn nào đang còn giữ tại xưởng cho khách này và mở chi
  tiết sổ cái từng lô.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadCustomerStocks(): gọi `customerStockApi.list({ customer_id })`.
  - openAdjust(item): mở dialog kiểm kê ngay trên hồ sơ khách hàng.
  - watcher props.customerId: tự nạp lại khi chuyển ID khách hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `customerId`.
  - OUTPUT: Danh sách lô ký gửi và KPI tồn của khách hàng đó.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { CUSTOMER_STOCK_STATUS_META, formatStockNumber } from '../data/customerStockStaticData'
import { customerStockApi } from '../services/customerStockApi'
import CustomerStockAdjustDialog from './dialogs/CustomerStockAdjustDialog.vue'

defineOptions({ name: 'CustomerConsignmentStockCard' })

const props = defineProps({
  customerId: { type: [Number, String], required: true },
})

const stocks = ref([])
const summary = ref(null)
const loading = shallowRef(false)
const accessDenied = shallowRef(false)
const adjustDialog = shallowRef(false)
const targetStock = ref(null)

let controller = null

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách lô ký gửi thuộc `props.customerId`.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `customerStockApi.list({ customer_id, itemsPerPage: 50 })`, cập nhật `stocks` & `summary`.
 * =====================================================================
 */
async function loadCustomerStocks() {
  if (!props.customerId)
    return

  if (controller)
    controller.abort()

  const current = new AbortController()

  controller = current
  loading.value = true
  accessDenied.value = false

  try {
    const res = await customerStockApi.list(
      { customer_id: props.customerId, itemsPerPage: 50 },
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
 * CHỨC NĂNG: Mở dialog kiểm kê điều chỉnh cho một lô của khách hàng.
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
  () => props.customerId,
  () => loadCustomerStocks(),
  { immediate: true },
)

onBeforeUnmount(() => {
  if (controller)
    controller.abort()
})
</script>

<template>
  <VCard
    v-if="!accessDenied"
    class="mt-6"
  >
    <VCardItem>
      <template #title>
        Kho hàng ký gửi của khách ({{ stocks.length }})
      </template>
      <template #subtitle>
        <span v-if="summary">
          Tổng nhập: <strong>{{ formatStockNumber(summary.total_initial_qty) }}</strong> •
          Đã lấy: <strong>{{ formatStockNumber(summary.total_delivered_qty) }}</strong> •
          Đang gửi tại xưởng: <strong class="text-primary">{{ formatStockNumber(summary.total_remaining_qty) }}</strong>
        </span>
        <span v-else>
          Các lô hàng in sẵn đang gửi tại xưởng để lấy dần theo nhiều đợt
        </span>
      </template>
      <template #append>
        <VBtn
          size="small"
          color="primary"
          variant="tonal"
          prepend-icon="tabler-packages"
          :to="{ name: 'admin-customer-stock-stocks-list' }"
        >
          Xem toàn kho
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
      class="text-body-2 text-medium-emphasis py-8 text-center"
    >
      Khách hàng này chưa có lô hàng ký gửi nào tại xưởng.
    </VCardText>

    <VTable
      v-else
      class="text-no-wrap"
    >
      <thead>
        <tr>
          <th>Mã lô</th>
          <th>Đơn nguồn</th>
          <th>Sản phẩm / SKU</th>
          <th class="text-end">
            Tổng nhập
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
            <RouterLink
              v-if="stock.order_id"
              :to="{ name: 'admin-order-orders-edit-id', params: { id: stock.order_id } }"
              class="text-body-2 text-decoration-none"
            >
              {{ stock.order_code || `#${stock.order_id}` }}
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
      @adjusted="loadCustomerStocks"
    />
  </VCard>
</template>
