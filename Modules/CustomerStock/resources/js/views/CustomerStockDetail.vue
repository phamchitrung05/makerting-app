<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chi tiết lô ký gửi & sổ cái biến động (`CustomerStockDetail`).
  =====================================================================

  Hiển thị thông tin tổng quan lô hàng (Khách hàng, Đơn hàng nguồn, SL nhập/đã giao/còn lại,
  thanh tiến độ xuất hàng), cho phép cập nhật ghi chú vị trí kệ/bảo quản và mở dialog
  kiểm kê điều chỉnh tồn kho kèm bảng lịch sử sổ cái `customer_stock_movements`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadDetail(): nạp chi tiết lô hàng và danh sách sổ cái biến động.
  - saveNote(): lưu ghi chú bảo quản lô lên API.
  - openAdjustDialog(): mở dialog kiểm kê điều chỉnh số lượng.
  - goBack(): quay lại trang danh sách Kho ký gửi.
  - watcher props.stockId: nạp lại dữ liệu khi đổi ID trên route.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `stockId`.
  - OUTPUT: Hiển thị chi tiết lô, cập nhật ghi chú và điều chỉnh tồn kho.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import CustomerStockAdjustDialog from '../components/dialogs/CustomerStockAdjustDialog.vue'
import ShippingHistoryCard from '@modules/Shipping/resources/js/components/ShippingHistoryCard.vue'
import {
  CUSTOMER_STOCK_MOVEMENT_META,
  CUSTOMER_STOCK_STATUS_META,
  formatStockNumber,
} from '../data/customerStockStaticData'
import { useCustomerStockStore } from '../stores/customerStock'

const props = defineProps({
  stockId: { type: [Number, String], required: true },
})

defineOptions({ name: 'CustomerStockDetail' })

const router = useRouter()
const snackbar = useSnackbar()
const store = useCustomerStockStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const stock = ref(null)
const noteInput = shallowRef('')
const loading = shallowRef(true)
const noteSaving = shallowRef(false)
const adjustDialog = shallowRef(false)

let detailController = null

const movements = computed(() => (Array.isArray(stock.value?.movements) ? stock.value.movements : []))

/**
 * =====================================================================
 * CHỨC NĂNG: Tải chi tiết lô ký gửi kèm lịch sử sổ cái từ API.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `stock.value` và `noteInput.value`.
 * =====================================================================
 */
async function loadDetail() {
  if (detailController)
    detailController.abort()

  const controller = new AbortController()

  detailController = controller
  loading.value = true

  try {
    const data = await store.fetchStock(props.stockId, { signal: controller.signal })

    stock.value = data
    noteInput.value = data?.note || ''
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  } finally {
    if (detailController === controller)
      loading.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Lưu ghi chú vị trí kệ / lưu ý bảo quản của lô hàng ký gửi.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.updateStockNote()` và đồng bộ `stock.value`.
 * =====================================================================
 */
async function saveNote() {
  if (!stock.value || noteSaving.value)
    return

  noteSaving.value = true
  try {
    const updated = await store.updateStockNote(stock.value.id, {
      note: noteInput.value,
    })

    stock.value = updated
    snackbar.success('Đã cập nhật ghi chú lô hàng ký gửi')
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    noteSaving.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cập nhật UI khi dialog kiểm kê vừa hoàn tất thành công.
 * =====================================================================
 *
 * INPUT: updated (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán `stock.value = updated`.
 * =====================================================================
 */
function handleAdjusted(updated) {
  if (updated)
    stock.value = updated
}

/**
 * =====================================================================
 * CHỨC NĂNG: Mở dialog kiểm kê điều chỉnh số lượng tồn kho.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Bật `adjustDialog.value = true`.
 * =====================================================================
 */
function openAdjustDialog() {
  adjustDialog.value = true
}

/**
 * =====================================================================
 * CHỨC NĂNG: Điều hướng sang trang tạo phiếu xuất kho mới với lô ký gửi hiện tại.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Chuyển route sang `admin-shipping-shipments-create?stock_id=...`.
 * =====================================================================
 */
function goToCreateDispatch() {
  if (!stock.value?.id)
    return

  router.push({
    name: 'admin-shipping-shipments-create',
    query: {
      stock_id: stock.value.id,
      customer_id: stock.value.customer_id || undefined,
      order_id: stock.value.order_id || undefined,
    },
  })
}

/**
 * =====================================================================
 * CHỨC NĂNG: Quay về trang danh sách Kho hàng ký gửi.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Điều hướng router về `admin-customer-stock-stocks-list`.
 * =====================================================================
 */
function goBack() {
  router.push({ name: 'admin-customer-stock-stocks-list' })
}

onMounted(() => {
  ensureSiteDateFormat()
})

watch(
  () => props.stockId,
  () => loadDetail(),
  { immediate: true },
)

onBeforeUnmount(() => {
  if (detailController)
    detailController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-3 flex-wrap">
          <h4 class="text-h4 font-weight-medium">
            {{ stock ? `Lô ${stock.stock_code}` : 'Chi tiết lô ký gửi' }}
          </h4>
          <VChip
            v-if="stock"
            size="small"
            :color="CUSTOMER_STOCK_STATUS_META[stock.status]?.color || stock.status_color"
            variant="tonal"
            label
          >
            {{ CUSTOMER_STOCK_STATUS_META[stock.status]?.label || stock.status_label }}
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          {{ stock ? `${stock.product_name}${stock.sku ? ` • SKU: ${stock.sku}` : ''}` : 'Đang tải thông tin lô ký gửi...' }}
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          @click="goBack"
        >
          Danh sách kho
        </VBtn>
        <VBtn
          v-if="stock && stock.status !== 'cancelled' && Number(stock.remaining_qty) > 0"
          variant="tonal"
          color="success"
          prepend-icon="tabler-truck-delivery"
          @click="goToCreateDispatch"
        >
          Tạo đợt xuất hàng
        </VBtn>
        <VBtn
          v-if="stock && stock.status !== 'cancelled'"
          variant="flat"
          color="primary"
          prepend-icon="tabler-adjustments"
          @click="openAdjustDialog"
        >
          Kiểm kê / Điều chỉnh
        </VBtn>
      </div>
    </div>

    <div
      v-if="loading"
      class="d-flex justify-center py-12"
    >
      <VProgressCircular
        indeterminate
        color="primary"
        size="42"
      />
    </div>

    <VRow v-else-if="stock">
      <!-- Cột trái: Tổng quan số lượng & Ghi chú -->
      <VCol
        cols="12"
        md="5"
      >
        <VCard
          title="Thông tin lô hàng"
          class="mb-6"
        >
          <VCardText>
            <div class="d-flex justify-space-between align-center mb-3 text-body-2">
              <span class="text-medium-emphasis">Khách hàng</span>
              <RouterLink
                v-if="stock.customer_id"
                :to="{ name: 'admin-customer-customers-edit-id', params: { id: stock.customer_id } }"
                class="font-weight-medium text-primary text-decoration-none"
              >
                {{ stock.customer_name }} {{ stock.customer_phone ? `(${stock.customer_phone})` : '' }}
              </RouterLink>
              <span v-else>Khách lẻ</span>
            </div>

            <div class="d-flex justify-space-between align-center mb-3 text-body-2">
              <span class="text-medium-emphasis">Đơn hàng nguồn</span>
              <RouterLink
                :to="{ name: 'admin-order-orders-edit-id', params: { id: stock.order_id } }"
                class="font-weight-medium text-primary text-decoration-none"
              >
                {{ stock.order_code || `#${stock.order_id}` }}
              </RouterLink>
            </div>

            <div class="d-flex justify-space-between align-center mb-3 text-body-2">
              <span class="text-medium-emphasis">Sản phẩm</span>
              <span class="font-weight-medium text-end">{{ stock.product_name }}</span>
            </div>

            <div
              v-if="stock.variant_name || stock.sku"
              class="d-flex justify-space-between align-center mb-3 text-body-2"
            >
              <span class="text-medium-emphasis">Biến thể / SKU</span>
              <span class="text-end">{{ [stock.variant_name, stock.sku].filter(Boolean).join(' • ') }}</span>
            </div>

            <VDivider class="my-4" />

            <VRow class="text-center mb-4">
              <VCol cols="4">
                <div class="text-caption text-medium-emphasis">
                  Tổng nhập
                </div>
                <div class="text-h5 font-weight-medium mt-1">
                  {{ formatStockNumber(stock.initial_qty) }}
                </div>
              </VCol>
              <VCol cols="4">
                <div class="text-caption text-medium-emphasis">
                  Đã giao
                </div>
                <div class="text-h5 font-weight-medium text-info mt-1">
                  {{ formatStockNumber(stock.delivered_qty) }}
                </div>
              </VCol>
              <VCol cols="4">
                <div class="text-caption text-medium-emphasis">
                  Còn lại ({{ stock.unit }})
                </div>
                <div class="text-h5 font-weight-medium text-primary mt-1">
                  {{ formatStockNumber(stock.remaining_qty) }}
                </div>
              </VCol>
            </VRow>

            <div class="d-flex justify-space-between text-caption text-medium-emphasis mb-1">
              <span>Tiến độ đã giao</span>
              <span>{{ stock.dispatched_percent || 0 }}%</span>
            </div>
            <VProgressLinear
              :model-value="stock.dispatched_percent || 0"
              color="primary"
              height="8"
              rounded
            />
          </VCardText>
        </VCard>

        <VCard title="Ghi chú bảo quản & vị trí kệ">
          <VCardText>
            <AppTextarea
              v-model="noteInput"
              label="Ghi chú kho xưởng"
              placeholder="Ví dụ: Xếp tại Kệ B2 - Tầng 3, đóng thùng 500 ly/thùng..."
              rows="3"
              auto-grow
              maxlength="2000"
              :disabled="noteSaving"
            />
            <div class="d-flex justify-end mt-4">
              <VBtn
                variant="flat"
                color="primary"
                prepend-icon="tabler-device-floppy"
                :loading="noteSaving"
                @click="saveNote"
              >
                Lưu ghi chú
              </VBtn>
            </div>
          </VCardText>
        </VCard>
      </VCol>

      <!-- Cột phải: Sổ cái biến động xuất/nhập kho -->
      <VCol
        cols="12"
        md="7"
      >
        <VCard
          title="Sổ cái biến động tồn kho"
          :subtitle="`${movements.length} lần ghi nhận xuất / nhập / điều chỉnh`"
        >
          <VDivider />

          <VCardText
            v-if="!movements.length"
            class="text-center py-8 text-medium-emphasis"
          >
            Chưa có biến động nào được ghi nhận.
          </VCardText>

          <VTable
            v-else
            class="text-no-wrap"
          >
            <thead>
              <tr>
                <th>Loại biến động</th>
                <th class="text-end">
                  Thay đổi
                </th>
                <th class="text-end">
                  Tồn sau
                </th>
                <th>Ghi chú & Chứng từ</th>
                <th>Thời gian</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="mov in movements"
                :key="mov.id"
              >
                <td>
                  <VChip
                    size="small"
                    variant="tonal"
                    :color="CUSTOMER_STOCK_MOVEMENT_META[mov.type]?.color || mov.type_color"
                    label
                  >
                    <VIcon
                      :icon="CUSTOMER_STOCK_MOVEMENT_META[mov.type]?.icon || mov.type_icon"
                      size="14"
                      start
                    />
                    {{ CUSTOMER_STOCK_MOVEMENT_META[mov.type]?.label || mov.type_label }}
                  </VChip>
                </td>
                <td
                  class="text-end font-weight-medium"
                  :class="mov.qty_delta >= 0 ? 'text-success' : 'text-error'"
                >
                  {{ mov.qty_delta >= 0 ? `+${formatStockNumber(mov.qty_delta)}` : formatStockNumber(mov.qty_delta) }}
                </td>
                <td class="text-end font-weight-medium">
                  {{ formatStockNumber(mov.balance_after) }} {{ stock.unit }}
                </td>
                <td>
                  <div class="text-body-2">
                    {{ mov.note || '—' }}
                  </div>
                  <div
                    v-if="mov.creator_name"
                    class="text-caption text-medium-emphasis"
                  >
                    Thực hiện: {{ mov.creator_name }}
                  </div>
                </td>
                <td>
                  <span class="text-caption text-medium-emphasis">
                    {{ formatDateTime(mov.created_at) }}
                  </span>
                </td>
              </tr>
            </tbody>
          </VTable>
        </VCard>
      </VCol>
    </VRow>

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy lô hàng ký gửi được yêu cầu.
    </VAlert>

    <ShippingHistoryCard
      v-if="stock"
      :customer-stock-id="stock.id"
      :customer-id="stock.customer_id"
      :order-id="stock.order_id"
      :can-create="stock.status !== 'cancelled' && Number(stock.remaining_qty) > 0"
      title="Các đợt xuất kho của lô hàng này"
      subtitle="Lịch sử phiếu giao trích xuất từ lô ký gửi và hoàn nhập khi hủy/trả"
    />

    <CustomerStockAdjustDialog
      v-model="adjustDialog"
      :stock="stock"
      @adjusted="handleAdjusted"
    />
  </div>
</template>
