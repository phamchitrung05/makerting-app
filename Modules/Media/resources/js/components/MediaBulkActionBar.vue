<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh thao tác hàng loạt ở đáy cột giữa khi có tệp được
  chọn checkbox (Khôi phục, Xóa vĩnh viễn, Chuyển thư mục, Xóa mềm, Bỏ chọn).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - selectedSizeText : định dạng tổng dung lượng các tệp đang chọn sang KB/MB.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `selectedCount`, `selectedSizeBytes`, `isTrashMode`,
  `deleting`, `restoring`.
  - OUTPUT: emits `restore`, `forceDelete`, `moveFolder`, `delete`, `clearSelection`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { fmtSize } from '../utils/mediaFormat'

const props = defineProps({
  selectedCount: {
    type: Number,
    default: 0,
  },
  selectedSizeBytes: {
    type: Number,
    default: 0,
  },
  isTrashMode: {
    type: Boolean,
    default: false,
  },
  deleting: {
    type: Boolean,
    default: false,
  },
  restoring: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits([
  'restore',
  'forceDelete',
  'moveFolder',
  'delete',
  'clearSelection',
])

const selectedSizeText = computed(() => fmtSize(props.selectedSizeBytes))
</script>

<template>
  <VDivider class="flex-shrink-0" />
  <div class="d-flex align-center flex-wrap gap-2 px-4 py-2 flex-shrink-0">
    <span class="text-body-2 font-weight-medium text-high-emphasis me-1">
      {{ selectedCount }} tệp tin đã chọn
    </span>
    <span class="text-caption text-medium-emphasis me-2">({{ selectedSizeText }})</span>

    <template v-if="isTrashMode">
      <VBtn
        variant="tonal"
        color="success"
        size="small"
        prepend-icon="tabler-restore"
        :loading="restoring"
        :disabled="deleting"
        @click="emit('restore')"
      >
        Khôi phục
      </VBtn>
      <VBtn
        variant="tonal"
        color="error"
        size="small"
        prepend-icon="tabler-trash-x"
        :loading="deleting"
        :disabled="restoring"
        @click="emit('forceDelete')"
      >
        Xóa vĩnh viễn
      </VBtn>
    </template>

    <template v-else>
      <VBtn
        variant="tonal"
        color="primary"
        size="small"
        prepend-icon="tabler-folder-share"
        :disabled="deleting"
        @click="emit('moveFolder')"
      >
        Chuyển thư mục
      </VBtn>
      <VBtn
        variant="tonal"
        color="error"
        size="small"
        prepend-icon="tabler-trash"
        :loading="deleting"
        @click="emit('delete')"
      >
        Xóa
      </VBtn>
    </template>

    <VBtn
      variant="tonal"
      color="secondary"
      size="small"
      :disabled="deleting || restoring"
      @click="emit('clearSelection')"
    >
      Bỏ chọn
    </VBtn>
  </div>
</template>
