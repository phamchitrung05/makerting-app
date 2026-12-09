<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý khách hàng CRM.
  =====================================================================

  Hiển thị và điều phối danh sách khách hàng từ Backend `Modules/Customer`:
  - Page Header chuẩn Vuexy kèm nút CTA Thêm khách hàng.
  - Hàng thẻ KPI tổng quan theo trạng thái (`all`, `lead`, `active`, `vip`, `trashed`).
  - Thanh bộ lọc server-side: tìm kiếm (debounce 350ms), trạng thái, loại KH,
  nguồn tiếp nhận, nhân viên phụ trách.
  - Bảng `VDataTableServer` hỗ trợ sắp xếp, phân trang, xem chi tiết, sửa,
  xóa mềm và khôi phục khách hàng đã xóa mềm.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadCustomers(): gọi API lấy danh sách có AbortController hủy request cũ.
  - resetFilters(): đặt lại toàn bộ bộ lọc và trang hiện tại.
  - openConfirm(mode, item): mở dialog xác nhận xóa mềm hoặc khôi phục.
  - confirmAction(): thực thi xóa mềm hoặc khôi phục khách hàng.
  - formatDateTime(iso): định dạng thời gian tiếng Việt.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Pinia store `useCustomerStore` và API `/v1/admin/customer/customers`.
  - OUTPUT: Render bảng khách hàng CRM và điều hướng Create/Detail/Edit.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import CustomerConfirmDialog from '../components/dialogs/CustomerConfirmDialog.vue'
import { useCustomerStore } from '../stores/customer'

const router = useRouter()
const snackbar = useSnackbar()
const store = useCustomerStore()

const searchQuery = ref('')
const statusFilter = ref('all')
const typeFilter = ref('')
const sourceFilter = ref('')
const assignedFilter = ref(null)

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

const confirmDialog = shallowRef(false)
const confirmMode = shallowRef('delete')
const targetCustomer = ref(null)
const actionBusy = shallowRef(false)

let listController = null
let searchDebounceTimer = null

const headers = [
  { title: 'Khách hàng', key: 'name' },
  { title: 'Liên hệ', key: 'phone', sortable: false },
  { title: 'Loại & Nguồn', key: 'customer_type', sortable: false },
  { title: 'Phụ trách', key: 'assigned_user', sortable: false },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Liên hệ gần nhất', key: 'last_contacted_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng khách hàng',
    value: store.statusCounts.all,
    icon: 'tabler-users',
    color: 'primary',
  },
  {
    key: 'lead',
    label: 'Tiềm năng',
    value: store.statusCounts.lead,
    icon: 'tabler-sparkles',
    color: 'info',
  },
  {
    key: 'active',
    label: 'Đang giao dịch',
    value: store.statusCounts.active,
    icon: 'tabler-user-check',
    color: 'success',
  },
  {
    key: 'vip',
    label: 'Khách VIP',
    value: store.statusCounts.vip,
    icon: 'tabler-crown',
    color: 'warning',
  },
])

const statusFilterItems = computed(() => [
  { title: 'Tất cả trạng thái', value: 'all' },
  ...(store.options?.statuses || []).map(item => ({ title: item.label, value: item.value })),
  { title: `Đã xóa (${store.statusCounts.trashed || 0})`, value: 'trashed' },
])

const typeFilterItems = computed(() => [
  { title: 'Tất cả loại KH', value: '' },
  ...(store.options?.customer_types || []).map(item => ({ title: item.label, value: item.value })),
])

const sourceFilterItems = computed(() => [
  { title: 'Tất cả nguồn', value: '' },
  ...(store.options?.sources || []).map(item => ({ title: item.label, value: item.value })),
])

const userFilterItems = computed(() =>
  (store.options?.users || []).map(u => ({ title: u.name, value: u.id })),
)

const isTrashedView = computed(() => statusFilter.value === 'trashed')

/**
 * CHỨC NĂNG: Tải danh sách khách hàng phân trang từ API theo bộ lọc hiện tại.
 * INPUT: không (đọc state bộ lọc và `tableOptions`).
 * OUTPUT: Promise<void>.
 */
async function loadCustomers() {
  if (listController)
    listController.abort()

  listController = new AbortController()

  const sortItem = tableOptions.value.sortBy?.[0]

  try {
    await store.fetchCustomers(
      {
        search: searchQuery.value.trim() || undefined,
        status: statusFilter.value !== 'all' ? statusFilter.value : undefined,
        customer_type: typeFilter.value || undefined,
        source: sourceFilter.value || undefined,
        assigned_user_id: assignedFilter.value || undefined,
        page: tableOptions.value.page,
        itemsPerPage: tableOptions.value.itemsPerPage,
        sortBy: sortItem?.key || 'id',
        sortDesc: sortItem?.order !== 'asc',
      },
      { signal: listController.signal },
    )
  } catch (error) {
    if (error?.name !== 'AbortError')
      snackbar.error(firstErrorMessage(error))
  }
}

/**
 * CHỨC NĂNG: Đặt lại toàn bộ bộ lọc và quay về trang 1.
 * INPUT: không. OUTPUT: void.
 */
function resetFilters() {
  searchQuery.value = ''
  statusFilter.value = 'all'
  typeFilter.value = ''
  sourceFilter.value = ''
  assignedFilter.value = null
  tableOptions.value.page = 1
}

/**
 * CHỨC NĂNG: Chọn nhanh thẻ KPI trạng thái để lọc danh sách.
 * INPUT: statusKey (string). OUTPUT: void.
 */
function selectStatusCard(statusKey) {
  statusFilter.value = statusKey
}

/**
 * CHỨC NĂNG: Mở dialog xác nhận xóa mềm hoặc khôi phục khách hàng.
 * INPUT: mode ('delete' | 'restore'), item (Object). OUTPUT: void.
 */
function openConfirm(mode, item) {
  confirmMode.value = mode
  targetCustomer.value = item
  confirmDialog.value = true
}

/**
 * CHỨC NĂNG: Thực thi xóa mềm hoặc khôi phục khách hàng đang chọn.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function confirmAction() {
  if (!targetCustomer.value)
    return

  actionBusy.value = true
  try {
    if (confirmMode.value === 'restore') {
      await store.restoreCustomer(targetCustomer.value.id)
      snackbar.success('Đã khôi phục hồ sơ khách hàng')
    } else {
      await store.deleteCustomer(targetCustomer.value.id)
      snackbar.success('Đã chuyển khách hàng vào thùng rác')
    }

    confirmDialog.value = false
    await loadCustomers()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    actionBusy.value = false
  }
}

/**
 * CHỨC NĂNG: Lấy 1-2 ký tự viết tắt làm avatar dự phòng khi khách chưa có ảnh.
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

/**
 * CHỨC NĂNG: Định dạng thời gian ISO sang ngày giờ Việt Nam.
 * INPUT: iso (string|null). OUTPUT: string.
 */
function formatDateTime(iso) {
  if (!iso)
    return 'Chưa có'

  const date = new Date(iso)
  if (Number.isNaN(date.getTime()))
    return '—'

  return new Intl.DateTimeFormat('vi-VN', {
    dateStyle: 'short',
    timeStyle: 'short',
  }).format(date)
}

watch([statusFilter, typeFilter, sourceFilter, assignedFilter], () => {
  tableOptions.value.page = 1
  loadCustomers()
})

watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    tableOptions.value.page = 1
    loadCustomers()
  }, 350)
})

onMounted(async () => {
  try {
    await store.fetchOptions()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }

  await loadCustomers()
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
          Theo dõi hồ sơ CRM, phân nhóm khách hàng và nhật ký chăm sóc
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="router.push({ name: 'admin-customer-customers-create' })"
        >
          Thêm khách hàng
        </VBtn>
      </div>
    </div>

    <!-- Hàng thẻ KPI theo trạng thái -->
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

    <!-- Bảng bộ lọc và danh sách khách hàng -->
    <VCard class="mb-6">
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="searchQuery"
              label="Tìm kiếm"
              placeholder="Tên, mã KH, SĐT, email, công ty, MST..."
              prepend-inner-icon="tabler-search"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="statusFilter"
              label="Trạng thái"
              :items="statusFilterItems"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="typeFilter"
              label="Loại khách"
              :items="typeFilterItems"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="sourceFilter"
              label="Nguồn"
              :items="sourceFilterItems"
            />
          </VCol>

          <VCol
            cols="12"
            sm="6"
            md="2"
          >
            <AppSelect
              v-model="assignedFilter"
              label="Phụ trách"
              :items="userFilterItems"
              clearable
              placeholder="Tất cả"
            />
          </VCol>
        </VRow>

        <div class="d-flex justify-end mt-4">
          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-filter-off"
            @click="resetFilters"
          >
            Đặt lại bộ lọc
          </VBtn>
        </div>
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
        item-value="id"
        @update:options="loadCustomers"
      >
        <template #item.name="{ item }">
          <div class="d-flex align-center gap-3 py-2">
            <VAvatar
              size="38"
              color="primary"
              variant="tonal"
            >
              <VImg
                v-if="item.avatar_media?.thumb_url || item.avatar_media?.url"
                :src="item.avatar_media.thumb_url || item.avatar_media.url"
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
                :to="{ name: 'admin-customer-customers-edit-id', params: { id: item.id } }"
                class="text-body-1 font-weight-medium text-high-emphasis text-decoration-none"
              >
                {{ item.name }}
              </RouterLink>
              <div class="text-caption text-medium-emphasis">
                {{ item.code }}
                <span v-if="item.company_name"> • {{ item.company_name }}</span>
              </div>
            </div>
          </div>
        </template>

        <template #item.phone="{ item }">
          <div class="d-flex flex-column">
            <span class="text-body-2">{{ item.phone || '—' }}</span>
            <span class="text-caption text-medium-emphasis">{{ item.email || '—' }}</span>
          </div>
        </template>

        <template #item.customer_type="{ item }">
          <div class="d-flex flex-column gap-1">
            <span class="text-body-2">{{ item.customer_type_label }}</span>
            <span class="text-caption text-medium-emphasis">{{ item.source_label }}</span>
          </div>
        </template>

        <template #item.assigned_user="{ item }">
          <div class="d-flex flex-column">
            <span class="text-body-2">{{ item.assigned_user?.name || 'Chưa phân công' }}</span>
            <span
              v-if="item.channel_group"
              class="text-caption text-medium-emphasis"
            >
              {{ item.channel_group.name }}
            </span>
          </div>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            :color="item.status_color || 'secondary'"
            variant="tonal"
            label
          >
            {{ item.status_label }}
          </VChip>
        </template>

        <template #item.last_contacted_at="{ item }">
          <div class="d-flex flex-column">
            <span class="text-body-2">{{ formatDateTime(item.last_contacted_at) }}</span>
            <span class="text-caption text-medium-emphasis">
              {{ item.customer_notes_count || 0 }} ghi chú
            </span>
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <template v-if="!isTrashedView">
              <IconBtn
                size="small"
                :to="{ name: 'admin-customer-customers-edit-id', params: { id: item.id } }"
                aria-label="Xem và chỉnh sửa khách hàng"
              >
                <VIcon icon="tabler-edit" />
                <VTooltip activator="parent">
                  Xem / Chỉnh sửa
                </VTooltip>
              </IconBtn>

              <IconBtn
                size="small"
                color="error"
                aria-label="Xóa khách hàng"
                @click="openConfirm('delete', item)"
              >
                <VIcon icon="tabler-trash" />
                <VTooltip activator="parent">
                  Xóa mềm
                </VTooltip>
              </IconBtn>
            </template>

            <template v-else>
              <VBtn
                size="small"
                variant="tonal"
                color="success"
                prepend-icon="tabler-restore"
                @click="openConfirm('restore', item)"
              >
                Khôi phục
              </VBtn>
            </template>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <CustomerConfirmDialog
      v-model="confirmDialog"
      :title="confirmMode === 'restore' ? 'Khôi phục khách hàng' : 'Xóa mềm khách hàng'"
      :subtitle="targetCustomer ? `${targetCustomer.code} — ${targetCustomer.name}` : ''"
      :message="confirmMode === 'restore'
        ? `Bạn có muốn khôi phục hồ sơ khách hàng ${targetCustomer?.name || ''}?`
        : `Hồ sơ khách hàng ${targetCustomer?.name || ''} sẽ được chuyển vào mục Đã xóa và có thể khôi phục lại sau.`"
      :confirm-label="confirmMode === 'restore' ? 'Khôi phục' : 'Xóa khách hàng'"
      :confirm-color="confirmMode === 'restore' ? 'success' : 'error'"
      :loading="actionBusy"
      @confirm="confirmAction"
    />
  </div>
</template>
