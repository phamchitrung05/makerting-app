<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang chi tiết & cập nhật phiếu xuất kho / giao hàng (`ShippingEdit`).
  =====================================================================

  Hiển thị mã phiếu `SHP-...`, chip trạng thái, chip đã trừ kho ký gửi
  (`is_stock_deducted`), các mốc thời gian (`dispatched_at`, `delivered_at`,
  `returned_at`, `cancelled_at`), nút đổi trạng thái nhanh và form chỉnh sửa
  dữ liệu + ảnh bằng chứng.

  CÁC HÀM/METHOD TRONG FILE:
  - loadDetail(): tải chi tiết phiếu qua `store.fetchDetail()`.
  - handleSubmit(payload): lưu cập nhật qua `store.updateShipment()`.
  - handleStatusUpdated(updated): đồng bộ lại `shipment.value` sau khi đổi trạng thái.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `shipmentId`.
  - OUTPUT: Cập nhật thông tin phiếu hoặc đổi trạng thái trừ/hoàn kho.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, fieldErrors, isAbortError } from '@/utils/api'
import ShippingForm from '../components/ShippingForm.vue'
import ShippingStatusDialog from '../components/dialogs/ShippingStatusDialog.vue'
import { SHIPMENT_STATUS_META } from '../data/shippingStaticData'
import { useShippingStore } from '../stores/shipping'

const props = defineProps({
  shipmentId: { type: [Number, String], required: true },
})

const router = useRouter()
const snackbar = useSnackbar()
const store = useShippingStore()
const { ensureSiteDateFormat, formatDateTime } = useSiteDateFormat()

const formCompRef = ref(null)
const shipment = ref(null)
const loading = shallowRef(true)
const formErrors = ref({})
const statusDialog = shallowRef(false)

let detailController = null

/**
 * =====================================================================
 * CHỨC NĂNG: Tải thông tin chi tiết phiếu giao hàng theo `props.shipmentId`.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `shipment.value`.
 * =====================================================================
 */
async function loadDetail() {
  if (!props.shipmentId)
    return

  if (detailController)
    detailController.abort()

  const controller = new AbortController()

  detailController = controller
  loading.value = true
  formErrors.value = {}

  try {
    shipment.value = await store.fetchDetail(props.shipmentId, { signal: controller.signal })
  } catch (error) {
    if (!isAbortError(error)) {
      snackbar.error(firstErrorMessage(error))
      shipment.value = null
    }
  } finally {
    if (detailController === controller)
      loading.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi cập nhật phiếu giao hàng lên API và đồng bộ lại giao diện.
 * =====================================================================
 *
 * INPUT: payload (Object).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.updateShipment()`, cập nhật `shipment.value`.
 * =====================================================================
 */
async function handleSubmit(payload) {
  if (!shipment.value?.id)
    return

  formErrors.value = {}
  try {
    const updated = await store.updateShipment(shipment.value.id, payload)

    shipment.value = updated
    snackbar.success(`Đã cập nhật phiếu giao ${updated.shipment_code}`)
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Cập nhật dữ liệu hiển thị sau khi đổi trạng thái từ `ShippingStatusDialog`.
 * =====================================================================
 *
 * INPUT: updated (Object).
 * OUTPUT: void.
 * SIDE EFFECT: Gán lại `shipment.value`.
 * =====================================================================
 */
function handleStatusUpdated(updated) {
  if (updated)
    shipment.value = updated
  else
    loadDetail()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kích hoạt submit form từ nút Lưu trên Page Header.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Gọi `formCompRef.value?.submit()`.
 * =====================================================================
 */
function triggerSave() {
  formCompRef.value?.submit()
}

/**
 * =====================================================================
 * CHỨC NĂNG: Quay lại trang danh sách phiếu giao hàng.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: void.
 * SIDE EFFECT: Điều hướng về `admin-shipping-shipments-list`.
 * =====================================================================
 */
function goBack() {
  router.push({ name: 'admin-shipping-shipments-list' })
}

onMounted(() => {
  ensureSiteDateFormat()
  store.fetchOptions().catch(() => null)
})

watch(
  () => props.shipmentId,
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
            {{ shipment ? `Phiếu ${shipment.shipment_code}` : 'Chi tiết phiếu giao hàng' }}
          </h4>
          <VChip
            v-if="shipment"
            size="small"
            :color="SHIPMENT_STATUS_META[shipment.status]?.color || shipment.status_color"
            variant="tonal"
            label
          >
            {{ SHIPMENT_STATUS_META[shipment.status]?.label || shipment.status_label }}
          </VChip>
          <VChip
            v-if="shipment?.is_stock_deducted"
            size="small"
            color="primary"
            variant="outlined"
            label
          >
            <VIcon
              icon="tabler-lock-check"
              size="14"
              start
            />
            Đã trừ kho ký gửi
          </VChip>
        </div>
        <div class="text-body-1 text-medium-emphasis">
          <template v-if="shipment">
            {{ shipment.customer_name || 'Khách lẻ' }}
            <span v-if="shipment.dispatched_at"> • Xuất kho: {{ formatDateTime(shipment.dispatched_at) }}</span>
            <span v-if="shipment.delivered_at"> • Giao xong: {{ formatDateTime(shipment.delivered_at) }}</span>
          </template>
          <template v-else>
            Đang tải dữ liệu phiếu giao hàng...
          </template>
        </div>
      </div>

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          :disabled="store.saving"
          @click="goBack"
        >
          Danh sách
        </VBtn>
        <VBtn
          v-if="shipment"
          variant="tonal"
          color="info"
          prepend-icon="tabler-transfer"
          :disabled="store.saving"
          @click="statusDialog = true"
        >
          Chuyển trạng thái
        </VBtn>
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="loading || !shipment"
          @click="triggerSave"
        >
          Lưu thay đổi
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

    <ShippingForm
      v-else-if="shipment"
      ref="formCompRef"
      mode="edit"
      :initial-data="shipment"
      :shipment-type-options="store.options.shipment_types"
      :status-options="store.options.statuses"
      :method-options="store.options.shipping_methods"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy phiếu giao hàng được yêu cầu.
    </VAlert>

    <ShippingStatusDialog
      v-model="statusDialog"
      :shipment="shipment"
      :status-options="store.options.statuses"
      @updated="handleStatusUpdated"
    />
  </div>
</template>
