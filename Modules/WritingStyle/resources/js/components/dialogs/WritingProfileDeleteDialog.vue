<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xác nhận xóa mềm hồ sơ Writing Profile.
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout`
  và chuẩn đặt trong thư mục `components/dialogs/`:
  - Khóa đóng dialog khi đang gọi API (`persistent="deleting"`).
  - Phát `afterLeave` để trang cha dọn `deletingItem` sạch sẽ.

  CÁC HÀM/COMPUTED TRONG FILE:
  - requestClose(): Đóng hộp thoại nếu không đang gọi API xóa.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), `item` (Object), `deleting` (Boolean).
  - OUTPUT: Emit `update:modelValue`, `confirm`, `afterLeave`.
  =====================================================================
-->
<script setup>
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  item: {
    type: Object,
    default: null,
  },
  deleting: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['confirm', 'afterLeave'])

const isOpen = defineModel({ type: Boolean, default: false })

/**
 * CHỨC NĂNG: Đóng hộp thoại xác nhận xóa khi không đang gọi API.
 */
function requestClose() {
  if (!props.deleting)
    isOpen.value = false
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="480"
    scrollable
    :persistent="deleting"
    @after-leave="emit('afterLeave')"
  >
    <AppDialogLayout
      v-if="item"
      :close-disabled="deleting"
      close-label="Đóng hộp thoại xác nhận xóa"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="error"
              variant="tonal"
              rounded
            >
              <VIcon icon="tabler-trash" />
            </VAvatar>
          </template>
          <template #title>
            <span class="text-subtitle-1 font-weight-medium">
              Xác nhận xóa Writing Profile
            </span>
          </template>
        </VCardItem>
      </template>

      <div class="pa-6 text-body-1">
        Bạn có chắc muốn xóa hồ sơ <strong>"{{ item.name }}"</strong>? Hồ sơ sẽ được chuyển vào trạng thái đã xóa mềm để bảo toàn lịch sử.
      </div>

      <template #footer>
        <VCardActions class="justify-end px-6 py-3">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="deleting"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            color="error"
            :loading="deleting"
            @click="emit('confirm')"
          >
            Xóa hồ sơ
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
