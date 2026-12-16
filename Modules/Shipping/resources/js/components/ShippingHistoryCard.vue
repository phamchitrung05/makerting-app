<!--
  =====================================================================
  CHỨC NĂNG FILE: Card lịch sử các đợt xuất kho / giao hàng dùng chung (`ShippingHistoryCard`).
  =====================================================================

  Nhúng vào `OrderEdit.vue`, `CustomerEdit.vue` và `CustomerStockDetail.vue`
  để hiển thị các chuyến hàng đã giao hoặc đang vận chuyển theo ngữ cảnh
  (`orderId`, `customerId`, `customerStockId`) kèm nút **"Tạo đợt xuất hàng"**
  mở trang tạo phiếu đã nạp sẵn thông tin khách hàng / lô hàng.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadShipments(): gọi `shippingApi.list(...)` với `AbortController`.
  - createShipment(): chuyển sang `/admin/shipping/shipments/create` kèm query prefill.
  - openShipment(item): mở chi tiết phiếu `SHP-...`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `customerId`, `orderId`, `customerStockId`, `title`, `subtitle`,
            `canCreate`, `createLabel`.
  - OUTPUT: Bảng lịch sử các đợt giao hàng và điều hướng tạo phiếu mới.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { isAbortError } from '@/utils/api'
import {
  SHIPMENT_STATUS_META,
  SHIPPING_METHOD_META,
  formatShippingMoney,
  formatShippingQty,
} from '../data/shippingStaticData'
import { shippingApi } from '../services/shippingApi'

defineOptions({ name: 'ShippingHistoryCard' })

const props = defineProps({
  customerId: { type: [Number, String], default: null },
  orderId: { type: [Number, String], default: null },
  customerStockId: { type: [Number, String], default: null },
  title: { type: String, default: 'Lịch sử các đợt xuất kho & giao hàng' },
  subtitle: { type: String, default: 'Theo dõi từng chuyến giao hàng và cước phí vận chuyển phát sinh' },
  canCreate: { type: Boolean, default: true },
  createLabel: { type: String, default: 'Tạo đợt xuất hàng' },
})

const router = useRouter()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const shipments = ref([])
const summary = ref(null)
const loading = shallowRef(false)
const accessDenied = shallowRef(false)

let controller = null

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách phiếu giao hàng theo ngữ cảnh đơn / khách / lô kho.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `shippingApi.list(...)` và cập nhật `shipments`, `summary`.
 * =====================================================================
 */
async function loadShipments() {
  if (!props.customerId && !props.orderId && !props.customerStockId) {
    shipments.value = []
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
    const res = await shippingApi.list(
      {
        customer_id: props.customerId || undefined,
        order_id: props.orderId || undefined,
        customer_stock_id: props.customerStockId || undefined,
        itemsPerPage: 30,
      },
      { signal: current.signal },
    )

    shipments.value = Array.isArray(res?.items) ? res.items : []
    summary.value = res?.summary_counts || null
  } catch (error) {
    if (isAbortError(error))
      return

    if (error?.status === 403)
      accessDenied.value = true

    shipments.value = []
  } finally {
    if (controller === current)
      loading.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở trang tạo phiếu giao hàng mới có prefill ngữ cảnh hiện tại.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Điều hướng sang `admin-shipping-shipments-create` kèm query.
 * =====================================================================
 */
function createShipment() {
  const query = {}

  if (props.customerId)
    query.customer_id = props.customerId
  if (props.orderId)
    query.order_id = props.orderId
  if (props.customerStockId)
    query.stock_id = props.customerStockId

  router.push({
    name: 'admin-shipping-shipments-create',
    query,
  })
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở trang chi tiết phiếu giao hàng khi bấm vào mã phiếu.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Điều hướng tới `admin-shipping-shipments-edit-id`.
 * =====================================================================
 */
function openShipment(item) {
  router.push({
    name: 'admin-shipping-shipments-edit-id',
    params: { id: item.id },
  })
}

onMounted(() => {
  ensureSiteDateFormat()
})

watch(
  () => [props.customerId, props.orderId, props.customerStockId],
  () => loadShipments(),
  { immediate: true },
)

onBeforeUnmount(() => {
  if (controller)
    controller.abort()
})
</script>

<template>
  <VCard class="mt-6">
    <VCardItem>
      <VCardTitle class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-truck-delivery"
          size="20"
          color="primary"
        />
        <span>{{ title }}</span>
      </VCardTitle>
      <VCardSubtitle>{{ subtitle }}</VCardSubtitle>

      <template #append>
        <div class="d-flex align-center gap-2 flex-wrap">
          <VChip
            v-if="summary"
            size="small"
            color="primary"
            variant="tonal"
            label
          >
            {{ summary.all || 0 }} đợt • {{ formatShippingMoney(summary.total_shipping_fee || 0) }}
          </VChip>

          <VBtn
            v-if="canCreate"
            size="small"
            variant="flat"
            color="primary"
            prepend-icon="tabler-plus"
            @click="createShipment"
          >
            {{ createLabel }}
          </VBtn>
        </div>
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

    <VCardText v-else-if="accessDenied">
      <VAlert
        type="info"
        variant="tonal"
      >
        Tài khoản hiện tại chưa được cấp quyền <code>shipping.view</code> để xem lịch sử giao hàng.
      </VAlert>
    </VCardText>

    <VCardText
      v-else-if="!shipments.length"
      class="text-center py-6 text-medium-emphasis"
    >
      Chưa có đợt xuất kho / giao hàng nào được tạo.
    </VCardText>

    <VTable
      v-else
      class="text-no-wrap"
    >
      <thead>
        <tr>
          <th>Mã phiếu</th>
          <th>Hình thức & Vận đơn</th>
          <th>Hàng hóa đợt này</th>
          <th class="text-end">
            Cước phí
          </th>
          <th>Trạng thái</th>
          <th>Thời gian</th>
          <th class="text-end">
            Chi tiết
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="item in shipments"
          :key="item.id"
        >
          <td>
            <div class="font-weight-bold text-primary">
              {{ item.shipment_code }}
            </div>
            <div
              v-if="item.is_stock_deducted"
              class="text-caption text-success"
            >
              Đã trừ kho ký gửi
            </div>
          </td>
          <td>
            <div class="text-body-2">
              {{ item.carrier_name || SHIPPING_METHOD_META[item.shipping_method]?.label }}
            </div>
            <div
              v-if="item.tracking_code"
              class="text-caption text-primary"
            >
              VĐ: {{ item.tracking_code }}
            </div>
          </td>
          <td>
            <div class="font-weight-medium">
              {{ item.items_count }} dòng • {{ formatShippingQty(item.total_quantity) }} SP
            </div>
            <div
              v-if="item.items?.length"
              class="text-caption text-medium-emphasis text-truncate"
              style="max-width: 240px;"
            >
              {{ item.items.map(r => `${r.product_name} (${formatShippingQty(r.quantity)})`).join(', ') }}
            </div>
          </td>
          <td class="text-end font-weight-medium">
            {{ formatShippingMoney(item.shipping_fee) }}
          </td>
          <td>
            <VChip
              size="small"
              variant="tonal"
              :color="SHIPMENT_STATUS_META[item.status]?.color || item.status_color"
              label
            >
              {{ SHIPMENT_STATUS_META[item.status]?.label || item.status_label }}
            </VChip>
          </td>
          <td>
            <span class="text-caption text-medium-emphasis">
              {{ formatDateTime(item.dispatched_at || item.created_at) }}
            </span>
          </td>
          <td class="text-end">
            <IconBtn
              size="small"
              color="primary"
              title="Mở phiếu giao hàng"
              @click="openShipment(item)"
            >
              <VIcon icon="tabler-external-link" />
            </IconBtn>
          </td>
        </tr>
      </tbody>
    </VTable>
  </VCard>
</template>
