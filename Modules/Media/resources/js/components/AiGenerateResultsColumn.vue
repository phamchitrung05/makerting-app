<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột phải hiển thị kết quả tạo ảnh AI trong AiGenerateImageDialog.
  =====================================================================
  Hiển thị thanh tiêu đề, công tắc xem Lưới/Danh sách, Empty state,
  lưới/danh sách ảnh preview kèm nút Yêu thích / Tải về và khung chờ pending.
  =====================================================================
-->
<script setup>
defineProps({
  resultHeaderSubtitle: { type: String, default: '' },
  resultViewMode: { type: String, default: 'grid' },
  generatedResults: { type: Array, default: () => [] },
  selectedResultId: { type: String, default: null },
  selectedResult: { type: Object, default: null },
  pendingSlotsCount: { type: Number, default: 0 },
  aiPromptText: { type: String, default: '' },
  selectedModelTitle: { type: String, default: '' },
  currentResolutionText: { type: String, default: '' },
  isGenerating: { type: Boolean, default: false },
  isSuggestingPrompt: { type: Boolean, default: false },
  isSaving: { type: Boolean, default: false },
  isBusy: { type: Boolean, default: false },
  hasNoAvailableModel: { type: Boolean, default: false },
  modelsLoading: { type: Boolean, default: false },
})

const emit = defineEmits([
  'update:resultViewMode',
  'selectResult',
  'generate',
  'downloadSelected',
  'downloadItem',
  'toggleLike',
])
</script>

<template>
  <VCol
    cols="12"
    md="6"
    class="ai-generate-right"
  >
    <div class="ai-generate-right__header pa-5 pb-4">
      <div class="d-flex flex-wrap align-center justify-space-between ga-3">
        <div>
          <h3 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-0">
            Kết quả tạo ảnh
          </h3>
          <p class="text-caption text-medium-emphasis mb-0">
            {{ resultHeaderSubtitle }}
          </p>
        </div>

        <div class="d-flex flex-wrap align-center ga-2">
          <div
            class="ai-view-toggle"
            role="group"
            aria-label="Chế độ xem kết quả"
          >
            <VBtn
              size="small"
              class="ai-view-toggle__btn"
              aria-label="Xem dạng lưới"
              :aria-pressed="resultViewMode === 'grid'"
              :variant="resultViewMode === 'grid' ? 'flat' : 'text'"
              :color="resultViewMode === 'grid' ? 'primary' : 'secondary'"
              @click="emit('update:resultViewMode', 'grid')"
            >
              <VIcon
                icon="tabler-layout-grid"
                size="18"
              />
              <VTooltip
                activator="parent"
                location="top"
              >
                Dạng lưới
              </VTooltip>
            </VBtn>
            <VBtn
              size="small"
              class="ai-view-toggle__btn"
              aria-label="Xem dạng danh sách"
              :aria-pressed="resultViewMode === 'list'"
              :variant="resultViewMode === 'list' ? 'flat' : 'text'"
              :color="resultViewMode === 'list' ? 'primary' : 'secondary'"
              @click="emit('update:resultViewMode', 'list')"
            >
              <VIcon
                icon="tabler-list"
                size="18"
              />
              <VTooltip
                activator="parent"
                location="top"
              >
                Dạng danh sách
              </VTooltip>
            </VBtn>
          </div>

          <VBtn
            variant="tonal"
            color="secondary"
            size="small"
            class="ai-toolbar-icon-btn"
            aria-label="Tải về ảnh đang chọn"
            :disabled="isBusy || !selectedResult"
            @click="emit('downloadSelected')"
          >
            <VIcon
              icon="tabler-download"
              size="18"
            />
            <VTooltip
              activator="parent"
              location="top"
            >
              Tải về ảnh đang chọn
            </VTooltip>
          </VBtn>

          <VBtn
            color="primary"
            variant="flat"
            size="small"
            :prepend-icon="generatedResults.length === 0 && !isGenerating ? 'tabler-sparkles' : 'tabler-refresh'"
            class="ai-toolbar-action-btn"
            :loading="isGenerating"
            :disabled="isSuggestingPrompt || isSaving || hasNoAvailableModel || modelsLoading"
            @click="emit('generate')"
          >
            {{ generatedResults.length === 0 && !isGenerating ? 'Tạo ảnh' : 'Tạo lại' }}
          </VBtn>
        </div>
      </div>
    </div>

    <VDivider class="flex-shrink-0" />

    <div class="ai-generate-right__scroll pa-5">
      <!-- Empty state khi chưa tạo ảnh lần nào -->
      <div
        v-if="!isGenerating && generatedResults.length === 0"
        class="ai-empty-state"
      >
        <VAvatar
          color="primary"
          variant="tonal"
          size="56"
          rounded="xl"
          class="mb-4"
        >
          <VIcon
            icon="tabler-sparkles"
            size="28"
          />
        </VAvatar>

        <h4 class="text-subtitle-1 font-weight-semibold text-high-emphasis mb-1">
          Chưa có ảnh nào được tạo
        </h4>
        <p class="text-body-2 text-medium-emphasis mb-5 ai-empty-state__desc">
          Nhập Prompt ở cột trái, chọn tỷ lệ khung hình, model tạo ảnh và số lượng mong muốn rồi bấm nút bên dưới để AI bắt đầu vẽ.
        </p>

        <VBtn
          color="primary"
          variant="flat"
          prepend-icon="tabler-sparkles"
          :disabled="isSuggestingPrompt || hasNoAvailableModel || modelsLoading || isSaving"
          @click="emit('generate')"
        >
          Tạo ảnh
        </VBtn>
      </div>

      <!-- Danh sách ảnh thật + khung chờ khi đang sinh nhiều ảnh -->
      <div
        v-else
        :class="resultViewMode === 'grid' ? 'ai-results-grid' : 'ai-results-list'"
      >
        <div
          v-for="(item, index) in generatedResults"
          :key="item.preview_id"
          class="ai-result-card"
          :class="[
            resultViewMode === 'list' ? 'ai-result-card--list' : 'ai-result-card--grid',
            { 'ai-result-card--selected': selectedResultId === item.preview_id },
          ]"
        >
          <button
            type="button"
            class="ai-result-card__trigger"
            :aria-label="`Chọn phương án ảnh ${index + 1}`"
            :aria-pressed="selectedResultId === item.preview_id"
            @click="emit('selectResult', item.preview_id)"
          >
            <div class="ai-result-card__canvas">
              <VAvatar
                v-if="selectedResultId === item.preview_id"
                color="primary"
                size="22"
                class="ai-result-card__check"
              >
                <VIcon
                  icon="tabler-check"
                  size="13"
                />
              </VAvatar>

              <VChip
                v-if="item.savedAssetId"
                color="success"
                size="x-small"
                variant="flat"
                prepend-icon="tabler-check"
                class="ai-result-card__saved-badge"
              >
                Đã lưu
              </VChip>

              <img
                :src="item.preview_url"
                :alt="`Ảnh AI phương án ${index + 1}`"
                decoding="async"
                class="ai-result-card__img"
              >
            </div>

            <div
              v-if="resultViewMode === 'list'"
              class="ai-result-card__meta"
            >
              <div class="d-flex flex-wrap align-center ga-2 mb-1">
                <span class="text-body-2 font-weight-semibold text-high-emphasis">
                  Phương án #{{ index + 1 }}
                </span>
                <VChip
                  v-if="selectedResultId === item.preview_id"
                  size="x-small"
                  color="primary"
                  variant="tonal"
                  prepend-icon="tabler-check"
                >
                  Đang chọn
                </VChip>
                <VChip
                  v-if="item.savedAssetId"
                  size="x-small"
                  color="success"
                  variant="tonal"
                  prepend-icon="tabler-folder-check"
                >
                  Đã lưu
                </VChip>
              </div>
              <div class="text-caption text-medium-emphasis mb-1">
                {{ item.resolutionText }} • {{ item.modelName }}
              </div>
              <div class="text-caption text-medium-emphasis text-truncate">
                {{ aiPromptText }}
              </div>
            </div>
          </button>

          <div class="ai-result-card__actions">
            <VBtn
              size="x-small"
              variant="flat"
              class="ai-result-action-btn"
              :color="item.liked ? 'error' : 'surface'"
              :aria-label="item.liked ? `Bỏ thích phương án ${index + 1}` : `Yêu thích phương án ${index + 1}`"
              :aria-pressed="item.liked"
              @click="emit('toggleLike', item)"
            >
              <VIcon
                :icon="item.liked ? 'tabler-heart-filled' : 'tabler-heart'"
                size="16"
              />
              <VTooltip
                activator="parent"
                location="top"
              >
                {{ item.liked ? 'Bỏ yêu thích' : 'Yêu thích' }}
              </VTooltip>
            </VBtn>

            <VBtn
              size="x-small"
              variant="flat"
              color="surface"
              class="ai-result-action-btn"
              :aria-label="`Tải xuống phương án ${index + 1}`"
              :disabled="isBusy"
              @click="emit('downloadItem', item)"
            >
              <VIcon
                icon="tabler-download"
                size="16"
              />
              <VTooltip
                activator="parent"
                location="top"
              >
                Tải xuống
              </VTooltip>
            </VBtn>
          </div>
        </div>

        <!-- Placeholder từng ô đang đợi AI sinh xong trong batch -->
        <div
          v-for="slot in pendingSlotsCount"
          :key="`pending-${slot}`"
          class="ai-result-card ai-result-card--pending"
          :class="resultViewMode === 'list' ? 'ai-result-card--list' : 'ai-result-card--grid'"
          aria-busy="true"
        >
          <div class="ai-result-card__canvas ai-result-card__canvas--pending">
            <div class="d-flex flex-column align-center justify-center h-100 ga-2">
              <VProgressCircular
                indeterminate
                color="primary"
                size="28"
                width="3"
              />
              <span
                v-if="resultViewMode === 'grid'"
                class="text-caption text-medium-emphasis"
              >
                Đang tạo ảnh...
              </span>
            </div>
          </div>
          <div
            v-if="resultViewMode === 'list'"
            class="ai-result-card__meta"
          >
            <div class="text-body-2 font-weight-medium text-medium-emphasis">
              Đang xử lý ảnh AI...
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ selectedModelTitle }} • {{ currentResolutionText }}
            </div>
          </div>
        </div>
      </div>
    </div>
  </VCol>
</template>

<style scoped lang="scss">
.ai-generate-right {
  display: flex;
  flex-direction: column;
  background-color: rgba(var(--v-theme-on-surface), 0.02);
  min-inline-size: 0;

  @media (min-width: 960px) {
    align-self: stretch;
    block-size: 100%;
    min-block-size: 0;
    overflow: hidden;
  }
}

.ai-generate-right__header {
  flex: 0 0 auto;
}

.ai-generate-right__scroll {
  display: flex;
  flex-direction: column;
  max-block-size: 420px;
  overflow-y: auto;
  overscroll-behavior: contain;
  scrollbar-gutter: stable;
  scrollbar-width: thin;

  @media (min-width: 960px) {
    flex: 1 1 0%;
    max-block-size: none;
    min-block-size: 0;
  }
}

.ai-empty-state {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  border: 1px dashed rgba(var(--v-border-color), calc(var(--v-border-opacity) + 0.1));
  border-radius: 12px;
  background-color: rgba(var(--v-theme-surface), 0.72);
  min-block-size: 300px;
  padding: 32px 24px;
  text-align: center;
}

.ai-empty-state__desc {
  max-inline-size: 380px;
}

.ai-view-toggle {
  display: inline-flex;
  align-items: center;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  overflow: hidden;
}

.ai-view-toggle__btn {
  border-radius: 0;
  block-size: 32px;
  inline-size: 34px;
  min-inline-size: 34px;
  padding: 0;
}

.ai-toolbar-icon-btn {
  border-radius: 6px;
  block-size: 32px;
  inline-size: 34px;
  min-inline-size: 34px;
  padding: 0;
}

.ai-toolbar-action-btn {
  border-radius: 6px;
  block-size: 32px;
}

.ai-results-grid {
  display: grid;
  gap: 16px;
  grid-template-columns: minmax(0, 1fr);

  @media (min-width: 600px) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.ai-results-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.ai-result-card {
  position: relative;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 10px;
  background-color: rgb(var(--v-theme-surface));
  overflow: hidden;
  transition: border-color 0.18s ease, box-shadow 0.18s ease;

  &:hover:not(.ai-result-card--pending) {
    border-color: rgba(var(--v-theme-primary), 0.5);
  }

  &--selected {
    border-color: rgb(var(--v-theme-primary));
    box-shadow: 0 0 0 1px rgb(var(--v-theme-primary));
  }

  &--list {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 12px;
  }

  &--pending {
    border-style: dashed;
  }
}

.ai-result-card__trigger {
  position: relative;
  display: block;
  border: 0;
  background: transparent;
  cursor: pointer;
  inline-size: 100%;
  padding: 0;

  &:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: -2px;
  }
}

.ai-result-card--list .ai-result-card__trigger {
  display: flex;
  flex: 1 1 auto;
  align-items: center;
  gap: 14px;
  min-inline-size: 0;
}

.ai-result-card__canvas {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  aspect-ratio: 1 / 1;
  background-color: rgba(var(--v-theme-on-surface), 0.03);
  overflow: hidden;
  padding: 8px;
}

.ai-result-card--list .ai-result-card__canvas {
  flex: 0 0 auto;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  block-size: 84px;
  inline-size: 84px;
  padding: 4px;
}

.ai-result-card__img {
  display: block;
  border-radius: 6px;
  block-size: 100%;
  inline-size: 100%;
  object-fit: contain;
}

.ai-result-card--list .ai-result-card__img {
  object-fit: cover;
}

.ai-result-card__meta {
  flex: 1 1 auto;
  min-inline-size: 0;
  text-align: start;
}

.ai-result-card__check {
  position: absolute;
  z-index: 2;
  inset-block-start: 10px;
  inset-inline-start: 10px;
}

.ai-result-card--list .ai-result-card__check {
  inset-block-start: 4px;
  inset-inline-start: 4px;
}

.ai-result-card__saved-badge {
  position: absolute;
  z-index: 2;
  inset-block-end: 10px;
  inset-inline-start: 10px;
}

.ai-result-card--list .ai-result-card__saved-badge {
  display: none;
}

.ai-result-card__actions {
  display: flex;
  align-items: center;
  gap: 6px;
}

.ai-result-card--grid .ai-result-card__actions {
  position: absolute;
  z-index: 2;
  inset-block-start: 8px;
  inset-inline-end: 8px;
}

.ai-result-card--list .ai-result-card__actions {
  flex: 0 0 auto;
}

.ai-result-action-btn {
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  block-size: 30px;
  box-shadow: 0 2px 6px rgba(var(--v-shadow-key-umbra-color), 0.08);
  inline-size: 30px;
  min-inline-size: 30px;
  padding: 0;
}
</style>
