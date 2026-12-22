<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý đơn hàng (`OrderList`).
  =====================================================================

  Hiển thị hàng thẻ KPI theo trạng thái, bộ lọc đa tiêu chí (tìm kiếm,
  trạng thái đơn, thanh toán, loại đơn) và bảng `VDataTableServer`.
  Đơn đã hủy sẽ ẩn hết nút thao tác (chỉ giữ nút xem chi tiết) và chuyển chip sang trắng đen;
  đơn đã hoàn thành sẽ ẩn nút chỉnh sửa; nút xóa đơn bị tắt trên toàn bộ danh sách.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadOrders(): nạp danh sách đơn phân trang và KPI từ `useOrderStore`.
  - selectStatusCard(key) / resetFilters(): lọc nhanh theo KPI hoặc đặt lại bộ lọc.
  - goCreate() / goEdit(item) / openQuickViewDialog(item) / openWorkflowDialog(item): điều hướng & thao tác.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Pinia `useOrderStore` (`items`, `total`, `statusCounts`, `options`).
  - OUTPUT: Render bảng danh sách và điều hướng tới trang Tạo/Xem/Sửa (khi đơn chưa khóa).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import CoreTableToolbar from '@modules/Core/resources/js/components/CoreTableToolbar.vue'
import { useCoreTable } from '@modules/Core/resources/js/composables/useCoreTable'
import OrderListKpiRow from '../components/OrderListKpiRow.vue'
import OrderStatusChip from '../components/OrderStatusChip.vue'
import OrderQuickViewDialog from '../components/dialogs/OrderQuickViewDialog.vue'
import OrderWorkflowStatusDialog from '../components/dialogs/OrderWorkflowStatusDialog.vue'
import {
  ORDER_DELIVERY_STATUS_META,
  ORDER_LIST_HEADERS,
  ORDER_PAYMENT_STATUS_META,
  ORDER_STATUS_META,
  ORDER_TYPE_META,
  formatOrderMoney,
} from '../data/orderStaticData'
import { useOrderStore } from '../stores/order'

const router = useRouter()
const snackbar = useSnackbar()
const store = useOrderStore()
const { ensureSiteDateFormat, formatDate, formatDateTime } = useSiteDateFormat()

const {
  searchQuery,
  filters,
  schemaFilters,
  allColumns,
  visibleColumnKeys,
  visibleHeaders,
  activeFilterCount,
  applyFilters,
  setFilter,
  resetFilters: resetCoreFilters,
  buildFilterParams,
  toggleColumn,
  resetColumns,
} = useCoreTable({
  scope: 'order',
  defaultHeaders: ORDER_LIST_HEADERS,
})

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

const quickViewDialog = shallowRef(false)
const targetQuickViewOrder = ref(null)
const workflowDialog = shallowRef(false)
const targetWorkflowOrder = ref(null)
const printingOrderId = shallowRef(null)

let listController = null
let searchDebounceTimer = null

const activeStatusKey = computed(() => filters.value.status || 'all')

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng đơn hàng',
    value: store.statusCounts.all,
    icon: 'tabler-shopping-cart',
    color: 'primary',
    isMoney: false,
  },
  {
    key: 'pending',
    label: 'Đơn mới',
    value: store.statusCounts.pending,
    icon: 'tabler-clock',
    color: 'warning',
    isMoney: false,
  },
  {
    key: 'processing',
    label: 'Đang xử lý',
    value: store.statusCounts.processing,
    icon: 'tabler-settings',
    color: 'info',
    isMoney: false,
  },
  {
    key: 'completed',
    label: 'Hoàn thành',
    value: store.statusCounts.completed,
    icon: 'tabler-circle-check',
    color: 'success',
    isMoney: false,
  },
])

/**
 * CHỨC NĂNG: Gọi `store.fetchOrders` với bộ lọc, tìm kiếm, phân trang và sắp xếp hiện tại.
 * INPUT: Không có. OUTPUT: Promise<void>. SIDE EFFECT: Cập nhật danh sách và KPI trong `store`.
 */
async function loadOrders() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const sort = tableOptions.value.sortBy?.[0]

  const params = {
    page: tableOptions.value.page,
    itemsPerPage: tableOptions.value.itemsPerPage,
    sortBy: sort?.key || 'id',
    sortDesc: sort ? sort.order === 'desc' : true,
    ...buildFilterParams(),
  }

  try {
    await store.fetchOrders(params, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  }
}

function selectStatusCard(statusKey) {
  setFilter('status', statusKey === 'all' ? null : statusKey)
}

function resetFilters() {
  resetCoreFilters()
}

function goCreate() {
  router.push({ name: 'admin-order-create' })
}

function goEdit(item) {
  if (isOrderCompleted(item) || isOrderCancelled(item))
    return

  router.push({ name: 'admin-order-edit-id', params: { id: item.id } })
}

function isOrderCancelled(item) {
  return item?.status === 'cancelled'
}

function isOrderCompleted(item) {
  return item?.status === 'completed'
}

function openQuickViewDialog(item) {
  targetQuickViewOrder.value = item
  quickViewDialog.value = true
}

function openWorkflowDialog(item) {
  if (isOrderCancelled(item))
    return

  targetWorkflowOrder.value = item
  workflowDialog.value = true
}

async function handlePrintOrder(item) {
  if (isOrderCancelled(item) || !item?.id || printingOrderId.value)
    return

  if (item.print_url) {
    const directWin = window.open(item.print_url, '_blank', 'noopener')
    if (!directWin)
      snackbar.warning('Trình duyệt đang chặn cửa sổ bật lên để mở trang in.')

    return
  }

  const printWin = window.open('', '_blank')
  if (!printWin) {
    snackbar.warning('Trình duyệt đang chặn cửa sổ bật lên để mở trang in.')

    return
  }

  printingOrderId.value = item.id
  try {
    const res = await store.fetchPrintHtml(item.id)
    if (res?.print_url) {
      printWin.location.replace(res.print_url)

      return
    }

    throw new Error('Không nhận được đường dẫn trang in.')
  } catch (error) {
    printWin.close()
    snackbar.error(firstErrorMessage(error))
  } finally {
    printingOrderId.value = null
  }
}

async function onWorkflowUpdated() {
  await loadOrders()
}

watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    tableOptions.value.page = 1
    loadOrders()
  }, 350)
})

watch(filters, () => {
  tableOptions.value.page = 1
  loadOrders()
}, { deep: true })

onMounted(() => {
  ensureSiteDateFormat()
  store.fetchOptions().catch(() => null)
})

onBeforeUnmount(() => {
  clearTimeout(searchDebounceTimer)
  if (listController)
    listController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-space-between align-center gap-4 mb-6">
      <div>
        <h4 class="text-h4 font-weight-medium mb-1">
          Quản lý Đơn hàng
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Theo dõi đơn đặt hàng, tiến độ sản xuất, công nợ thanh toán • Tổng doanh thu:
          <strong class="text-primary">{{ formatOrderMoney(store.statusCounts.total_revenue) }}</strong>
        </div>
      </div>

      <VBtn
        color="primary"
        prepend-icon="tabler-plus"
        @click="goCreate"
      >
        Tạo đơn hàng mới
      </VBtn>
    </div>

    <!-- Hàng KPI trạng thái -->
    <OrderListKpiRow
      :cards="kpiCards"
      :active-key="activeStatusKey"
      @select="selectStatusCard"
    />

    <!-- Bộ lọc & Bảng danh sách -->
    <VCard>
      <CoreTableToolbar
        v-model:search="searchQuery"
        search-placeholder="Tìm mã đơn, tên khách, SĐT hoặc sản phẩm..."
        :filters="filters"
        :filter-schemas="schemaFilters"
        :active-filter-count="activeFilterCount"
        :columns="allColumns"
        :visible-column-keys="visibleColumnKeys"
        @apply-filters="applyFilters"
        @reset-filters="resetFilters"
        @toggle-column="toggleColumn"
        @reset-columns="resetColumns"
      />

      <VDivider />

      <VDataTableServer
        v-model:items-per-page="tableOptions.itemsPerPage"
        v-model:page="tableOptions.page"
        v-model:sort-by="tableOptions.sortBy"
        :headers="visibleHeaders"
        :items="store.items"
        :items-length="store.total"
        :loading="store.loading"
        class="text-no-wrap"
        @update:options="loadOrders"
      >
        <template #item.order_code="{ item }">
          <div class="py-2">
            <a
              v-if="isOrderCompleted(item) || isOrderCancelled(item)"
              href="javascript:void(0)"
              class="text-body-1 font-weight-medium text-primary text-decoration-none"
              @click="openQuickViewDialog(item)"
            >
              {{ item.order_code }}
            </a>
            <a
              v-else
              href="javascript:void(0)"
              class="text-body-1 font-weight-medium text-primary text-decoration-none"
              @click="goEdit(item)"
            >
              {{ item.order_code }}
            </a>
            <div class="d-flex align-center gap-2 mt-1 flex-wrap">
              <OrderStatusChip
                size="x-small"
                :muted="isOrderCancelled(item)"
                :color="ORDER_TYPE_META[item.order_type]?.color || item.order_type_color || 'secondary'"
                :icon="ORDER_TYPE_META[item.order_type]?.icon || item.order_type_icon || 'tabler-package-export'"
                :label="ORDER_TYPE_META[item.order_type]?.label || item.order_type_label || 'Hàng lấy 1 lần'"
              />
            </div>
          </div>
        </template>

        <template #item.customer_name="{ item }">
          <div class="text-body-1 font-weight-medium text-high-emphasis">
            {{ item.customer_name }}
          </div>
        </template>

        <template #item.expected_delivery_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDate(item.expected_delivery_at, '—') }}
          </span>
        </template>

        <template #item.status="{ item }">
          <OrderStatusChip
            size="small"
            :muted="isOrderCancelled(item)"
            :color="ORDER_STATUS_META[item.status]?.color || item.status_color"
            :icon="ORDER_STATUS_META[item.status]?.icon || ''"
            :label="ORDER_STATUS_META[item.status]?.label || item.status_label"
          />
        </template>

        <template #item.payment_status="{ item }">
          <OrderStatusChip
            size="small"
            :muted="isOrderCancelled(item)"
            :color="ORDER_PAYMENT_STATUS_META[item.payment_status]?.color || item.payment_status_color"
            dot
            :label="ORDER_PAYMENT_STATUS_META[item.payment_status]?.label || item.payment_status_label"
          />
        </template>

        <template #item.delivery_status="{ item }">
          <OrderStatusChip
            size="small"
            :muted="isOrderCancelled(item)"
            :color="ORDER_DELIVERY_STATUS_META[item.delivery_status]?.color || item.delivery_status_color || 'warning'"
            :icon="ORDER_DELIVERY_STATUS_META[item.delivery_status]?.icon || 'tabler-clock'"
            :label="item.delivery_status_label || ORDER_DELIVERY_STATUS_META[item.delivery_status]?.label || 'Chưa giao'"
          />
        </template>

        <template #item.shipping_method_name="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ item.shipping_method_name || item.shipping_method || '—' }}
          </span>
        </template>

        <template #item.created_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDateTime(item.created_at, '—') }}
          </span>
        </template>

        <template #item.total_amount="{ item }">
          <div>
            <div class="text-body-2 font-weight-medium">
              {{ formatOrderMoney(item.total_amount) }}
            </div>
            <div
              v-if="item.remaining_amount > 0"
              class="text-caption font-weight-medium order-remaining-text"
            >
              Còn thu: {{ formatOrderMoney(item.remaining_amount) }}
            </div>
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <VBtn
              icon="tabler-eye"
              size="small"
              variant="text"
              color="secondary"
              title="Xem nhanh chi tiết đơn hàng"
              @click="openQuickViewDialog(item)"
            />
            <template v-if="!isOrderCancelled(item)">
              <VBtn
                v-if="item.print_url"
                icon="tabler-printer"
                size="small"
                variant="text"
                color="success"
                title="In đơn hàng"
                :href="item.print_url"
                target="_blank"
                rel="noopener noreferrer"
              />
              <VBtn
                v-else
                icon="tabler-printer"
                size="small"
                variant="text"
                color="success"
                title="In đơn hàng"
                :loading="printingOrderId === item.id"
                @click="handlePrintOrder(item)"
              />
              <VBtn
                icon="tabler-list-check"
                size="small"
                variant="text"
                color="info"
                title="Cập nhật trạng thái đơn hàng"
                @click="openWorkflowDialog(item)"
              />
              <VBtn
                v-if="!isOrderCompleted(item)"
                icon="tabler-edit"
                size="small"
                variant="text"
                color="primary"
                title="Chỉnh sửa đơn hàng"
                @click="goEdit(item)"
              />
            </template>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có đơn hàng nào khớp bộ lọc hiện tại.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <OrderWorkflowStatusDialog
      v-model="workflowDialog"
      :order="targetWorkflowOrder"
      @updated="onWorkflowUpdated"
    />

    <OrderQuickViewDialog
      v-model="quickViewDialog"
      :order="targetQuickViewOrder"
    />
  </div>
</template>

<style scoped lang="scss">
.order-remaining-text {
  color: #b45309;
}

:global(.v-theme--dark) .order-remaining-text {
  color: #fcd34d;
}
</style>
