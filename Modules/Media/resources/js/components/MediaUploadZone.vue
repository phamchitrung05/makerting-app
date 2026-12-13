<!--
  =====================================================================
  CHỨC NĂNG FILE: Dropzone upload media — kéo thả file hoặc bấm chọn.
  =====================================================================
  - Validate client-side theo allowedKinds (extension + mime hint).
  - Upload qua store.upload/uploadMany -> prepend vào library.
  - Emit('uploaded', assets[]) cho caller (MediaPickerDialog auto chọn).
  PROPS:
  allowedKinds  : array kind được phép (để validate client-side).
  multiple      : cho phép nhiều file.
  folder        : folder gán cho file mới (mặc định 'root').
  channelGroupId: kênh chủ sở hữu (tùy chọn).
  autoUpload    : tự upload ngay khi chọn file (mặc định true).
  EMITS:
  uploaded(assets[]) — upload xong (mỗi asset MediaItemDto-shaped).
  error(message)     — lỗi client/server.
  =====================================================================
-->
<script setup>
import { ref } from 'vue'
import { useMediaDirectUpload } from '../composables/useMediaDirectUpload'

const props = defineProps({
  allowedKinds: { type: Array, default: () => [] },
  multiple: { type: Boolean, default: false },
  folder: { type: String, default: 'root' },
  channelGroupId: { type: [Number, String], default: null },
  autoUpload: { type: Boolean, default: true },
})

const emit = defineEmits(['uploaded', 'error'])

const dragging = ref(false)
const fileInput = ref(null)

const {
  allowedExts,
  acceptAttr,
  uploading,
  uploadError: error,
  uploadFiles,
} = useMediaDirectUpload({
  allowedKinds: () => props.allowedKinds,
  multiple: () => props.multiple,
  folder: () => props.folder,
  channelGroupId: () => props.channelGroupId,
  autoUpload: () => props.autoUpload,
  onUploaded: assets => emit('uploaded', assets),
  onError: message => emit('error', message),
})

function pick() { fileInput.value?.click() }

function onDrop(e) {
  dragging.value = false
  uploadFiles(e.dataTransfer?.files)
}

function onPick(e) {
  uploadFiles(e.target.files)
  e.target.value = ''
}
</script>

<template>
  <div>
    <div
      class="upload-zone rounded border-2 border-dashed pa-8 text-center cursor-pointer"
      :class="{ 'upload-zone--dragging': dragging }"
      @click="pick"
      @dragover.prevent="dragging = true"
      @dragleave.prevent="dragging = false"
      @drop.prevent="onDrop"
    >
      <input
        ref="fileInput"
        type="file"
        class="d-none"
        :multiple="multiple"
        :accept="acceptAttr"
        @change="onPick"
      >

      <VProgressCircular
        v-if="uploading"
        indeterminate
        color="primary"
        class="mb-3"
      />
      <template v-else>
        <VAvatar
          color="primary"
          variant="tonal"
          size="48"
          class="mb-3"
        >
          <VIcon
            icon="tabler-cloud-upload"
            size="24"
          />
        </VAvatar>
        <div class="text-body-1 font-weight-medium mb-1">
          Kéo thả file vào đây hoặc <span class="text-primary">bấm chọn</span>
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ allowedExts.length ? `Chấp nhận: ${allowedExts.join(', ')}` : 'Mọi loại file' }}
          {{ multiple ? ' (nhiều file)' : '' }}
        </div>
      </template>
    </div>

    <VAlert
      v-if="error"
      type="error"
      variant="tonal"
      class="mt-4"
      closable
      @click:close="error = ''"
    >
      {{ error }}
    </VAlert>
  </div>
</template>

<style scoped lang="scss">
.upload-zone {
  border-color: rgba(var(--v-theme-on-surface), 0.2);
  transition: border-color 0.15s ease, background 0.15s ease;

  &:hover,
  &--dragging {
    border-color: rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), 0.04);
  }
}
</style>
