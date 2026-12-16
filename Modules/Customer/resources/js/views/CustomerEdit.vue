<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chỉnh sửa thông tin khách hàng.
  =====================================================================

  Nạp chi tiết khách hàng theo `customerId` từ route params và hiển thị
  `CustomerForm` ở chế độ `edit`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadDetail(): nạp chi tiết khách hàng từ API.
  - handleSubmit(payload): gọi `store.updateCustomer` và cập nhật lại state.
  - triggerSave(): kích hoạt submit của `CustomerForm` từ Page Header.
  - goBack(): quay về danh sách khách hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `customerId`.
  - OUTPUT: Cập nhật khách hàng qua API và phản hồi snackbar.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage, isAbortError } from '@/utils/api'
import CustomerConsignmentStockCard from '@modules/CustomerStock/resources/js/components/CustomerConsignmentStockCard.vue'
import PaymentHistoryCard from '@modules/Payment/resources/js/components/PaymentHistoryCard.vue'
import ShippingHistoryCard from '@modules/Shipping/resources/js/components/ShippingHistoryCard.vue'
import CustomerForm from '../components/CustomerForm.vue'
import CustomerOrdersCard from '../components/CustomerOrdersCard.vue'
import { useCustomerStore } from '../stores/customer'

const props = defineProps({
  customerId: { type: [Number, String], required: true },
})

const router = useRouter()
const snackbar = useSnackbar()
const store = useCustomerStore()

const formCompRef = ref(null)
const customer = ref(null)
const loading = shallowRef(true)
const formErrors = ref({})

let detailController = null

/**
 * CHỨC NĂNG: Tải chi tiết hồ sơ khách hàng theo `props.customerId`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function loadDetail() {
  if (detailController)
    detailController.abort()

  const controller = new AbortController()

  detailController = controller
  loading.value = true

  try {
    customer.value = await store.fetchCustomer(props.customerId, { signal: controller.signal })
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
 * CHỨC NĂNG: Gửi payload cập nhật hồ sơ khách hàng lên API.
 * INPUT: payload (Object). OUTPUT: Promise<void>.
 */
async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const updated = await store.updateCustomer(props.customerId, payload)

    customer.value = { ...customer.value, ...updated }
    snackbar.success('Đã cập nhật thông tin khách hàng')
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}

/**
 * CHỨC NĂNG: Kích hoạt submit từ nút Lưu trên Page Header.
 * INPUT: không. OUTPUT: void.
 */
function triggerSave() {
  formCompRef.value?.submit()
}

/**
 * CHỨC NĂNG: Quay lại trang danh sách khách hàng.
 * INPUT: không. OUTPUT: void.
 */
function goBack() {
  router.push({ name: 'admin-customer-customers-list' })
}

watch(
  () => props.customerId,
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
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          {{ customer ? `Chỉnh sửa: ${customer.name}` : 'Chỉnh sửa khách hàng' }}
        </h4>
        <div class="text-body-1">
          {{ customer ? `ID #${customer.id}${customer.phone ? ` • ${customer.phone}` : ''}` : 'Đang tải thông tin khách hàng...' }}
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
          :disabled="loading || !customer"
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

    <template v-else-if="customer">
      <CustomerForm
        ref="formCompRef"
        mode="edit"
        :initial-data="customer"
        :saving="store.saving"
        :errors="formErrors"
        @submit="handleSubmit"
      />

      <CustomerOrdersCard
        :customer-id="customer.id"
        :orders="customer.orders || []"
        :orders-count="customer.orders_count || 0"
        :total-spent="customer.total_spent || 0"
      />

      <CustomerConsignmentStockCard :customer-id="customer.id" />

      <ShippingHistoryCard
        :customer-id="customer.id"
        :can-create="false"
        title="Lịch sử các đợt giao hàng của khách"
        subtitle="Danh sách toàn bộ phiếu xuất từ Kho ký gửi và giao đơn hàng cho khách này"
      />

      <PaymentHistoryCard
        :customer-id="customer.id"
        :can-create="false"
        title="Lịch sử thanh toán & Công nợ của khách"
        subtitle="Toàn bộ giao dịch đặt cọc, thu nhiều đợt và hoàn tiền của khách hàng này"
      />
    </template>

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy khách hàng được yêu cầu.
    </VAlert>
  </div>
</template>
