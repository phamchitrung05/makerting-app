<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Chỉnh sửa & Chi tiết đơn hàng (`OrderEdit`).
  =====================================================================

  Nạp chi tiết đơn hàng từ `useOrderStore`, hiển thị badge phân loại đơn
  (`Hàng lấy 1 lần` / `Hàng ký gửi`), `OrderForm` và nhúng thêm khối theo dõi
  Kho ký gửi (`OrderConsignmentStockCard`) khi đơn thuộc loại ký gửi.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadDetail(): tải chi tiết đơn hàng từ API.
  - handleSubmit(payload): lưu cập nhật đơn hàng qua `store.updateOrder`.
  - triggerSave(): kích hoạt submit của `OrderForm` từ Page Header.
  - goBack(): quay về danh sách đơn hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `orderId`.
  - OUTPUT: Cập nhật đơn hàng và đồng bộ tồn kho ký gửi liên kết.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage, isAbortError } from '@/utils/api'
import OrderConsignmentStockCard from '@modules/CustomerStock/resources/js/components/OrderConsignmentStockCard.vue'
import OrderForm from '../components/OrderForm.vue'
import { ORDER_TYPE_META } from '../data/orderStaticData'
import { useOrderStore } from '../stores/order'

const props = defineProps({
  orderId: { type: [Number, String], required: true },
})

const router = useRouter()
const snackbar = useSnackbar()
const store = useOrderStore()

const formCompRef = ref(null)
const order = ref(null)
const loading = shallowRef(true)
const formErrors = ref({})

let detailController = null

async function loadDetail() {
  if (detailController)
    detailController.abort()

  const controller = new AbortController()

  detailController = controller
  loading.value = true

  try {
    order.value = await store.fetchOrder(props.orderId, { signal: controller.signal })
  } catch (error) {
    if (controller.signal.aborted || isAbortError(error))
      return

    snackbar.error(firstErrorMessage(error))
  } finally {
    if (detailController === controller)
      loading.value = false
  }
}

async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const updated = await store.updateOrder(props.orderId, payload)

    order.value = { ...order.value, ...updated }
    snackbar.success('Đã cập nhật thông tin đơn hàng')
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}

function triggerSave() {
  formCompRef.value?.submit()
}

function goBack() {
  router.push({ name: 'admin-order-orders-list' })
}

onMounted(() => {
  store.fetchOptions().catch(() => null)
})

watch(
  () => props.orderId,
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
    <!-- Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-3 flex-wrap">
          <h4 class="text-h4 font-weight-medium">
            {{ order ? `Đơn hàng ${order.order_code}` : 'Chi tiết đơn hàng' }}
          </h4>
          <VChip
            v-if="order"
            size="small"
            :color="order.status_color"
            variant="tonal"
            label
          >
            {{ order.status_label }}
          </VChip>
          <VChip
            v-if="order"
            size="small"
            :color="ORDER_TYPE_META[order.order_type]?.color || order.order_type_color || 'secondary'"
            variant="tonal"
            label
          >
            <VIcon
              :icon="ORDER_TYPE_META[order.order_type]?.icon || order.order_type_icon || 'tabler-package-export'"
              size="14"
              start
            />
            {{ ORDER_TYPE_META[order.order_type]?.label || order.order_type_label || 'Hàng lấy 1 lần' }}
          </VChip>
        </div>
        <div class="text-body-1">
          {{ order ? `${order.customer_name}${order.customer_phone ? ` • ${order.customer_phone}` : ''}` : 'Đang tải thông tin đơn hàng...' }}
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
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
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          :disabled="loading || !order"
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

    <template v-else-if="order">
      <OrderForm
        ref="formCompRef"
        mode="edit"
        :initial-data="order"
        :status-items="store.options.statuses"
        :payment-status-items="store.options.payment_statuses"
        :payment-method-items="store.options.payment_methods"
        :source-items="store.options.sources"
        :order-type-items="store.options.order_types"
        :saving="store.saving"
        :errors="formErrors"
        @submit="handleSubmit"
      />

      <OrderConsignmentStockCard
        :order-id="order.id"
        :order-status="order.status"
        :order-type="order.order_type"
      />
    </template>

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy đơn hàng được yêu cầu.
    </VAlert>
  </div>
</template>
