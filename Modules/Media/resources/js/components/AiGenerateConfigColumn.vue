<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột trái cấu hình tham số tạo ảnh AI trong AiGenerateImageDialog.
  =====================================================================
  Chứa Mô tả + nút Gợi ý prompt, Prompt*, khung kéo thả Ảnh tham chiếu,
  lưới Tỷ lệ khung hình, lưới Phong cách hình ảnh, chọn Model & Số lượng ảnh.
  =====================================================================
-->
<script setup>
import { nextTick, ref, useId } from 'vue'
import AppSelect from '@core/components/app-form-elements/AppSelect.vue'
import AppTextarea from '@core/components/app-form-elements/AppTextarea.vue'
import {
  MEDIA_AI_BATCH_COUNT_OPTIONS,
  MEDIA_AI_VISUAL_STYLES,
} from '../data/mediaAiStaticData'

const props = defineProps({
  promptText: { type: String, default: '' },
  aiPromptText: { type: String, default: '' },
  promptError: { type: String, default: '' },
  referenceImage: { type: Object, default: null },
  referenceError: { type: String, default: '' },
  referenceImageMetaText: { type: String, default: '' },
  aspectRatios: { type: Array, default: () => [] },
  selectedRatio: { type: String, default: '1:1' },
  selectedStyle: { type: String, default: 'watercolor' },
  selectedModel: { type: [Number, String], default: null },
  batchCount: { type: Number, default: 4 },
  modelSelectOptions: { type: Array, default: () => [] },
  modelsLoading: { type: Boolean, default: false },
  modelsLoadError: { type: String, default: '' },
  hasNoAvailableModel: { type: Boolean, default: false },
  isSuggestingPrompt: { type: Boolean, default: false },
  isBusy: { type: Boolean, default: false },
})

const emit = defineEmits([
  'update:promptText',
  'update:aiPromptText',
  'update:selectedRatio',
  'update:selectedStyle',
  'update:selectedModel',
  'update:batchCount',
  'suggestPrompt',
  'selectReferenceFile',
  'clearReference',
  'retryModels',
])

const descriptionInputId = useId()
const referenceInputId = useId()
const ratioGroupId = useId()
const styleGroupId = useId()

const promptInputRef = ref(null)
const referenceFileInput = ref(null)
const isReferenceDragging = ref(false)

function focusPromptInput() {
  nextTick(() => {
    promptInputRef.value?.$el?.querySelector('textarea')?.focus()
  })
}

function onPickReferenceImage() {
  if (!props.isBusy)
    referenceFileInput.value?.click()
}

function onReferenceFileChange(event) {
  const file = event.target?.files?.[0]
  if (file)
    emit('selectReferenceFile', file)

  if (event.target)
    event.target.value = ''
}

function onReferenceDragOver() {
  if (!props.isBusy)
    isReferenceDragging.value = true
}

function onReferenceDragLeave(event) {
  if (!event.currentTarget?.contains(event.relatedTarget))
    isReferenceDragging.value = false
}

function onReferenceDrop(event) {
  isReferenceDragging.value = false
  if (props.isBusy)
    return

  const file = event.dataTransfer?.files?.[0]
  if (file)
    emit('selectReferenceFile', file)
}

function onClearReference() {
  if (referenceFileInput.value)
    referenceFileInput.value.value = ''
  emit('clearReference')
}

defineExpose({ focusPromptInput })
</script>

<template>
  <VCol
    cols="12"
    md="6"
    class="px-5 py-4 ai-generate-left"
  >
    <div class="d-flex flex-column ga-3">
      <!-- 1. Mô tả hình ảnh -->
      <div>
        <div class="d-flex align-center justify-space-between ga-2 mb-2">
          <VLabel
            :for="descriptionInputId"
            class="text-body-2 font-weight-medium text-high-emphasis"
          >
            Mô tả hình ảnh
          </VLabel>
          <VBtn
            size="small"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-wand"
            :loading="isSuggestingPrompt"
            :disabled="isBusy"
            @click="emit('suggestPrompt')"
          >
            Gợi ý prompt
          </VBtn>
        </div>

        <AppTextarea
          :id="descriptionInputId"
          :model-value="promptText"
          rows="3"
          maxlength="1000"
          counter="1000"
          persistent-counter
          persistent-placeholder
          no-resize
          placeholder="Ví dụ: Tem dán đồ uống &quot;Olong Sen Kem Nhãn&quot;, phong cách mực nước vẽ tay, màu tươi sáng, nền trắng, có hoa sen, hạt sen và nhãn, chữ nâu mềm mại, bố cục hài hòa."
          @update:model-value="emit('update:promptText', $event ?? '')"
        />
      </div>

      <!-- 2. Prompt -->
      <AppTextarea
        ref="promptInputRef"
        :model-value="aiPromptText"
        label="Prompt *"
        rows="3"
        maxlength="2000"
        counter="2000"
        persistent-counter
        persistent-placeholder
        no-resize
        required
        :error-messages="promptError"
        :aria-invalid="Boolean(promptError)"
        placeholder="Nhập hoặc bấm Gợi ý prompt để AI tạo (ví dụ: Minh họa màu nước tem dán đồ uống &quot;Olong Sen Kem Nhãn&quot; với hoa sen, hạt sen và nhãn, nền trắng sáng, bố cục hài hòa)."
        @update:model-value="emit('update:aiPromptText', $event ?? '')"
      />

      <!-- 3. Ảnh tham chiếu -->
      <div>
        <div class="d-flex align-center justify-space-between ga-2 mb-2">
          <VLabel
            :for="referenceInputId"
            class="text-body-2 font-weight-medium text-high-emphasis"
          >
            Ảnh tham chiếu
          </VLabel>
          <span class="text-caption text-medium-emphasis">
            Tùy chọn • JPG, PNG, WEBP (tối đa 10 MB)
          </span>
        </div>

        <input
          :id="referenceInputId"
          ref="referenceFileInput"
          type="file"
          accept=".jpg,.jpeg,.png,.webp,.avif,.gif,.bmp"
          class="d-none"
          @change="onReferenceFileChange"
        >

        <div
          v-if="!referenceImage"
          class="ai-ref-dropzone"
          :class="{
            'ai-ref-dropzone--dragging': isReferenceDragging,
            'ai-ref-dropzone--disabled': isBusy,
          }"
          @click="onPickReferenceImage"
          @dragenter.prevent="onReferenceDragOver"
          @dragover.prevent="onReferenceDragOver"
          @dragleave="onReferenceDragLeave"
          @drop.prevent="onReferenceDrop"
        >
          <div class="ai-ref-dropzone__content">
            <VAvatar
              color="primary"
              variant="tonal"
              size="38"
              rounded="lg"
              class="flex-shrink-0"
            >
              <VIcon
                icon="tabler-photo-plus"
                size="20"
              />
            </VAvatar>

            <div class="ai-ref-dropzone__text">
              <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate">
                Kéo thả hoặc chọn ảnh tham chiếu
              </div>
              <div class="text-caption text-medium-emphasis text-truncate">
                Dùng làm ảnh mẫu bố cục hoặc phong cách cho AI
              </div>
            </div>
          </div>

          <VBtn
            variant="tonal"
            color="primary"
            size="small"
            prepend-icon="tabler-upload"
            class="flex-shrink-0"
            :disabled="isBusy"
            @click.stop="onPickReferenceImage"
          >
            Chọn ảnh
          </VBtn>
        </div>

        <div
          v-else
          class="ai-ref-card"
          :class="{ 'ai-ref-card--dragging': isReferenceDragging }"
          @dragenter.prevent="onReferenceDragOver"
          @dragover.prevent="onReferenceDragOver"
          @dragleave="onReferenceDragLeave"
          @drop.prevent="onReferenceDrop"
        >
          <div class="ai-ref-card__thumb">
            <img
              :src="referenceImage.previewUrl"
              :alt="referenceImage.name"
              class="ai-ref-card__img"
            >
          </div>

          <div class="ai-ref-card__info">
            <div class="text-body-2 font-weight-medium text-high-emphasis text-truncate">
              {{ referenceImage.name }}
            </div>
            <div class="text-caption text-medium-emphasis text-truncate">
              {{ referenceImageMetaText || 'Ảnh tham chiếu đã chọn' }}
            </div>
          </div>

          <div class="d-flex align-center ga-1 flex-shrink-0">
            <VBtn
              variant="tonal"
              color="primary"
              size="small"
              prepend-icon="tabler-replace"
              :disabled="isBusy"
              @click="onPickReferenceImage"
            >
              Đổi ảnh
            </VBtn>
            <VBtn
              variant="tonal"
              color="error"
              size="small"
              class="ai-ref-card__remove"
              aria-label="Xóa ảnh tham chiếu"
              :disabled="isBusy"
              @click="onClearReference"
            >
              <VIcon
                icon="tabler-trash"
                size="16"
              />
              <VTooltip
                activator="parent"
                location="top"
              >
                Bỏ ảnh tham chiếu
              </VTooltip>
            </VBtn>
          </div>
        </div>

        <div
          v-if="referenceError"
          class="text-caption text-error mt-1"
          role="alert"
        >
          {{ referenceError }}
        </div>
      </div>

      <!-- 4. Tỷ lệ khung hình -->
      <div
        role="group"
        :aria-labelledby="ratioGroupId"
      >
        <span
          :id="ratioGroupId"
          class="d-block text-body-2 font-weight-medium text-high-emphasis mb-2"
        >
          Tỷ lệ khung hình
        </span>
        <div class="ai-ratio-grid">
          <button
            v-for="ratio in aspectRatios"
            :key="ratio.value"
            type="button"
            class="ai-ratio-card"
            :class="{ 'ai-ratio-card--selected': selectedRatio === ratio.value }"
            :aria-pressed="selectedRatio === ratio.value"
            :disabled="isBusy"
            @click="emit('update:selectedRatio', ratio.value)"
          >
            <VAvatar
              v-if="selectedRatio === ratio.value"
              color="primary"
              size="18"
              class="ai-ratio-card__badge"
            >
              <VIcon
                icon="tabler-check"
                size="12"
              />
            </VAvatar>

            <div
              class="ai-ratio-card__preview"
              aria-hidden="true"
            >
              <span
                class="ai-ratio-card__shape"
                :style="{ inlineSize: `${ratio.boxWidth}px`, blockSize: `${ratio.boxHeight}px` }"
              />
            </div>
            <span class="text-caption font-weight-semibold text-high-emphasis">
              {{ ratio.value }}
            </span>
            <span class="text-caption text-medium-emphasis">
              {{ ratio.label }}
            </span>
          </button>
        </div>
      </div>

      <!-- 5. Phong cách hình ảnh -->
      <div
        role="group"
        :aria-labelledby="styleGroupId"
      >
        <span
          :id="styleGroupId"
          class="d-block text-body-2 font-weight-medium text-high-emphasis mb-2"
        >
          Phong cách hình ảnh
        </span>
        <div class="ai-style-grid">
          <button
            v-for="styleItem in MEDIA_AI_VISUAL_STYLES"
            :key="styleItem.value"
            type="button"
            class="ai-style-card"
            :class="{ 'ai-style-card--selected': selectedStyle === styleItem.value }"
            :aria-pressed="selectedStyle === styleItem.value"
            @click="emit('update:selectedStyle', styleItem.value)"
          >
            <div class="ai-style-card__thumb">
              <VImg
                :src="styleItem.image"
                alt=""
                height="56"
                cover
              >
                <template #error>
                  <div class="d-flex align-center justify-center h-100 w-100 ai-style-card__fallback">
                    <VIcon
                      icon="tabler-photo"
                      size="20"
                      class="text-disabled"
                    />
                  </div>
                </template>
              </VImg>
              <VAvatar
                v-if="selectedStyle === styleItem.value"
                color="primary"
                size="18"
                class="ai-style-card__badge"
              >
                <VIcon
                  icon="tabler-check"
                  size="12"
                />
              </VAvatar>
            </div>
            <span class="ai-style-card__title text-caption font-weight-medium text-high-emphasis">
              {{ styleItem.title }}
            </span>
          </button>
        </div>
      </div>

      <!-- 6. Model tạo ảnh & Số lượng ảnh tạo -->
      <VRow>
        <VCol
          cols="12"
          sm="7"
        >
          <AppSelect
            :model-value="selectedModel"
            label="Model tạo ảnh"
            :items="modelSelectOptions"
            :loading="modelsLoading"
            :disabled="isBusy || modelsLoading || hasNoAvailableModel"
            persistent-placeholder
            placeholder="Chọn model AI tạo ảnh"
            prepend-inner-icon="tabler-cpu"
            @update:model-value="emit('update:selectedModel', $event)"
          />
        </VCol>

        <VCol
          cols="12"
          sm="5"
        >
          <AppSelect
            :model-value="batchCount"
            label="Số lượng ảnh tạo"
            :items="MEDIA_AI_BATCH_COUNT_OPTIONS"
            :disabled="isBusy"
            persistent-placeholder
            placeholder="Chọn số lượng ảnh tạo"
            prepend-inner-icon="tabler-photo-plus"
            @update:model-value="emit('update:batchCount', Number($event))"
          />
        </VCol>
      </VRow>

      <VAlert
        v-if="modelsLoadError"
        variant="tonal"
        color="error"
        role="alert"
      >
        <div class="d-flex flex-wrap align-center justify-space-between ga-2">
          <span>{{ modelsLoadError }}</span>
          <VBtn
            size="x-small"
            variant="tonal"
            color="error"
            @click="emit('retryModels')"
          >
            Thử lại
          </VBtn>
        </div>
      </VAlert>

      <VAlert
        v-else-if="hasNoAvailableModel"
        variant="tonal"
        color="warning"
        role="status"
      >
        Chưa có model AI hỗ trợ tạo ảnh nào được bật trong CoreAi. Vui lòng kích hoạt model trước khi tạo ảnh.
      </VAlert>
    </div>
  </VCol>
</template>

<style scoped lang="scss">
.ai-generate-left {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  min-inline-size: 0;

  @media (min-width: 960px) {
    align-self: stretch;
    block-size: 100%;
    border-block-end: none;
    border-inline-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
    min-block-size: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
    scrollbar-gutter: stable;
    scrollbar-width: thin;
  }
}

.ai-ratio-grid {
  display: grid;
  gap: 8px;
  grid-template-columns: repeat(auto-fit, minmax(84px, 1fr));

  @media (min-width: 600px) {
    grid-template-columns: repeat(5, minmax(0, 1fr));
  }
}

.ai-ref-dropzone {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  border: 1px dashed rgba(var(--v-border-color), calc(var(--v-border-opacity) + 0.12));
  border-radius: 8px;
  background-color: rgba(var(--v-theme-on-surface), 0.02);
  cursor: pointer;
  padding: 10px 12px;
  transition: border-color 0.18s ease, background-color 0.18s ease;

  &:hover:not(.ai-ref-dropzone--disabled),
  &--dragging {
    border-color: rgb(var(--v-theme-primary));
    background-color: rgba(var(--v-theme-primary), 0.06);
  }

  &--disabled {
    cursor: not-allowed;
    opacity: 0.6;
  }
}

.ai-ref-dropzone__content {
  display: flex;
  flex: 1 1 0%;
  align-items: center;
  gap: 12px;
  min-inline-size: 0;
}

.ai-ref-dropzone__text,
.ai-ref-card__info {
  flex: 1 1 auto;
  min-inline-size: 0;
}

.ai-ref-card {
  display: flex;
  align-items: center;
  gap: 12px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  background-color: rgb(var(--v-theme-surface));
  padding: 8px 10px;
  transition: border-color 0.18s ease, background-color 0.18s ease;

  &--dragging {
    border-color: rgb(var(--v-theme-primary));
    background-color: rgba(var(--v-theme-primary), 0.06);
  }
}

.ai-ref-card__thumb {
  flex: 0 0 auto;
  overflow: hidden;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  block-size: 46px;
  inline-size: 46px;
}

.ai-ref-card__img {
  display: block;
  block-size: 100%;
  inline-size: 100%;
  object-fit: cover;
}

.ai-ref-card__remove {
  border-radius: 6px;
  block-size: 30px;
  inline-size: 32px;
  min-inline-size: 32px;
  padding: 0;
}

.ai-ratio-card {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  background-color: rgb(var(--v-theme-surface));
  cursor: pointer;
  padding-block: 10px;
  padding-inline: 6px;
  text-align: center;
  transition: border-color 0.18s ease, background-color 0.18s ease, box-shadow 0.18s ease;

  &:hover:not(:disabled) {
    border-color: rgba(var(--v-theme-primary), 0.5);
  }

  &:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.65;
  }

  &--selected {
    border-color: rgb(var(--v-theme-primary));
    background-color: rgba(var(--v-theme-primary), 0.08);
    box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
  }
}

.ai-ratio-card__badge {
  position: absolute;
  inset-block-start: -7px;
  inset-inline-end: -7px;
}

.ai-ratio-card__preview {
  display: flex;
  align-items: center;
  justify-content: center;
  block-size: 22px;
  margin-block-end: 6px;
}

.ai-ratio-card__shape {
  border: 1.5px solid rgba(var(--v-theme-on-surface), 0.45);
  border-radius: 3px;
  transition: border-color 0.18s ease, background-color 0.18s ease;
}

.ai-ratio-card--selected .ai-ratio-card__shape {
  border-color: rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.14);
}

.ai-style-grid {
  display: grid;
  gap: 8px;
  grid-template-columns: repeat(auto-fit, minmax(90px, 1fr));

  @media (min-width: 600px) {
    grid-template-columns: repeat(5, minmax(0, 1fr));
  }
}

.ai-style-card {
  display: flex;
  flex-direction: column;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  background-color: rgb(var(--v-theme-surface));
  cursor: pointer;
  overflow: hidden;
  padding: 0;
  text-align: center;
  transition: border-color 0.18s ease, box-shadow 0.18s ease;

  &:hover {
    border-color: rgba(var(--v-theme-primary), 0.5);
  }

  &:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
  }

  &--selected {
    border-color: rgb(var(--v-theme-primary));
    box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
  }
}

.ai-style-card__thumb {
  position: relative;
  inline-size: 100%;
}

.ai-style-card__fallback {
  background-color: rgba(var(--v-theme-on-surface), 0.06);
}

.ai-style-card__badge {
  position: absolute;
  inset-block-start: 4px;
  inset-inline-end: 4px;
}

.ai-style-card__title {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  padding: 6px;
}
</style>
