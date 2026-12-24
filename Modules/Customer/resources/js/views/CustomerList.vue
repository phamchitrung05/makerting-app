<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý khách hàng.
  =====================================================================

  Hiển thị và điều phối danh sách khách hàng từ Backend `Modules/Customer`:
  - Page Header chuẩn Vuexy kèm nút CTA Thêm khách hàng.
  - Hàng thẻ KPI tổng quan theo cờ `is_active` (`all`, `active`, `inactive`).
  - Thanh bộ lọc server-side: tìm kiếm (debounce 350ms) và trạng thái.
  - Bảng `VDataTableServer` hiển thị đầy đủ các cột: `name`, `phone`, `address`, `note`, `is_active`, `last_order`, `created_at` và thao tác chỉnh sửa / xóa bản ghi.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadCustomers(): gọi API lấy danh sách có AbortController hủy request cũ.
  - resetFilters(): đặt lại bộ lọc và quay về trang 1.
  - selectStatusCard(statusKey): lọc nhanh khi nhấn thẻ KPI.
  - openConfirm(item): mở dialog xác nhận xóa khách hàng.
  - confirmDelete(): gọi API xóa bản ghi và tải lại danh sách.
  - formatDate / formatDateTime: lấy từ composable `useSiteDateFormat` theo Setting `site.date_format`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Pinia store `useCustomerStore` và API `/v1/admin/customer/customers`.
  - OUTPUT: Render bảng khách hàng và điều hướng Create/Edit.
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
import CustomerConfirmDialog from '../components/dialogs/CustomerConfirmDialog.vue'
import { useCustomerStore } from '../stores/customer'

const router = useRouter()
const snackbar = useSnackbar()
const store = useCustomerStore()
const { ensureSiteDateFormat, formatDate, formatDateTime } = useSiteDateFormat()

const defaultHeaders = [
  { title: 'Khách hàng', key: 'name', locked: true, default_visible: true },
  { title: 'Thương hiệu', key: 'brand_name', default_visible: true },
  { title: 'Số điện thoại', key: 'phone', default_visible: true },
  { title: 'Địa chỉ', key: 'address', sortable: false, default_visible: true },
  { title: 'Ghi chú', key: 'note', sortable: false, default_visible: true },
  { title: 'Trạng thái', key: 'is_active', default_visible: true },
  { title: 'Số đơn', key: 'orders_count', default_visible: true },
  { title: 'Đơn gần nhất', key: 'last_order', default_visible: true },
  { title: 'Ngày tạo', key: 'created_at', default_visible: true },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end', locked: true, default_visible: true },
]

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
  scope: 'customer',
  defaultHeaders,
})

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

const confirmDialog = shallowRef(false)
const targetCustomer = ref(null)
const actionBusy = shallowRef(false)

let listController = null
let searchDebounceTimer = null

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng khách hàng',
    value: store.statusCounts.all,
    icon: 'tabler-users',
    color: 'primary',
  },
  {
    key: 'active',
    label: 'Đang hoạt động',
    value: store.statusCounts.active,
    icon: 'tabler-user-check',
    color: 'success',
  },
  {
    key: 'inactive',
    label: 'Ngưng hoạt động',
    value: store.statusCounts.inactive,
    icon: 'tabler-user-off',
    color: 'secondary',
  },
])

async function loadCustomers() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const sortItem = tableOptions.value.sortBy?.[0]

  try {
    await store.fetchCustomers(
      {
        page: tableOptions.value.page,
        itemsPerPage: tableOptions.value.itemsPerPage,
        sortBy: sortItem?.key || 'id',
        sortDesc: sortItem?.order !== 'asc',
        ...buildFilterParams(),
      },
      { signal: controller.signal },
    )
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  }
}

/**
 * CHỨC NĂNG: Đặt lại toàn bộ bộ lọc và quay về trang 1.
 * INPUT: không. OUTPUT: void.
 */
function resetFilters() {
  resetCoreFilters()
}

/**
 * CHỨC NĂNG: Chọn nhanh thẻ KPI trạng thái để lọc danh sách.
 * INPUT: statusKey (string). OUTPUT: void.
 */
function selectStatusCard(statusKey) {
  if (statusKey === 'active')
    setFilter('is_active', '1')
  else if (statusKey === 'inactive')
    setFilter('is_active', '0')
  else
    setFilter('is_active', null)
}

/**
 * CHỨC NĂNG: Mở dialog xác nhận xóa khách hàng.
 * INPUT: item (Object). OUTPUT: void.
 */
function openConfirm(item) {
  targetCustomer.value = item
  confirmDialog.value = true
}

/**
 * CHỨC NĂNG: Thực thi xóa khách hàng đang chọn.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function confirmDelete() {
  if (!targetCustomer.value)
    return

  actionBusy.value = true
  try {
    await store.deleteCustomer(targetCustomer.value.id)
    snackbar.success('Đã xóa khách hàng')
    confirmDialog.value = false
    await loadCustomers()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    actionBusy.value = false
  }
}

/**
 * CHỨC NĂNG: Lấy 1-2 ký tự viết tắt làm avatar chữ cho khách hàng.
 * INPUT: name (string). OUTPUT: string.
 */
function initials(name) {
  const parts = String(name || '').trim().split(/\s+/).filter(Boolean)
  if (!parts.length)
    return 'KH'
  if (parts.length === 1)
    return parts[0].slice(0, 2).toUpperCase()

  return `${parts[0][0]}${parts[parts.length - 1][0]}`.toUpperCase()
}

onMounted(() => {
  ensureSiteDateFormat()
})

watch(filters, () => {
  if (tableOptions.value.page !== 1) {
    tableOptions.value.page = 1

    return
  }

  loadCustomers()
}, { deep: true })

watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    if (tableOptions.value.page !== 1) {
      tableOptions.value.page = 1

      return
    }

    loadCustomers()
  }, 350)
})

onBeforeUnmount(() => {
  clearTimeout(searchDebounceTimer)
  if (listController)
    listController.abort()
})
</script>

<template>
  <div>
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Quản lý khách hàng
        </h4>
        <div class="text-body-1">
          Danh sách khách hàng, địa chỉ liên hệ, ghi chú và thời gian đặt đơn gần nhất
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="router.push({ name: 'admin-customer-create' })"
        >
          Thêm khách hàng
        </VBtn>
      </div>
    </div>

    <!-- Hàng thẻ KPI theo trạng thái hoạt động -->
    <VRow class="mb-6">
      <VCol
        v-for="card in kpiCards"
        :key="card.key"
        cols="12"
        sm="4"
      >
        <VCard
          class="cursor-pointer"
          @click="selectStatusCard(card.key)"
        >
          <VCardText class="d-flex justify-space-between align-center">
            <div>
              <div class="text-body-2 text-medium-emphasis mb-1">
                {{ card.label }}
              </div>
              <div class="text-h4 font-weight-medium">
                {{ card.value }}
              </div>
            </div>
            <VAvatar
              size="44"
              variant="tonal"
              :color="card.color"
              rounded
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

    <!-- Bộ lọc và bảng danh sách khách hàng -->
    <VCard class="mb-6">
      <CoreTableToolbar
        v-model:search="searchQuery"
        search-placeholder="Tên khách hàng, SĐT, địa chỉ, ghi chú..."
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
        item-value="id"
        @update:options="loadCustomers"
      >
        <template #item.name="{ item }">
          <div class="d-flex align-center gap-3 py-2">
            <VAvatar
              size="36"
              color="primary"
              :variant="item.avatar_url ? undefined : 'tonal'"
            >
              <VImg
                v-if="item.avatar_url"
                :src="item.avatar_url"
                :alt="item.name"
                cover
              />
              <span
                v-else
                class="text-body-2 font-weight-medium"
              >
                {{ initials(item.name) }}
              </span>
            </VAvatar>

            <div class="d-flex flex-column">
              <RouterLink
                :to="{ name: 'admin-customer-edit-id', params: { id: item.id } }"
                class="text-body-1 font-weight-medium text-high-emphasis text-decoration-none"
              >
                {{ item.name }}
              </RouterLink>
              <span class="text-caption text-medium-emphasis">
                #{{ item.id }}
              </span>
            </div>
          </div>
        </template>

        <template #item.brand_name="{ item }">
          <span
            v-if="item.brand_name"
            class="text-body-2 font-weight-medium text-high-emphasis"
          >
            {{ item.brand_name }}
          </span>
          <span
            v-else
            class="text-body-2 text-disabled"
          >
            —
          </span>
        </template>

        <template #item.phone="{ item }">
          <span class="text-body-2">{{ item.phone || '—' }}</span>
        </template>

        <template #item.address="{ item }">
          <span class="text-body-2 customer-cell-truncate">
            {{ item.address || '—' }}
          </span>
        </template>

        <template #item.note="{ item }">
          <span class="text-body-2 customer-cell-truncate">
            {{ item.note || '—' }}
          </span>
        </template>

        <template #item.is_active="{ item }">
          <VChip
            size="small"
            rounded="pill"
            :color="item.is_active ? 'success' : 'secondary'"
            variant="tonal"
            :prepend-icon="item.is_active ? 'tabler-circle-check' : 'tabler-circle-minus'"
            class="customer-status-sticker font-weight-medium"
          >
            {{ item.is_active ? 'Đang hoạt động' : 'Ngưng hoạt động' }}
          </VChip>
        </template>

        <template #item.last_order="{ item }">
          <span class="text-body-2">{{ formatDate(item.last_order) }}</span>
        </template>

        <template #item.orders_count="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="item.orders_count > 0 ? 'primary' : 'secondary'"
            label
          >
            {{ item.orders_count || 0 }} đơn
          </VChip>
        </template>

        <template #item.created_at="{ item }">
          <span class="text-body-2">{{ formatDateTime(item.created_at) }}</span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              :to="{ name: 'admin-customer-edit-id', params: { id: item.id } }"
              aria-label="Chỉnh sửa khách hàng"
            >
              <VIcon icon="tabler-edit" />
              <VTooltip activator="parent">
                Chỉnh sửa
              </VTooltip>
            </IconBtn>

            <IconBtn
              v-if="item.can_delete"
              size="small"
              color="error"
              aria-label="Xóa khách hàng"
              @click="openConfirm(item)"
            >
              <VIcon icon="tabler-trash" />
              <VTooltip activator="parent">
                Xóa khách hàng
              </VTooltip>
            </IconBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <CustomerConfirmDialog
      v-model="confirmDialog"
      title="Xóa khách hàng"
      :subtitle="targetCustomer ? `#${targetCustomer.id} — ${targetCustomer.name}` : ''"
      :message="targetCustomer?.orders_count > 0
        ? `Bạn có chắc chắn muốn xóa khách hàng ${targetCustomer?.name || ''}? Toàn bộ ${targetCustomer.orders_count} đơn hàng (đã hủy/hoàn thành đã giao) cùng các bản ghi thanh toán, giao hàng và ký gửi liên quan cũng sẽ bị xóa.`
        : `Bạn có chắc chắn muốn xóa khách hàng ${targetCustomer?.name || ''}? Thao tác này không thể hoàn tác.`"
      confirm-label="Xóa khách hàng"
      confirm-color="error"
      :loading="actionBusy"
      @confirm="confirmDelete"
    />
  </div>
</template>

<style scoped>
.customer-cell-truncate {
  display: inline-block;
  max-inline-size: 240px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.customer-status-sticker {
  border: 1px solid color-mix(in srgb, currentcolor 26%, transparent);
}
</style>
