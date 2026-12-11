<!--
  =====================================================================
  CHỨC NĂNG FILE: Giao diện Chỉnh sửa thông tin sản phẩm.
  =====================================================================

  Nạp chi tiết sản phẩm theo `productId` từ route params và hiển thị
  `ProductForm` ở chế độ `edit`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - loadDetail(): tải chi tiết sản phẩm qua API (hỗ trợ AbortController).
  - handleSubmit(payload): gọi `store.updateProduct` và cập nhật dữ liệu cục bộ.
  - triggerSave(): kích hoạt submit của `ProductForm` từ Page Header.
  - goBack(): quay lại trang danh sách sản phẩm.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `productId`.
  - OUTPUT: Cập nhật thông tin sản phẩm qua API và phản hồi snackbar.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useSnackbar } from '@/composables/useSnackbar'
import { fieldErrors, firstErrorMessage, isAbortError } from '@/utils/api'
import ProductForm from '../components/ProductForm.vue'
import { useProductStore } from '../stores/product'

const props = defineProps({
  productId: { type: [Number, String], required: true },
})

const router = useRouter()
const snackbar = useSnackbar()
const store = useProductStore()

const formCompRef = ref(null)
const product = ref(null)
const loading = shallowRef(true)
const formErrors = ref({})

let detailController = null

/**
 * CHỨC NĂNG: Tải chi tiết sản phẩm theo `props.productId`.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function loadDetail() {
  if (detailController)
    detailController.abort()

  const controller = new AbortController()

  detailController = controller
  loading.value = true

  try {
    product.value = await store.fetchProduct(props.productId, { signal: controller.signal })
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
 * CHỨC NĂNG: Gửi payload cập nhật sản phẩm lên API.
 * INPUT: payload (Object). OUTPUT: Promise<void>.
 */
async function handleSubmit(payload) {
  formErrors.value = {}
  try {
    const updated = await store.updateProduct(props.productId, payload)

    product.value = { ...product.value, ...updated }
    snackbar.success('Đã cập nhật thông tin sản phẩm')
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
 * CHỨC NĂNG: Quay lại trang danh sách sản phẩm.
 * INPUT: không. OUTPUT: void.
 */
function goBack() {
  router.push({ name: 'admin-product-products-list' })
}

onMounted(() => {
  store.fetchOptions().catch(() => null)
})

watch(
  () => props.productId,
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
        <h4 class="text-h4 font-weight-medium">
          {{ product ? `Chỉnh sửa: ${product.name}` : 'Chỉnh sửa sản phẩm' }}
        </h4>
        <div class="text-body-1">
          {{ product ? `ID #${product.id}${product.sku ? ` • SKU: ${product.sku}` : ''}` : 'Đang tải thông tin sản phẩm...' }}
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
          :disabled="loading || !product"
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

    <ProductForm
      v-else-if="product"
      ref="formCompRef"
      mode="edit"
      :initial-data="product"
      :status-items="store.options.statuses"
      :saving="store.saving"
      :errors="formErrors"
      @submit="handleSubmit"
    />

    <VAlert
      v-else
      type="warning"
      variant="tonal"
    >
      Không tìm thấy sản phẩm được yêu cầu.
    </VAlert>
  </div>
</template>
