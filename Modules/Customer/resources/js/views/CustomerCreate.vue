<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Tạo mới hồ sơ khách hàng.
  =====================================================================

  Triển khai bố cục chuẩn Vuexy 2 cột (8 / 4) với toàn bộ trường nối API:
  - Cột chính (`md="8"`): `CustomerInfoCard` (`Tên khách hàng`, `Số điện thoại`,
  `Địa chỉ`, `Ghi chú`).
  - Cột phụ (`md="4"`): `CustomerCreateSidebar` (`Trạng thái khách hàng`,
  `Lịch sử đơn hàng gần nhất` readonly, `Ảnh đại diện` upload lên Media API
  và gắn slot đa hình `'customer.avatar'`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - isBusy: computed kết hợp trạng thái upload avatar và `store.saving`.
  - buildApiPayload(avatarMediaId): chuẩn hóa payload snake_case gửi lên API Laravel.
  - submitCreateCustomer(): validate VForm, upload avatar nếu có file chờ,
  gọi `store.createCustomer` và chuyển sang trang Edit.
  - goBack(): quay lại trang danh sách khách hàng.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : form state, `customerApi.uploadAvatar`, `useCustomerStore`.
  - OUTPUT: tạo bản ghi Customer + gán avatar slot trên Backend & chuyển trang Edit.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useSiteDateFormat } from '@/composables/useSiteDateFormat'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import CustomerCreateSidebar from '../components/CustomerCreateSidebar.vue'
import CustomerInfoCard from '../components/CustomerInfoCard.vue'
import { createDefaultCustomerForm } from '../data/customerStaticData'
import { customerApi } from '../services/customerApi'
import { useCustomerStore } from '../stores/customer'

const router = useRouter()
const snackbar = useSnackbar()
const store = useCustomerStore()
const { ensureSiteDateFormat, toIsoDate } = useSiteDateFormat()

const formRef = ref(null)
const formErrors = ref({})
const pendingAvatarFile = ref(null)
const uploadingAvatar = ref(false)

const customerForm = reactive(createDefaultCustomerForm())

const isBusy = computed(() => uploadingAvatar.value || store.saving)

/**
 * CHỨC NĂNG: Chuẩn hóa dữ liệu biểu mẫu thành payload gửi API tạo khách hàng.
 * INPUT: avatarMediaId (number|null). OUTPUT: Object.
 */
function buildApiPayload(avatarMediaId) {
  return {
    name: String(customerForm.name || '').trim(),
    brand_name: String(customerForm.brand_name || '').trim() || null,
    phone: String(customerForm.phone || '').trim() || null,
    address: String(customerForm.address || '').trim() || null,
    note: String(customerForm.note || '').trim() || null,
    is_active: Boolean(customerForm.is_active),
    last_order: toIsoDate(customerForm.last_order),
    avatar_media_id: avatarMediaId || null,
  }
}

onMounted(() => {
  ensureSiteDateFormat()
})

/**
 * CHỨC NĂNG: Validate VForm, upload avatar (nếu người dùng chọn tệp từ máy),
 * gửi API tạo khách hàng và điều hướng sang trang Edit.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function submitCreateCustomer() {
  const result = await formRef.value?.validate()
  if (result && !result.valid)
    return

  formErrors.value = {}
  let avatarMediaId = customerForm.avatar_media_id ? Number(customerForm.avatar_media_id) : null

  try {
    if (pendingAvatarFile.value) {
      uploadingAvatar.value = true

      const uploaded = await customerApi.uploadAvatar(pendingAvatarFile.value, customerForm.name)

      avatarMediaId = uploaded?.id ? Number(uploaded.id) : null
      customerForm.avatar_media_id = avatarMediaId
      customerForm.avatar_url = uploaded?.conversions?.thumb || uploaded?.url || ''
      pendingAvatarFile.value = null
      uploadingAvatar.value = false
    }

    const created = await store.createCustomer(buildApiPayload(avatarMediaId))

    snackbar.success('Đã tạo khách hàng mới')
    router.push({ name: 'admin-customer-customers-edit-id', params: { id: created.id } })
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  } finally {
    uploadingAvatar.value = false
  }
}

/**
 * CHỨC NĂNG: Quay lại trang danh sách khách hàng.
 * INPUT: không. OUTPUT: void.
 */
function goBack() {
  router.push({ name: 'admin-customer-customers-list' })
}
</script>

<template>
  <div>
    <!-- Page Header chuẩn Vuexy (Section 3.1 & 3.5a) -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <div class="d-flex align-center gap-2 text-caption text-medium-emphasis mb-1">
          <VIcon
            icon="tabler-users"
            size="14"
          />
          <span
            class="text-primary cursor-pointer"
            @click="goBack"
          >
            Khách hàng
          </span>
          <VIcon
            icon="tabler-chevron-right"
            size="14"
          />
          <span class="text-high-emphasis font-weight-medium">Thêm khách hàng mới</span>
        </div>

        <h4 class="text-h4 font-weight-medium">
          Thêm khách hàng mới
        </h4>
        <div class="text-body-1">
          Nhập thông tin liên hệ, địa chỉ, ghi chú, trạng thái và ảnh đại diện của khách hàng
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="isBusy"
          @click="goBack"
        >
          Hủy bỏ
        </VBtn>
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="isBusy"
          @click="submitCreateCustomer"
        >
          Lưu khách hàng
        </VBtn>
      </div>
    </div>

    <!-- Bố cục 2 cột chuẩn 8 / 4 (Section 3.2) -->
    <VForm
      ref="formRef"
      @submit.prevent="submitCreateCustomer"
    >
      <VRow>
        <VCol
          cols="12"
          md="8"
        >
          <CustomerInfoCard
            v-model:form="customerForm"
            :errors="formErrors"
          />
        </VCol>

        <VCol
          cols="12"
          md="4"
        >
          <CustomerCreateSidebar
            v-model:form="customerForm"
            v-model:pending-file="pendingAvatarFile"
            :errors="formErrors"
            :disabled="isBusy"
          />
        </VCol>
      </VRow>
    </VForm>
  </div>
</template>
