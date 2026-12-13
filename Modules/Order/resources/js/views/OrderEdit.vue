<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Chỉnh sửa & Chi tiết đơn hàng (`OrderEdit`).
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage, isAbortError } from '@/utils/api'
import OrderForm from '../components/OrderForm.vue'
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

    <OrderForm
      v-else-if="order"
      ref="formCompRef"
      mode="edit"
      :initial-data="order"
      :status-items="store.options.statuses"
      :payment-status-items="store.options.payment_statuses"
      :payment-method-items="store.options.payment_methods"
      :source-items="store.options.sources"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy đơn hàng được yêu cầu.
    </VAlert>
  </div>
</template>
