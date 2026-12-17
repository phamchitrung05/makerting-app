<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang tạo mới phiếu xuất kho / giao hàng (`ShippingCreate`).
  =====================================================================

  Hỗ trợ nạp sẵn bối cảnh từ query string (`?customer_id=...`, `?order_id=...`,
  `?stock_id=...`) qua `shippingApi.lookupContext()` để nhân viên bấm từ
  `OrderEdit`, `CustomerEdit` hoặc `CustomerStockDetail` là tạo đợt xuất
  ngay mà không cần chọn lại khách hàng hay lô hàng.

  CÁC HÀM/METHOD TRONG FILE:
  - loadPrefillContext(): đọc `route.query` và tải ngữ cảnh khởi tạo.
  - handleSubmit(payload): gọi `store.createShipment()` và điều hướng tới màn Edit.
  - triggerSave() / goBack().

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Query params `customer_id`, `order_id`, `stock_id`.
  - OUTPUT: Tạo bản ghi `Shipment` mới và chuyển hướng sang `ShippingEdit`.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, fieldErrors, isAbortError } from '@/utils/api'
import ShippingForm from '../components/ShippingForm.vue'
import { shippingApi } from '../services/shippingApi'
import { useShippingStore } from '../stores/shipping'

const route = useRoute()
const router = useRouter()
const snackbar = useSnackbar()
const store = useShippingStore()

const formCompRef = ref(null)
const prefillContext = ref(null)
const loadingContext = shallowRef(false)
const formErrors = ref({})

const isStockDispatchFlow = computed(() => Boolean(route.query.stock_id))

let contextController = null

/**
 * =====================================================================
 * CHỨC NĂNG: Đọc query params (`customer_id`, `order_id`, `stock_id`) để nạp sẵn form.
 * =====================================================================
 *
 * INPUT: Không có.
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Cập nhật `prefillContext`.
 * =====================================================================
 */
async function loadPrefillContext() {
  const customerId = route.query.customer_id
  const orderId = route.query.order_id
  const stockId = route.query.stock_id

  if (!customerId && !orderId && !stockId)
    return

  if (contextController)
    contextController.abort()

  const controller = new AbortController()

  contextController = controller
  loadingContext.value = true

  try {
    const res = await shippingApi.lookupContext(
      {
        customer_id: customerId || undefined,
        order_id: orderId || undefined,
        stock_id: stockId || undefined,
      },
      { signal: controller.signal },
    )

    prefillContext.value = res || null
  } catch (error) {
    if (!isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (contextController === controller)
      loadingContext.value = false
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Gửi dữ liệu tạo phiếu mới lên API và điều hướng tới màn Edit.
 * =====================================================================
 *
 * INPUT: payload (Object).
 * OUTPUT: Promise<void>.
 * SIDE EFFECT: Gọi `store.createShipment()`, bật snackbar và chuyển route.
 * =====================================================================
 */
async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const created = await store.createShipment(payload)

    snackbar.success(`Đã tạo phiếu giao hàng ${created.shipment_code}`)
    router.replace({ name: 'admin-shipping-shipments-list' })
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}

/**
 * =====================================================================
 * CHỨC NĂNG: Kích hoạt submit từ nút trên Page Header.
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
 * CHỨC NĂNG: Quay lại màn danh sách phiếu giao hàng.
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
  if (!isStockDispatchFlow.value)
    return

  store.fetchOptions().catch(() => null)
  loadPrefillContext()
})

onBeforeUnmount(() => {
  if (contextController)
    contextController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          {{ isStockDispatchFlow ? 'Tạo đợt xuất kho ký gửi' : 'Phiếu vận chuyển & Xuất kho' }}
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          {{ isStockDispatchFlow ? 'Lên đợt xuất hàng giao khách từ lô Kho ký gửi' : 'Module Vận chuyển chỉ hỗ trợ xuất đợt giao hàng từ Kho ký gửi hoặc tự động từ Đơn hàng' }}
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
          v-if="isStockDispatchFlow"
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="loadingContext"
          @click="triggerSave"
        >
          Lưu phiếu xuất
        </VBtn>
      </div>
    </div>

    <VCard v-if="!isStockDispatchFlow">
      <VCardText>
        <VAlert
          type="info"
          variant="tonal"
          class="mb-4"
        >
          Không thể tạo mới phiếu vận chuyển bằng tay trực tiếp trong module Vận chuyển. Vui lòng xác nhận giao hàng trong <strong>Đơn hàng</strong> hoặc bấm <strong>Tạo đợt xuất hàng</strong> từ chi tiết lô <strong>Kho ký gửi</strong>.
        </VAlert>

        <div class="d-flex gap-3 flex-wrap">
          <VBtn
            variant="flat"
            color="primary"
            prepend-icon="tabler-packages"
            @click="router.push({ name: 'admin-customer-stock-stocks-list' })"
          >
            Mở Kho ký gửi
          </VBtn>
          <VBtn
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-shopping-cart"
            @click="router.push({ name: 'admin-order-orders-list' })"
          >
            Mở Đơn hàng
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <div
      v-else-if="loadingContext"
      class="d-flex justify-center py-12"
    >
      <VProgressCircular
        indeterminate
        color="primary"
        size="42"
      />
    </div>

    <ShippingForm
      v-else
      ref="formCompRef"
      mode="create"
      :prefill-context="prefillContext"
      :shipment-type-options="store.options.shipment_types"
      :status-options="store.options.statuses"
      :method-options="store.options.shipping_methods"
      :driver-options="store.options.shipping_drivers"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />
  </div>
</template>
