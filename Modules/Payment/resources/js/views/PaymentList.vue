<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & đối soát Thanh toán (`PaymentList`).
  =====================================================================

  Hiển thị KPI thực thu ròng (`net_collected`), tổng thu đã xác nhận, tổng hoàn
  tiền, số tiền đang chờ đối soát, thanh lọc theo từ khóa / loại thu-hoàn / phương
  thức / trạng thái và cho phép tạo/sửa/xác nhận/xóa phiếu thu chi trực tiếp.

  CÁC HÀM/COMPUTED TRONG FILE:
  - loadList(): gọi `store.fetchPayments()` kèm `AbortController`.
  - openCreate() / openEdit(item) / openStatusDialog(item) / openDeleteDialog(item).
  - confirmDelete() / handleFilterChange().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/payment/payments/list`.
  - OUTPUT: Danh sách giao dịch thanh toán và thao tác đối soát trực tiếp.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import PaymentConfirmDialog from '../components/dialogs/PaymentConfirmDialog.vue'
import PaymentFormDialog from '../components/dialogs/PaymentFormDialog.vue'
import PaymentStatusDialog from '../components/dialogs/PaymentStatusDialog.vue'
import {
  PAYMENT_METHOD_META,
  PAYMENT_STATUS_META,
  PAYMENT_TRANSACTION_TYPE_META,
  formatPaymentMoney,
} from '../data/paymentStaticData'
import { usePaymentStore } from '../stores/payment'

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

const formDialog = shallowRef(false)
const statusDialog = shallowRef(false)
const deleteDialog = shallowRef(false)
const targetPayment = ref(null)
const actionBusy = shallowRef(false)

let listController = null
let searchDebounceTimer = null

const headers = [
  { title: 'Mã giao dịch', key: 'payment_code' },
  { title: 'Đơn hàng & Khách', key: 'customer_name' },
  { title: 'Loại & Phương thức', key: 'method' },
  { title: 'Số tiền', key: 'amount', align: 'end' },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Ngày thu', key: 'paid_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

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
 * CHỨC NĂNG: Mở modal ghi nhận giao dịch thanh toán mới.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Reset `targetPayment` và bật `formDialog`.
 * =====================================================================
 */
function openCreate() {
  targetPayment.value = null
  formDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở modal chỉnh sửa thông tin / bill của một giao dịch.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetPayment` và bật `formDialog`.
 * =====================================================================
 */
function openEdit(item) {
  targetPayment.value = item
  formDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog đối soát trạng thái (`pending`/`confirmed`/`cancelled`).
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetPayment` và bật `statusDialog`.
 * =====================================================================
 */
function openStatusDialog(item) {
  targetPayment.value = item
  statusDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở hộp thoại xác nhận xóa giao dịch thanh toán.
 * =====================================================================
 *
 * INPUT: item (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `targetPayment` và bật `deleteDialog`.
 * =====================================================================
 */
function openDeleteDialog(item) {
  targetPayment.value = item
  deleteDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Thực hiện xóa mềm giao dịch và nạp lại danh sách + KPI.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.deletePayment()`, thông báo snackbar và reload danh sách.
 * =====================================================================
 */
async function confirmDelete() {
  if (!targetPayment.value?.id)
    return

  actionBusy.value = true
  try {
    await store.deletePayment(targetPayment.value.id)
    snackbar.success(`Đã xóa giao dịch ${targetPayment.value.payment_code}`)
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
          Theo dõi thu tiền đặt cọc, thu theo từng đợt giao COD, hoàn tiền và tự động cập nhật công nợ Đơn hàng
        </div>
      </div>

      <div class="d-flex gap-3 align-center">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreate"
        >
          Ghi nhận thanh toán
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
                {{ card.isMoney ? formatPaymentMoney(card.value) : new Intl.NumberFormat('vi-VN').format(card.value || 0) }}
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
            md="3"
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
            <span class="font-weight-bold text-primary">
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
            class="font-weight-bold"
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

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              color="info"
              title="Đối soát trạng thái"
              @click="openStatusDialog(item)"
            >
              <VIcon icon="tabler-check" />
            </IconBtn>

            <IconBtn
              size="small"
              color="default"
              title="Xem & Sửa giao dịch"
              @click="openEdit(item)"
            >
              <VIcon icon="tabler-edit" />
            </IconBtn>

            <IconBtn
              size="small"
              color="error"
              title="Xóa giao dịch"
              @click="openDeleteDialog(item)"
            >
              <VIcon icon="tabler-trash" />
            </IconBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <PaymentFormDialog
      v-model="formDialog"
      :payment="targetPayment"
      @saved="loadList"
    />

    <PaymentStatusDialog
      v-model="statusDialog"
      :payment="targetPayment"
      @updated="loadList"
    />

    <PaymentConfirmDialog
      v-model="deleteDialog"
      :payment="targetPayment"
      :loading="actionBusy"
      @confirm="confirmDelete"
    />
  </div>
</template>
