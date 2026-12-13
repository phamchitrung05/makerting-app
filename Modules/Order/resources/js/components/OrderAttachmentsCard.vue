<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel Tệp đính kèm dạng list danh sách (`order.attachments`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import { mediaApi } from '@modules/Media/resources/js/services/mediaApi'
import { useMediaAssetStore } from '@modules/Media/resources/js/stores/mediaAsset'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderAttachmentsCard' })

const MAX_ATTACHMENTS = 20
const ALLOWED_KINDS = ['image', 'document', 'archive', 'video']

const store = useMediaAssetStore()
const picker = ref(null)
const items = ref([])

const slotInfo = computed(() => store.slotInfo('order.attachments'))

watch(
  () => form.value?.attachment_media_ids,
  async ids => {
    const list = Array.isArray(ids) ? ids : []
    const known = new Map(items.value.map(i => [i.id, i]))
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
  if (props.disabled || items.value.length >= MAX_ATTACHMENTS)
    return

  picker.value?.open()
}

function syncModel() {
  form.value.attachment_media_ids = items.value.map(i => Number(i.id))
}

function onSelect(assets) {
  const existing = new Set(items.value.map(i => Number(i.id)))
  for (const asset of assets || []) {
    const id = Number(asset?.id)
    if (id && !existing.has(id) && items.value.length < MAX_ATTACHMENTS) {
      items.value.push(asset)
      existing.add(id)
    }
  }
  syncModel()
}

function removeAt(idx) {
  items.value.splice(idx, 1)
  syncModel()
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
  <VCard>
    <VCardItem>
      <template #title>
        Tệp đính kèm
      </template>
      <template #subtitle>
        {{ items.length }}/{{ MAX_ATTACHMENTS }} tệp thiết kế, ảnh mẫu hoặc chứng từ
      </template>
      <template #append>
        <VBtn
          variant="tonal"
          color="primary"
          size="small"
          prepend-icon="tabler-plus"
          :disabled="props.disabled || items.length >= MAX_ATTACHMENTS"
          @click="openPicker"
        >
          Thêm tệp
        </VBtn>
      </template>
    </VCardItem>

    <VDivider />

    <VCardText>
      <!-- Danh sách tệp đính kèm -->
      <div
        v-if="items.length"
        class="order-attachment-list rounded border"
      >
        <div
          v-for="(item, idx) in items"
          :key="item.id"
          class="order-attachment-list__row d-flex align-center justify-space-between gap-3 px-3 py-2"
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
              :disabled="props.disabled"
              @click="removeAt(idx)"
            />
          </div>
        </div>
      </div>

      <!-- Trạng thái trống -->
      <button
        v-else
        type="button"
        class="order-attachment-empty rounded w-100 d-flex flex-column align-center justify-center py-6 px-4 text-center"
        :disabled="props.disabled"
        @click="openPicker"
      >
        <VIcon
          icon="tabler-paperclip"
          size="24"
          class="mb-1 text-medium-emphasis"
        />
        <span class="text-body-2 text-medium-emphasis">
          Chưa có tệp đính kèm. Nhấn để chọn hoặc tải tệp lên.
        </span>
      </button>

      <div
        v-if="props.errors.attachment_media_ids"
        class="text-caption text-error mt-2"
      >
        {{ props.errors.attachment_media_ids }}
      </div>
    </VCardText>

    <MediaPickerDialog
      ref="picker"
      slot-prop="order.attachments"
      :model-value="form.attachment_media_ids"
      :allowed-kinds="ALLOWED_KINDS"
      :max-items="MAX_ATTACHMENTS"
      multiple
      :title="`Chọn ${slotInfo?.label || 'Tệp đính kèm'}`"
      @select="onSelect"
    />
  </VCard>
</template>

<style scoped lang="scss">
.order-attachment-list__row {
  border-bottom: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));

  &:last-child {
    border-bottom: none;
  }
}

.order-attachment-empty {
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
