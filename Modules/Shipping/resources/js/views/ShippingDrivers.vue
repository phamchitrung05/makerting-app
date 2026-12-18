<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình quản lý danh mục Tài xế / Nhà xe & Phương thức vận chuyển (`ShippingDrivers`).
  =====================================================================
  Tuân thủ chuẩn Trang Admin Vuexy (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`):
  - Page Header chuẩn với nút `Làm mới` + `Thêm tài xế`.
  - Hàng 4 thẻ KPI tổng quan (`mb-6`).
  - VCard chứa 2 Tab (`Tài xế / Nhà xe` và `Phương thức vận chuyển`), đi qua `useShippingStore`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : Route `/admin/shipping/drivers/list`.
  - OUTPUT: Giao diện quản lý danh mục tài xế và phương thức vận chuyển.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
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
const driversTabRef = ref(null)
let loadController = null

const kpiCards = computed(() => {
  const drivers = store.drivers || []
  const methods = store.methods || []
  const activeDrivers = drivers.filter(d => d.is_active).length
  const inactiveDrivers = drivers.length - activeDrivers
  const activeMethods = methods.filter(m => m.is_active).length

  return [
    {
      key: 'total_drivers',
      label: 'Tổng tài xế / nhà xe',
      value: drivers.length,
      icon: 'tabler-id-badge-2',
      color: 'primary',
    },
    {
      key: 'active_drivers',
      label: 'Đang hoạt động',
      value: activeDrivers,
      icon: 'tabler-circle-check',
      color: 'success',
    },
    {
      key: 'inactive_drivers',
      label: 'Đang tạm ẩn',
      value: inactiveDrivers,
      icon: 'tabler-eye-off',
      color: 'secondary',
    },
    {
      key: 'active_methods',
      label: 'Phương thức đang bật',
      value: activeMethods,
      icon: 'tabler-truck',
      color: 'info',
    },
  ]
})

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
    if (!controller.signal.aborted && !isAbortError(error))
      snackbar.error(firstErrorMessage(error))
  } finally {
    if (loadController === controller)
      loading.value = false
  }
}

function handleCreateDriver() {
  activeTab.value = 'drivers'
  driversTabRef.value?.openCreate()
}

onMounted(loadDirectory)

onBeforeUnmount(() => {
  if (loadController)
    loadController.abort()
})
</script>

<template>
  <div>
    <!-- Page Header chuẩn Vuexy -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Tài xế &amp; Phương thức vận chuyển
        </h4>
        <div class="text-body-1">
          Quản lý hồ sơ tài xế, nhà xe / chành xe và cấu hình phương thức giao nhận dùng chung cho Đơn hàng &amp; Phiếu giao hàng
        </div>
      </div>

      <div class="d-flex gap-4 align-center flex-wrap">
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-refresh"
          :loading="loading"
          @click="loadDirectory"
        >
          Làm mới
        </VBtn>
        <VBtn
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="handleCreateDriver"
        >
          Thêm tài xế
        </VBtn>
      </div>
    </div>

    <!-- Hàng thẻ KPI tổng quan -->
    <VRow class="mb-6">
      <VCol
        v-for="card in kpiCards"
        :key="card.key"
        cols="12"
        sm="6"
        md="3"
      >
        <VCard>
          <VCardText class="d-flex align-center justify-space-between">
            <div>
              <div class="text-body-2 text-medium-emphasis">
                {{ card.label }}
              </div>
              <div class="text-h5 font-weight-medium mt-1">
                {{ card.value }}
              </div>
            </div>
            <VAvatar
              :color="card.color"
              variant="tonal"
              rounded
              size="42"
            >
              <VIcon :icon="card.icon" />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Card Tab nội dung -->
    <VCard>
      <VTabs
        v-model="activeTab"
        color="primary"
      >
        <VTab value="drivers">
          <VIcon
            icon="tabler-id-badge-2"
            size="18"
            class="me-2"
          />
          Tài xế / Nhà xe
          <VChip
            size="small"
            color="primary"
            variant="tonal"
            label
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
            size="small"
            color="info"
            variant="tonal"
            label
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
          class="disable-tab-transition"
          :touch="false"
        >
          <VWindowItem
            value="drivers"
            eager
          >
            <ShippingDriversDirectoryTab
              ref="driversTabRef"
              :show-create-button="false"
            />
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
