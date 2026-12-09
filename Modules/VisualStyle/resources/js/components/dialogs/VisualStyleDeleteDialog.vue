<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xác nhận xóa vĩnh viễn hồ sơ Visual Style.
  =====================================================================

  Tuân thủ chuẩn kiến trúc Dialog 3 vùng bắt buộc `AppDialogLayout`
  và chuẩn đặt trong thư mục `components/dialogs/`:
  - Khóa đóng dialog khi đang gọi API (`persistent="deleting"`).
  - Phát sự kiện `afterLeave` để trang cha dọn `deletingItem` sạch sẽ.

  CÁC HÀM/COMPUTED TRONG FILE:
  - requestClose(): Đóng dialog nếu không đang xóa.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : modelValue (Boolean), `item` (Object hồ sơ cần xóa), `deleting` (Boolean).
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
 * CHỨC NĂNG: Đóng hộp thoại xác nhận xóa khi không trong trạng thái đang gọi API.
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
              Xác nhận xóa hồ sơ
            </span>
          </template>
          <template #subtitle>
            <span class="text-body-2 text-medium-emphasis">
              Thao tác xóa vĩnh viễn và giải phóng slug
            </span>
          </template>
        </VCardItem>
      </template>

      <VCardText class="text-body-1">
        Bạn có chắc muốn xóa vĩnh viễn hồ sơ Visual Style <strong>"{{ item.name }}"</strong>? Toàn bộ định dạng kênh kèm theo sẽ bị xóa và không thể hoàn tác.
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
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
            @click="emit('confirm')"
          >
            Xóa hồ sơ
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
