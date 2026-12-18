<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab quản lý danh mục Tài xế / Nhà xe (`ShippingDriversDirectoryTab`).
  =====================================================================
  Hỗ trợ tìm theo tên / SĐT / biển số, lọc theo phương thức & trạng thái,
  tạo mới / sửa qua `ShippingDriverEditorDialog`, bật tắt hiển thị và xác nhận
  xóa mềm qua `AppDialogLayout`.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : Danh sách `store.drivers`, `store.methods` và prop `showCreateButton`.
  - OUTPUT: Đồng bộ CRUD tài xế qua `useShippingStore`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { SHIPPING_DRIVER_HEADERS } from '../../data/shippingStaticData'
import { useShippingStore } from '../../stores/shipping'
import ShippingDriverEditorDialog from '../dialogs/ShippingDriverEditorDialog.vue'

defineOptions({ name: 'ShippingDriversDirectoryTab' })

const props = defineProps({
  showCreateButton: { type: Boolean, default: true },
})

const snackbar = useSnackbar()
const store = useShippingStore()

const searchKeyword = shallowRef('')
const methodFilter = shallowRef('all')
const activeFilter = shallowRef('all')

const editorDialog = shallowRef(false)
const targetDriver = ref(null)

const deleteDialog = shallowRef(false)
const deleteTarget = ref(null)
const deleting = shallowRef(false)

const methodFilterItems = computed(() => [
  { title: 'Tất cả phương thức', value: 'all' },
  ...(store.methods || []).map(item => ({
    title: item.name,
    value: Number(item.id),
  })),
])

const activeFilterItems = [
  { title: 'Tất cả trạng thái', value: 'all' },
  { title: 'Đang hoạt động', value: 'active' },
  { title: 'Đang tạm ẩn', value: 'inactive' },
]

const filteredDrivers = computed(() => {
  const clean = searchKeyword.value.trim().toLowerCase()

  return (store.drivers || []).filter(driver => {
    if (methodFilter.value !== 'all' && Number(driver.shipping_method_id || 0) !== Number(methodFilter.value))
      return false

    if (activeFilter.value === 'active' && !driver.is_active)
      return false
    if (activeFilter.value === 'inactive' && driver.is_active)
      return false

    if (!clean)
      return true

    return `${driver.name || ''} ${driver.phone || ''} ${driver.vehicle_plate || ''} ${driver.vehicle_type || ''} ${driver.note || ''}`
      .toLowerCase()
      .includes(clean)
  })
})

function openCreate() {
  targetDriver.value = null
  editorDialog.value = true
}

function openEdit(item) {
  targetDriver.value = item
  editorDialog.value = true
}

function openDeleteConfirm(item) {
  deleteTarget.value = item
  deleteDialog.value = true
}

function requestDeleteClose() {
  if (!deleting.value)
    deleteDialog.value = false
}

function resetFilters() {
  searchKeyword.value = ''
  methodFilter.value = 'all'
  activeFilter.value = 'all'
}

async function toggleActive(item) {
  try {
    await store.updateDriver(item.id, { is_active: !item.is_active })
    snackbar.success(!item.is_active ? `Đã kích hoạt "${item.name}"` : `Đã tạm ẩn "${item.name}"`)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}

async function confirmDelete() {
  if (!deleteTarget.value?.id)
    return

  deleting.value = true
  try {
    const name = deleteTarget.value.name

    await store.deleteDriver(deleteTarget.value.id)
    snackbar.success(`Đã xóa tài xế "${name}"`)
    deleteDialog.value = false
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    deleting.value = false
  }
}

defineExpose({ openCreate })
</script>

<template>
  <div>
    <!-- Thanh tìm kiếm & bộ lọc -->
    <VRow class="align-end mb-4">
      <VCol
        cols="12"
        md="5"
      >
        <AppTextField
          v-model="searchKeyword"
          label="Tìm kiếm tài xế / nhà xe"
          placeholder="Tên tài xế, số điện thoại hoặc biển số..."
          prepend-inner-icon="tabler-search"
          clearable
        />
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="3"
      >
        <AppSelect
          v-model="methodFilter"
          label="Phương thức gắn"
          :items="methodFilterItems"
        />
      </VCol>

      <VCol
        cols="12"
        sm="6"
        md="2"
      >
        <AppSelect
          v-model="activeFilter"
          label="Trạng thái"
          :items="activeFilterItems"
        />
      </VCol>

      <VCol
        cols="12"
        md="2"
        class="d-flex justify-end gap-2"
      >
        <IconBtn
          color="secondary"
          @click="resetFilters"
        >
          <VIcon icon="tabler-refresh" />
          <VTooltip
            activator="parent"
            location="top"
          >
            Đặt lại bộ lọc
          </VTooltip>
        </IconBtn>

        <VBtn
          v-if="props.showCreateButton"
          variant="flat"
          color="primary"
          prepend-icon="tabler-plus"
          @click="openCreate"
        >
          Thêm tài xế
        </VBtn>
      </VCol>
    </VRow>

    <!-- Bảng dữ liệu chuẩn Vuexy -->
    <VDataTable
      :headers="SHIPPING_DRIVER_HEADERS"
      :items="filteredDrivers"
      :items-per-page="15"
      class="text-no-wrap"
    >
      <template #item.name="{ item }">
        <div class="d-flex align-center gap-3 py-2">
          <VAvatar
            color="primary"
            variant="tonal"
            rounded
            size="36"
          >
            <VIcon
              icon="tabler-id-badge-2"
              size="18"
            />
          </VAvatar>

          <div>
            <div class="text-body-1 font-weight-medium text-high-emphasis">
              {{ item.name }}
            </div>
            <div
              v-if="item.note"
              class="text-caption text-medium-emphasis"
            >
              {{ item.note }}
            </div>
          </div>
        </div>
      </template>

      <template #item.phone="{ item }">
        <span class="font-weight-medium text-high-emphasis">
          {{ item.phone }}
        </span>
      </template>

      <template #item.vehicle_plate="{ item }">
        <div v-if="item.vehicle_plate || item.vehicle_type">
          <VChip
            v-if="item.vehicle_plate"
            size="small"
            color="secondary"
            variant="tonal"
            label
            class="me-1"
          >
            {{ item.vehicle_plate }}
          </VChip>
          <span
            v-if="item.vehicle_type"
            class="text-body-2 text-medium-emphasis"
          >
            {{ item.vehicle_type }}
          </span>
        </div>
        <span
          v-else
          class="text-body-2 text-medium-emphasis"
        >
          —
        </span>
      </template>

      <template #item.shipping_method_name="{ item }">
        <VChip
          size="small"
          :color="item.shipping_method_name ? 'info' : 'secondary'"
          variant="tonal"
          label
        >
          {{ item.shipping_method_name || 'Dùng chung' }}
        </VChip>
      </template>

      <template #item.is_active="{ item }">
        <VSwitch
          :model-value="Boolean(item.is_active)"
          color="success"
          class="d-inline-flex"
          @update:model-value="toggleActive(item)"
        />
      </template>

      <template #item.actions="{ item }">
        <div class="d-flex justify-end gap-1">
          <IconBtn
            color="primary"
            @click="openEdit(item)"
          >
            <VIcon icon="tabler-edit" />
            <VTooltip
              activator="parent"
              location="top"
            >
              Chỉnh sửa hồ sơ
            </VTooltip>
          </IconBtn>

          <IconBtn
            color="error"
            @click="openDeleteConfirm(item)"
          >
            <VIcon icon="tabler-trash" />
            <VTooltip
              activator="parent"
              location="top"
            >
              Xóa tài xế
            </VTooltip>
          </IconBtn>
        </div>
      </template>

      <template #no-data>
        <div class="text-center py-8 text-medium-emphasis">
          Chưa có tài xế / nhà xe nào phù hợp.
        </div>
      </template>
    </VDataTable>

    <ShippingDriverEditorDialog
      v-model="editorDialog"
      :driver="targetDriver"
    />

    <!-- Dialog xác nhận xóa tài xế -->
    <VDialog
      v-model="deleteDialog"
      max-width="460"
      :persistent="deleting"
      @after-leave="deleteTarget = null"
    >
      <AppDialogLayout
        title="Xác nhận xóa tài xế"
        subtitle="Thao tác chỉ xóa khỏi danh bạ chọn mới; snapshot đơn hàng cũ vẫn giữ nguyên"
        :close-disabled="deleting"
        @close="requestDeleteClose"
      >
        <VCardText>
          <div class="text-body-1">
            Bạn có chắc muốn xóa tài xế <strong>{{ deleteTarget?.name }}</strong>
            <span v-if="deleteTarget?.phone"> ({{ deleteTarget.phone }})</span>?
          </div>
        </VCardText>

        <template #footer>
          <VCardActions class="justify-end">
            <VBtn
              variant="tonal"
              color="secondary"
              :disabled="deleting"
              @click="deleteDialog = false"
            >
              Hủy
            </VBtn>
            <VBtn
              variant="flat"
              color="error"
              prepend-icon="tabler-trash"
              :loading="deleting"
              @click="confirmDelete"
            >
              Xác nhận xóa
            </VBtn>
          </VCardActions>
        </template>
      </AppDialogLayout>
    </VDialog>
  </div>
</template>
