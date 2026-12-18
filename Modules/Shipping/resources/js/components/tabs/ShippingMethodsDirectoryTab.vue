<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab xem & cấu hình 4 Phương thức vận chuyển cố định (`ShippingMethodsDirectoryTab`).
  =====================================================================
  Hiển thị 4 phương thức nền (`express`, `local_courier`, `freight`, `pickup`)
  qua `VDataTable` và mở `ShippingMethodEditorDialog` khi chỉnh sửa.

  INPUT/OUTPUT CỦA COMPONENT:
  - INPUT : Danh sách `store.methods`.
  - OUTPUT: Cập nhật cấu hình phương thức qua `useShippingStore.updateMethod()`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { ref, shallowRef } from 'vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { SHIPPING_METHOD_HEADERS, formatShippingMoney } from '../../data/shippingStaticData'
import { useShippingStore } from '../../stores/shipping'
import ShippingMethodEditorDialog from '../dialogs/ShippingMethodEditorDialog.vue'

defineOptions({ name: 'ShippingMethodsDirectoryTab' })

const snackbar = useSnackbar()
const store = useShippingStore()

const editorDialog = shallowRef(false)
const targetMethod = ref(null)

function openEdit(item) {
  targetMethod.value = item
  editorDialog.value = true
}

async function toggleActive(item) {
  try {
    await store.updateMethod(item.id, { is_active: !item.is_active })
    snackbar.success(!item.is_active ? `Đã kích hoạt "${item.name}"` : `Đã tạm ẩn "${item.name}"`)
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  }
}
</script>

<template>
  <div>
    <VDataTable
      :headers="SHIPPING_METHOD_HEADERS"
      :items="store.methods"
      items-per-page="-1"
      hide-default-footer
      class="text-no-wrap"
    >
      <template #item.name="{ item }">
        <div class="d-flex align-center gap-2 py-2">
          <VAvatar
            :color="item.color || 'primary'"
            variant="tonal"
            rounded
            size="34"
          >
            <VIcon
              :icon="item.icon || 'tabler-truck'"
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

      <template #item.code="{ item }">
        <VChip
          size="small"
          color="secondary"
          variant="tonal"
          label
        >
          {{ item.code }}
        </VChip>
      </template>

      <template #item.group_label="{ item }">
        <span class="text-body-2">
          {{ item.group_label }}
        </span>
      </template>

      <template #item.default_fee="{ item }">
        <span class="font-weight-medium text-high-emphasis">
          {{ formatShippingMoney(item.default_fee) }}
        </span>
      </template>

      <template #item.requires_driver="{ item }">
        <VChip
          size="small"
          :color="item.requires_driver ? 'info' : 'secondary'"
          variant="tonal"
          label
        >
          {{ item.requires_driver ? 'Có' : 'Không' }}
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
        <div class="d-flex justify-end">
          <IconBtn
            color="primary"
            @click="openEdit(item)"
          >
            <VIcon icon="tabler-edit" />
            <VTooltip
              activator="parent"
              location="top"
            >
              Cấu hình phương thức
            </VTooltip>
          </IconBtn>
        </div>
      </template>

      <template #no-data>
        <div class="text-center py-8 text-medium-emphasis">
          Chưa có phương thức vận chuyển nào.
        </div>
      </template>
    </VDataTable>

    <ShippingMethodEditorDialog
      v-model="editorDialog"
      :method="targetMethod"
    />
  </div>
</template>
