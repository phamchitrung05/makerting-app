<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện chỉnh sửa hồ sơ khách hàng & nhật ký chăm sóc.
  =====================================================================

  Nạp chi tiết khách hàng theo `customerId` từ route params, hiển thị
  `CustomerForm` ở chế độ `edit` và tích hợp `CustomerNotesPanel` ngay
  trong cột phụ/dưới để tiện ghi chú khi cập nhật hồ sơ.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadDetail(): nạp `options` và chi tiết khách hàng từ API.
  - handleSubmit(payload): gọi `store.updateCustomer` và cập nhật lại state.
  - triggerSave(): kích hoạt submit của `CustomerForm` từ Page Header.
  - goBack(): quay về danh sách khách hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `customerId`.
  - OUTPUT: Cập nhật hồ sơ khách hàng qua API và phản hồi snackbar.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import CustomerForm from '../components/CustomerForm.vue'
import CustomerNotesPanel from '../components/CustomerNotesPanel.vue'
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
 * CHỨC NĂNG: Tải options và chi tiết hồ sơ khách hàng theo `props.customerId`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function loadDetail() {
  if (detailController)
    detailController.abort()

  detailController = new AbortController()
  loading.value = true

  try {
    const [, detail] = await Promise.all([
      store.fetchOptions(),
      store.fetchCustomer(props.customerId, { signal: detailController.signal }),
    ])

    customer.value = detail
  } catch (error) {
    if (error?.name !== 'AbortError')
      snackbar.error(firstErrorMessage(error))
  } finally {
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
    snackbar.success('Đã cập nhật hồ sơ khách hàng')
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
          {{ customer ? `${customer.code} • ${customer.customer_type_label}` : 'Đang tải thông tin hồ sơ...' }}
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

    <CustomerForm
      v-else-if="customer"
      ref="formCompRef"
      mode="edit"
      :initial-data="customer"
      :options="store.options || {}"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    >
      <template #extra-left>
        <CustomerNotesPanel
          :customer-id="customer.id"
          :initial-notes="customer.customer_notes || []"
          :note-type-options="store.options?.note_types || []"
        />
      </template>
    </CustomerForm>

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy hồ sơ khách hàng được yêu cầu.
    </VAlert>
  </div>
</template>
