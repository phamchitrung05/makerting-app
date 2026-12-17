<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xem danh sách Order đang được cấp / giữ hàng từ SKU (`InventoryReservationsDialog`).
  =====================================================================
  Tuân thủ chuẩn Dialog 3 vùng (`AppDialogLayout`) & gọi dữ liệu qua `useInventoryStore`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `isOpen`, prop `item` (InventoryItem).
  - OUTPUT: Hiển thị các đơn hàng hiện đang giữ chỗ (`reserved_qty > 0`) cho SKU.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import { formatCurrencyVnd, formatInventoryNumber } from '../../data/inventoryStaticData'
import { useInventoryStore } from '../../stores/inventory'

defineOptions({ name: 'InventoryReservationsDialog' })

const props = defineProps({
  item: { type: Object, default: null },
})

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useInventoryStore()
const { ensureSiteDateFormat, formatDate, formatDateTime } = useSiteDateFormat()

const loading = shallowRef(false)
const reservations = ref([])
const currentItem = ref(null)
let controller = null

async function loadReservations() {
  if (!props.item?.id)
    return

  if (controller)
    controller.abort()

  const active = new AbortController()

  controller = active
  loading.value = true

  try {
    const res = await store.fetchReservations(props.item.id, { itemsPerPage: 50 }, { signal: active.signal })

    currentItem.value = res?.item || props.item
    reservations.value = Array.isArray(res?.items) ? res.items : []
  } catch (error) {
    if (!active.signal.aborted && !isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (controller === active)
      loading.value = false
  }
}

function requestClose() {
  isOpen.value = false
}

function resetAfterLeave() {
  if (isOpen.value)
    return

  reservations.value = []
  currentItem.value = null
}

watch(
  () => [isOpen.value, props.item?.id],
  ([open]) => {
    if (open && props.item?.id) {
      ensureSiteDateFormat()
      loadReservations()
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
      title="Order đang được cấp hàng"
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

      <template v-else>
        <VCardText v-if="currentItem || item">
          <VAlert
            color="info"
            variant="tonal"
            class="mb-2"
          >
            <div class="d-flex flex-wrap justify-space-between gap-2 text-body-2">
              <span>
                Tồn kho: <strong>{{ formatInventoryNumber((currentItem || item).on_hand_qty) }}</strong> {{ (currentItem || item).unit }}
              </span>
              <span>
                Đang giữ chỗ cho đơn: <strong class="text-warning">{{ formatInventoryNumber((currentItem || item).reserved_qty) }}</strong> {{ (currentItem || item).unit }}
              </span>
              <span>
                Khả dụng bán: <strong class="text-primary">{{ formatInventoryNumber((currentItem || item).available_qty) }}</strong> {{ (currentItem || item).unit }}
              </span>
            </div>
          </VAlert>
        </VCardText>

        <VCardText
          v-if="!reservations.length"
          class="text-center py-10 text-medium-emphasis"
        >
          Hiện chưa có đơn hàng nào đang giữ chỗ SKU này.
        </VCardText>

        <VTable
          v-else
          class="text-no-wrap"
        >
          <thead>
            <tr>
              <th>Mã đơn</th>
              <th>Khách hàng</th>
              <th>Loại đơn</th>
              <th>Trạng thái</th>
              <th class="text-end">
                SL đang giữ
              </th>
              <th class="text-end">
                Tổng đơn
              </th>
              <th>Giao dự kiến</th>
              <th class="text-end">
                Thao tác
              </th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in reservations"
              :key="row.id"
            >
              <td>
                <RouterLink
                  :to="{ name: 'admin-order-orders-edit-id', params: { id: row.order_id } }"
                  class="font-weight-medium text-primary text-decoration-none"
                >
                  #{{ row.order_code }}
                </RouterLink>
                <div class="text-caption text-medium-emphasis">
                  {{ formatDateTime(row.created_at) }}
                </div>
              </td>
              <td>
                <div class="font-weight-medium text-high-emphasis">
                  {{ row.customer_name }}
                </div>
                <div
                  v-if="row.customer_phone"
                  class="text-caption text-medium-emphasis"
                >
                  {{ row.customer_phone }}
                </div>
              </td>
              <td class="text-body-2">
                {{ row.order_type_label || '—' }}
              </td>
              <td>
                <VChip
                  size="x-small"
                  :color="row.order_status_color || 'warning'"
                  variant="tonal"
                  label
                >
                  {{ row.order_status_label || row.order_status }}
                </VChip>
              </td>
              <td class="text-end font-weight-medium text-warning">
                {{ formatInventoryNumber(row.reserved_qty) }} {{ row.unit }}
              </td>
              <td class="text-end font-weight-medium">
                {{ formatCurrencyVnd(row.total_amount) }}
              </td>
              <td class="text-body-2 text-medium-emphasis">
                {{ row.expected_delivery_at ? formatDate(row.expected_delivery_at) : '—' }}
              </td>
              <td class="text-end">
                <IconBtn
                  size="small"
                  color="primary"
                  :to="{ name: 'admin-order-orders-edit-id', params: { id: row.order_id } }"
                >
                  <VIcon icon="tabler-external-link" />
                  <VTooltip
                    activator="parent"
                    location="top"
                  >
                    Xem chi tiết đơn hàng
                  </VTooltip>
                </IconBtn>
              </td>
            </tr>
          </tbody>
        </VTable>
      </template>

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
