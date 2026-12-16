<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý các đợt Xuất kho / Giao hàng (`ShippingList`).
  =====================================================================

  Hiển thị KPI tổng quan (Tổng phiếu, Đã xuất/Đang giao, Đã giao khách, Hoàn/Hủy,
  Tổng cước phí), thanh lọc tìm kiếm + loại phiếu + hình thức giao + trạng thái,
  bảng dữ liệu phân trang server-side và thao tác nhanh chuyển trạng thái / xóa.

  CÁC HÀM/COMPUTED TRONG FILE:
  - loadList(): gọi `store.fetchShipments()` với AbortController chống race.
  - openStatusDialog(item) / openDeleteDialog(item) / confirmDelete().
  - goToCreate() / goToEdit(item).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/shipping/shipments/list`.
  - OUTPUT: Danh sách phiếu giao và điều hướng sang Create/Edit.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import ShippingConfirmDialog from '../components/dialogs/ShippingConfirmDialog.vue'
import ShippingStatusDialog from '../components/dialogs/ShippingStatusDialog.vue'
import {
  SHIPMENT_STATUS_META,
  SHIPMENT_TYPE_META,
  SHIPPING_METHOD_META,
  formatShippingMoney,
  formatShippingQty,
} from '../data/shippingStaticData'
import { useShippingStore } from '../stores/shipping'

const router = useRouter()
const snackbar = useSnackbar()
const store = useShippingStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const searchQuery = shallowRef('')
const statusFilter = shallowRef('all')
const typeFilter = shallowRef('all')
const methodFilter = shallowRef('all')

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

const statusDialog = shallowRef(false)
const deleteDialog = shallowRef(false)
const targetShipment = ref(null)
const actionBusy = shallowRef(false)

let listController = null
let searchDebounceTimer = null

const headers = [
  { title: 'Mã phiếu', key: 'shipment_code' },
  { title: 'Khách hàng / Người nhận', key: 'customer_name' },
  { title: 'Hàng xuất đợt này', key: 'items', sortable: false },
  { title: 'Vận chuyển & Cước', key: 'shipping_fee' },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Ngày tạo', key: 'created_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng phiếu giao',
    value: store.summaryCounts.all,
    icon: 'tabler-truck-delivery',
    color: 'primary',
    isMoney: false,
  },
  {
    key: 'pending',
    label: 'Chờ xuất kho',
    value: store.summaryCounts.pending,
    icon: 'tabler-clock',
    color: 'warning',
    isMoney: false,
  },
  {
    key: 'shipping',
    label: 'Đã xuất / Đang giao',
    value: Number(store.summaryCounts.dispatched || 0) + Number(store.summaryCounts.shipping || 0),
    icon: 'tabler-box-seam',
    color: 'info',
    isMoney: false,
  },
  {
    key: 'delivered',
    label: 'Đã giao khách',
    value: store.summaryCounts.delivered,
    icon: 'tabler-circle-check',
    color: 'success',
    isMoney: false,
  },
  {
    key: 'fee',
    label: 'Tổng cước vận chuyển',
    value: store.summaryCounts.total_shipping_fee,
    icon: 'tabler-receipt',
    color: 'secondary',
    isMoney: true,
  },
])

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
 * CHỨC NĂNG: Điều hướng sang trang tạo mới phiếu xuất / giao hàng.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Chuyển route sang `admin-shipping-shipments-create`.
 * =====================================================================
 */
function goToCreate() {
  router.push({ name: 'admin-shipping-shipments-create' })
}

/**
 * =====================================================================
 * CHỨC NĂNG: Điều hướng sang trang chi tiết / chỉnh sửa một phiếu giao.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Chuyển route sang `admin-shipping-shipments-edit-id`.
 * =====================================================================
 */
function goToEdit(item) {
  router.push({ name: 'admin-shipping-shipments-edit-id', params: { id: item.id } })
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog chuyển nhanh trạng thái cho phiếu giao.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetShipment` và bật `statusDialog`.
 * =====================================================================
 */
function openStatusDialog(item) {
  targetShipment.value = item
  statusDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở hộp thoại xác nhận xóa mềm phiếu giao.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetShipment` và bật `deleteDialog`.
 * =====================================================================
 */
function openDeleteDialog(item) {
  targetShipment.value = item
  deleteDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Thực hiện xóa mềm phiếu giao và nạp lại bảng + KPI.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.deleteShipment()`, hiển thị snackbar và reload danh sách.
 * =====================================================================
 */
async function confirmDelete() {
  if (!targetShipment.value?.id)
    return

  actionBusy.value = true
  try {
    await store.deleteShipment(targetShipment.value.id)
    snackbar.success(`Đã xóa phiếu giao ${targetShipment.value.shipment_code}`)
    deleteDialog.value = false
    await loadList()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    actionBusy.value = false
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
          Quản lý các chuyến xuất hàng từ Kho ký gửi (trừ tồn tự động) và giao đơn lấy 1 lần
        </div>
      </div>

      <div class="d-flex gap-3 align-center">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="goToCreate"
        >
          Tạo phiếu xuất / giao
        </VBtn>
      </div>
    </div>

    <!-- KPI Cards -->
    <VRow class="mb-6">
      <VCol
        v-for="card in kpiCards"
        :key="card.key"
        cols="12"
        sm="6"
        md=""
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-body-2 text-medium-emphasis">
                {{ card.label }}
              </div>
              <div class="text-h5 font-weight-bold mt-1">
                {{ card.isMoney ? formatShippingMoney(card.value) : formatShippingQty(card.value) }}
              </div>
            </div>
            <VAvatar
              :color="card.color"
              variant="tonal"
              rounded
              size="42"
            >
              <VIcon :icon="card.icon" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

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
              placeholder="Tìm mã phiếu SHP, vận đơn, người nhận, SĐT..."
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
        :headers="headers"
        :items="store.items"
        :items-length="store.total"
        :loading="store.loading"
        class="text-no-wrap"
        @update:options="loadList"
      >
        <template #item.shipment_code="{ item }">
          <div class="d-flex flex-column py-2">
            <RouterLink
              :to="{ name: 'admin-shipping-shipments-edit-id', params: { id: item.id } }"
              class="font-weight-bold text-primary text-decoration-none"
            >
              {{ item.shipment_code }}
            </RouterLink>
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
              class="text-caption text-medium-emphasis text-truncate"
              style="max-width: 240px;"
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
                :icon="SHIPPING_METHOD_META[item.shipping_method]?.icon || 'tabler-truck'"
                size="14"
                class="me-1"
              />
              {{ item.carrier_name || SHIPPING_METHOD_META[item.shipping_method]?.label }}
            </div>
            <div
              v-if="item.tracking_code"
              class="text-caption text-primary"
            >
              VĐ: {{ item.tracking_code }}
            </div>
            <div class="text-caption text-medium-emphasis">
              Cước: <strong>{{ formatShippingMoney(item.shipping_fee) }}</strong>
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

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              color="primary"
              title="Đổi trạng thái nhanh"
              @click="openStatusDialog(item)"
            >
              <VIcon icon="tabler-transfer" />
            </IconBtn>

            <IconBtn
              size="small"
              color="default"
              title="Xem & Sửa phiếu"
              @click="goToEdit(item)"
            >
              <VIcon icon="tabler-edit" />
            </IconBtn>

            <IconBtn
              size="small"
              color="error"
              title="Xóa phiếu"
              @click="openDeleteDialog(item)"
            >
              <VIcon icon="tabler-trash" />
            </IconBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <ShippingStatusDialog
      v-model="statusDialog"
      :shipment="targetShipment"
      :status-options="store.options.statuses"
      @updated="loadList"
    />

    <ShippingConfirmDialog
      v-model="deleteDialog"
      :shipment="targetShipment"
      :loading="actionBusy"
      @confirm="confirmDelete"
    />
  </div>
</template>
