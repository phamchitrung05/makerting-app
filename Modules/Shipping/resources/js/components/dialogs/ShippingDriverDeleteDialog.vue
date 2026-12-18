<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog xác nhận xóa tài xế / nhà xe (`ShippingDriverDeleteDialog`).
  =====================================================================

  Dùng `AppDialogLayout` chuẩn 3 vùng để xác nhận xóa mềm tài xế khỏi
  danh bạ `useShippingStore` mà vẫn giữ nguyên snapshot trên đơn hàng cũ.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - requestClose(): đóng dialog an toàn khi không ở trạng thái đang xóa.
  - confirmDelete(): gọi `store.deleteDriver`, báo snackbar và đóng dialog.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : model `isOpen`, prop `driver`.
  - OUTPUT: Emit `deleted` và đồng bộ lại danh sách trong `useShippingStore`.
  =====================================================================
-->
<script setup>
import { shallowRef } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'
import { useSnackbar } from '@/composables/useSnackbar'
import { firstErrorMessage } from '@/utils/api'
import { useShippingStore } from '../../stores/shipping'

defineOptions({ name: 'ShippingDriverDeleteDialog' })

const props = defineProps({
  driver: { type: Object, default: null },
})

const emit = defineEmits(['deleted', 'closed'])
const isOpen = defineModel({ type: Boolean, default: false })

const snackbar = useSnackbar()
const store = useShippingStore()

const deleting = shallowRef(false)

/**
 * CHỨC NĂNG: Đóng dialog an toàn khi không trong quá trình gọi API xóa.
 * INPUT: không. OUTPUT: void.
 */
function requestClose() {
  if (!deleting.value)
    isOpen.value = false
}

/**
 * CHỨC NĂNG: Gửi yêu cầu xóa mềm tài xế và thông báo kết quả.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function confirmDelete() {
  if (!props.driver?.id)
    return

  deleting.value = true
  try {
    const name = props.driver.name

    await store.deleteDriver(props.driver.id)
    snackbar.success(`Đã xóa tài xế "${name}"`)
    emit('deleted', props.driver.id)
    isOpen.value = false
  } catch (error) {
    snackbar.error(firstErrorMessage(error))
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="460"
    :persistent="deleting"
    @after-leave="emit('closed')"
  >
    <AppDialogLayout
      title="Xác nhận xóa tài xế"
      subtitle="Thao tác chỉ xóa khỏi danh bạ chọn mới; snapshot đơn hàng cũ vẫn giữ nguyên"
      :close-disabled="deleting"
      @close="requestClose"
    >
      <VCardText>
        <div class="text-body-1">
          Bạn có chắc muốn xóa tài xế <strong>{{ props.driver?.name }}</strong>
          <span v-if="props.driver?.phone"> ({{ props.driver.phone }})</span>?
        </div>
      </VCardText>

      <template #footer>
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="deleting"
          @click="requestClose"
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
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
