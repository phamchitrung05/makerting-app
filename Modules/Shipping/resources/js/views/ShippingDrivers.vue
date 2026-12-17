<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình quản lý danh mục Tài xế / Nhà xe & Phương thức vận chuyển (`ShippingDrivers`).
  =====================================================================

  Tái sử dụng `ShippingDriversDirectoryTab` và `ShippingMethodsDirectoryTab`
  từ `useShippingStore` để nhân viên tìm kiếm, chỉnh sửa hoặc ẩn
  tài xế / nhà xe và phương thức vận chuyển từ menu Sidebar `Tài xế`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/shipping/drivers/list`.
  - OUTPUT: Giao diện quản lý danh mục tài xế và phương thức vận chuyển.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, onMounted, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import ShippingDriversDirectoryTab from '../components/tabs/ShippingDriversDirectoryTab.vue'
import ShippingMethodsDirectoryTab from '../components/tabs/ShippingMethodsDirectoryTab.vue'
import { useShippingStore } from '../stores/shipping'

defineOptions({ name: 'ShippingDrivers' })

const snackbar = useSnackbar()
const store = useShippingStore()

const activeTab = shallowRef('drivers')
const loading = shallowRef(false)
let loadController = null

async function loadDirectory() {
  if (loadController)
    loadController.abort()

  const controller = new AbortController()

  loadController = controller
  loading.value = true

  try {
    await Promise.all([
      store.fetchOptions({ signal: controller.signal }),
      store.fetchDrivers({}, { signal: controller.signal }),
      store.fetchMethods({}, { signal: controller.signal }),
    ])
  } catch (error) {
    if (!isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (loadController === controller)
      loading.value = false
  }
}

onMounted(loadDirectory)

onBeforeUnmount(() => {
  if (loadController)
    loadController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Tài xế &amp; Phương thức vận chuyển
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Quản lý hồ sơ tài xế, nhà xe / chành xe và các phương thức giao nhận dùng chung cho Đơn hàng &amp; Phiếu giao hàng
        </div>
      </div>

      <div class="d-flex align-center gap-3">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="loading"
          @click="loadDirectory"
        >
          Làm mới
        </VBtn>
      </div>
    </div>

    <VCard>
      <VTabs
        v-model="activeTab"
        color="primary"
        class="px-4 pt-2"
      >
        <VTab value="drivers">
          <VIcon
            icon="tabler-id-badge-2"
            size="18"
            class="me-2"
          />
          Tài xế / Nhà xe
          <VChip
            size="x-small"
            color="primary"
            variant="tonal"
            class="ms-2"
          >
            {{ store.drivers.length }}
          </VChip>
        </VTab>

        <VTab value="methods">
          <VIcon
            icon="tabler-truck"
            size="18"
            class="me-2"
          />
          Phương thức vận chuyển
          <VChip
            size="x-small"
            color="info"
            variant="tonal"
            class="ms-2"
          >
            {{ store.methods.length }}
          </VChip>
        </VTab>
      </VTabs>

      <VDivider />

      <VProgressLinear
        v-if="loading"
        indeterminate
        color="primary"
        height="2"
      />

      <VCardText>
        <VWindow
          v-model="activeTab"
          :touch="false"
        >
          <VWindowItem
            value="drivers"
            eager
          >
            <ShippingDriversDirectoryTab />
          </VWindowItem>

          <VWindowItem
            value="methods"
            eager
          >
            <ShippingMethodsDirectoryTab />
          </VWindowItem>
        </VWindow>
      </VCardText>
    </VCard>
  </div>
</template>
