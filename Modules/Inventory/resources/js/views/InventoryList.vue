<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện quản lý Tồn kho gộp theo Sản phẩm (`InventoryList`).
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
import InventoryListKpiRow from '../components/InventoryListKpiRow.vue'
import InventoryBulkImportDialog from '../components/dialogs/InventoryBulkImportDialog.vue'
import InventoryProductSkusDialog from '../components/dialogs/InventoryProductSkusDialog.vue'
import {
  INVENTORY_PRODUCT_HEADERS,
  INVENTORY_STATUS_META,
  formatInventoryNumber,
} from '../data/inventoryStaticData'
import { useInventoryStore } from '../stores/inventory'

defineOptions({ name: 'InventoryList' })

const snackbar = useSnackbar()
const store = useInventoryStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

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
  scope: 'inventory',
  defaultHeaders: INVENTORY_PRODUCT_HEADERS.map(col => ({
    ...col,
    locked: col.key === 'product_name' || col.key === 'actions',
    default_visible: true,
  })),
})

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'product_id', order: 'desc' }],
})

const skusDialog = shallowRef(false)
const targetProductId = shallowRef(null)
const bulkImportDialog = shallowRef(false)

let listController = null
let searchDebounceTimer = null

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Sản phẩm trong kho',
    value: formatInventoryNumber(store.summaryCounts.all),
    icon: 'tabler-packages',
    color: 'primary',
  },
  {
    key: 'in_stock',
    label: 'Đang còn hàng',
    value: formatInventoryNumber(store.summaryCounts.in_stock),
    icon: 'tabler-circle-check',
    color: 'success',
  },
  {
    key: 'low_stock',
    label: 'Có SKU sắp hết',
    value: formatInventoryNumber(store.summaryCounts.low_stock),
    icon: 'tabler-alert-triangle',
    color: 'warning',
  },
  {
    key: 'out_of_stock',
    label: 'Đã hết hàng',
    value: formatInventoryNumber(store.summaryCounts.out_of_stock),
    icon: 'tabler-circle-x',
    color: 'error',
  },
])

async function loadProducts() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const sort = tableOptions.value.sortBy?.[0]

  try {
    await store.fetchProducts({
      page: tableOptions.value.page,
      itemsPerPage: tableOptions.value.itemsPerPage,
      sortBy: sort?.key || 'product_id',
      sortDesc: sort ? sort.order === 'desc' : true,
      ...buildFilterParams(),
    }, { signal: controller.signal })
  } catch (error) {
    if (!controller.signal.aborted && !isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  }
}

function selectStatusCard(statusKey) {
  setFilter('status', statusKey === 'all' ? null : statusKey)
}

function resetFilters() {
  resetCoreFilters()
}

function openProductSkus(row) {
  targetProductId.value = Number(row.product_id)
  skusDialog.value = true
}

watch(searchQuery, () => {
  clearTimeout(searchDebounceTimer)
  searchDebounceTimer = setTimeout(() => {
    if (tableOptions.value.page !== 1) {
      tableOptions.value.page = 1

      return
    }

    loadProducts()
  }, 350)
})

watch(filters, () => {
  if (tableOptions.value.page !== 1) {
    tableOptions.value.page = 1

    return
  }

  loadProducts()
}, { deep: true })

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
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Quản lý Tồn kho xưởng
        </h4>
        <div class="text-body-1">
          Thực tế: <strong class="text-high-emphasis">{{ formatInventoryNumber(store.summaryCounts.total_on_hand) }}</strong>
          • Đang giữ chỗ đơn: <strong class="text-warning">{{ formatInventoryNumber(store.summaryCounts.total_reserved) }}</strong>
          • Khả dụng bán: <strong class="text-primary">{{ formatInventoryNumber(store.summaryCounts.total_available) }}</strong>
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          color="success"
          prepend-icon="tabler-package-import"
          @click="bulkImportDialog = true"
        >
          Nhập kho hàng loạt
        </VBtn>
        <VBtn
          variant="tonal"
          color="primary"
          prepend-icon="tabler-package"
          :to="{ name: 'admin-product-list' }"
        >
          Danh mục Sản phẩm
        </VBtn>
      </div>
    </div>

    <!-- KPI Cards -->
    <InventoryListKpiRow
      :kpi-cards="kpiCards"
      :active-status="filters.status || 'all'"
      @select="selectStatusCard"
    />

    <!-- Bộ lọc & Bảng Sản phẩm -->
    <VCard>
      <CoreTableToolbar
        v-model:search="searchQuery"
        search-placeholder="Tìm tên sản phẩm, tên biến thể hoặc mã SKU..."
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
        :items="store.products"
        :items-length="store.productTotal"
        :loading="store.loading"
        class="text-no-wrap"
        @update:options="loadProducts"
      >
        <template #item.product_name="{ item }">
          <div class="d-flex align-center gap-3 py-2">
            <VAvatar
              size="40"
              rounded
              color="grey-lighten-3"
              class="flex-shrink-0 border"
            >
              <VImg
                v-if="item.thumbnail_url"
                :src="item.thumbnail_url"
                cover
              />
              <VIcon
                v-else
                icon="tabler-package"
                size="20"
                color="secondary"
              />
            </VAvatar>

            <div class="min-w-0">
              <RouterLink
                :to="{ name: 'admin-product-edit-id', params: { id: item.product_id } }"
                class="text-body-1 font-weight-medium text-high-emphasis text-decoration-none d-block text-truncate inventory-product-title"
              >
                {{ item.product_name }}
              </RouterLink>
              <div class="text-caption text-medium-emphasis">
                <span>#{{ item.product_id }}</span>
                <span v-if="item.product_sku"> • {{ item.product_sku }}</span>
                <span v-if="item.category_label"> • {{ item.category_label }}</span>
              </div>
            </div>
          </div>
        </template>

        <template #item.sku_count="{ item }">
          <VChip
            size="small"
            color="primary"
            variant="tonal"
            class="cursor-pointer"
            @click="openProductSkus(item)"
          >
            {{ item.sku_count }} SKU
          </VChip>
        </template>

        <template #item.on_hand_qty="{ item }">
          <span class="font-weight-medium">
            {{ formatInventoryNumber(item.on_hand_qty) }} {{ item.unit }}
          </span>
        </template>

        <template #item.reserved_qty="{ item }">
          <span
            class="font-weight-medium"
            :class="item.reserved_qty > 0 ? 'text-warning' : 'text-medium-emphasis'"
          >
            {{ formatInventoryNumber(item.reserved_qty) }} {{ item.unit }}
          </span>
        </template>

        <template #item.available_qty="{ item }">
          <span
            class="font-weight-medium"
            :class="item.available_qty > 0 ? 'text-primary' : 'text-error'"
          >
            {{ formatInventoryNumber(item.available_qty) }} {{ item.unit }}
          </span>
        </template>

        <template #item.status="{ item }">
          <div>
            <VChip
              size="small"
              :color="INVENTORY_STATUS_META[item.status]?.color || item.status_color"
              variant="tonal"
              label
            >
              {{ INVENTORY_STATUS_META[item.status]?.label || item.status_label }}
            </VChip>
            <div
              v-if="item.status === 'low_stock' && (item.low_stock_skus > 0 || item.out_of_stock_skus > 0)"
              class="text-caption text-warning mt-1"
            >
              {{ item.low_stock_skus + item.out_of_stock_skus }}/{{ item.sku_count }} SKU cần nhập
            </div>
          </div>
        </template>

        <template #item.updated_at="{ item }">
          <span class="text-body-2 text-medium-emphasis">
            {{ formatDateTime(item.updated_at) }}
          </span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <VBtn
              size="small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-packages"
              @click="openProductSkus(item)"
            >
              SKU & Nhập hàng
            </VBtn>
          </div>
        </template>

        <template #no-data>
          <div class="text-center py-8 text-medium-emphasis">
            Chưa có sản phẩm nào được theo dõi tồn kho.
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <InventoryProductSkusDialog
      v-model="skusDialog"
      :product-id="targetProductId"
      @updated="loadProducts"
    />

    <InventoryBulkImportDialog
      v-model="bulkImportDialog"
      @updated="loadProducts"
    />
  </div>
</template>

<style scoped>
.inventory-product-title {
  max-inline-size: 320px;
}
</style>
