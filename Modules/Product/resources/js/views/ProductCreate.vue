<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Tạo mới sản phẩm.
  =====================================================================

  Hiển thị Page Header chuẩn Vuexy (Hủy bỏ / Lưu sản phẩm) và ghép `ProductForm`
  ở chế độ `create` theo bố cục 2 cột (8 / 4).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - handleSubmit(payload): gọi `store.createProduct` và điều hướng sang trang Edit.
  - triggerSave(): kích hoạt validate & submit của `ProductForm` từ Page Header.
  - goBack(): quay về trang danh sách sản phẩm.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Pinia store `useProductStore`.
  - OUTPUT: Tạo mới bản ghi `Product` qua API và chuyển trang Edit.
  =====================================================================
-->
<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage } from '@/utils/api'
import ProductForm from '../components/ProductForm.vue'
import { useProductStore } from '../stores/product'

const router = useRouter()
const snackbar = useSnackbar()
const store = useProductStore()

const formCompRef = ref(null)
const formErrors = ref({})

/**
 * CHỨC NĂNG: Gửi payload tạo mới sản phẩm lên API và chuyển sang màn hình Edit.
 * INPUT: payload (Object). OUTPUT: Promise<void>.
 */
async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const created = await store.createProduct(payload)

    snackbar.success('Đã tạo sản phẩm mới')
    router.push({ name: 'admin-product-products-edit-id', params: { id: created.id } })
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}

/**
 * CHỨC NĂNG: Kích hoạt submit từ nút Lưu sản phẩm trên Page Header.
 * INPUT: không. OUTPUT: void.
 */
function triggerSave() {
  formCompRef.value?.submit()
}

/**
 * CHỨC NĂNG: Quay lại trang danh sách sản phẩm.
 * INPUT: không. OUTPUT: void.
 */
function goBack() {
  router.push({ name: 'admin-product-products-list' })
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
          Thêm sản phẩm mới
        </h4>
        <div class="text-body-1">
          Nhập thông tin giới thiệu, giá bán, biến thể, hình ảnh và thẻ SEO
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
          Lưu sản phẩm
        </VBtn>
      </div>
    </div>

    <ProductForm
      ref="formCompRef"
      mode="create"
      :status-items="store.options.statuses"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />
  </div>
</template>
