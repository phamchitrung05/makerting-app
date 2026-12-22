<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chi tiết tồn kho từng SKU theo Sản phẩm (`InventoryProductSkusDialog`).
  =====================================================================
  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`), quy chuẩn `VCard` Vuexy,
  không ép cứng màu/font-size và đi qua Pinia Store (`useInventoryStore`).

  CÁC HÀM/COMPUTED CHÍNH:
  - loadProductDetail(): nạp thông tin SP + tổng hợp + danh sách SKU theo ngày lọc.
  - openSkuAction(item, mode) / openSkuMovements(item): mở dialog thao tác hoặc sổ cái SKU.
  - handleActionUpdated(): làm mới chi tiết SKU & báo bảng cha đồng bộ lại.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `isOpen`, prop `productId` (Number).
  - OUTPUT: Emit `'updated'` sau khi nhập kho / xuất kho / kiểm kê / đổi ngưỡng.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import {
  INVENTORY_PRODUCT_SKU_HEADERS,
  INVENTORY_STATUS_META,
  formatCurrencyVnd,
  formatInventoryNumber,
} from '../../data/inventoryStaticData'
import { useInventoryStore } from '../../stores/inventory'
import InventoryProductSummaryHeader from '../InventoryProductSummaryHeader.vue'
import InventoryActionDialog from './InventoryActionDialog.vue'
import InventoryBulkImportDialog from './InventoryBulkImportDialog.vue'
import InventoryMovementsDialog from './InventoryMovementsDialog.vue'
import InventoryReservationsDialog from './InventoryReservationsDialog.vue'

const props = defineProps({
  productId: { type: Number, default: null },
})

const emit = defineEmits(['updated'])

defineOptions({ name: 'InventoryProductSkusDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useInventoryStore()
const { dateFormat, flatpickrDateFormat, ensureSiteDateFormat, toIsoDate } = useSiteDateFormat()

const loading = shallowRef(false)
const detail = ref(null)
const dateFrom = shallowRef('')
const dateTo = shallowRef('')
const skuSearch = shallowRef('')

const actionDialog = shallowRef(false)
const actionMode = shallowRef('import')
const targetSkuItem = ref(null)

const movementsDialog = shallowRef(false)
const targetMovementItem = ref(null)

const reservationsDialog = shallowRef(false)
const targetReservationItem = ref(null)

const selectedSkuIds = ref([])
const bulkImportDialog = shallowRef(false)
const bulkInitialItems = ref([])

let detailController = null

const productInfo = computed(() => detail.value?.product || null)

const summary = computed(() => detail.value?.summary || {
  sku_count: 0,
  total_on_hand: 0,
  total_reserved: 0,
  total_available: 0,
  low_stock_skus: 0,
  out_of_stock_skus: 0,
})

const filteredSkus = computed(() => {
  const rows = Array.isArray(detail.value?.skus) ? detail.value.skus : []
  const q = skuSearch.value.trim().toLowerCase()
  if (!q)
    return rows

  return rows.filter(item =>
    String(item.sku || '').toLowerCase().includes(q)
    || String(item.variant_name || '').toLowerCase().includes(q)
    || String(item.display_sku || '').toLowerCase().includes(q),
  )
})

const kpiItems = computed(() => [
  {
    key: 'sku_count',
    label: 'Tổng SKU',
    value: formatInventoryNumber(summary.value.sku_count),
    icon: 'tabler-box',
    color: 'primary',
  },
  {
    key: 'total_on_hand',
    label: 'Tổng tồn kho',
    value: formatInventoryNumber(summary.value.total_on_hand),
    icon: 'tabler-database',
    color: 'success',
  },
  {
    key: 'total_reserved',
    label: 'Đã giữ chỗ',
    value: formatInventoryNumber(summary.value.total_reserved),
    icon: 'tabler-bookmark',
    color: 'info',
  },
  {
    key: 'low_stock_skus',
    label: 'Sắp hết / Hết',
    value: formatInventoryNumber(Number(summary.value.low_stock_skus || 0) + Number(summary.value.out_of_stock_skus || 0)),
    icon: 'tabler-alert-triangle',
    color: 'warning',
  },
])

const dialogTitle = computed(() => (
  productInfo.value?.product_name
    ? `Tồn kho SKU - ${productInfo.value.product_name}`
    : 'Tồn kho SKU sản phẩm'
))

async function loadProductDetail() {
  if (!props.productId)
    return

  if (detailController)
    detailController.abort()

  const controller = new AbortController()

  detailController = controller
  loading.value = true

  try {
    const params = {}
    const fromIso = toIsoDate(dateFrom.value)
    const toIso = toIsoDate(dateTo.value)

    if (fromIso)
      params.date_from = fromIso
    if (toIso)
      params.date_to = toIso

    detail.value = await store.fetchProductDetail(props.productId, params, { signal: controller.signal })
  } catch (error) {
    if (!controller.signal.aborted && !isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (detailController === controller)
      loading.value = false
  }
}

function openSkuAction(skuItem, mode) {
  targetSkuItem.value = skuItem
  actionMode.value = mode
  actionDialog.value = true
}

function openSkuMovements(skuItem) {
  targetMovementItem.value = skuItem
  movementsDialog.value = true
}

function openSkuReservations(skuItem) {
  targetReservationItem.value = skuItem
  reservationsDialog.value = true
}

function openBulkImportForProduct() {
  const rows = filteredSkus.value
  const pickedIds = new Set(selectedSkuIds.value.map(Number))

  bulkInitialItems.value = pickedIds.size > 0
    ? rows.filter(item => pickedIds.has(Number(item.id)))
    : rows

  bulkImportDialog.value = true
}

async function handleBulkUpdated() {
  selectedSkuIds.value = []
  await loadProductDetail()
  emit('updated')
}

async function handleActionUpdated() {
  await loadProductDetail()
  emit('updated')
}

function resetFilters() {
  dateFrom.value = ''
  dateTo.value = ''
  skuSearch.value = ''
}

function requestClose() {
  isOpen.value = false
}

function resetAfterLeave() {
  if (isOpen.value)
    return

  detail.value = null
  selectedSkuIds.value = []
  bulkInitialItems.value = []
  resetFilters()
}

watch(
  () => [isOpen.value, props.productId],
  ([open, id]) => {
    if (open && id) {
      ensureSiteDateFormat()
      loadProductDetail()
    }
  },
  { immediate: true },
)

watch([dateFrom, dateTo], () => {
  if (isOpen.value && props.productId)
    loadProductDetail()
})

onBeforeUnmount(() => {
  if (detailController)
    detailController.abort()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1120"
    scrollable
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      :title="dialogTitle"
      subtitle="Theo dõi số lượng tồn kho, giữ chỗ và thao tác nhập/xuất theo từng biến thể SKU"
      @close="requestClose"
    >
      <VCardText
        v-if="loading && !detail"
        class="d-flex justify-center py-12"
      >
        <VProgressCircular
          indeterminate
          color="primary"
          size="36"
        />
      </VCardText>

      <VCardText v-else-if="productInfo">
        <!-- Hàng 1: Thông tin sản phẩm + 4 KPI -->
        <InventoryProductSummaryHeader
          :product-info="productInfo"
          :kpi-items="kpiItems"
        />

        <!-- Hàng 2: Bộ lọc SKU & Khoảng ngày biến động -->
        <VCard class="mb-6">
          <VCardText>
            <VRow class="align-end">
              <VCol
                cols="12"
                md="5"
              >
                <AppTextField
                  v-model="skuSearch"
                  label="Tìm nhanh SKU / biến thể"
                  placeholder="Nhập mã SKU hoặc tên biến thể..."
                  prepend-inner-icon="tabler-search"
                  clearable
                />
              </VCol>

              <VCol
                cols="12"
                sm="5"
                md="3"
              >
                <AppDateTimePicker
                  v-model="dateFrom"
                  label="Từ ngày"
                  :placeholder="dateFormat"
                  clearable
                  :config="{ dateFormat: flatpickrDateFormat }"
                />
              </VCol>

              <VCol
                cols="12"
                sm="5"
                md="3"
              >
                <AppDateTimePicker
                  v-model="dateTo"
                  label="Đến ngày"
                  :placeholder="dateFormat"
                  clearable
                  :config="{ dateFormat: flatpickrDateFormat }"
                />
              </VCol>

              <VCol
                cols="12"
                sm="2"
                md="1"
                class="d-flex justify-end"
              >
                <IconBtn
                  color="secondary"
                  @click="resetFilters"
                >
                  <VIcon icon="tabler-refresh" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    Đặt lại bộ lọc
                  </VTooltip>
                </IconBtn>
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <!-- Hàng 3: Bảng chi tiết từng SKU -->
        <VCard>
          <div class="d-flex flex-wrap align-center justify-space-between gap-2 px-4 py-3 border-b">
            <div class="text-body-2 text-medium-emphasis">
              <template v-if="selectedSkuIds.length">
                Đã chọn <strong class="text-high-emphasis">{{ selectedSkuIds.length }}</strong> SKU
              </template>
              <template v-else>
                Tick chọn SKU cần nhập, hoặc nhấn nút bên phải để nhập toàn bộ SKU đang hiển thị
              </template>
            </div>
            <VBtn
              size="small"
              color="success"
              variant="tonal"
              prepend-icon="tabler-package-import"
              :disabled="!filteredSkus.length"
              @click="openBulkImportForProduct"
            >
              {{ selectedSkuIds.length ? `Nhập hàng loạt (${selectedSkuIds.length} SKU)` : 'Nhập hàng loạt SKU' }}
            </VBtn>
          </div>

          <VDataTable
            v-model="selectedSkuIds"
            :headers="INVENTORY_PRODUCT_SKU_HEADERS"
            :items="filteredSkus"
            item-value="id"
            show-select
            :loading="loading"
            items-per-page="-1"
            hide-default-footer
            class="text-no-wrap"
          >
            <template #item.display_sku="{ item }">
              <div class="py-2">
                <div class="text-body-1 font-weight-medium text-high-emphasis">
                  {{ item.variant_name || item.sku || `SP #${item.product_id}` }}
                </div>
                <div class="text-caption text-medium-emphasis d-flex align-center gap-2 mt-1">
                  <span v-if="item.sku">SKU: {{ item.sku }}</span>
                  <VBtn
                    size="x-small"
                    variant="text"
                    color="primary"
                    prepend-icon="tabler-bell"
                    class="px-1"
                    @click="openSkuAction(item, 'threshold')"
                  >
                    Ngưỡng CB: {{ formatInventoryNumber(item.low_stock_threshold) }}
                  </VBtn>
                </div>
              </div>
            </template>

            <template #item.on_hand_qty="{ item }">
              <span class="font-weight-medium text-high-emphasis">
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

            <template #item.selling_price="{ item }">
              <span class="font-weight-medium text-high-emphasis">
                {{ formatCurrencyVnd(item.selling_price) }}
              </span>
            </template>

            <template #item.status="{ item }">
              <VChip
                size="small"
                :color="INVENTORY_STATUS_META[item.status]?.color || item.status_color"
                variant="tonal"
                label
              >
                {{ INVENTORY_STATUS_META[item.status]?.label || item.status_label }}
              </VChip>
            </template>

            <template #item.actions="{ item }">
              <div class="d-flex justify-center gap-1">
                <IconBtn
                  size="small"
                  color="success"
                  @click="openSkuAction(item, 'import')"
                >
                  <VIcon icon="tabler-plus" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    Nhập hàng tăng
                  </VTooltip>
                </IconBtn>

                <IconBtn
                  size="small"
                  color="error"
                  :disabled="item.available_qty <= 0"
                  @click="openSkuAction(item, 'export')"
                >
                  <VIcon icon="tabler-minus" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    Nhập hàng giảm
                  </VTooltip>
                </IconBtn>

                <IconBtn
                  size="small"
                  color="info"
                  @click="openSkuMovements(item)"
                >
                  <VIcon icon="tabler-history" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    Lịch sử
                  </VTooltip>
                </IconBtn>

                <IconBtn
                  size="small"
                  :color="item.reserved_qty > 0 ? 'warning' : 'primary'"
                  @click="openSkuReservations(item)"
                >
                  <VIcon icon="tabler-receipt" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    Order đang được cấp hàng{{ item.reserved_qty > 0 ? ` (${formatInventoryNumber(item.reserved_qty)})` : '' }}
                  </VTooltip>
                </IconBtn>
              </div>
            </template>

            <template #no-data>
              <div class="text-center py-6 text-medium-emphasis">
                Không tìm thấy SKU phù hợp cho sản phẩm này.
              </div>
            </template>
          </VDataTable>
        </VCard>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="requestClose"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>

    <InventoryActionDialog
      v-model="actionDialog"
      :item="targetSkuItem"
      :action-mode="actionMode"
      @updated="handleActionUpdated"
    />

    <InventoryMovementsDialog
      v-model="movementsDialog"
      :item="targetMovementItem"
      :date-from="toIsoDate(dateFrom)"
      :date-to="toIsoDate(dateTo)"
    />

    <InventoryReservationsDialog
      v-model="reservationsDialog"
      :item="targetReservationItem"
    />

    <InventoryBulkImportDialog
      v-model="bulkImportDialog"
      :initial-items="bulkInitialItems"
      @updated="handleBulkUpdated"
    />
  </VDialog>
</template>
