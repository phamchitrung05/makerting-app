<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog Nhập kho hàng loạt nhiều SKU (`InventoryBulkImportDialog`).
  =====================================================================
  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`), đi qua Pinia Store
  (`useInventoryStore`), hỗ trợ tìm/chọn SKU đa sản phẩm, áp số lượng
  chung 1 lần và chỉnh tay riêng từng dòng.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `isOpen`, prop `initialItems` (mảng SKU tick sẵn nếu mở từ dialog chi tiết SP).
  - OUTPUT: Emit `'updated'` sau khi nhập kho hàng loạt thành công.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import { formatInventoryNumber } from '../../data/inventoryStaticData'
import { useInventoryStore } from '../../stores/inventory'

const props = defineProps({
  initialItems: { type: Array, default: () => [] },
})

const emit = defineEmits(['updated'])

defineOptions({ name: 'InventoryBulkImportDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

const MAX_BATCH_SIZE = 100

const snackbar = useSnackbar()
const store = useInventoryStore()

const searchQuery = shallowRef('')
const searchResults = ref([])
const searching = shallowRef(false)
const commonQuantity = shallowRef('')
const batchNote = shallowRef('')
const selectedRows = ref([])
const errorMessage = shallowRef('')

let searchTimer = null
let searchController = null

const selectedIdSet = computed(() => new Set(selectedRows.value.map(r => Number(r.id))))

const totalQuantity = computed(() => selectedRows.value.reduce((sum, row) => {
  const qty = Math.floor(Number(row.quantity || 0))

  return sum + (Number.isFinite(qty) && qty > 0 ? qty : 0)
}, 0))

const hasInvalidRow = computed(() => selectedRows.value.some(row => {
  const qty = Math.floor(Number(row.quantity || 0))

  return !Number.isFinite(qty) || qty < 1
}))

const canSubmit = computed(() => (
  selectedRows.value.length > 0
  && selectedRows.value.length <= MAX_BATCH_SIZE
  && !hasInvalidRow.value
  && !store.saving
))

const tableHeaders = [
  { title: 'SKU / Sản phẩm', key: 'sku_info', sortable: false },
  { title: 'Tồn hiện tại', key: 'on_hand_qty', align: 'end', sortable: false, width: '130' },
  { title: 'Số lượng nhập', key: 'quantity', align: 'end', sortable: false, width: '160' },
  { title: 'Sau khi nhập', key: 'after_qty', align: 'end', sortable: false, width: '135' },
  { title: '', key: 'actions', align: 'center', sortable: false, width: '60' },
]

function normalizeRow(item, defaultQty = 1) {
  return {
    id: Number(item.id),
    product_id: Number(item.product_id),
    sku: item.sku || '',
    product_name: item.product_name || '',
    variant_name: item.variant_name || '',
    unit: item.unit || 'cái',
    on_hand_qty: Number(item.on_hand_qty ?? 0),
    available_qty: Number(item.available_qty ?? 0),
    quantity: defaultQty,
  }
}

function defaultQtyForNewRow() {
  const parsed = Math.floor(Number(commonQuantity.value || 0))

  return Number.isFinite(parsed) && parsed >= 1 ? parsed : 1
}

function addSku(item) {
  if (!item?.id)
    return

  const id = Number(item.id)
  if (selectedIdSet.value.has(id))
    return

  if (selectedRows.value.length >= MAX_BATCH_SIZE) {
    snackbar.warning(`Mỗi đợt nhập kho hàng loạt tối đa ${MAX_BATCH_SIZE} SKU.`)

    return
  }

  selectedRows.value.push(normalizeRow(item, defaultQtyForNewRow()))
  errorMessage.value = ''
}

function removeSku(itemId) {
  selectedRows.value = selectedRows.value.filter(r => r.id !== Number(itemId))
}

function clearAllRows() {
  selectedRows.value = []
}

function applyCommonQuantity() {
  const parsed = Math.floor(Number(commonQuantity.value || 0))
  if (!Number.isFinite(parsed) || parsed < 1) {
    snackbar.warning('Vui lòng nhập số lượng chung lớn hơn 0.')

    return
  }

  selectedRows.value = selectedRows.value.map(row => ({
    ...row,
    quantity: parsed,
  }))
  errorMessage.value = ''
}

function addAllSearchResults() {
  for (const item of searchResults.value) {
    if (selectedRows.value.length >= MAX_BATCH_SIZE)
      break

    if (!selectedIdSet.value.has(Number(item.id)))
      addSku(item)
  }
}

function afterQtyOf(row) {
  const qty = Math.floor(Number(row?.quantity || 0))

  return Number(row?.on_hand_qty || 0) + (Number.isFinite(qty) && qty > 0 ? qty : 0)
}

async function fetchSearchResults() {
  if (searchController)
    searchController.abort()

  const controller = new AbortController()

  searchController = controller
  searching.value = true

  try {
    const data = await store.searchItems({
      search: searchQuery.value.trim(),
      itemsPerPage: 20,
      page: 1,
      sortBy: 'product_id',
      sortDesc: true,
    }, { signal: controller.signal })

    searchResults.value = Array.isArray(data?.items) ? data.items : []
  } catch (error) {
    if (!controller.signal.aborted && !isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (searchController === controller)
      searching.value = false
  }
}

function seedInitialItems() {
  const seeded = Array.isArray(props.initialItems) ? props.initialItems : []
  const qty = defaultQtyForNewRow()
  const uniqueMap = new Map()

  for (const item of seeded) {
    const id = Number(item?.id || 0)
    if (id > 0 && !uniqueMap.has(id))
      uniqueMap.set(id, normalizeRow(item, qty))
  }

  selectedRows.value = Array.from(uniqueMap.values()).slice(0, MAX_BATCH_SIZE)
}

async function submit() {
  if (!canSubmit.value)
    return

  errorMessage.value = ''

  try {
    const res = await store.bulkImport({
      items: selectedRows.value.map(row => ({
        inventory_item_id: row.id,
        quantity: Math.floor(Number(row.quantity)),
      })),
      note: batchNote.value.trim() || null,
    })

    const count = Number(res?.imported_count ?? selectedRows.value.length)
    const total = Number(res?.total_quantity ?? totalQuantity.value)

    snackbar.success(`Đã nhập kho ${count} SKU (tổng +${formatInventoryNumber(total)}).`)
    emit('updated', res)
    isOpen.value = false
  } catch (error) {
    errorMessage.value = firstErrorMessage(error)
  }
}

function requestClose() {
  if (store.saving)
    return

  isOpen.value = false
}

function resetAfterLeave() {
  if (isOpen.value)
    return

  searchQuery.value = ''
  searchResults.value = []
  commonQuantity.value = ''
  batchNote.value = ''
  selectedRows.value = []
  errorMessage.value = ''
}

watch(searchQuery, () => {
  if (!isOpen.value)
    return

  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    fetchSearchResults()
  }, 250)
})

watch(isOpen, open => {
  if (!open)
    return

  errorMessage.value = ''
  seedInitialItems()
  fetchSearchResults()
})

onBeforeUnmount(() => {
  clearTimeout(searchTimer)
  if (searchController)
    searchController.abort()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="980"
    scrollable
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Nhập kho hàng loạt"
      subtitle="Chọn nhiều SKU về cùng đợt, áp nhanh số lượng chung hoặc chỉnh riêng từng dòng"
      @close="requestClose"
    >
      <VCardText>
        <VAlert
          v-if="errorMessage"
          type="error"
          variant="tonal"
          class="mb-4"
        >
          {{ errorMessage }}
        </VAlert>

        <!-- Vùng 1: Tìm & thêm SKU -->
        <VCard
          variant="outlined"
          class="mb-5"
        >
          <VCardText>
            <div class="d-flex flex-wrap align-center gap-3 mb-3">
              <AppTextField
                v-model="searchQuery"
                placeholder="Tìm mã SKU, tên sản phẩm hoặc biến thể để thêm..."
                prepend-inner-icon="tabler-search"
                clearable
                hide-details
                class="flex-grow-1"
              />
              <VBtn
                variant="tonal"
                color="primary"
                prepend-icon="tabler-playlist-add"
                :disabled="!searchResults.length || selectedRows.length >= MAX_BATCH_SIZE"
                @click="addAllSearchResults"
              >
                Thêm hết kết quả
              </VBtn>
            </div>

            <div
              v-if="searching"
              class="d-flex justify-center py-4"
            >
              <VProgressCircular
                indeterminate
                color="primary"
                size="24"
              />
            </div>

            <div
              v-else-if="!searchResults.length"
              class="text-body-2 text-medium-emphasis py-2"
            >
              Không tìm thấy SKU phù hợp.
            </div>

            <div
              v-else
              class="bulk-import-search-list"
            >
              <div
                v-for="item in searchResults"
                :key="item.id"
                class="d-flex flex-wrap align-center justify-space-between gap-2 py-2 px-3 rounded border mb-2"
              >
                <div class="min-w-0">
                  <div class="text-body-2 font-weight-medium text-high-emphasis">
                    {{ item.product_name }}
                    <span
                      v-if="item.variant_name"
                      class="text-medium-emphasis"
                    >
                      — {{ item.variant_name }}
                    </span>
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    <span v-if="item.sku">SKU: {{ item.sku }} • </span>
                    Tồn thực tế: {{ formatInventoryNumber(item.on_hand_qty) }} {{ item.unit }}
                    • Khả dụng: {{ formatInventoryNumber(item.available_qty) }} {{ item.unit }}
                  </div>
                </div>

                <VChip
                  v-if="selectedIdSet.has(Number(item.id))"
                  size="small"
                  color="success"
                  variant="tonal"
                  label
                >
                  Đã chọn
                </VChip>
                <VBtn
                  v-else
                  size="small"
                  variant="tonal"
                  color="primary"
                  prepend-icon="tabler-plus"
                  @click="addSku(item)"
                >
                  Thêm
                </VBtn>
              </div>
            </div>
          </VCardText>
        </VCard>

        <!-- Vùng 2: Thiết lập nhanh số lượng chung & ghi chú đợt nhập -->
        <VCard
          variant="outlined"
          class="mb-5"
        >
          <VCardText>
            <VRow class="align-end">
              <VCol
                cols="12"
                sm="4"
                md="3"
              >
                <AppTextField
                  v-model.number="commonQuantity"
                  type="number"
                  min="1"
                  step="1"
                  label="Số lượng chung"
                  placeholder="VD: 1000"
                  hide-details
                />
              </VCol>

              <VCol
                cols="12"
                sm="4"
                md="3"
              >
                <VBtn
                  block
                  variant="tonal"
                  color="success"
                  prepend-icon="tabler-copy-check"
                  :disabled="!selectedRows.length"
                  @click="applyCommonQuantity"
                >
                  Áp cho tất cả
                </VBtn>
              </VCol>

              <VCol
                cols="12"
                sm="12"
                md="6"
              >
                <AppTextField
                  v-model="batchNote"
                  label="Ghi chú chung (tùy chọn)"
                  placeholder="VD: Lô hàng về ngày 22/12 - NCC A"
                  maxlength="500"
                  hide-details
                />
              </VCol>
            </VRow>
          </VCardText>
        </VCard>

        <!-- Vùng 3: Danh sách SKU đã chọn -->
        <VCard variant="outlined">
          <div class="d-flex flex-wrap align-center justify-space-between gap-2 px-4 py-3 border-b">
            <div class="text-subtitle-2 font-weight-semibold text-high-emphasis">
              Danh sách SKU sẽ nhập ({{ selectedRows.length }}/{{ MAX_BATCH_SIZE }})
            </div>
            <VBtn
              v-if="selectedRows.length"
              size="small"
              variant="text"
              color="error"
              prepend-icon="tabler-trash"
              @click="clearAllRows"
            >
              Xóa hết
            </VBtn>
          </div>

          <VDataTable
            :headers="tableHeaders"
            :items="selectedRows"
            item-value="id"
            items-per-page="-1"
            hide-default-footer
            class="text-no-wrap"
          >
            <template #item.sku_info="{ item }">
              <div class="py-2">
                <div class="text-body-2 font-weight-medium text-high-emphasis">
                  {{ item.product_name }}
                  <span
                    v-if="item.variant_name"
                    class="text-medium-emphasis"
                  >
                    — {{ item.variant_name }}
                  </span>
                </div>
                <div class="text-caption text-medium-emphasis">
                  {{ item.sku ? `SKU: ${item.sku}` : `SP #${item.product_id}` }}
                </div>
              </div>
            </template>

            <template #item.on_hand_qty="{ item }">
              <span class="text-body-2">
                {{ formatInventoryNumber(item.on_hand_qty) }} {{ item.unit }}
              </span>
            </template>

            <template #item.quantity="{ item }">
              <AppTextField
                v-model.number="item.quantity"
                type="number"
                min="1"
                step="1"
                density="compact"
                hide-details="auto"
                :rules="[v => Number(v) >= 1 || 'Tối thiểu 1']"
                class="bulk-qty-input ms-auto"
              />
            </template>

            <template #item.after_qty="{ item }">
              <span class="text-body-2 font-weight-medium text-success">
                {{ formatInventoryNumber(afterQtyOf(item)) }} {{ item.unit }}
              </span>
            </template>

            <template #item.actions="{ item }">
              <IconBtn
                size="small"
                color="error"
                @click="removeSku(item.id)"
              >
                <VIcon icon="tabler-trash" />
                <VTooltip
                  activator="parent"
                  location="top"
                >
                  Bỏ khỏi đợt nhập
                </VTooltip>
              </IconBtn>
            </template>

            <template #no-data>
              <div class="text-center py-8 text-medium-emphasis">
                Chưa chọn SKU nào. Hãy tìm và nhấn <strong>Thêm</strong> ở khung phía trên.
              </div>
            </template>
          </VDataTable>
        </VCard>
      </VCardText>

      <template #footer>
        <VCardActions class="flex-wrap justify-space-between gap-3">
          <div class="text-body-2 text-medium-emphasis">
            Đã chọn <strong class="text-high-emphasis">{{ selectedRows.length }}</strong> SKU
            • Tổng nhập: <strong class="text-success">+{{ formatInventoryNumber(totalQuantity) }}</strong>
          </div>

          <div class="d-flex gap-3">
            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="store.saving"
              @click="requestClose"
            >
              Hủy
            </VBtn>
            <VBtn
              color="success"
              prepend-icon="tabler-package-import"
              :loading="store.saving"
              :disabled="!canSubmit"
              @click="submit"
            >
              Xác nhận nhập kho
            </VBtn>
          </div>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.bulk-import-search-list {
  max-block-size: 220px;
  overflow-y: auto;
}

.bulk-qty-input {
  max-inline-size: 132px;
}
</style>
