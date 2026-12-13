<!--
  =====================================================================
  CHỨC NĂNG FILE: Field danh sách tệp đính kèm dùng chung cho nhiều module.
  =====================================================================
  - Hiển thị các asset đã gắn theo dạng list danh sách (thumbnail/icon,
  tên tệp, loại & dung lượng, mở xem tab mới, kéo thả sắp xếp, xóa).
  - Nút "Thêm tệp" mở <MediaPickerDialog multiple> theo `slotName` / `allowedKinds`.
  - Hỗ trợ `variant="card"` (panel độc lập có header) hoặc `variant="inline"`.
  PROPS:
  modelValue     : number[] mảng `media_asset_id` theo thứ tự.
  slotName/slot  : tên slot trong `MediaSlotRegistry` (vd 'order.attachments').
  title          : tiêu đề panel khi `variant="card"`.
  subtitle       : mô tả ngắn dưới tiêu đề (tùy chọn).
  label          : nhãn field khi `variant="inline"`.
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
  buttonText: { type: String, default: 'Thêm tệp' },
  emptyText: { type: String, default: 'Chưa có tệp đính kèm. Nhấn để chọn hoặc tải tệp lên.' },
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
const items = ref([])
const dragIndex = ref(null)

const effectiveSlot = computed(() => props.slotName || props.slot || '')
const slotInfo = computed(() => store.slotInfo(effectiveSlot.value))

const effectiveKinds = computed(() =>
  props.allowedKinds.length ? props.allowedKinds : (slotInfo.value?.allowedKinds || []),
)

const effectiveMax = computed(() =>
  props.maxItems !== null ? props.maxItems : (slotInfo.value?.maxItems ?? 0),
)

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

watch(
  () => props.modelValue,
  async ids => {
    const list = Array.isArray(ids) ? ids : []
    const known = new Map(items.value.map(i => [Number(i.id), i]))
    const out = []

    for (const rawId of list) {
      const id = Number(rawId)
      if (!id)
        continue

      if (known.has(id)) {
        out.push(known.get(id))
      } else {
        try {
          out.push(await mediaApi.asset(id))
        } catch {
          out.push({ id, title: `Tệp #${id}`, kind: 'document' })
        }
      }
    }

    items.value = out
  },
  { immediate: true, deep: true },
)

function openPicker() {
  if (!canAddMore.value)
    return

  picker.value?.open()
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

function onDragOver(e) {
  e.preventDefault()
}

function onDrop(target) {
  if (dragIndex.value === null || dragIndex.value === target)
    return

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
            prepend-icon="tabler-plus"
            :disabled="!canAddMore"
            @click="openPicker"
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
        prepend-icon="tabler-plus"
        :disabled="!canAddMore"
        @click="openPicker"
      >
        {{ buttonText }}
      </VBtn>
    </div>

    <component :is="variant === 'card' ? VCardText : 'div'">
      <!-- Danh sách tệp đính kèm -->
      <div
        v-if="items.length"
        class="media-attachment-list rounded border"
      >
        <div
          v-for="(item, idx) in items"
          :key="item.id"
          class="media-attachment-list__row d-flex align-center justify-space-between gap-3 px-3 py-2"
          :draggable="!disabled && items.length > 1"
          @dragstart="onDragStart(idx)"
          @dragover="onDragOver"
          @drop="onDrop(idx)"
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

      <!-- Trạng thái trống -->
      <button
        v-else
        type="button"
        class="media-attachment-empty rounded w-100 d-flex flex-column align-center justify-center py-6 px-4 text-center"
        :disabled="disabled"
        @click="openPicker"
      >
        <VIcon
          icon="tabler-paperclip"
          size="24"
          class="mb-1 text-medium-emphasis"
        />
        <span class="text-body-2 text-medium-emphasis">
          {{ emptyText }}
        </span>
      </button>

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

.media-attachment-empty {
  border: 1px dashed rgba(var(--v-theme-on-surface), 0.24);
  background: transparent;
  cursor: pointer;
  transition: border-color 0.15s ease, background-color 0.15s ease;

  &:hover:not(:disabled) {
    border-color: rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), 0.04);
  }
}

.min-width-0 {
  min-width: 0;
}
</style>
