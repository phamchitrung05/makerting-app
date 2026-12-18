<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog quản lý danh mục Phương thức vận chuyển & Tài xế (`ShippingDirectoryDialog`).
  =====================================================================
  Dùng `AppDialogLayout` chuẩn 3 vùng (`#footer` bọc `VCardActions`), tái sử dụng
  `ShippingMethodsDirectoryTab` và `ShippingDriversDirectoryTab`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : model `isOpen`.
  - OUTPUT: Nạp dữ liệu mới nhất khi mở và đồng bộ cache `useShippingStore`.
  =====================================================================
-->
<script setup>
import { onBeforeUnmount, shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage, isAbortError } from '@/utils/api'
import { useShippingStore } from '../../stores/shipping'
import ShippingDriversDirectoryTab from '../tabs/ShippingDriversDirectoryTab.vue'
import ShippingMethodsDirectoryTab from '../tabs/ShippingMethodsDirectoryTab.vue'

defineOptions({ name: 'ShippingDirectoryDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useShippingStore()

const activeTab = shallowRef('drivers')
const loading = shallowRef(false)
let controller = null

async function loadDirectory() {
  if (controller)
    controller.abort()

  const active = new AbortController()

  controller = active
  loading.value = true

  try {
    await Promise.all([
      store.fetchMethods({}, { signal: active.signal }),
      store.fetchDrivers({}, { signal: active.signal }),
    ])
  } catch (error) {
    if (!active.signal.aborted && !isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (controller === active)
      loading.value = false
  }
}

function requestClose() {
  isOpen.value = false
}

watch(isOpen, open => {
  if (open)
    loadDirectory()
})

onBeforeUnmount(() => {
  if (controller)
    controller.abort()
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="1080"
    scrollable
  >
    <AppDialogLayout
      title="Danh mục Phương thức Vận chuyển & Tài xế"
      subtitle="Quản lý danh sách dùng chung cho Đơn hàng và các đợt Xuất kho / Giao hàng"
      @close="requestClose"
    >
      <VCardText>
        <VTabs
          v-model="activeTab"
          color="primary"
          class="mb-4"
        >
          <VTab value="drivers">
            <VIcon
              icon="tabler-id-badge-2"
              size="18"
              class="me-2"
            />
            Tài xế / Nhà xe
          </VTab>
          <VTab value="methods">
            <VIcon
              icon="tabler-truck"
              size="18"
              class="me-2"
            />
            Phương thức vận chuyển
          </VTab>
        </VTabs>

        <VProgressLinear
          v-if="loading"
          indeterminate
          color="primary"
          height="2"
          class="mb-4"
        />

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

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            @click="requestClose"
          >
            Đóng
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
