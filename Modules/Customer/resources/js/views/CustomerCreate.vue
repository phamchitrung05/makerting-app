<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện tạo mới hồ sơ khách hàng CRM.
  =====================================================================

  Hiển thị Page Header chuẩn Vuexy và nhúng `CustomerForm` ở chế độ `create`.
  Sau khi lưu thành công, điều hướng tới trang chỉnh sửa/chi tiết khách hàng vừa tạo.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - handleSubmit(payload): gọi `store.createCustomer` và chuyển hướng.
  - triggerSave(): kích hoạt submit của `CustomerForm` từ nút Header.
  - goBack(): quay về danh sách khách hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/customer/customers/create`.
  - OUTPUT: Tạo mới bản ghi Customer và điều hướng sang trang chỉnh sửa.
  =====================================================================
-->
<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import CustomerForm from '../components/CustomerForm.vue'
import { useCustomerStore } from '../stores/customer'

const router = useRouter()
const snackbar = useSnackbar()
const store = useCustomerStore()

const formCompRef = ref(null)
const formErrors = ref({})

/**
 * CHỨC NĂNG: Gửi payload tạo mới khách hàng lên API và xử lý lỗi 422 nếu có.
 * INPUT: payload (Object). OUTPUT: Promise<void>.
 */
async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const created = await store.createCustomer(payload)

    snackbar.success('Đã tạo hồ sơ khách hàng mới')
    router.push({ name: 'admin-customer-customers-edit-id', params: { id: created.id } })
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

onMounted(async () => {
  try {
    await store.fetchOptions()
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
})
</script>

<template>
  <div>
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Thêm khách hàng mới
        </h4>
        <div class="text-body-1">
          Tạo hồ sơ khách hàng cá nhân hoặc doanh nghiệp mới vào hệ thống CRM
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
          Lưu khách hàng
        </VBtn>
      </div>
    </div>

    <CustomerForm
      ref="formCompRef"
      mode="create"
      :options="store.options || {}"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />
  </div>
</template>
