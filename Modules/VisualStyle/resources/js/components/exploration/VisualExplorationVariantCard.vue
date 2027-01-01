<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ hiển thị từng phương án trong bộ phối mẫu
  (`VisualExplorationVariantCard`): ảnh theo tỷ lệ, khung chờ tạo ảnh,
  checkbox chọn, bảng màu, tóm tắt, phong cách, lỗi, xem nội dung gửi AI và nút chốt.
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: Trạng thái khóa, tạo lại, màu trạng thái, URL và tỷ lệ ảnh.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Phương án và trạng thái bộ → hiển thị cảnh báo,
  phát toggleCheck, regenerate và select.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, shallowRef } from 'vue'
import VisualPaletteDots from '../VisualPaletteDots.vue'

const props = defineProps({
  variant: { type: Object, required: true },
  aspectRatio: { type: String, default: '1:1' },
  checked: { type: Boolean, default: false },
  packStatus: { type: String, default: 'planned' },
  busy: { type: Boolean, default: false },
})

const emit = defineEmits(['toggleCheck', 'regenerate', 'select'])

const showAiContent = shallowRef(false)
const STATUS_COLORS = { planned: 'secondary', queued: 'info', generating: 'info', ready: 'success', failed: 'error' }

const isPackSelected = computed(() => props.packStatus === 'selected')
const isWorking = computed(() => props.variant.status === 'queued' || props.variant.status === 'generating')
const isActionLocked = computed(() => props.busy || props.packStatus === 'generating' || isWorking.value)
const canRegenerate = computed(() => !isPackSelected.value && (props.variant.status === 'ready' || props.variant.status === 'failed'))
const statusColor = computed(() => STATUS_COLORS[props.variant.status] || 'secondary')
const previewImageUrl = computed(() => props.variant.image?.featured_url || props.variant.image?.thumb_url || props.variant.image?.url || '')
const fullImageUrl = computed(() => props.variant.image?.url || props.variant.image?.featured_url || props.variant.image?.thumb_url || '')

const parsedRatio = computed(() => {
  const parts = String(props.aspectRatio || '1:1').split(':').map(Number)

  return parts.length === 2 && parts[0] > 0 && parts[1] > 0 ? parts[0] / parts[1] : 1
})
</script>

<template>
  <VCard
    class="h-100 d-flex flex-column"
    :class="{ 'exploration-variant-card--selected': variant.is_selected }"
  >
    <VCardText class="d-flex flex-column gap-3 flex-grow-1">
      <div class="d-flex align-start gap-2">
        <VCheckboxBtn
          v-if="!isPackSelected"
          :model-value="checked"
          :disabled="isActionLocked"
          class="flex-0-0"
          @update:model-value="emit('toggleCheck', variant.id)"
        />
        <div class="flex-grow-1 min-w-0">
          <div class="text-subtitle-1 font-weight-medium">
            {{ variant.label }}
          </div>
          <div class="d-flex flex-wrap align-center gap-1 mt-1">
            <VChip
              size="small"
              variant="tonal"
              :color="statusColor"
            >
              {{ variant.status_label || variant.status }}
            </VChip>
            <VChip
              v-if="variant.is_selected"
              size="small"
              variant="flat"
              color="success"
              prepend-icon="tabler-check"
            >
              Đã chốt
            </VChip>
          </div>
        </div>
      </div>

      <a
        v-if="!isWorking && previewImageUrl"
        :href="fullImageUrl"
        target="_blank"
        rel="noopener noreferrer"
        class="d-block rounded border overflow-hidden"
        title="Mở ảnh gốc ở tab mới"
      >
        <VImg
          :src="previewImageUrl"
          :aspect-ratio="parsedRatio"
          max-height="420"
          :cover="false"
        />
      </a>
      <div
        v-else
        class="exploration-variant-frame rounded border d-flex flex-column align-center justify-center gap-2 pa-4 text-medium-emphasis"
      >
        <VProgressCircular
          v-if="isWorking"
          indeterminate
          color="primary"
          size="32"
        />
        <VIcon
          v-else
          :icon="variant.status === 'failed' ? 'tabler-photo-off' : 'tabler-photo'"
          size="32"
        />
        <span class="text-body-2">
          {{ isWorking ? (variant.status === 'queued' ? 'Đang xếp hàng tạo ảnh...' : 'Đang tạo ảnh...') : (variant.status === 'failed' ? 'Tạo ảnh thất bại' : 'Chưa tạo ảnh') }}
        </span>
      </div>

      <VisualPaletteDots :hexes="variant.palette_hex" />
      <div
        v-if="variant.rationale"
        class="text-body-2"
      >
        {{ variant.rationale }}
      </div>
      <div
        v-if="variant.style?.name"
        class="d-flex align-center gap-1 text-caption text-medium-emphasis"
      >
        <VIcon
          icon="tabler-palette"
          size="16"
        />
        <span>Phong cách: {{ variant.style.name }}</span>
      </div>

      <div
        v-for="(warning, index) in variant.warnings"
        :key="index"
        class="d-flex align-start gap-2 text-body-2"
        :class="warning.severity === 'error' ? 'text-error' : warning.severity === 'warning' ? 'text-warning' : 'text-info'"
      >
        <VIcon
          icon="tabler-alert-triangle"
          size="18"
        />
        <span>{{ warning.message }}</span>
      </div>
      <VAlert
        v-if="variant.error_message"
        type="error"
        variant="tonal"
        density="compact"
      >
        {{ variant.error_message }}
      </VAlert>

      <div v-if="variant.prompt">
        <VBtn
          type="button"
          variant="text"
          color="secondary"
          size="small"
          :prepend-icon="showAiContent ? 'tabler-chevron-up' : 'tabler-chevron-down'"
          @click="showAiContent = !showAiContent"
        >
          Xem nội dung gửi AI
        </VBtn>
        <VExpandTransition>
          <div
            v-show="showAiContent"
            class="exploration-ai-content text-caption text-medium-emphasis pa-2 mt-1 rounded border"
          >
            {{ variant.prompt }}
          </div>
        </VExpandTransition>
      </div>

      <div class="d-flex flex-wrap gap-2 mt-auto pt-2">
        <VBtn
          v-if="canRegenerate"
          type="button"
          variant="tonal"
          color="secondary"
          size="small"
          prepend-icon="tabler-refresh"
          :disabled="isActionLocked"
          @click="emit('regenerate', variant)"
        >
          Tạo lại ảnh
        </VBtn>
        <VBtn
          v-if="!variant.is_selected"
          type="button"
          :variant="isPackSelected ? 'tonal' : 'flat'"
          color="primary"
          size="small"
          prepend-icon="tabler-check"
          :disabled="isActionLocked"
          @click="emit('select', variant)"
        >
          {{ isPackSelected ? 'Đổi sang mẫu này' : 'Chốt mẫu này' }}
        </VBtn>
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped>
.exploration-variant-card--selected { outline: 2px solid rgb(var(--v-theme-success)); }
.exploration-variant-frame { min-block-size: 160px; background-color: rgba(var(--v-theme-on-surface), 0.03); }
.exploration-ai-content { white-space: pre-wrap; word-break: break-word; }
</style>
