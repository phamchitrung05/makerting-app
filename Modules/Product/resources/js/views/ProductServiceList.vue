<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện quản lý Danh mục Loại hình Dịch vụ (`ProductServiceList`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import CoreTableToolbar from '@modules/Core/resources/js/components/CoreTableToolbar.vue'
import { useCoreTable } from '@modules/Core/resources/js/composables/useCoreTable'
import ProductConfirmDialog from '../components/dialogs/ProductConfirmDialog.vue'
import ProductServiceFormDialog from '../components/dialogs/ProductServiceFormDialog.vue'
import { formatPriceVnd } from '../data/productStaticData'
import { useProductServiceStore } from '../stores/productService'

defineOptions({ name: 'ProductServiceList' })

const snackbar = useSnackbar()
const store = useProductServiceStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const defaultHeaders = [
  { title: 'Tên dịch vụ', key: 'name', locked: true, default_visible: true },
  { title: 'Tiền dịch vụ', key: 'price', default_visible: true },
  { title: 'Danh mục áp dụng', key: 'categories', sortable: false, default_visible: true },
  { title: 'Thứ tự', key: 'sort_order', default_visible: true },
  { title: 'Trạng thái', key: 'is_active', default_visible: true },
  { title: 'Cập nhật', key: 'updated_at', default_visible: true },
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
  scope: 'product_service',
  defaultHeaders,
})

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'sort_order', order: 'asc' }],
})

const formDialog = shallowRef(false)
const editingService = ref(null)
const confirmDialog = shallowRef(false)
const targetService = ref(null)
const actionBusy = shallowRef(false)

let listController = null
let searchTimer = null

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng dịch vụ',
    value: store.stats.all,
    icon: 'tabler-sparkles',
    color: 'primary',
  },
  {
    key: 'active',
    label: 'Đang áp dụng',
    value: store.stats.active,
    icon: 'tabler-circle-check',
    color: 'success',
  },
  {
    key: 'inactive',
    label: 'Đang tạm ẩn',
    value: store.stats.inactive,
    icon: 'tabler-circle-minus',
    color: 'secondary',
  },
])

async function loadServices() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const firstSort = tableOptions.value.sortBy?.[0]

  const params = {
    page: tableOptions.value.page,
    itemsPerPage: tableOptions.value.itemsPerPage,
    sortBy: firstSort?.key || 'sort_order',
    sortDesc: firstSort?.order === 'desc',
    ...buildFilterParams(),
  }

  try {
    await store.fetchServices(params, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  }
}

function selectStatusCard(key) {
  if (key === 'active')
    setFilter('is_active', '1')
  else if (key === 'inactive')
    setFilter('is_active', '0')
  else
    setFilter('is_active', null)
}

function resetFilters() {
  resetCoreFilters()
}

function openCreateDialog() {
  editingService.value = null
  formDialog.value = true
}

function openEditDialog(item) {
  editingService.value = item
  formDialog.value = true
}

function openConfirmDelete(item) {
  targetService.value = item
  confirmDialog.value = true
}

async function confirmDelete() {
  if (!targetService.value)
    return

  actionBusy.value = true
  try {
    await store.deleteService(targetService.value.id)
    snackbar.success(`Đã xóa dịch vụ "${targetService.value.name}"`)
    confirmDialog.value = false
    targetService.value = null
    await loadServices()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    actionBusy.value = false
  }
}

function onTableOptionsUpdate(next) {
  tableOptions.value = next
  loadServices()
}

watch(searchQuery, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    if (tableOptions.value.page !== 1) {
      tableOptions.value.page = 1

      return
    }

    loadServices()
  }, 350)
})

watch(filters, () => {
  if (tableOptions.value.page !== 1) {
    tableOptions.value.page = 1

    return
  }

  loadServices()
}, { deep: true })

onMounted(() => {
  ensureSiteDateFormat()
  store.fetchOptions().catch(() => null)
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  if (listController)
    listController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Loại hình dịch vụ
        </h4>
        <div class="text-body-1">
          Quản lý các dịch vụ gia công/in ấn và gán danh mục sản phẩm áp dụng khi lên đơn hàng
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreateDialog"
        >
          Thêm dịch vụ
        </VBtn>
      </div>
    </div>

    <!-- KPI Cards -->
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

    <!-- Bộ lọc & Bảng danh sách -->
    <VCard class="mb-6">
      <CoreTableToolbar
        v-model:search="searchQuery"
        search-placeholder="Nhập tên dịch vụ..."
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
        class="text-no-wrap"
        @update:options="onTableOptionsUpdate"
      >
        <template #item.name="{ item }">
          <span class="font-weight-medium text-high-emphasis">{{ item.name }}</span>
        </template>

        <template #item.price="{ item }">
          <span class="font-weight-semibold text-primary">
            {{ formatPriceVnd(item.price) }}
          </span>
          <span class="text-caption text-medium-emphasis"> / sản phẩm</span>
        </template>

        <template #item.categories="{ item }">
          <div class="d-flex flex-wrap gap-1 py-1">
            <VChip
              v-for="cat in (item.categories || [])"
              :key="cat.id"
              size="small"
              color="info"
              variant="tonal"
              label
            >
              {{ cat.name }}
            </VChip>
            <span
              v-if="!(item.categories || []).length"
              class="text-disabled text-caption"
            >
              Chưa gán danh mục
            </span>
          </div>
        </template>

        <template #item.is_active="{ item }">
          <VChip
            size="small"
            :color="item.is_active ? 'success' : 'secondary'"
            variant="tonal"
            label
          >
            {{ item.is_active ? 'Đang áp dụng' : 'Tạm ẩn' }}
          </VChip>
        </template>

        <template #item.updated_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDateTime(item.updated_at) }}
          </span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <VBtn
              icon="tabler-edit"
              size="small"
              variant="text"
              color="primary"
              title="Chỉnh sửa"
              @click="openEditDialog(item)"
            />
            <VBtn
              icon="tabler-trash"
              size="small"
              variant="text"
              color="error"
              title="Xóa"
              @click="openConfirmDelete(item)"
            />
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có loại hình dịch vụ nào. Nhấn <strong>Thêm dịch vụ</strong> để tạo mới.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <ProductServiceFormDialog
      v-model:open="formDialog"
      :service="editingService"
      @saved="loadServices"
      @category-created="store.fetchOptions()"
    />

    <ProductConfirmDialog
      v-model:open="confirmDialog"
      title="Xóa loại hình dịch vụ"
      :message="`Bạn có chắc muốn xóa dịch vụ '${targetService?.name || ''}'? Các đơn hàng đã lên trước đó vẫn giữ nguyên thông tin lịch sử.`"
      confirm-label="Xóa dịch vụ"
      confirm-color="error"
      :loading="actionBusy"
      @confirm="confirmDelete"
    />
  </div>
</template>
