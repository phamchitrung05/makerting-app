<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Tạo mới đơn hàng (`OrderCreate`).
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

async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const created = await store.createOrder(payload)

    snackbar.success(`Đã tạo đơn hàng ${created.order_code}`)
    router.push({ name: 'admin-order-orders-edit-id', params: { id: created.id } })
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
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />
  </div>
</template>
