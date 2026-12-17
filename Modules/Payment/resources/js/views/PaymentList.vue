<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & đối soát Thanh toán (`PaymentList`).
  =====================================================================

  Hiển thị KPI thực thu ròng (`net_collected`), tổng thu đã xác nhận, tổng hoàn
  tiền, số tiền đang chờ đối soát, thanh lọc theo từ khóa / loại thu-hoàn / phương
  thức / trạng thái và bảng dữ liệu phân trang server-side.

  CÁC HÀM/COMPUTED TRONG FILE:
  - loadList(): gọi `store.fetchPayments()` kèm `AbortController`.
  - handleFilterChange(): đưa về trang 1 khi thay đổi bộ lọc.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/payment/payments/list`.
  - OUTPUT: Danh sách giao dịch thanh toán.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import PaymentListKpiRow from '../components/PaymentListKpiRow.vue'
import {
  PAYMENT_LIST_HEADERS,
  PAYMENT_METHOD_META,
  PAYMENT_STATUS_META,
  PAYMENT_TRANSACTION_TYPE_META,
  formatPaymentMoney,
} from '../data/paymentStaticData'
import { usePaymentStore } from '../stores/payment'

defineOptions({ name: 'PaymentList' })

const snackbar = useSnackbar()
const store = usePaymentStore()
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

let listController = null
let searchDebounceTimer = null

const headers = PAYMENT_LIST_HEADERS

const kpiCards = computed(() => [
  {
    key: 'net',
    label: 'Thực thu ròng (Đã XN)',
    value: store.summaryCounts.net_collected,
    icon: 'tabler-cash-register',
    color: 'primary',
    isMoney: true,
  },
  {
    key: 'in',
    label: 'Tổng thu xác nhận',
    value: store.summaryCounts.total_confirmed_payment,
    icon: 'tabler-arrow-down-left',
    color: 'success',
    isMoney: true,
  },
  {
    key: 'refund',
    label: 'Tổng hoàn tiền',
    value: store.summaryCounts.total_confirmed_refund,
    icon: 'tabler-arrow-up-right',
    color: 'warning',
    isMoney: true,
  },
  {
    key: 'pending',
    label: 'Chờ đối soát',
    value: store.summaryCounts.pending_amount,
    icon: 'tabler-clock',
    color: 'info',
    isMoney: true,
  },
  {
    key: 'all',
    label: 'Số phiếu giao dịch',
    value: store.summaryCounts.all,
    icon: 'tabler-receipt',
    color: 'secondary',
    isMoney: false,
  },
])

/**
 * =====================================================================
 * CHỨC NĂNG: Tải danh sách giao dịch thanh toán theo filter & phân trang hiện tại.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.fetchPayments()` với `AbortController`.
 * =====================================================================
 */
async function loadList() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const sortItem = tableOptions.value.sortBy?.[0]

  try {
    await store.fetchPayments({
      page: tableOptions.value.page,
      itemsPerPage: tableOptions.value.itemsPerPage,
      sortBy: sortItem?.key || 'id',
      sortDesc: sortItem?.order === 'asc' ? 'asc' : 'desc',
      q: searchQuery.value || undefined,
      status: statusFilter.value,
      transaction_type: typeFilter.value,
      method: methodFilter.value,
    }, { signal: controller.signal })
  } catch (error) {
    if (!isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đưa về trang 1 khi thay đổi điều kiện lọc.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Cập nhật `tableOptions.value.page` hoặc gọi `loadList()`.
 * =====================================================================
 */
function handleFilterChange() {
  if (tableOptions.value.page !== 1)
    tableOptions.value.page = 1
  else
    loadList()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Đặt lại toàn bộ bộ lọc danh sách thanh toán về mặc định.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Reset `searchQuery`, `typeFilter`, `methodFilter`, `statusFilter` và nạp lại danh sách.
 * =====================================================================
 */
function resetFilters() {
  searchQuery.value = ''
  typeFilter.value = 'all'
  methodFilter.value = 'all'
  statusFilter.value = 'all'
  tableOptions.value.page = 1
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
          Thanh toán & Đối soát công nợ
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Theo dõi và đối soát các giao dịch thu tiền, hoàn tiền phát sinh tự động từ Đơn hàng
        </div>
      </div>
    </div>

    <!-- KPI Cards -->
    <PaymentListKpiRow :kpi-cards="kpiCards" />

    <!-- Bộ lọc & Bảng danh sách -->
    <VCard>
      <VCardText>
        <VRow class="align-center">
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="searchQuery"
              placeholder="Tìm mã PAY, mã giao dịch NH, mã đơn ORD, khách..."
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
              :items="[{ value: 'all', label: 'Tất cả loại giao dịch' }, ...store.options.transaction_types]"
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
              v-model="methodFilter"
              :items="[{ value: 'all', label: 'Tất cả phương thức' }, ...store.options.methods]"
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

          <VCol
            cols="12"
            md="1"
            class="d-flex justify-end"
          >
            <VBtn
              icon="tabler-refresh"
              variant="tonal"
              color="secondary"
              title="Đặt lại bộ lọc"
              @click="resetFilters"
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
        <template #item.payment_code="{ item }">
          <div class="d-flex flex-column py-2">
            <span class="font-weight-semibold text-primary">
              {{ item.payment_code }}
            </span>
            <span
              v-if="item.reference_code"
              class="text-caption text-medium-emphasis"
            >
              Ref: {{ item.reference_code }}
            </span>
            <span
              v-if="item.shipment_code"
              class="text-caption text-info"
            >
              Đợt giao: {{ item.shipment_code }}
            </span>
          </div>
        </template>

        <template #item.customer_name="{ item }">
          <div class="d-flex flex-column py-2">
            <RouterLink
              v-if="item.order_id"
              :to="{ name: 'admin-order-orders-edit-id', params: { id: item.order_id } }"
              class="font-weight-medium text-primary text-decoration-none"
            >
              {{ item.order_code || `Đơn #${item.order_id}` }}
            </RouterLink>
            <span class="text-body-2">
              {{ item.customer_name || 'Khách lẻ' }}
              <span
                v-if="item.customer_phone"
                class="text-caption text-medium-emphasis"
              >
                • {{ item.customer_phone }}
              </span>
            </span>
          </div>
        </template>

        <template #item.method="{ item }">
          <div class="d-flex flex-column gap-1 py-2">
            <div>
              <VChip
                size="x-small"
                variant="tonal"
                :color="PAYMENT_TRANSACTION_TYPE_META[item.transaction_type]?.color || item.transaction_type_color"
                label
              >
                <VIcon
                  :icon="PAYMENT_TRANSACTION_TYPE_META[item.transaction_type]?.icon || 'tabler-cash'"
                  size="12"
                  start
                />
                {{ PAYMENT_TRANSACTION_TYPE_META[item.transaction_type]?.label || item.transaction_type_label }}
              </VChip>
            </div>
            <div class="text-caption text-medium-emphasis">
              <VIcon
                :icon="PAYMENT_METHOD_META[item.method]?.icon || 'tabler-wallet'"
                size="14"
                class="me-1"
              />
              {{ PAYMENT_METHOD_META[item.method]?.label || item.method_label }}
            </div>
          </div>
        </template>

        <template #item.amount="{ item }">
          <span
            class="font-weight-semibold"
            :class="item.transaction_type === 'refund' ? 'text-warning' : 'text-success'"
          >
            {{ item.transaction_type === 'refund' ? '-' : '+' }}{{ formatPaymentMoney(item.amount) }}
          </span>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="PAYMENT_STATUS_META[item.status]?.color || item.status_color"
            label
          >
            <VIcon
              :icon="PAYMENT_STATUS_META[item.status]?.icon || 'tabler-clock'"
              size="14"
              start
            />
            {{ PAYMENT_STATUS_META[item.status]?.label || item.status_label }}
          </VChip>
        </template>

        <template #item.paid_at="{ item }">
          <div class="text-caption text-medium-emphasis">
            {{ formatDateTime(item.paid_at || item.created_at) }}
          </div>
        </template>
      </VDataTableServer>
    </VCard>
  </div>
</template>
