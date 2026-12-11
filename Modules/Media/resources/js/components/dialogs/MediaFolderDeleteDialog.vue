<!--
  =====================================================================
  CHỨC NĂNG FILE: Hộp thoại xác nhận xóa thư mục Media an toàn.
  =====================================================================

  Component UI thuần `props + emits` dùng khung 3 vùng bắt buộc
  `AppDialogLayout` (header cố định -> body `VCardText` cuộn -> footer
  `VCardActions` cố định) theo `docs/architecture/VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md` §4 & §7.4.

  Nếu thư mục đang chứa tệp, cho phép chọn giữa:
  - Chuyển toàn bộ tệp về thư mục cha / root (mặc định, an toàn).
  - Đưa toàn bộ tệp bên trong vào Thùng rác (backend tự chặn nếu đang sử dụng).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - parentDestination (computed): đường dẫn đích khi chọn chuyển tệp về cha/root.
  - fileCount (computed)        : số lượng tệp hiển thị hiện có trong thư mục.
  - watch(isOpen)               : mặc định chọn chế độ an toàn `move_to_parent`.
  - requestClose()              : đóng dialog nếu không đang xử lý API.
  - resetAfterLeave()           : đưa lựa chọn về mặc định sau khi animation đóng xong.
  - submitConfirm()             : phát sự kiện `confirm` với `{ path, mode }`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `modelValue` (v-model), `targetNode` ({ id, name, count }), `loading`.
  - OUTPUT: emit `confirm` ({ path, mode }), `update:modelValue`.
  =====================================================================
-->
<script setup>
import { computed, ref, watch } from 'vue'
import AppDialogLayout from '@/components/dialogs/AppDialogLayout.vue'

const props = defineProps({
  targetNode: {
    type: Object,
    default: null,
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['confirm'])

defineOptions({ name: 'MediaFolderDeleteDialog' })

const isOpen = defineModel({ type: Boolean, default: false })
const deleteMode = ref('move_to_parent')

const parentDestination = computed(() => {
  const path = String(props.targetNode?.id || '')
  const idx = path.lastIndexOf('/')

  return idx > 0 ? path.slice(0, idx) : 'root'
})

const fileCount = computed(() => Number(props.targetNode?.count || 0))

watch(isOpen, open => {
  if (open)
    deleteMode.value = 'move_to_parent'
})

/**
 * =====================================================================
 * CHỨC NĂNG: Đóng hộp thoại xác nhận xóa khi không trong trạng thái loading.
 * =====================================================================
 * INPUT: không (đọc `props.loading`).
 * OUTPUT: void.
 * SIDE EFFECT: đặt `isOpen = false`.
 */
function requestClose() {
  if (!props.loading)
    isOpen.value = false
}

/**
 * =====================================================================
 * CHỨC NĂNG: Reset chế độ xóa về mặc định sau khi animation đóng kết thúc.
 * =====================================================================
 * INPUT: không (kiểm tra `isOpen.value`).
 * OUTPUT: void.
 * SIDE EFFECT: gán `deleteMode = 'move_to_parent'`.
 */
function resetAfterLeave() {
  if (!isOpen.value)
    deleteMode.value = 'move_to_parent'
}

/**
 * =====================================================================
 * CHỨC NĂNG: Phát xác nhận xóa thư mục lên component cha kèm chế độ xử lý tệp.
 * =====================================================================
 * INPUT: không (đọc `props.targetNode`, `deleteMode`, `fileCount`).
 * OUTPUT: void (`emit('confirm', { path, mode })`).
 * SIDE EFFECT: không tự gọi API.
 */
function submitConfirm() {
  if (props.loading || !props.targetNode?.id)
    return

  emit('confirm', {
    path: props.targetNode.id,
    mode: fileCount.value > 0 ? deleteMode.value : 'move_to_parent',
  })
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="500"
    scrollable
    :persistent="loading"
    @after-leave="resetAfterLeave"
  >
    <AppDialogLayout
      close-label="Đóng xác nhận xóa thư mục"
      :close-disabled="loading"
      @close="requestClose"
    >
      <template #header>
        <VCardItem>
          <template #prepend>
            <VAvatar
              color="error"
              variant="tonal"
              size="38"
              rounded="lg"
            >
              <VIcon
                icon="tabler-folder-x"
                size="20"
              />
            </VAvatar>
          </template>
          <VCardTitle>Xóa thư mục "{{ targetNode?.name }}"</VCardTitle>
          <VCardSubtitle>{{ targetNode?.id }}</VCardSubtitle>
        </VCardItem>
      </template>

      <VCardText>
        <VRow>
          <VCol cols="12">
            <p class="text-body-1 text-medium-emphasis mb-0">
              Đường dẫn: <strong class="text-high-emphasis">{{ targetNode?.id }}</strong>
              <span v-if="fileCount > 0"> (đang có <strong>{{ fileCount }} tệp</strong> bên trong)</span>
              <span v-else> (thư mục đang trống)</span>.
            </p>
          </VCol>

          <VCol
            v-if="fileCount > 0"
            cols="12"
          >
            <VRadioGroup
              v-model="deleteMode"
              :disabled="loading"
            >
              <VRadio
                value="move_to_parent"
                :label="`Chỉ xóa thư mục và chuyển ${fileCount} tệp về '${parentDestination}' (khuyên dùng)`"
              />
              <VRadio
                value="trash_assets"
                :label="`Xóa thư mục và đưa toàn bộ ${fileCount} tệp vào Thùng rác`"
              />
            </VRadioGroup>
          </VCol>

          <VCol cols="12">
            <VAlert
              variant="tonal"
              color="secondary"
            >
              <span class="text-body-2">
                Thao tác này chỉ xóa thư mục trong Thư viện Media, không xóa tệp/thư mục gốc đã lưu trên Google Drive.
              </span>
            </VAlert>
          </VCol>
        </VRow>
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            variant="tonal"
            color="secondary"
            :disabled="loading"
            @click="requestClose"
          >
            Hủy
          </VBtn>
          <VBtn
            variant="flat"
            color="error"
            :loading="loading"
            @click="submitConfirm"
          >
            Xóa thư mục
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
