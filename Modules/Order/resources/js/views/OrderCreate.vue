<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Tạo mới đơn hàng (`OrderCreate`).
  =====================================================================

  Hiển thị Page Header chuẩn Vuexy, bao bọc `OrderForm` ở chế độ `create` và
  điều hướng về danh sách đơn hàng sau khi tạo thành công.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - handleSubmit(payload): gọi `store.createOrder` và xử lý lỗi 422.
  - triggerSave(): kích hoạt validate & submit của `OrderForm`.
  - goBack(): quay về trang danh sách đơn hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Pinia `useOrderStore` (`options`, `saving`).
  - OUTPUT: Tạo đơn hàng mới qua API và chuyển về route `admin-order-orders-list`.
  =====================================================================
-->
<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import OrderForm from '../components/OrderForm.vue'
import { useOrderStore } from '../stores/order'

const router = useRouter()
const snackbar = useSnackbar()
const store = useOrderStore()

const formCompRef = ref(null)
const formErrors = ref({})

/**
 * CHỨC NĂNG: Gửi payload tạo mới đơn hàng và quay về danh sách khi thành công.
 * INPUT: payload (Object). OUTPUT: Promise<void>. SIDE EFFECT: Gọi POST API, hiển thị thông báo và điều hướng.
 */
async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const created = await store.createOrder(payload)

    snackbar.success(`Đã tạo đơn hàng ${created.order_code}`)
    router.push({ name: 'admin-order-orders-list' })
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
</script>

<template>
  <div>
    <!-- Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Tạo đơn hàng mới
        </h4>
        <div class="text-body-1">
          Chọn khách hàng, thêm sản phẩm đặt hàng, quy cách in ấn và cấu hình thanh toán
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="store.saving"
          @click="goBack"
        >
          Hủy bỏ
        </VBtn>
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving"
          @click="triggerSave"
        >
          Lưu đơn hàng
        </VBtn>
      </div>
    </div>

    <OrderForm
      ref="formCompRef"
      mode="create"
      :status-items="store.options.statuses"
      :payment-status-items="store.options.payment_statuses"
      :payment-method-items="store.options.payment_methods"
      :source-items="store.options.sources"
      :order-type-items="store.options.order_types"
      :product-services="store.options.product_services"
      :shipping-method-items="store.options.shipping_methods"
      :shipping-driver-items="store.options.shipping_drivers"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />
  </div>
</template>
