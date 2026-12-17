<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem lịch sử sổ cái biến động SKU (`InventoryMovementsDialog`).
  =====================================================================
  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`) & gọi dữ liệu qua `useInventoryStore`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `isOpen`, props `item`, `dateFrom`, `dateTo`.
  - OUTPUT: Hiển thị danh sách bút toán biến động tồn kho bất biến của SKU.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import { INVENTORY_MOVEMENT_META, formatInventoryNumber } from '../../data/inventoryStaticData'
import { useInventoryStore } from '../../stores/inventory'

defineOptions({ name: 'InventoryMovementsDialog' })

const props = defineProps({
  item: { type: Object, default: null },
  dateFrom: { type: String, default: '' },
  dateTo: { type: String, default: '' },
})

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useInventoryStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const loading = shallowRef(false)
const movements = ref([])
let controller = null

async function loadMovements() {
  if (!props.item?.id)
    return

  if (controller)
    controller.abort()

  const current = new AbortController()

  controller = current
  loading.value = true

  try {
    const res = await store.fetchMovements(props.item.id, {
      itemsPerPage: 50,
      date_from: props.dateFrom || undefined,
      date_to: props.dateTo || undefined,
    }, { signal: current.signal })

    movements.value = Array.isArray(res?.items) ? res.items : []
  } catch (error) {
    if (!current.signal.aborted && !isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (controller === current)
      loading.value = false
  }
}

function requestClose() {
  isOpen.value = false
}

function resetAfterLeave() {
  if (isOpen.value)
    return

  movements.value = []
}

watch(
  () => [isOpen.value, props.item?.id, props.dateFrom, props.dateTo],
  ([open]) => {
    if (open && props.item?.id) {
      ensureSiteDateFormat()
      loadMovements()
    }
  },
  { immediate: true },
)

onBeforeUnmount(() => {
  if (controller)
    controller.abort()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="960"
    scrollable
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      title="Lịch sử biến động tồn kho"
      :subtitle="item ? `${item.product_name}${item.sku ? ` • SKU: ${item.sku}` : ''}` : ''"
      @close="requestClose"
    >
      <VCardText
        v-if="loading"
        class="d-flex justify-center py-10"
      >
        <VProgressCircular
          indeterminate
          color="primary"
          size="32"
        />
      </VCardText>

      <VCardText
        v-else-if="!movements.length"
        class="text-center py-10 text-medium-emphasis"
      >
        Chưa có bút toán biến động nào cho mặt hàng này.
      </VCardText>

      <VTable
        v-else
        class="text-no-wrap"
      >
        <thead>
          <tr>
            <th>Thời gian</th>
            <th>Loại nghiệp vụ</th>
            <th class="text-end">
              Biến động
            </th>
            <th class="text-end">
              Thực tế sau
            </th>
            <th class="text-end">
              Giữ chỗ sau
            </th>
            <th class="text-end">
              Khả dụng sau
            </th>
            <th>Ghi chú</th>
            <th>Người thực hiện</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in movements"
            :key="row.id"
          >
            <td class="text-caption text-medium-emphasis">
              {{ formatDateTime(row.created_at) }}
            </td>
            <td>
              <VChip
                size="x-small"
                :color="INVENTORY_MOVEMENT_META[row.type]?.color || row.type_color"
                variant="tonal"
                label
              >
                {{ INVENTORY_MOVEMENT_META[row.type]?.label || row.type_label }}
              </VChip>
            </td>
            <td
              class="text-end font-weight-medium"
              :class="row.qty_delta >= 0 ? 'text-success' : 'text-error'"
            >
              {{ row.qty_delta >= 0 ? `+${formatInventoryNumber(row.qty_delta)}` : formatInventoryNumber(row.qty_delta) }}
            </td>
            <td class="text-end">
              {{ formatInventoryNumber(row.on_hand_after) }}
            </td>
            <td class="text-end text-warning">
              {{ formatInventoryNumber(row.reserved_after) }}
            </td>
            <td class="text-end font-weight-medium text-primary">
              {{ formatInventoryNumber(row.available_after) }}
            </td>
            <td class="text-body-2">
              {{ row.note || '—' }}
            </td>
            <td class="text-caption text-medium-emphasis">
              {{ row.created_by_name || 'Hệ thống' }}
            </td>
          </tr>
        </tbody>
      </VTable>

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
  </VDialog>
</template>
