<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện danh sách & quản lý sản phẩm.
  =====================================================================

  Hiển thị và điều phối danh sách sản phẩm từ Backend `Modules/Product`:
  - Page Header chuẩn Vuexy kèm nút CTA Thêm sản phẩm.
  - Hàng thẻ KPI tổng quan theo trạng thái (`all`, `active`, `draft`, `inactive`).
  - Thanh bộ lọc server-side: tìm kiếm (debounce 350ms), trạng thái, danh mục.
  - Bảng `VDataTableServer` hiển thị ảnh đại diện, tên/SKU/slug, danh mục,
    giá bán/đơn vị tính, MOQ/tồn kho, trạng thái và thao tác sửa/xóa.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadProducts(): gọi API lấy danh sách có AbortController hủy request cũ.
  - resetFilters(): đặt lại toàn bộ bộ lọc và quay về trang 1.
  - selectStatusCard(statusKey): lọc nhanh khi nhấn thẻ KPI.
  - openConfirm(item): mở dialog xác nhận xóa sản phẩm.
  - confirmDelete(): gọi API xóa bản ghi và tải lại danh sách.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Pinia store `useProductStore` và API `/v1/admin/product/products`.
  - OUTPUT: Render bảng sản phẩm và điều hướng Create/Edit.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import ProductConfirmDialog from '../components/dialogs/ProductConfirmDialog.vue'
import { PRODUCT_STATUS_META, formatPriceVnd } from '../data/productStaticData'
import { useProductStore } from '../stores/product'

const router = useRouter()
const snackbar = useSnackbar()
const store = useProductStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const searchQuery = shallowRef('')
const statusFilter = shallowRef('all')
const categoryFilter = shallowRef(null)

const tableOptions = ref({
  page: 1,
  itemsPerPage: 15,
  sortBy: [{ key: 'id', order: 'desc' }],
})

const confirmDialog = shallowRef(false)
const targetProduct = ref(null)
const actionBusy = shallowRef(false)

let listController = null
let searchDebounceTimer = null

const headers = [
  { title: 'Sản phẩm', key: 'name' },
  { title: 'Danh mục', key: 'categories', sortable: false },
  { title: 'Giá tham khảo', key: 'price' },
  { title: 'MOQ / Tồn kho', key: 'min_order_qty', sortable: false },
  { title: 'Trạng thái', key: 'status' },
  { title: 'Cập nhật', key: 'updated_at' },
  { title: 'Thao tác', key: 'actions', sortable: false, align: 'end' },
]

const kpiCards = computed(() => [
  {
    key: 'all',
    label: 'Tổng sản phẩm',
    value: store.statusCounts.all,
    icon: 'tabler-package',
    color: 'primary',
  },
  {
    key: 'active',
    label: 'Đang bán',
    value: store.statusCounts.active,
    icon: 'tabler-circle-check',
    color: 'success',
  },
  {
    key: 'draft',
    label: 'Bản nháp',
    value: store.statusCounts.draft,
    icon: 'tabler-file-pencil',
    color: 'warning',
  },
  {
    key: 'inactive',
    label: 'Ngưng bán',
    value: store.statusCounts.inactive,
    icon: 'tabler-circle-minus',
    color: 'secondary',
  },
])

const statusFilterItems = computed(() => [
  { title: 'Tất cả trạng thái', value: 'all' },
  ...(store.options.statuses || []).map(s => ({ title: s.label, value: s.value })),
])

const categoryFilterItems = computed(() => [
  { title: 'Tất cả danh mục', value: null },
  ...(store.options.categories || []).map(c => ({ title: c.name, value: c.id })),
])

/**
 * CHỨC NĂNG: Tải danh sách sản phẩm phân trang từ API theo bộ lọc hiện tại.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function loadProducts() {
  if (listController)
    listController.abort()

  const controller = new AbortController()

  listController = controller

  const sortItem = tableOptions.value.sortBy?.[0]

  try {
    await store.fetchProducts(
      {
        search: searchQuery.value.trim() || undefined,
        status: statusFilter.value !== 'all' ? statusFilter.value : undefined,
        category_id: categoryFilter.value || undefined,
        page: tableOptions.value.page,
        itemsPerPage: tableOptions.value.itemsPerPage,
        sortBy: sortItem?.key || 'id',
        sortDesc: sortItem?.order !== 'asc',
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
  searchQuery.value = ''
  statusFilter.value = 'all'
  categoryFilter.value = null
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
 * CHỨC NĂNG: Mở dialog xác nhận xóa sản phẩm.
 * INPUT: item (Object). OUTPUT: void.
 */
function openConfirm(item) {
  targetProduct.value = item
  confirmDialog.value = true
}

/**
 * CHỨC NĂNG: Thực thi xóa mềm sản phẩm đang chọn và làm mới danh sách.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function confirmDelete() {
  if (!targetProduct.value)
    return

  actionBusy.value = true
  try {
    await store.deleteProduct(targetProduct.value.id)
    snackbar.success('Đã xóa sản phẩm')
    confirmDialog.value = false
    await loadProducts()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    actionBusy.value = false
  }
}

/**
 * CHỨC NĂNG: Trả metadata hiển thị trạng thái (label/color/icon).
 * INPUT: status (string). OUTPUT: Object.
 */
function statusMeta(status) {
  return PRODUCT_STATUS_META[status] || PRODUCT_STATUS_META.active
}

onMounted(() => {
  ensureSiteDateFormat()
  store.fetchOptions().catch(() => null)
})

watch([statusFilter, categoryFilter], () => {
  if (tableOptions.value.page !== 1) {
    tableOptions.value.page = 1

    return
  }

  loadProducts()
})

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

onBeforeUnmount(() => {
  clearTimeout(searchDebounceTimer)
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
          Quản lý sản phẩm
        </h4>
        <div class="text-body-1">
          Danh mục sản phẩm, giá tham khảo, thông số quy cách và dữ liệu giới thiệu cho AI tư vấn
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="router.push({ name: 'admin-product-products-create' })"
        >
          Thêm sản phẩm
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

    <!-- Bộ lọc và bảng danh sách sản phẩm -->
    <VCard class="mb-6">
      <VCardText>
        <VRow align="end">
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model="searchQuery"
              label="Tìm kiếm"
              placeholder="Tên sản phẩm, mã SKU, mô tả..."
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
              v-model="categoryFilter"
              label="Danh mục"
              :items="categoryFilterItems"
              clearable
            />
          </VCol>

          <VCol
            cols="12"
            md="2"
            class="d-flex justify-md-end"
          >
            <VBtn
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-filter-off"
              @click="resetFilters"
            >
              Đặt lại
            </VBtn>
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
        item-value="id"
        @update:options="loadProducts"
      >
        <template #item.name="{ item }">
          <div class="d-flex align-center gap-3 py-2">
            <VAvatar
              size="44"
              color="primary"
              :variant="item.thumbnail_url ? undefined : 'tonal'"
              rounded="lg"
            >
              <VImg
                v-if="item.thumbnail_url"
                :src="item.thumbnail_url"
                :alt="item.name"
                cover
              />
              <VIcon
                v-else
                icon="tabler-package"
                size="22"
              />
            </VAvatar>

            <div class="d-flex flex-column">
              <div class="d-flex align-center gap-2">
                <RouterLink
                  :to="{ name: 'admin-product-products-edit-id', params: { id: item.id } }"
                  class="text-body-1 font-weight-medium text-high-emphasis text-decoration-none"
                >
                  {{ item.name }}
                </RouterLink>
                <VIcon
                  v-if="item.is_featured"
                  icon="tabler-star-filled"
                  color="warning"
                  size="16"
                />
              </div>
              <span class="text-caption text-medium-emphasis">
                {{ item.sku ? `SKU: ${item.sku}` : `#${item.id}` }}{{ item.slug ? ` • /${item.slug}` : '' }}
              </span>
            </div>
          </div>
        </template>

        <template #item.categories="{ item }">
          <div
            v-if="item.categories?.length"
            class="d-flex flex-wrap gap-1"
          >
            <VChip
              v-for="cat in item.categories.slice(0, 2)"
              :key="cat.id"
              size="x-small"
              color="secondary"
              variant="tonal"
              label
            >
              {{ cat.name }}
            </VChip>
            <VChip
              v-if="item.categories.length > 2"
              size="x-small"
              color="secondary"
              variant="text"
              label
            >
              +{{ item.categories.length - 2 }}
            </VChip>
          </div>
          <span
            v-else
            class="text-body-2 text-disabled"
          >
            —
          </span>
        </template>

        <template #item.price="{ item }">
          <div class="d-flex flex-column">
            <span class="text-body-1 font-weight-medium text-high-emphasis">
              {{ formatPriceVnd(item.price) }}
              <span class="text-caption text-medium-emphasis">/ {{ item.unit || 'cái' }}</span>
            </span>
            <span
              v-if="item.compare_at_price"
              class="text-caption text-disabled text-decoration-line-through"
            >
              {{ formatPriceVnd(item.compare_at_price) }}
            </span>
            <VChip
              v-if="item.has_variants && item.variants_count"
              size="x-small"
              color="primary"
              variant="tonal"
              label
              class="align-self-start mt-1"
            >
              {{ item.variants_count }} biến thể
            </VChip>
          </div>
        </template>

        <template #item.min_order_qty="{ item }">
          <div class="d-flex flex-column">
            <span class="text-body-2">Từ {{ item.min_order_qty || 1 }} {{ item.unit || 'cái' }}</span>
            <span class="text-caption text-medium-emphasis">
              {{ item.stock_qty !== null && item.stock_qty !== undefined ? `Kho: ${item.stock_qty}` : 'Theo đơn' }}
            </span>
          </div>
        </template>

        <template #item.status="{ item }">
          <VChip
            size="small"
            rounded="pill"
            :color="statusMeta(item.status).color"
            variant="tonal"
            :prepend-icon="statusMeta(item.status).icon"
            label
          >
            {{ item.status_label || statusMeta(item.status).label }}
          </VChip>
        </template>

        <template #item.updated_at="{ item }">
          <span class="text-body-2">{{ formatDateTime(item.updated_at) }}</span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex justify-end gap-1">
            <IconBtn
              size="small"
              :to="{ name: 'admin-product-products-edit-id', params: { id: item.id } }"
              aria-label="Chỉnh sửa sản phẩm"
            >
              <VIcon icon="tabler-edit" />
              <VTooltip activator="parent">
                Chỉnh sửa
              </VTooltip>
            </IconBtn>

            <IconBtn
              size="small"
              color="error"
              aria-label="Xóa sản phẩm"
              @click="openConfirm(item)"
            >
              <VIcon icon="tabler-trash" />
              <VTooltip activator="parent">
                Xóa sản phẩm
              </VTooltip>
            </IconBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <ProductConfirmDialog
      v-model="confirmDialog"
      title="Xóa sản phẩm"
      :subtitle="targetProduct ? `#${targetProduct.id} — ${targetProduct.name}` : ''"
      :message="`Bạn có chắc chắn muốn xóa sản phẩm ${targetProduct?.name || ''}?`"
      confirm-label="Xóa sản phẩm"
      confirm-color="error"
      :loading="actionBusy"
      @confirm="confirmDelete"
    />
  </div>
</template>
