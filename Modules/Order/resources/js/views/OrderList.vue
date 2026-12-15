<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý đơn hàng (`OrderList`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import OrderConfirmDialog from '../components/dialogs/OrderConfirmDialog.vue'
import {
  ORDER_PAYMENT_STATUS_META,
  ORDER_STATUS_META,
  ORDER_TYPE_META,
  formatOrderMoney,
} from '../data/orderStaticData'
import { useOrderStore } from '../stores/order'

const router = useRouter()
const snackbar = useSnackbar()
const store = useOrderStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const searchQuery = shallowRef('')
const statusFilter = shallowRef('all')
const paymentStatusFilter = shallowRef('all')
const orderTypeFilter = shallowRef('all')

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

const confirmDialog = shallowRef(false)
const targetOrder = ref(null)
const actionBusy = shallowRef(false)

let listController = null
let searchDebounceTimer = null

const headers = [
  { title: 'Mã đơn', key: 'order_code' },
  { title: 'Khách hàng', key: 'customer_name' },
  { title: 'Sản phẩm', key: 'items', sortable: false },
  { title: 'Tổng tiền', key: 'total_amount' },
  { title: 'Thanh toán', key: 'payment_status' },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Ngày tạo', key: 'created_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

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
    label: 'Chờ xác nhận',
    value: store.statusCounts.pending,
    icon: 'tabler-clock',
    color: 'warning',
    isMoney: false,
  },
  {
    key: 'in_production',
    label: 'Đang sản xuất',
    value: store.statusCounts.in_production,
    icon: 'tabler-printer',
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

const statusFilterItems = computed(() => [
  { title: 'Tất cả trạng thái', value: 'all' },
  ...(store.options.statuses || []).map(s => ({
    title: s.label,
    value: s.value,
  })),
])

const paymentFilterItems = computed(() => [
  { title: 'Tất cả thanh toán', value: 'all' },
  ...(store.options.payment_statuses || []).map(p => ({
    title: p.label,
    value: p.value,
  })),
])

const orderTypeFilterItems = computed(() => [
  { title: 'Tất cả loại đơn', value: 'all' },
  ...(store.options.order_types || []).map(t => ({
    title: t.label,
    value: t.value,
  })),
])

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
  }

  if (searchQuery.value.trim())
    params.search = searchQuery.value.trim()

  if (statusFilter.value && statusFilter.value !== 'all')
    params.status = statusFilter.value

  if (paymentStatusFilter.value && paymentStatusFilter.value !== 'all')
    params.payment_status = paymentStatusFilter.value

  if (orderTypeFilter.value && orderTypeFilter.value !== 'all')
    params.order_type = orderTypeFilter.value

  try {
    await store.fetchOrders(params, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  }
}

function selectStatusCard(statusKey) {
  statusFilter.value = statusKey
  tableOptions.value.page = 1
  loadOrders()
}

function resetFilters() {
  searchQuery.value = ''
  statusFilter.value = 'all'
  paymentStatusFilter.value = 'all'
  orderTypeFilter.value = 'all'
  tableOptions.value.page = 1
  loadOrders()
}

function goCreate() {
  router.push({ name: 'admin-order-orders-create' })
}

function goEdit(item) {
  router.push({ name: 'admin-order-orders-edit-id', params: { id: item.id } })
}

function openConfirmDelete(item) {
  targetOrder.value = item
  confirmDialog.value = true
}

async function confirmDelete() {
  if (!targetOrder.value || actionBusy.value)
    return

  actionBusy.value = true
  try {
    await store.deleteOrder(targetOrder.value.id)
    snackbar.success(`Đã xóa đơn hàng "${targetOrder.value.order_code}"`)
    confirmDialog.value = false
    targetOrder.value = null
    await loadOrders()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    actionBusy.value = false
  }
}

watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    tableOptions.value.page = 1
    loadOrders()
  }, 350)
})

watch([statusFilter, paymentStatusFilter, orderTypeFilter], () => {
  tableOptions.value.page = 1
  loadOrders()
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
    <VRow class="mb-6">
      <VCol
        v-for="card in kpiCards"
        :key="card.key"
        cols="12"
        sm="6"
        md="3"
      >
        <VCard
          class="cursor-pointer"
          :class="{ 'border-primary': statusFilter === card.key }"
          @click="selectStatusCard(card.key)"
        >
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-body-2 text-medium-emphasis mb-1">
                {{ card.label }}
              </div>
              <h4 class="text-h4 font-weight-medium">
                {{ card.value }}
              </h4>
            </div>

            <VAvatar
              :color="card.color"
              variant="tonal"
              size="44"
              rounded="lg"
            >
              <VIcon
                :icon="card.icon"
                size="24"
              />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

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
              placeholder="Tìm mã đơn, tên khách, SĐT hoặc sản phẩm..."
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
            md="2"
          >
            <AppSelect
              v-model="paymentStatusFilter"
              :items="paymentFilterItems"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="orderTypeFilter"
              :items="orderTypeFilterItems"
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
        @update:options="loadOrders"
      >
        <template #item.order_code="{ item }">
          <div class="py-2">
            <a
              href="javascript:void(0)"
              class="text-body-1 font-weight-medium text-primary text-decoration-none"
              @click="goEdit(item)"
            >
              {{ item.order_code }}
            </a>
            <div class="d-flex align-center gap-2 mt-1 flex-wrap">
              <VChip
                size="x-small"
                :color="ORDER_TYPE_META[item.order_type]?.color || item.order_type_color || 'secondary'"
                variant="tonal"
                label
              >
                <VIcon
                  :icon="ORDER_TYPE_META[item.order_type]?.icon || item.order_type_icon || 'tabler-package-export'"
                  size="12"
                  start
                />
                {{ ORDER_TYPE_META[item.order_type]?.label || item.order_type_label || 'Hàng lấy 1 lần' }}
              </VChip>
              <span class="text-caption text-medium-emphasis">
                {{ item.source_label }}
              </span>
            </div>
          </div>
        </template>

        <template #item.customer_name="{ item }">
          <div>
            <div class="text-body-2 font-weight-medium">
              {{ item.customer_name }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ item.customer_phone || 'Chưa có SĐT' }}
            </div>
          </div>
        </template>

        <template #item.items="{ item }">
          <div>
            <div class="text-body-2">
              {{ item.items?.[0]?.product_name || '—' }}
              <span
                v-if="item.items_count > 1"
                class="text-caption text-primary"
              >
                (+{{ item.items_count - 1 }} dòng)
              </span>
            </div>
            <div class="text-caption text-medium-emphasis">
              Tổng SL: {{ item.total_quantity }}
            </div>
          </div>
        </template>

        <template #item.total_amount="{ item }">
          <div>
            <div class="text-body-2 font-weight-medium">
              {{ formatOrderMoney(item.total_amount) }}
            </div>
            <div
              v-if="item.remaining_amount > 0"
              class="text-caption text-warning"
            >
              Còn thu: {{ formatOrderMoney(item.remaining_amount) }}
            </div>
          </div>
        </template>

        <template #item.payment_status="{ item }">
          <VChip
            size="small"
            :color="ORDER_PAYMENT_STATUS_META[item.payment_status]?.color || item.payment_status_color"
            variant="tonal"
            label
          >
            {{ ORDER_PAYMENT_STATUS_META[item.payment_status]?.label || item.payment_status_label }}
          </VChip>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            :color="ORDER_STATUS_META[item.status]?.color || item.status_color"
            variant="tonal"
            label
          >
            {{ ORDER_STATUS_META[item.status]?.label || item.status_label }}
          </VChip>
        </template>

        <template #item.created_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDateTime(item.created_at) }}
          </span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <VBtn
              icon="tabler-edit"
              size="small"
              variant="text"
              color="primary"
              @click="goEdit(item)"
            />
            <VBtn
              icon="tabler-trash"
              size="small"
              variant="text"
              color="error"
              @click="openConfirmDelete(item)"
            />
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có đơn hàng nào khớp bộ lọc hiện tại.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <OrderConfirmDialog
      v-model="confirmDialog"
      title="Xác nhận xóa đơn hàng"
      :subtitle="targetOrder?.order_code || ''"
      :message="`Bạn có chắc chắn muốn xóa đơn hàng ${targetOrder?.order_code || ''}? Đơn sẽ được chuyển vào thùng rác (xóa mềm).`"
      confirm-label="Xóa đơn hàng"
      confirm-color="error"
      :loading="actionBusy"
      @confirm="confirmDelete"
    />
  </div>
</template>
