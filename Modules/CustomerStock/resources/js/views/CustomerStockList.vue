<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý Kho hàng ký gửi (`CustomerStockList`).
  =====================================================================

  Hiển thị KPI tồn kho theo trạng thái và tổng số lượng đang giữ tại xưởng,
  kèm bộ lọc tìm kiếm theo mã lô/đơn/khách/SKU, trạng thái, công tắc chỉ hiện
  lô còn tồn và bảng dữ liệu phân trang server (`VDataTableServer`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadStocks(): nạp danh sách phân trang từ `useCustomerStockStore`.
  - selectStatusCard(key): lọc nhanh theo card KPI trạng thái.
  - resetFilters(): đặt lại toàn bộ bộ lọc về mặc định.
  - openDispatchDialog(item): mở dialog Xuất hàng cho khách.
  - watcher searchQuery / statusFilter / onlyAvailable: tự động nạp lại trang 1.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Tương tác bộ lọc và phân trang của người dùng.
  - OUTPUT: Danh sách lô ký gửi, KPI và điều hướng tới màn hình chi tiết / kiểm kê.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import CustomerStockListKpiRow from '../components/CustomerStockListKpiRow.vue'
import CustomerStockDispatchDialog from '../components/dialogs/CustomerStockDispatchDialog.vue'
import {
  CUSTOMER_STOCK_LIST_HEADERS,
  CUSTOMER_STOCK_STATUS_META,
  formatStockNumber,
} from '../data/customerStockStaticData'
import { useCustomerStockStore } from '../stores/customerStock'

defineOptions({ name: 'CustomerStockList' })

const snackbar = useSnackbar()
const store = useCustomerStockStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const searchQuery = shallowRef('')
const statusFilter = shallowRef('all')
const onlyAvailable = shallowRef(false)

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

const dispatchDialog = shallowRef(false)
const targetDispatchStock = ref(null)

let listController = null
let searchDebounceTimer = null

const headers = CUSTOMER_STOCK_LIST_HEADERS

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng đơn ký gửi',
    value: formatStockNumber(store.summaryCounts.all),
    icon: 'tabler-packages',
    color: 'primary',
  },
  {
    key: 'in_stock',
    label: 'Còn nguyên tại xưởng',
    value: formatStockNumber(store.summaryCounts.in_stock),
    icon: 'tabler-box',
    color: 'success',
  },
  {
    key: 'partially_delivered',
    label: 'Đang lấy dần',
    value: formatStockNumber(store.summaryCounts.partially_delivered),
    icon: 'tabler-truck-delivery',
    color: 'info',
  },
  {
    key: 'depleted',
    label: 'Đã lấy hết',
    value: formatStockNumber(store.summaryCounts.depleted),
    icon: 'tabler-circle-check',
    color: 'secondary',
  },
])

const statusFilterItems = computed(() => [
  { title: 'Tất cả trạng thái', value: 'all' },
  ...(store.options.statuses || []).map(item => ({
    title: item.label,
    value: item.value,
  })),
])

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách lô hàng ký gửi phân trang theo bộ lọc hiện tại.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.fetchStocks()`, hủy request cũ qua `AbortController`.
 * EXCEPTION: Lỗi API được hiển thị qua `snackbar.error`.
 * =====================================================================
 */
async function loadStocks() {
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
    group_by: 'order',
  }

  if (searchQuery.value.trim())
    params.search = searchQuery.value.trim()

  if (statusFilter.value && statusFilter.value !== 'all')
    params.status = statusFilter.value

  if (onlyAvailable.value)
    params.only_available = 1

  try {
    await store.fetchStocks(params, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Lọc nhanh bảng theo trạng thái khi bấm vào card KPI.
 * =====================================================================
 *
 * INPUT: statusKey (string).
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `statusFilter`, đặt lại trang 1 và gọi `loadStocks()`.
 * =====================================================================
 */
function selectStatusCard(statusKey) {
  statusFilter.value = statusKey
  tableOptions.value.page = 1
  loadStocks()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đặt lại toàn bộ điều kiện tìm kiếm và bộ lọc kho ký gửi.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Reset `searchQuery`, `statusFilter`, `onlyAvailable`, quay về trang 1.
 * =====================================================================
 */
function resetFilters() {
  searchQuery.value = ''
  statusFilter.value = 'all'
  onlyAvailable.value = false
  tableOptions.value.page = 1
  loadStocks()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog Xuất hàng cho khách cho đơn ký gửi được chọn.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetDispatchStock` và bật `dispatchDialog`.
 * =====================================================================
 */
function openDispatchDialog(item) {
  targetDispatchStock.value = item
  dispatchDialog.value = true
}

watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    tableOptions.value.page = 1
    loadStocks()
  }, 350)
})

watch([statusFilter, onlyAvailable], () => {
  tableOptions.value.page = 1
  loadStocks()
})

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
          Kho hàng ký gửi
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Theo dõi hàng in sẵn khách gửi tại xưởng • Đang lưu kho:
          <strong class="text-primary">{{ formatStockNumber(store.summaryCounts.total_remaining_qty) }}</strong> sản phẩm
        </div>
      </div>

      <VBtn
        variant="tonal"
        color="primary"
        prepend-icon="tabler-shopping-cart"
        :to="{ name: 'admin-order-orders-list' }"
      >
        Quản lý Đơn hàng
      </VBtn>
    </div>

    <!-- Hàng KPI trạng thái lô ký gửi -->
    <CustomerStockListKpiRow
      :kpi-cards="kpiCards"
      :active-status="statusFilter"
      @select="selectStatusCard"
    />

    <!-- Bộ lọc & Bảng danh sách -->
    <VCard>
      <VCardText>
        <VRow class="align-center">
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm mã đơn, tên khách, SĐT, sản phẩm hoặc SKU..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <AppSelect
              v-model="statusFilter"
              :items="statusFilterItems"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="3"
          >
            <VSwitch
              v-model="onlyAvailable"
              label="Chỉ hiện lô còn tồn"
              color="primary"
            />
          </VCol>

          <VCol
            cols="12"
            md="1"
            class="d-flex justify-end"
          >
            <VBtn
              icon="tabler-refresh"
              variant="tonal"
              color="secondary"
              @click="resetFilters"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VDataTableServer
        v-model:items-per-page="tableOptions.itemsPerPage"
        v-model:page="tableOptions.page"
        v-model:sort-by="tableOptions.sortBy"
        :headers="headers"
        :items="store.items"
        :items-length="store.total"
        :loading="store.loading"
        class="text-no-wrap"
        @update:options="loadStocks"
      >
        <template #item.order_id="{ item }">
          <div class="py-2">
            <RouterLink
              v-if="item.order_id"
              :to="{ name: 'admin-order-orders-edit-id', params: { id: item.order_id } }"
              class="text-body-1 font-weight-medium text-primary text-decoration-none"
            >
              {{ item.order_code || `#${item.order_id}` }}
            </RouterLink>
            <div class="text-caption text-medium-emphasis mt-1">
              <VChip
                size="x-small"
                color="primary"
                variant="tonal"
                label
              >
                {{ item.items_count || 1 }} sản phẩm
              </VChip>
            </div>
          </div>
        </template>

        <template #item.customer_name="{ item }">
          <RouterLink
            v-if="item.customer_id"
            :to="{ name: 'admin-customer-customers-edit-id', params: { id: item.customer_id } }"
            class="text-body-1 font-weight-medium text-high-emphasis text-decoration-none"
          >
            {{ item.customer_name || 'Khách lẻ' }}
          </RouterLink>
          <div
            v-else
            class="text-body-1 font-weight-medium text-high-emphasis"
          >
            Khách lẻ
          </div>
        </template>

        <template #item.product_name="{ item }">
          <div
            v-if="Array.isArray(item.items) && item.items.length"
            class="d-flex flex-column gap-1 py-2"
          >
            <div
              v-for="lot in item.items"
              :key="lot.id"
              class="d-flex align-center justify-space-between gap-3"
            >
              <div>
                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ lot.product_name }}
                </div>
                <div
                  v-if="lot.variant_name || lot.sku"
                  class="text-caption text-medium-emphasis"
                >
                  {{ [lot.variant_name, lot.sku ? `SKU: ${lot.sku}` : ''].filter(Boolean).join(' • ') }}
                </div>
              </div>
              <VChip
                size="x-small"
                :color="lot.remaining_qty > 0 ? 'primary' : 'secondary'"
                variant="tonal"
                label
              >
                {{ formatStockNumber(lot.remaining_qty) }}/{{ formatStockNumber(lot.initial_qty) }} {{ lot.unit }}
              </VChip>
            </div>
          </div>
          <div v-else>
            <div class="text-body-2 font-weight-medium">
              {{ item.product_name }}
            </div>
            <div
              v-if="item.variant_name || item.sku"
              class="text-caption text-medium-emphasis"
            >
              {{ [item.variant_name, item.sku ? `SKU: ${item.sku}` : ''].filter(Boolean).join(' • ') }}
            </div>
          </div>
        </template>

        <template #item.initial_qty="{ item }">
          <span>{{ formatStockNumber(item.initial_qty) }} {{ item.unit }}</span>
        </template>

        <template #item.delivered_qty="{ item }">
          <span>{{ formatStockNumber(item.delivered_qty) }} {{ item.unit }}</span>
        </template>

        <template #item.remaining_qty="{ item }">
          <span
            class="font-weight-medium"
            :class="item.remaining_qty > 0 ? 'text-primary' : 'text-medium-emphasis'"
          >
            {{ formatStockNumber(item.remaining_qty) }} {{ item.unit }}
          </span>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            :color="CUSTOMER_STOCK_STATUS_META[item.status]?.color || item.status_color"
            variant="tonal"
            label
          >
            {{ CUSTOMER_STOCK_STATUS_META[item.status]?.label || item.status_label }}
          </VChip>
        </template>

        <template #item.stocked_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDateTime(item.stocked_at || item.created_at) }}
          </span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <VBtn
              v-if="item.status !== 'cancelled'"
              icon="tabler-truck-delivery"
              size="small"
              variant="text"
              color="primary"
              title="Xuất hàng cho khách"
              @click="openDispatchDialog(item)"
            />
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có lô hàng ký gửi nào khớp bộ lọc hiện tại.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <CustomerStockDispatchDialog
      v-model="dispatchDialog"
      :stock="targetDispatchStock"
      @dispatched="loadStocks"
    />
  </div>
</template>
