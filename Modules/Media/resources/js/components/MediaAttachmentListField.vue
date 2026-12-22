<!--
  =====================================================================
  CHỨC NĂNG FILE: Field danh sách tệp đính kèm dùng chung cho nhiều module.
  =====================================================================
  - Nút "Thêm tệp" mở trực tiếp trình chọn file từ máy tính để upload ngay.
  - Bấm vào ô tệp đính kèm (vùng trống / thanh chọn thư viện) mở <MediaPickerDialog>.
  - Hỗ trợ kéo thả file từ máy tính thẳng vào panel (lúc trống hoặc đã có file)
  và kéo thả sắp xếp thứ tự các dòng bên trong danh sách.
  - Hỗ trợ `variant="card"` (panel độc lập có header) hoặc `variant="inline"`.
  PROPS:
  modelValue     : number[] mảng `media_asset_id` theo thứ tự.
  slotName/slot  : tên slot trong `MediaSlotRegistry` (vd 'order.attachments').
  title          : tiêu đề panel khi `variant="card"`.
  subtitle       : mô tả ngắn dưới tiêu đề (tùy chọn).
  label          : nhãn field khi `variant="inline"`.
  folder         : thư mục lưu khi upload trực tiếp từ máy tính (mặc định 'root').
  variant        : 'card' | 'inline'.
  allowedKinds   : override danh sách loại file (mặc định lấy từ slot).
  maxItems       : giới hạn số tệp (0 = không giới hạn; mặc định lấy từ slot).
  channelGroupId : lọc thư viện theo nhóm kênh khi mở picker.
  errorMessages  : thông báo lỗi validate từ form cha.
  disabled       : khóa thao tác chỉnh sửa/xóa/thêm.
  EMITS:
  update:modelValue(ids[]) — mảng id theo thứ tự mới.
  change(ids[])            — đồng bộ cho caller dùng sự kiện change.
  =====================================================================
-->
<script setup>
import { computed, ref, watch } from 'vue'
import { VCard, VCardText } from 'vuetify/components/VCard'
import { useMediaDirectUpload } from '../composables/useMediaDirectUpload'
import { mediaApi } from '../services/mediaApi'
import { useMediaAssetStore } from '../stores/mediaAsset'
import MediaPickerDialog from './dialogs/MediaPickerDialog.vue'

const props = defineProps({
  modelValue: { type: Array, default: () => [] },
  slotName: { type: String, default: '' },
  slot: { type: String, default: '' },
  title: { type: String, default: 'Tệp đính kèm' },
  subtitle: { type: String, default: '' },
  label: { type: String, default: '' },
  folder: { type: String, default: 'root' },
  buttonText: { type: String, default: 'Thêm tệp' },
  emptyText: { type: String, default: 'Bấm vào đây để chọn từ thư viện hoặc kéo thả tệp từ máy tính.' },
  variant: { type: String, default: 'card' },
  allowedKinds: { type: Array, default: () => [] },
  maxItems: { type: Number, default: null },
  channelGroupId: { type: [Number, String], default: null },
  errorMessages: { type: [String, Array], default: '' },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'change'])

defineOptions({ name: 'MediaAttachmentListField' })

const store = useMediaAssetStore()
const picker = ref(null)
const fileInput = ref(null)
const items = ref([])
const dragIndex = ref(null)
const externalDragCount = ref(0)

const effectiveSlot = computed(() => props.slotName || props.slot || '')
const slotInfo = computed(() => store.slotInfo(effectiveSlot.value))

const effectiveKinds = computed(() =>
  props.allowedKinds.length ? props.allowedKinds : (slotInfo.value?.allowedKinds || []),
)

const effectiveMax = computed(() =>
  props.maxItems !== null ? props.maxItems : (slotInfo.value?.maxItems ?? 0),
)

const maxRemaining = computed(() => {
  if (effectiveMax.value <= 0)
    return 0

  return Math.max(0, effectiveMax.value - items.value.length)
})

const resolvedSubtitle = computed(() => {
  const countLabel = effectiveMax.value > 0
    ? `${items.value.length}/${effectiveMax.value} tệp`
    : `${items.value.length} tệp`

  return props.subtitle ? `${countLabel} • ${props.subtitle}` : countLabel
})

const errorText = computed(() => {
  if (Array.isArray(props.errorMessages))
    return props.errorMessages[0] || ''

  return String(props.errorMessages || '')
})

const canAddMore = computed(() =>
  !props.disabled && (effectiveMax.value === 0 || items.value.length < effectiveMax.value),
)

const isExternalDragging = computed(() => externalDragCount.value > 0 && canAddMore.value)

const {
  acceptAttr,
  uploading,
  uploadError,
  clearUploadError,
  uploadFiles,
} = useMediaDirectUpload({
  allowedKinds: () => effectiveKinds.value,
  multiple: () => effectiveMax.value !== 1,
  folder: () => props.folder,
  channelGroupId: () => props.channelGroupId,
  maxRemaining: () => maxRemaining.value,
  onUploaded: assets => onSelect(assets),
})

let loadSeq = 0

watch(
  () => props.modelValue,
  async ids => {
    const seq = ++loadSeq
    const list = Array.isArray(ids) ? ids : []
    const known = new Map(items.value.map(i => [Number(i.id), i]))

    const resolved = await Promise.all(list.map(async rawId => {
      const id = Number(rawId)
      if (!id)
        return null

      if (known.has(id))
        return known.get(id)

      try {
        return await mediaApi.asset(id)
      } catch {
        return { id, title: `Tệp #${id}`, kind: 'document' }
      }
    }))

    if (seq !== loadSeq)
      return

    items.value = resolved.filter(Boolean)
  },
  { immediate: true, deep: true },
)

function openPicker() {
  if (!canAddMore.value)
    return

  picker.value?.open()
}

function openComputerPicker() {
  if (!canAddMore.value || uploading.value)
    return

  clearUploadError()
  fileInput.value?.click()
}

function onFilePick(e) {
  uploadFiles(e.target.files)
  e.target.value = ''
}

function hasExternalFiles(e) {
  if (dragIndex.value !== null)
    return false

  const types = e?.dataTransfer?.types

  return Boolean(types && Array.from(types).includes('Files'))
}

function onExternalDragEnter(e) {
  if (!hasExternalFiles(e) || !canAddMore.value)
    return

  e.preventDefault()
  externalDragCount.value += 1
}

function onExternalDragOver(e) {
  if (!hasExternalFiles(e) || !canAddMore.value)
    return

  e.preventDefault()
}

function onExternalDragLeave(e) {
  if (!hasExternalFiles(e))
    return

  e.preventDefault()
  externalDragCount.value = Math.max(0, externalDragCount.value - 1)
}

function onExternalDrop(e) {
  if (!hasExternalFiles(e))
    return

  e.preventDefault()
  externalDragCount.value = 0

  if (!canAddMore.value || uploading.value)
    return

  clearUploadError()
  uploadFiles(e.dataTransfer?.files)
}

function emitAll() {
  const ids = items.value.map(i => Number(i.id))

  emit('update:modelValue', ids)
  emit('change', ids)
}

function onSelect(assets) {
  const existing = new Set(items.value.map(i => Number(i.id)))
  for (const asset of assets || []) {
    const id = Number(asset?.id)
    if (id && !existing.has(id) && (effectiveMax.value === 0 || items.value.length < effectiveMax.value)) {
      items.value.push(asset)
      existing.add(id)
    }
  }
  emitAll()
}

function removeAt(idx) {
  if (props.disabled)
    return

  items.value.splice(idx, 1)
  emitAll()
}

function onDragStart(idx) {
  dragIndex.value = idx
}

function onDragEnd() {
  dragIndex.value = null
}

function onRowDragOver(e) {
  if (dragIndex.value !== null)
    e.preventDefault()
}

function onRowDrop(target) {
  if (dragIndex.value === null || dragIndex.value === target) {
    dragIndex.value = null

    return
  }

  const moved = items.value.splice(dragIndex.value, 1)[0]

  items.value.splice(target, 0, moved)
  dragIndex.value = null
  emitAll()
}

function kindIcon(kind) {
  if (kind === 'video')
    return 'tabler-video'
  if (kind === 'archive')
    return 'tabler-file-zip'
  if (kind === 'audio')
    return 'tabler-music'

  return 'tabler-file-text'
}

function formatFileSize(bytes) {
  const num = Number(bytes || 0)
  if (!num)
    return ''
  if (num < 1024)
    return `${num} B`
  if (num < 1024 * 1024)
    return `${Math.round(num / 1024)} KB`

  return `${(num / (1024 * 1024)).toFixed(1)} MB`
}
</script>

<template>
  <component
    :is="variant === 'card' ? VCard : 'div'"
    class="media-attachment-list-field"
  >
    <input
      ref="fileInput"
      type="file"
      class="d-none"
      :multiple="effectiveMax !== 1"
      :accept="acceptAttr"
      @change="onFilePick"
    >

    <!-- Header khi dùng dạng panel Card -->
    <template v-if="variant === 'card'">
      <VCardItem>
        <template #title>
          {{ title }}
        </template>
        <template #subtitle>
          {{ resolvedSubtitle }}
        </template>
        <template #append>
          <VBtn
            variant="tonal"
            color="primary"
            size="small"
            prepend-icon="tabler-upload"
            :loading="uploading"
            :disabled="!canAddMore"
            @click="openComputerPicker"
          >
            {{ buttonText }}
          </VBtn>
        </template>
      </VCardItem>

      <VDivider />
    </template>

    <!-- Header nhỏ gọn khi dùng dạng inline -->
    <div
      v-else
      class="d-flex align-center justify-space-between mb-2"
    >
      <VLabel
        v-if="label"
        class="text-body-2 font-weight-medium"
      >
        {{ label }}
        <span
          v-if="effectiveMax > 0"
          class="text-caption text-medium-emphasis ms-1"
        >
          ({{ items.length }}/{{ effectiveMax }})
        </span>
      </VLabel>

      <VBtn
        variant="tonal"
        color="primary"
        size="small"
        prepend-icon="tabler-upload"
        :loading="uploading"
        :disabled="!canAddMore"
        @click="openComputerPicker"
      >
        {{ buttonText }}
      </VBtn>
    </div>

    <component :is="variant === 'card' ? VCardText : 'div'">
      <div
        class="media-attachment-dropzone rounded"
        :class="{ 'media-attachment-dropzone--dragging': isExternalDragging }"
        @dragenter="onExternalDragEnter"
        @dragover="onExternalDragOver"
        @dragleave="onExternalDragLeave"
        @drop="onExternalDrop"
      >
        <VProgressLinear
          v-if="uploading"
          indeterminate
          color="primary"
          class="mb-3 rounded"
        />

        <!-- Danh sách tệp đính kèm -->
        <template v-if="items.length">
          <div class="media-attachment-list rounded border">
            <div
              v-for="(item, idx) in items"
              :key="item.id"
              class="media-attachment-list__row d-flex align-center justify-space-between gap-3 px-3 py-2"
              :draggable="!disabled && items.length > 1"
              @dragstart="onDragStart(idx)"
              @dragend="onDragEnd"
              @dragover="onRowDragOver"
              @drop="onRowDrop(idx)"
            >
              <div class="d-flex align-center gap-3 min-width-0 flex-grow-1">
                <VAvatar
                  size="36"
                  rounded
                  variant="tonal"
                  :color="item.kind === 'image' ? undefined : 'primary'"
                  class="flex-shrink-0"
                >
                  <VImg
                    v-if="item.kind === 'image' && (item.conversions?.thumb || item.url)"
                    :src="item.conversions?.thumb || item.url"
                    cover
                  />
                  <VIcon
                    v-else
                    :icon="kindIcon(item.kind)"
                    size="20"
                  />
                </VAvatar>

                <div class="min-width-0 flex-grow-1">
                  <div class="text-body-2 font-weight-medium text-truncate">
                    {{ item.title || `Tệp #${item.id}` }}
                  </div>
                  <div class="text-caption text-medium-emphasis">
                    {{ item.kind || 'file' }}{{ formatFileSize(item.size) ? ` • ${formatFileSize(item.size)}` : '' }}
                  </div>
                </div>
              </div>

              <div class="d-flex align-center gap-1 flex-shrink-0">
                <VBtn
                  v-if="item.url"
                  :href="item.url"
                  target="_blank"
                  rel="noopener noreferrer"
                  icon="tabler-external-link"
                  size="x-small"
                  variant="text"
                  color="secondary"
                />
                <VBtn
                  icon="tabler-trash"
                  size="x-small"
                  variant="text"
                  color="error"
                  :disabled="disabled"
                  @click="removeAt(idx)"
                />
              </div>
            </div>
          </div>

          <!-- Ô bấm mở Dialog chọn từ thư viện hoặc kéo thả thêm tệp -->
          <button
            v-if="canAddMore"
            type="button"
            class="media-attachment-picker-bar rounded w-100 d-flex align-center justify-center gap-2 py-2 px-3 mt-3 text-caption text-medium-emphasis"
            @click="openPicker"
          >
            <VIcon
              icon="tabler-folder-open"
              size="16"
            />
            <span>Bấm để chọn thêm từ thư viện Media hoặc kéo thả tệp vào đây</span>
          </button>
        </template>

        <!-- Trạng thái trống: bấm mở Dialog, kéo thả nhận file -->
        <button
          v-else
          type="button"
          class="media-attachment-empty rounded w-100 d-flex flex-column align-center justify-center py-6 px-4 text-center"
          :disabled="disabled"
          @click="openPicker"
        >
          <VIcon
            :icon="isExternalDragging ? 'tabler-cloud-upload' : 'tabler-paperclip'"
            size="24"
            class="mb-1"
            :class="isExternalDragging ? 'text-primary' : 'text-medium-emphasis'"
          />
          <span
            class="text-body-2"
            :class="isExternalDragging ? 'text-primary font-weight-medium' : 'text-medium-emphasis'"
          >
            {{ isExternalDragging ? 'Thả tệp vào đây để tải lên ngay' : emptyText }}
          </span>
        </button>

        <!-- Overlay khi kéo file từ máy tính vào lúc danh sách đã có tệp -->
        <div
          v-if="isExternalDragging && items.length"
          class="media-attachment-dropzone__hint text-caption text-primary font-weight-medium text-center mt-2"
        >
          Thả tệp vào đây để tải lên và đính kèm
        </div>
      </div>

      <VAlert
        v-if="uploadError"
        type="error"
        variant="tonal"
        density="compact"
        closable
        class="mt-3"
        @click:close="clearUploadError"
      >
        {{ uploadError }}
      </VAlert>

      <div
        v-if="errorText"
        class="text-caption text-error mt-2"
      >
        {{ errorText }}
      </div>
    </component>

    <MediaPickerDialog
      ref="picker"
      :slot-prop="effectiveSlot"
      :model-value="modelValue"
      :allowed-kinds="effectiveKinds"
      :max-items="effectiveMax"
      :channel-group-id="channelGroupId"
      multiple
      :title="`Chọn ${slotInfo?.label || title || 'tệp đính kèm'}`"
      @select="onSelect"
    />
  </component>
</template>

<style scoped lang="scss">
.media-attachment-dropzone {
  transition: background-color 0.15s ease, outline-color 0.15s ease;

  &--dragging {
    outline: 2px dashed rgb(var(--v-theme-primary));
    outline-offset: 4px;
    background: rgba(var(--v-theme-primary), 0.04);
  }
}

.media-attachment-list__row {
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  transition: background-color 0.15s ease;

  &[draggable="true"] {
    cursor: grab;

    &:active {
      cursor: grabbing;
    }
  }

  &:hover {
    background: rgba(var(--v-theme-on-surface), 0.02);
  }

  &:last-child {
    border-bottom: none;
  }
}

.media-attachment-empty,
.media-attachment-picker-bar {
  border: 1px dashed rgba(var(--v-theme-on-surface), 0.24);
  background: transparent;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease, color 0.15s ease;

  &:hover:not(:disabled) {
    border-color: rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), 0.04);
    color: rgb(var(--v-theme-primary)) !important;
  }
}

.min-width-0 {
  min-width: 0;
}
</style>
