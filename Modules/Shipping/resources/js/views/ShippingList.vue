<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý các đợt Xuất kho / Giao hàng (`ShippingList`).
  =====================================================================

  Hiển thị KPI tổng quan qua `ShippingListKpiRow`, thanh lọc tìm kiếm + loại phiếu +
  hình thức giao + trạng thái và bảng dữ liệu phân trang server-side.

  CÁC HÀM/COMPUTED TRONG FILE:
  - loadList(): gọi `store.fetchShipments()` với AbortController chống race.
  - handleFilterChange(): đưa về trang 1 khi thay đổi bộ lọc.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/shipping/shipments/list`.
  - OUTPUT: Danh sách phiếu giao hàng & xuất kho.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import ShippingListKpiRow from '../components/ShippingListKpiRow.vue'
import ShippingDirectoryDialog from '../components/dialogs/ShippingDirectoryDialog.vue'
import {
  SHIPMENT_LIST_HEADERS,
  SHIPMENT_STATUS_META,
  SHIPMENT_TYPE_META,
  SHIPPING_METHOD_META,
  formatShippingMoney,
  formatShippingQty,
} from '../data/shippingStaticData'
import { useShippingStore } from '../stores/shipping'

defineOptions({ name: 'ShippingList' })

const snackbar = useSnackbar()
const store = useShippingStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const searchQuery = shallowRef('')
const statusFilter = shallowRef('all')
const typeFilter = shallowRef('all')
const methodFilter = shallowRef('all')
const directoryDialog = shallowRef(false)

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

let listController = null
let searchDebounceTimer = null

/**
 * =====================================================================
 * CHỨC NĂNG: Nạp danh sách phiếu giao theo filter và phân trang hiện tại.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.fetchShipments()` với AbortController.
 * =====================================================================
 */
async function loadList() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const sortItem = tableOptions.value.sortBy?.[0]

  try {
    await store.fetchShipments({
      page: tableOptions.value.page,
      itemsPerPage: tableOptions.value.itemsPerPage,
      sortBy: sortItem?.key || 'id',
      sortDesc: sortItem?.order === 'asc' ? 'asc' : 'desc',
      q: searchQuery.value || undefined,
      status: statusFilter.value,
      shipment_type: typeFilter.value,
      shipping_method: methodFilter.value,
    }, { signal: controller.signal })
  } catch (error) {
    if (!isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đặt lại về trang 1 khi thay đổi điều kiện lọc.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Reset `tableOptions.value.page` hoặc gọi trực tiếp `loadList()`.
 * =====================================================================
 */
function handleFilterChange() {
  if (tableOptions.value.page !== 1)
    tableOptions.value.page = 1
  else
    loadList()
}

watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    handleFilterChange()
  }, 300)
})

watch([statusFilter, typeFilter, methodFilter], () => {
  handleFilterChange()
})

onMounted(() => {
  ensureSiteDateFormat()
  store.fetchOptions().catch(() => null)
})

onBeforeUnmount(() => {
  if (listController)
    listController.abort()
  clearTimeout(searchDebounceTimer)
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Vận chuyển & Xuất kho theo đợt
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Theo dõi các chuyến xuất hàng từ Kho ký gửi và giao đơn lấy 1 lần (phiếu được tạo tự động từ Đơn hàng hoặc Kho ký gửi)
        </div>
      </div>

      <div class="d-flex align-center gap-3 flex-wrap">
        <VBtn
          variant="tonal"
          color="primary"
          prepend-icon="tabler-address-book"
          @click="directoryDialog = true"
        >
          Phương thức & Tài xế
        </VBtn>
      </div>
    </div>

    <!-- KPI Cards -->
    <ShippingListKpiRow :summary-counts="store.summaryCounts" />

    <!-- Bộ lọc & Bảng danh sách -->
    <VCard>
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm mã phiếu SHIP, vận đơn, người nhận, SĐT..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <AppSelect
              v-model="typeFilter"
              :items="[{ value: 'all', label: 'Tất cả loại phiếu' }, ...store.options.shipment_types]"
              item-title="label"
              item-value="value"
            />
          </VCol>

          <VCol
            cols="12"
            sm="4"
            md="3"
          >
            <AppSelect
              v-model="methodFilter"
              :items="[{ value: 'all', label: 'Tất cả hình thức giao' }, ...store.options.shipping_methods]"
              item-title="label"
              item-value="value"
            />
          </VCol>

          <VCol
            cols="12"
            sm="4"
            md="2"
          >
            <AppSelect
              v-model="statusFilter"
              :items="[{ value: 'all', label: 'Mọi trạng thái' }, ...store.options.statuses]"
              item-title="label"
              item-value="value"
            />
          </VCol>
        </VRow>
      </VCardText>

      <VDivider />

      <VDataTableServer
        v-model:page="tableOptions.page"
        v-model:items-per-page="tableOptions.itemsPerPage"
        v-model:sort-by="tableOptions.sortBy"
        :headers="SHIPMENT_LIST_HEADERS"
        :items="store.items"
        :items-length="store.total"
        :loading="store.loading"
        class="text-no-wrap"
        @update:options="loadList"
      >
        <template #item.shipment_code="{ item }">
          <div class="d-flex flex-column py-2">
            <span class="font-weight-medium text-primary">
              {{ item.shipment_code }}
            </span>
            <div class="mt-1">
              <VChip
                size="x-small"
                variant="tonal"
                :color="SHIPMENT_TYPE_META[item.shipment_type]?.color || item.shipment_type_color"
                label
              >
                <VIcon
                  :icon="SHIPMENT_TYPE_META[item.shipment_type]?.icon || 'tabler-packages'"
                  size="12"
                  start
                />
                {{ SHIPMENT_TYPE_META[item.shipment_type]?.label || item.shipment_type_label }}
              </VChip>
            </div>
          </div>
        </template>

        <template #item.customer_name="{ item }">
          <div class="d-flex flex-column py-2">
            <span class="font-weight-medium">
              {{ item.recipient_name || item.customer_name || 'Khách lẻ' }}
            </span>
            <span
              v-if="item.recipient_phone || item.customer_phone"
              class="text-caption text-medium-emphasis"
            >
              {{ item.recipient_phone || item.customer_phone }}
            </span>
            <span
              v-if="item.order_code"
              class="text-caption text-primary"
            >
              Đơn: {{ item.order_code }}
            </span>
          </div>
        </template>

        <template #item.items="{ item }">
          <div class="d-flex flex-column py-2">
            <div class="font-weight-medium">
              {{ item.items_count }} dòng • {{ formatShippingQty(item.total_quantity) }} SP
            </div>
            <div
              v-if="item.items?.length"
              class="text-caption text-medium-emphasis text-truncate shipping-items-summary"
            >
              {{ item.items.map(r => `${r.product_name} (${formatShippingQty(r.quantity)})`).join(', ') }}
            </div>
            <div
              v-if="item.is_stock_deducted"
              class="mt-1"
            >
              <VChip
                size="x-small"
                color="primary"
                variant="outlined"
                label
              >
                Đã trừ kho ký gửi
              </VChip>
            </div>
          </div>
        </template>

        <template #item.shipping_fee="{ item }">
          <div class="d-flex flex-column py-2">
            <div class="text-body-2 font-weight-medium">
              <VIcon
                :icon="item.shipping_method_icon || SHIPPING_METHOD_META[item.shipping_method]?.icon || 'tabler-truck'"
                size="14"
                class="me-1"
              />
              {{ item.shipping_method_label || item.carrier_name || SHIPPING_METHOD_META[item.shipping_method]?.label }}
            </div>
            <div
              v-if="item.driver_name || item.driver_phone"
              class="text-caption text-medium-emphasis"
            >
              <VIcon
                icon="tabler-user-check"
                size="12"
                class="me-1"
              />
              {{ [item.driver_name, item.driver_phone].filter(Boolean).join(' • ') }}
            </div>
            <div
              v-if="item.tracking_code"
              class="text-caption text-primary"
            >
              VĐ: {{ item.tracking_code }}
            </div>
            <div class="text-caption text-medium-emphasis">
              Cước: <span class="font-weight-medium">{{ formatShippingMoney(item.shipping_fee) }}</span>
            </div>
          </div>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="SHIPMENT_STATUS_META[item.status]?.color || item.status_color"
            label
          >
            <VIcon
              :icon="SHIPMENT_STATUS_META[item.status]?.icon || 'tabler-truck'"
              size="14"
              start
            />
            {{ SHIPMENT_STATUS_META[item.status]?.label || item.status_label }}
          </VChip>
        </template>

        <template #item.created_at="{ item }">
          <div class="text-caption text-medium-emphasis">
            {{ formatDateTime(item.created_at) }}
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <ShippingDirectoryDialog v-model="directoryDialog" />
  </div>
</template>

<style lang="scss" scoped>
.shipping-items-summary {
  max-inline-size: 240px;
}
</style>
