<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog quản lý danh mục Phương thức vận chuyển & Tài xế (`ShippingDirectoryDialog`).
  =====================================================================

  Dùng `AppDialogLayout` chuẩn 3 vùng có chiều cao cố định, chứa 2 tab:
  1) Phương thức vận chuyển (`ShippingMethodsDirectoryTab`)
  2) Tài xế / Nhà xe (`ShippingDriversDirectoryTab`)

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`.
  - OUTPUT: Nạp dữ liệu mới nhất khi mở và đồng bộ cache `useShippingStore`.
  =====================================================================
-->
<script setup>
import { shallowRef, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useShippingStore } from '../../stores/shipping'
import ShippingDriversDirectoryTab from '../tabs/ShippingDriversDirectoryTab.vue'
import ShippingMethodsDirectoryTab from '../tabs/ShippingMethodsDirectoryTab.vue'

defineOptions({ name: 'ShippingDirectoryDialog' })

const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useShippingStore()

const activeTab = shallowRef('methods')
const loading = shallowRef(false)

async function loadDirectory() {
  loading.value = true
  try {
    await Promise.all([
      store.fetchMethods(),
      store.fetchDrivers(),
    ])
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    loading.value = false
  }
}

watch(isOpen, open => {
  if (open) {
    activeTab.value = 'methods'
    loadDirectory()
  }
})
</script>

<template>
  <VDialog
    v-model="isOpen"
    width="min(1080px, 94vw)"
    max-width="1080"
    height="min(740px, 88dvh)"
    max-height="88dvh"
  >
    <AppDialogLayout
      title="Danh mục Phương thức Vận chuyển & Tài xế"
      subtitle="Quản lý danh sách dùng chung cho Đơn hàng và các đợt Xuất kho / Giao hàng"
      height="100%"
      :body-scroll="true"
      @close="isOpen = false"
    >
      <div class="px-6 pt-3">
        <VTabs
          v-model="activeTab"
          color="primary"
        >
          <VTab value="methods">
            <VIcon
              icon="tabler-truck"
              size="18"
              class="me-2"
            />
            Phương thức vận chuyển
          </VTab>
          <VTab value="drivers">
            <VIcon
              icon="tabler-id-badge-2"
              size="18"
              class="me-2"
            />
            Tài xế / Nhà xe
          </VTab>
        </VTabs>
      </div>

      <VDivider />

      <VCardText>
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
            value="methods"
            eager
          >
            <ShippingMethodsDirectoryTab />
          </VWindowItem>

          <VWindowItem
            value="drivers"
            eager
          >
            <ShippingDriversDirectoryTab />
          </VWindowItem>
        </VWindow>
      </VCardText>

      <template #footer>
        <VBtn
          variant="tonal"
          color="secondary"
          @click="isOpen = false"
        >
          Đóng
        </VBtn>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
