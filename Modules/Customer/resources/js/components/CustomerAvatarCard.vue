<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ chọn / tải lên ảnh đại diện (Avatar) khách hàng.
  =====================================================================

  Dùng chung cho cả màn hình Tạo mới và Chỉnh sửa khách hàng:
  - Hỗ trợ kéo thả hoặc chọn tệp từ máy (JPG, PNG, WebP tối đa 2 MB)
  và xem trước tức thì bằng ObjectURL (trả `pendingFile` lên cha để
  upload lên Media API khi lưu).
  - Hỗ trợ chọn trực tiếp ảnh có sẵn trong thư viện qua `MediaPickerDialog`
  (slot `customer.avatar`, cập nhật `modelValue = media_asset_id`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - resolvedPreviewUrl: ưu tiên ObjectURL mới -> ảnh chọn từ Media -> `previewUrl` từ API.
  - triggerFileUpload(): mở cửa sổ chọn tệp ảnh từ thiết bị.
  - handleAvatarFile(file): validate định dạng/dung lượng và gán `pendingFile`.
  - onPickerSelect(assets): nhận `MediaAsset` từ `MediaPickerDialog`.
  - clearAvatar(): gỡ ảnh hiện tại và giải phóng ObjectURL.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `modelValue` (avatar_media_id), `previewUrl`, `errorMessage`, `disabled`.
  - OUTPUT: `update:modelValue`, `update:pendingFile`, `clear`.
  =====================================================================
-->
<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'

const props = defineProps({
  modelValue: { type: [Number, String], default: null },
  previewUrl: { type: String, default: '' },
  errorMessage: { type: [String, Array], default: '' },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'update:pendingFile', 'clear'])

const fileInputRef = ref(null)
const mediaPickerRef = ref(null)
const isDragging = ref(false)
const localError = ref('')
const localObjectUrl = ref('')
const pickedPreviewUrl = ref('')
const removedLocally = ref(false)

const MAX_AVATAR_BYTES = 2 * 1024 * 1024
const ALLOWED_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp']

const resolvedPreviewUrl = computed(() => {
  if (localObjectUrl.value)
    return localObjectUrl.value

  if (pickedPreviewUrl.value)
    return pickedPreviewUrl.value

  if (removedLocally.value)
    return ''

  return props.previewUrl || ''
})

const displayError = computed(() => {
  if (localError.value)
    return localError.value

  if (Array.isArray(props.errorMessage))
    return props.errorMessage[0] || ''

  return props.errorMessage || ''
})

watch(() => props.previewUrl, val => {
  if (val)
    removedLocally.value = false
})

/**
 * CHỨC NĂNG: Thu hồi ObjectURL tạm nếu đang tồn tại.
 * INPUT: không. OUTPUT: void.
 */
function revokeLocalUrl() {
  if (localObjectUrl.value) {
    URL.revokeObjectURL(localObjectUrl.value)
    localObjectUrl.value = ''
  }
}

/**
 * CHỨC NĂNG: Mở hộp thoại chọn tệp ảnh từ thiết bị.
 * INPUT: không. OUTPUT: void.
 */
function triggerFileUpload() {
  if (props.disabled)
    return

  fileInputRef.value?.click()
}

/**
 * CHỨC NĂNG: Mở dialog thư viện Media để chọn ảnh đại diện có sẵn.
 * INPUT: không. OUTPUT: void.
 */
function openMediaPicker() {
  if (props.disabled)
    return

  mediaPickerRef.value?.open()
}

/**
 * CHỨC NĂNG: Kiểm tra tệp ảnh hợp lệ (JPG/PNG/WebP, <= 2MB) và cập nhật preview.
 * INPUT: file (File|undefined). OUTPUT: void.
 */
function handleAvatarFile(file) {
  localError.value = ''
  if (!file || props.disabled)
    return

  if (!ALLOWED_MIME_TYPES.includes(file.type)) {
    localError.value = 'Chỉ hỗ trợ định dạng JPG, PNG hoặc WebP.'

    return
  }

  if (file.size > MAX_AVATAR_BYTES) {
    localError.value = 'Dung lượng ảnh tối đa là 2 MB.'

    return
  }

  revokeLocalUrl()
  localObjectUrl.value = URL.createObjectURL(file)
  pickedPreviewUrl.value = ''
  removedLocally.value = false

  emit('update:modelValue', null)
  emit('update:pendingFile', file)
}

/**
 * CHỨC NĂNG: Xử lý sự kiện chọn tệp từ `<input type="file">`.
 * INPUT: event (Event). OUTPUT: void.
 */
function onFileSelected(event) {
  handleAvatarFile(event.target.files?.[0])
  event.target.value = ''
}

/**
 * CHỨC NĂNG: Xử lý kéo thả tệp ảnh vào vùng dropzone.
 * INPUT: event (DragEvent). OUTPUT: void.
 */
function onDropAvatar(event) {
  isDragging.value = false
  handleAvatarFile(event.dataTransfer?.files?.[0])
}

/**
 * CHỨC NĂNG: Nhận ảnh đã chọn hoặc tải lên từ `MediaPickerDialog`.
 * INPUT: assets (Array<Object>). OUTPUT: void.
 */
function onPickerSelect(assets) {
  const asset = Array.isArray(assets) ? assets[0] : assets
  if (!asset?.id)
    return

  localError.value = ''
  revokeLocalUrl()
  pickedPreviewUrl.value = asset.conversions?.thumb || asset.url || ''
  removedLocally.value = false

  emit('update:pendingFile', null)
  emit('update:modelValue', asset.id)
}

/**
 * CHỨC NĂNG: Gỡ ảnh đại diện hiện tại (xóa file chờ upload và đặt `avatar_media_id = null`).
 * INPUT: không. OUTPUT: void.
 */
function clearAvatar() {
  localError.value = ''
  revokeLocalUrl()
  pickedPreviewUrl.value = ''
  removedLocally.value = true

  emit('update:pendingFile', null)
  emit('update:modelValue', null)
  emit('clear')
}

onBeforeUnmount(() => {
  revokeLocalUrl()
})
</script>

<template>
  <VCard
    title="Ảnh đại diện (Avatar)"
    subtitle="Tải ảnh lên hoặc chọn từ thư viện Media (gắn slot customer.avatar)"
    class="mb-6"
  >
    <VCardText>
      <div class="d-flex align-center gap-4">
        <div class="customer-avatar-preview rounded-lg d-flex align-center justify-center flex-shrink-0 overflow-hidden position-relative">
          <VImg
            v-if="resolvedPreviewUrl"
            :src="resolvedPreviewUrl"
            cover
            class="w-100 h-100"
          />
          <VIcon
            v-else
            icon="tabler-user"
            color="primary"
            size="36"
          />
        </div>

        <div
          class="customer-avatar-dropzone flex-grow-1 rounded-lg pa-4 text-center cursor-pointer d-flex flex-column align-center justify-center"
          :class="{ 'is-dragging': isDragging }"
          @click="triggerFileUpload"
          @dragover.prevent="isDragging = true"
          @dragleave.prevent="isDragging = false"
          @drop.prevent="onDropAvatar"
        >
          <input
            ref="fileInputRef"
            type="file"
            accept="image/png, image/jpeg, image/webp"
            class="d-none"
            :disabled="props.disabled"
            @change="onFileSelected"
          >
          <VIcon
            icon="tabler-upload"
            color="primary"
            size="22"
            class="mb-1"
          />
          <div class="text-body-2 text-high-emphasis">
            <span class="text-primary font-weight-medium">Nhấn để tải lên</span> hoặc kéo thả
          </div>
          <div class="text-caption text-medium-emphasis mt-1">
            JPG, PNG hoặc WebP (tối đa 2 MB)
          </div>
        </div>
      </div>

      <div
        v-if="displayError"
        class="text-caption text-error mt-2"
      >
        {{ displayError }}
      </div>

      <div class="d-flex justify-space-between align-center gap-2 mt-3">
        <VBtn
          variant="tonal"
          color="primary"
          size="small"
          prepend-icon="tabler-photo-search"
          :disabled="props.disabled"
          @click="openMediaPicker"
        >
          Chọn từ Media
        </VBtn>

        <VBtn
          v-if="resolvedPreviewUrl"
          variant="text"
          color="secondary"
          size="small"
          prepend-icon="tabler-x"
          :disabled="props.disabled"
          @click="clearAvatar"
        >
          Gỡ ảnh
        </VBtn>
      </div>
    </VCardText>

    <MediaPickerDialog
      ref="mediaPickerRef"
      slot-prop="customer.avatar"
      :allowed-kinds="['image']"
      title="Chọn ảnh đại diện khách hàng"
      @select="onPickerSelect"
      @upload="onPickerSelect"
    />
  </VCard>
</template>

<style scoped>
.customer-avatar-preview {
  background-color: rgba(var(--v-theme-primary), 0.08);
  block-size: 92px;
  border: 1px solid rgba(var(--v-theme-primary), 0.2);
  inline-size: 92px;
}

.customer-avatar-dropzone {
  border: 1.5px dashed rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgba(var(--v-theme-on-surface), 0.02);
  min-block-size: 92px;
  transition: border-color 0.15s ease, background-color 0.15s ease;
}

.customer-avatar-dropzone:hover,
.customer-avatar-dropzone.is-dragging {
  border-color: rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.06);
}
</style>
