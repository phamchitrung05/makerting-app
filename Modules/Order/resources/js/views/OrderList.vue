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
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { gsap } from 'gsap'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import CoreMetricRow from '@modules/Core/resources/js/components/CoreMetricRow.vue'
import CoreTableToolbar from '@modules/Core/resources/js/components/CoreTableToolbar.vue'
import { useCoreTable } from '@modules/Core/resources/js/composables/useCoreTable'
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
  bulkActions,
  selectedIds,
  bulkRunning,
  allColumns,
  visibleColumnKeys,
  visibleHeaders,
  activeFilterCount,
  clearSelection,
  executeBulkAction,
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
const bulkPrinting = shallowRef(false)
const togglingUrgentId = shallowRef(null)
const confirmingDraftId = shallowRef(null)
const tableWrapRef = ref(null)

let listController = null
let searchDebounceTimer = null
let urgentMotionCtx = null

const activeMetricKey = shallowRef(null)

const kpiCards = computed(() => [
  {
    key: 'pending',
    label: 'Đơn mới tạo',
    value: store.statusCounts.pending,
    caption: 'Đơn đang chờ tiếp nhận',
    icon: 'tabler-sparkles',
    color: 'warning',
  },
  {
    key: 'processing',
    label: 'Đơn đang xử lý',
    value: store.statusCounts.processing,
    caption: 'Đơn đang trong sản xuất',
    icon: 'tabler-refresh',
    color: 'primary',
  },
  {
    key: 'completed_undelivered',
    label: 'Hoàn thành chưa giao',
    value: store.statusCounts.completed_undelivered,
    caption: 'Đơn đang chờ giao hàng',
    icon: 'tabler-truck-delivery',
    color: 'warning',
  },
  {
    key: 'completed_unpaid',
    label: 'Hoàn thành chưa thanh toán',
    value: store.statusCounts.completed_unpaid,
    caption: `Tổng: ${formatOrderMoney(store.statusCounts.completed_unpaid_amount)}`,
    icon: 'tabler-credit-card',
    color: 'error',
  },
])

/**
 * CHỨC NĂNG: Gọi `store.fetchOrders` với bộ lọc, tìm kiếm, phân trang và sắp xếp hiện tại.
 * INPUT: Không có. OUTPUT: Promise<void>. SIDE EFFECT: Cập nhật danh sách và KPI trong `store`.
 */
async function runUrgentAnimation(targetOrderId = null) {
  await nextTick()

  if (!tableWrapRef.value || window.matchMedia('(prefers-reduced-motion: reduce)').matches)
    return

  urgentMotionCtx?.revert()
  urgentMotionCtx = gsap.context(() => {
    const rows = tableWrapRef.value.querySelectorAll('.order-urgent-row')

    rows.forEach((row, index) => {
      const badge = row.querySelector('.order-urgent-badge')

      // Chữ "GẤP" tỏa vòng sáng (pulse ring) liên tục.
      if (badge) {
        gsap.fromTo(
          badge,
          { boxShadow: '0 0 0 0px rgba(231, 34, 64, 0.42)' },
          {
            boxShadow: '0 0 0 9px rgba(231, 34, 64, 0)',
            duration: 1.1,
            repeat: -1,
            repeatDelay: 0.32,
            ease: 'power2.out',
            delay: index * 0.2,
          },
        )
      }

      const shouldIntro = !targetOrderId || String(row.dataset.orderId) === String(targetOrderId)
      if (!shouldIntro)
        return

      const tl = gsap.timeline({ delay: targetOrderId ? 0 : index * 0.08 })

      if (badge) {
        tl.fromTo(
          badge,
          { scale: 0.78 },
          { scale: 1, duration: 0.5, ease: 'back.out(2.6)' },
          0,
        )
      }

      tl.fromTo(
        row,
        { '--beam-sheen': '-48%' },
        { '--beam-sheen': '148%', duration: 1.65, ease: 'power1.inOut' },
        0,
      )
    })
  }, tableWrapRef.value)
}

async function loadOrders(animateTargetId = null) {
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

  if (activeMetricKey.value === 'completed_undelivered' || activeMetricKey.value === 'completed_unpaid')
    params.metric_filter = activeMetricKey.value

  try {
    await store.fetchOrders(params, { signal: controller.signal })
    await runUrgentAnimation(animateTargetId)
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  }
}

function selectStatusCard(cardKey) {
  const prevStatus = filters.value.status || null

  // Bấm lại đúng thẻ đang active -> bỏ lọc nhanh.
  if (activeMetricKey.value === cardKey) {
    activeMetricKey.value = null
    if (prevStatus !== null) {
      setFilter('status', null)
    } else {
      tableOptions.value.page = 1
      loadOrders()
    }

    return
  }

  activeMetricKey.value = cardKey

  if (cardKey === 'completed_undelivered' || cardKey === 'completed_unpaid') {
    if (prevStatus !== null) {
      setFilter('status', null)
    } else {
      tableOptions.value.page = 1
      loadOrders()
    }

    return
  }

  setFilter('status', cardKey)
}

function resetFilters() {
  activeMetricKey.value = null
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

function isOrderDraft(item) {
  return item?.status === 'draft'
}

function isOrderCancelled(item) {
  return item?.status === 'cancelled'
}

function isOrderCompleted(item) {
  return item?.status === 'completed'
}

function isOrderActiveUrgent(item) {
  return Boolean(item?.is_urgent) && !isOrderCompleted(item) && !isOrderCancelled(item)
}

/**
 * CHỨC NĂNG: Tính khoảng thời gian từ hôm nay đến ngày giao dự kiến (theo ngày lịch).
 * Ẩn với đơn đã hoàn thành hoặc đã hủy để tránh gây nhiễu cảnh báo trễ hạn.
 */
function getDeliveryCountdown(item) {
  if (!item?.expected_delivery_at || isOrderCompleted(item) || isOrderCancelled(item))
    return null

  const target = new Date(item.expected_delivery_at)
  if (Number.isNaN(target.getTime()))
    return null

  const now = new Date()
  const todayUtc = Date.UTC(now.getFullYear(), now.getMonth(), now.getDate())
  const targetUtc = Date.UTC(target.getFullYear(), target.getMonth(), target.getDate())
  const diffDays = Math.round((targetUtc - todayUtc) / 86400000)

  if (diffDays === 0)
    return { text: 'Giao trong ngày', colorClass: isOrderActiveUrgent(item) ? 'order-urgent-date font-weight-bold' : 'text-warning font-weight-medium' }

  if (diffDays < 0)
    return { text: `Trễ ${Math.abs(diffDays)} ngày`, colorClass: 'text-error font-weight-medium' }

  return {
    text: `Còn ${diffDays} ngày`,
    colorClass: diffDays === 1 ? 'text-warning font-weight-medium' : 'text-medium-emphasis',
  }
}

function getRowProps({ item }) {
  if (!isOrderActiveUrgent(item))
    return {}

  return {
    'class': 'order-urgent-row',
    'data-order-id': String(item.id),
  }
}

async function handleToggleUrgent(item) {
  if (!item?.id || isOrderCompleted(item) || isOrderCancelled(item) || togglingUrgentId.value)
    return

  togglingUrgentId.value = item.id
  try {
    const nextUrgent = !item.is_urgent

    await store.updateOrderStatus(item.id, { is_urgent: nextUrgent })
    snackbar.success(nextUrgent ? `Đã đánh dấu gấp đơn ${item.order_code}.` : `Đã bỏ đánh dấu gấp đơn ${item.order_code}.`)
    await loadOrders(nextUrgent ? item.id : null)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    togglingUrgentId.value = null
  }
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

/**
 * CHỨC NĂNG: Chuyển nhanh đơn nháp (`draft`) thành đơn mới (`pending`) từ danh sách đơn hàng.
 * INPUT: item (Object đơn hàng). OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi PATCH status sang `pending`, đồng bộ lại danh sách & KPI.
 */
async function handleConfirmDraftOrder(item) {
  if (!item?.id || !isOrderDraft(item) || confirmingDraftId.value !== null)
    return

  confirmingDraftId.value = item.id
  try {
    await store.updateOrderStatus(item.id, { status: 'pending' })
    snackbar.success(`Đã xác nhận đơn ${item.order_code} thành Đơn mới.`)
    await loadOrders()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    confirmingDraftId.value = null
  }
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

/**
 * CHỨC NĂNG: Xử lý action phía client từ `CoreTableToolbar` (hiện hỗ trợ `print` in hàng loạt).
 */
async function handleBulkClientAction(action, ids = []) {
  if (action?.key !== 'print' || !Array.isArray(ids) || ids.length === 0 || bulkPrinting.value)
    return

  if (ids.length > 50) {
    snackbar.warning('Chỉ được in tối đa 50 đơn hàng mỗi lần.')

    return
  }

  // Mở tab trống đồng bộ theo thao tác click để tránh bị trình duyệt chặn popup sau khi gọi API.
  const printWin = window.open('', '_blank')
  if (!printWin) {
    snackbar.warning('Trình duyệt đang chặn cửa sổ bật lên để mở trang in.')

    return
  }

  bulkPrinting.value = true
  try {
    const res = await store.fetchBatchPrintUrl(ids)
    if (!res?.print_url)
      throw new Error('Không nhận được đường dẫn trang in hàng loạt.')

    printWin.location.replace(res.print_url)

    const skippedCancelled = Number(res.skipped_cancelled_count ?? 0)
    const printedCount = Number(res.printed_count ?? ids.length)
    if (skippedCancelled > 0)
      snackbar.warning(`Đã mở trang in ${printedCount} đơn hàng (bỏ qua ${skippedCancelled} đơn đã hủy).`)

    clearSelection()
  } catch (error) {
    printWin.close()
    snackbar.error(firstErrorMessage(error))
  } finally {
    bulkPrinting.value = false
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
  if (
    filters.value.status
    && activeMetricKey.value !== filters.value.status
  )
    activeMetricKey.value = null

  tableOptions.value.page = 1
  loadOrders()
}, { deep: true })

watch(
  () => [tableOptions.value.page, tableOptions.value.itemsPerPage],
  () => {
    clearSelection()
  },
)

onMounted(() => {
  ensureSiteDateFormat()
  store.fetchOptions().catch(() => null)
})

onBeforeUnmount(() => {
  clearTimeout(searchDebounceTimer)
  urgentMotionCtx?.revert()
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

    <!-- Hàng thống kê Metric dùng chung từ Core -->
    <CoreMetricRow
      :cards="kpiCards"
      :active-key="activeMetricKey"
      @select="selectStatusCard"
    />

    <!-- Bộ lọc & Bảng danh sách -->
    <VCard>
      <CoreTableToolbar
        v-model:search="searchQuery"
        search-placeholder="Tìm mã đơn, tên khách, SĐT hoặc sản phẩm..."
        search-min-width="320px"
        search-max-width="520px"
        search-density="comfortable"
        :filters="filters"
        :filter-schemas="schemaFilters"
        :active-filter-count="activeFilterCount"
        :columns="allColumns"
        :visible-column-keys="visibleColumnKeys"
        :selected-ids="selectedIds"
        :bulk-actions="bulkActions"
        :bulk-running="bulkRunning || bulkPrinting"
        :bulk-execute="executeBulkAction"
        @apply-filters="applyFilters"
        @reset-filters="resetFilters"
        @toggle-column="toggleColumn"
        @reset-columns="resetColumns"
        @clear-selection="clearSelection"
        @bulk-client-action="handleBulkClientAction"
      />

      <VDivider />

      <div ref="tableWrapRef">
        <VDataTableServer
          v-model="selectedIds"
          v-model:items-per-page="tableOptions.itemsPerPage"
          v-model:page="tableOptions.page"
          v-model:sort-by="tableOptions.sortBy"
          show-select
          item-value="id"
          :headers="visibleHeaders"
          :items="store.items"
          :items-length="store.total"
          :loading="store.loading"
          :row-props="getRowProps"
          class="text-no-wrap"
          @update:options="() => loadOrders()"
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
                class="text-body-1 font-weight-medium text-decoration-none"
                :class="isOrderActiveUrgent(item) ? 'order-urgent-code font-weight-bold' : 'text-primary'"
                @click="goEdit(item)"
              >
                {{ item.order_code }}
              </a>
              <div class="d-flex align-center gap-2 mt-1 flex-wrap">
                <span
                  v-if="item.is_urgent"
                  class="order-urgent-badge"
                  :class="{ 'order-urgent-badge--muted': isOrderCompleted(item) || isOrderCancelled(item) }"
                >
                  <VIcon
                    icon="tabler-bolt"
                    size="12"
                  />
                  Gấp
                </span>
                <span
                  v-if="isOrderActiveUrgent(item)"
                  class="text-caption order-urgent-type-text"
                >
                  {{ ORDER_TYPE_META[item.order_type]?.label || item.order_type_label || 'Hàng lấy 1 lần' }}
                </span>
                <OrderStatusChip
                  v-else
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
            <div
              class="text-body-1 text-high-emphasis"
              :class="isOrderActiveUrgent(item) ? 'font-weight-semibold' : 'font-weight-medium'"
            >
              {{ [item.customer_name, item.customer_brand_name || item.customer?.brand_name].filter(Boolean).join(' - ') }}
            </div>
          </template>

          <template #item.expected_delivery_at="{ item }">
            <div class="d-flex flex-column py-1">
              <span
                class="text-body-2"
                :class="isOrderActiveUrgent(item) ? 'order-urgent-date font-weight-bold' : 'text-medium-emphasis'"
              >
                {{ formatDate(item.expected_delivery_at, '—') }}
              </span>
              <span
                v-if="getDeliveryCountdown(item)"
                class="text-caption"
                :class="getDeliveryCountdown(item).colorClass"
              >
                {{ getDeliveryCountdown(item).text }}
              </span>
            </div>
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
            <div class="d-flex justify-end align-center gap-1">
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
                  v-if="isOrderDraft(item)"
                  size="small"
                  variant="tonal"
                  color="success"
                  prepend-icon="tabler-check"
                  title="Xác nhận đơn nháp thành Đơn mới"
                  :loading="confirmingDraftId === item.id"
                  :disabled="confirmingDraftId !== null && confirmingDraftId !== item.id"
                  @click="handleConfirmDraftOrder(item)"
                >
                  Xác nhận đơn
                </VBtn>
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
                  :icon="item.is_urgent ? 'tabler-flag-off' : 'tabler-flag'"
                  size="small"
                  :variant="item.is_urgent ? 'tonal' : 'text'"
                  :color="item.is_urgent ? 'error' : 'secondary'"
                  :class="{ 'order-urgent-flag-btn': item.is_urgent }"
                  :title="item.is_urgent ? 'Bỏ đánh dấu đơn gấp' : 'Đánh dấu đơn gấp (đưa lên đầu)'"
                  :loading="togglingUrgentId === item.id"
                  @click="handleToggleUrgent(item)"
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
      </div>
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

:deep(.order-urgent-row) {
  --beam-sheen: -48%;

  background-image:
    linear-gradient(110deg, transparent 0%, rgba(255, 83, 99, 10%) 40%, rgba(255, 255, 255, 74%) 50%, transparent 100%),
    linear-gradient(95deg, #ffe5e8, #fff3f3 38%, #fff8f7 78%, #ffefef);
  background-position:
    var(--beam-sheen) 0%,
    0% 0%;
  background-repeat: no-repeat;
  background-size: 32% 100%, 100% 100%;
}

:deep(.order-urgent-row td) {
  background-color: transparent !important;
  border-block: 1px solid #ffbdc4 !important;
}

:deep(.order-urgent-row td:first-child) {
  box-shadow: inset 4px 0 0 #ee324b;
}

:global(.v-theme--dark) :deep(.order-urgent-row) {
  background-image:
    linear-gradient(110deg, transparent 0%, rgba(238, 50, 75, 16%) 40%, rgba(255, 255, 255, 14%) 50%, transparent 100%),
    linear-gradient(95deg, rgba(238, 50, 75, 20%), rgba(238, 50, 75, 10%) 45%, rgba(238, 50, 75, 6%));
}

:global(.v-theme--dark) :deep(.order-urgent-row td) {
  border-block: 1px solid rgba(238, 50, 75, 45%) !important;
}

:global(.v-theme--dark) :deep(.order-urgent-row td:first-child) {
  box-shadow: inset 4px 0 0 #ee324b;
}

.order-urgent-code,
.order-urgent-date {
  color: #cc233c;
}

:global(.v-theme--dark) .order-urgent-code,
:global(.v-theme--dark) .order-urgent-date {
  color: #ff6b81;
}

.order-urgent-type-text {
  color: #705761;
}

:global(.v-theme--dark) .order-urgent-type-text {
  color: rgba(255, 224, 228, 78%);
}

.order-urgent-badge {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding-block: 3px;
  padding-inline: 5px 7px;
  border-radius: 5px;
  background-color: #e72240;
  color: #fff;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.4px;
  line-height: 1;
  text-transform: uppercase;
  transform-origin: center;
}

.order-urgent-badge--muted {
  background-color: rgba(var(--v-theme-on-surface), 0.28);
  color: #fff;
}

.order-urgent-flag-btn {
  background-color: #ffdde2 !important;
  color: #cc233c !important;
}

:global(.v-theme--dark) .order-urgent-flag-btn {
  background-color: rgba(231, 34, 64, 24%) !important;
  color: #ff6b81 !important;
}
</style>
