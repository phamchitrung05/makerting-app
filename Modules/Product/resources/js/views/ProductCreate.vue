<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Tạo mới sản phẩm.
  =====================================================================

  Hiển thị Page Header chuẩn Vuexy (Hủy bỏ / Lưu & thêm tiếp / Lưu sản phẩm)
  và ghép `ProductForm` ở chế độ `create` theo bố cục 2 cột (8 / 4).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - handleSubmit(payload): gọi `store.createProduct`, reset form nếu chọn "Lưu & thêm tiếp" hoặc chuyển trang Edit.
  - triggerSave(intent): kích hoạt validate & submit của `ProductForm` theo nút người dùng bấm.
  - goBack(): quay về trang danh sách sản phẩm.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Pinia store `useProductStore`.
  - OUTPUT: Tạo mới bản ghi `Product`, ở lại tạo tiếp hoặc chuyển trang Edit.
  =====================================================================
-->
<script setup>
import { onMounted, ref, shallowRef } from 'vue'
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
const submitIntent = shallowRef('save')

/**
 * CHỨC NĂNG: Gửi payload tạo mới sản phẩm lên API; nếu chọn "Lưu & thêm tiếp"
 * thì giữ nguyên trang Create và reset form, ngược lại chuyển sang màn hình Edit.
 * INPUT: payload (Object). OUTPUT: Promise<void>.
 */
async function handleSubmit(payload) {
  formErrors.value = {}

  const intent = submitIntent.value

  try {
    const created = await store.createProduct(payload)

    if (intent === 'save_and_new') {
      const label = created?.name || payload?.name || 'sản phẩm'

      snackbar.success(`Đã tạo "${label}" — sẵn sàng nhập sản phẩm tiếp theo`)
      await formCompRef.value?.reset()
      window.scrollTo({ top: 0, behavior: 'smooth' })

      return
    }

    snackbar.success('Đã tạo sản phẩm mới')
    router.push({ name: 'admin-product-edit-id', params: { id: created.id } })
  } catch (error) {
    formErrors.value = fieldErrors(error)
    snackbar.error(firstErrorMessage(error))
  }
}

/**
 * CHỨC NĂNG: Kích hoạt validate & submit của `ProductForm` từ Page Header.
 * INPUT: intent ('save' | 'save_and_new'). OUTPUT: void.
 */
function triggerSave(intent = 'save') {
  submitIntent.value = intent
  formCompRef.value?.submit()
}

/**
 * CHỨC NĂNG: Quay lại trang danh sách sản phẩm.
 * INPUT: không. OUTPUT: void.
 */
function goBack() {
  router.push({ name: 'admin-product-list' })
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

      <div class="d-flex gap-3 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="store.saving"
          @click="goBack"
        >
          Hủy bỏ
        </VBtn>
        <VBtn
          variant="tonal"
          color="primary"
          prepend-icon="tabler-plus"
          :loading="store.saving && submitIntent === 'save_and_new'"
          :disabled="store.saving && submitIntent !== 'save_and_new'"
          @click="triggerSave('save_and_new')"
        >
          Lưu &amp; thêm tiếp
        </VBtn>
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-device-floppy"
          :loading="store.saving && submitIntent === 'save'"
          :disabled="store.saving && submitIntent !== 'save'"
          @click="triggerSave('save')"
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
