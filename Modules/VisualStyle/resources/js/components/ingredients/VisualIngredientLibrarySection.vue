<!--
  =====================================================================
  CHỨC NĂNG FILE: Khu vực 1 — Kho Chất liệu Thiết kế 5 Ngăn đã lưu
  (`VisualIngredientLibrarySection`).
  =====================================================================
  - Lọc theo 5 ngăn, nguồn ảnh, trạng thái giải mã DNA & từ khóa.
  - Hỗ trợ kéo thả file / chọn ảnh tải lên / Dán nhanh `Ctrl + V` (0đ LLM).
  - Mỗi thẻ hiển thị ảnh thoáng rộng (Masonry/Grid), nhãn trạng thái DNA &
  Vector tìm theo nghĩa, mô tả tìm kiếm rút gọn, bảng màu CIE Lab,
  nút Cắt ảnh, Tương tự (Google Lens) và một nút chính (Giải mã DNA hoặc
  Tạo Style nháp); việc phụ (sửa, giải mã lại, gỡ) nằm trong menu ba chấm.
  =====================================================================
-->
<script setup>
import { computed, useTemplateRef } from 'vue'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'
import { visualIngredientDnaBadge } from '../../utils/visualIngredientStatus'
import VisualReferenceThumb from '../VisualReferenceThumb.vue'

const props = defineProps({
  items: { type: Array, default: () => [] },
  categoryCounts: { type: Object, default: () => ({}) },
  pagination: { type: Object, required: true },
  selectedIds: { type: Array, default: () => [] },
  loading: { type: Boolean, default: false },
  uploadingPaste: { type: Boolean, default: false },
  busyId: { type: [Number, String], default: null },
})

const emit = defineEmits([
  'selectCategory',
  'applyFilters',
  'changePage',
  'uploadFiles',
  'toggleSelect',
  'batchAnalyze',
  'openApprovedOrder',
  'openCrop',
  'analyzeOne',
  'findSimilar',
  'createDraftStyle',
  'viewDna',
  'editMeta',
  'revokeOne',
])

// Bộ lọc của component cha, sửa trực tiếp từng trường (liên kết 2 chiều)
const filters = defineModel('filters', { type: Object, required: true })

const fileInputEl = useTemplateRef('fileInputEl')

const sourceFilterItems = [
  { title: 'Tất cả nguồn', value: '' },
  { title: 'Mẫu khách đã chốt', value: 'approved_order' },
  { title: 'Pinterest cá nhân', value: 'pinterest' },
  { title: 'Tìm kiếm Web', value: 'web_search' },
  { title: 'Nhân viên tải lên / Ctrl+V', value: 'upload' },
  { title: 'Ảnh từ Visual Style', value: 'legacy' },
]

const analyzedFilterItems = [
  { title: 'Mọi trạng thái DNA', value: '' },
  { title: 'Đã giải mã DNA', value: '1' },
  { title: 'Chưa giải mã (0đ LLM)', value: '0' },
]

const activeCategoryMeta = computed(() =>
  INGREDIENT_CATEGORIES.find(c => c.value === filters.value.ingredient_category) || INGREDIENT_CATEGORIES[0],
)

function categoryLabel(catVal) {
  return INGREDIENT_CATEGORIES.find(c => c.value === catVal)?.label || catVal
}

function categoryColor(catVal) {
  return INGREDIENT_CATEGORIES.find(c => c.value === catVal)?.color || 'primary'
}

/**
 * Mẫu khách đã chốt và đã giải mã DNA thì được tạo Style nháp.
 */
function canCreateDraftStyle(item) {
  return item.ingredient_category === 'full_design' && Boolean(item.latest_analysis)
}

function triggerUploadClick() {
  fileInputEl.value?.click?.()
}

function onFileInputChange(event) {
  const files = event.target?.files
  if (files?.length)
    emit('uploadFiles', files)
  if (event.target)
    event.target.value = ''
}

function onDropFiles(event) {
  const files = event.dataTransfer?.files
  if (files?.length)
    emit('uploadFiles', files)
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <!-- Thanh 5 ngăn chất liệu -->
    <div class="d-flex flex-wrap gap-2">
      <VBtn
        v-for="cat in INGREDIENT_CATEGORIES"
        :key="cat.value"
        type="button"
        size="small"
        :color="filters.ingredient_category === cat.value ? cat.color : 'secondary'"
        :variant="filters.ingredient_category === cat.value ? 'flat' : 'tonal'"
        :prepend-icon="cat.icon"
        @click="emit('selectCategory', cat.value)"
      >
        {{ cat.label }}
        <VChip
          size="x-small"
          class="ms-2"
          :color="filters.ingredient_category === cat.value ? 'surface' : cat.color"
          variant="tonal"
        >
          {{ categoryCounts[cat.value] ?? 0 }}
        </VChip>
      </VBtn>
    </div>

    <!-- Vùng Dán nhanh Ctrl+V + Bộ lọc -->
    <VCard
      :loading="loading || uploadingPaste"
      @dragover.prevent
      @drop.prevent="onDropFiles"
    >
      <VCardText class="d-flex flex-column gap-3">
        <div class="paste-dropzone d-flex flex-wrap align-center justify-space-between gap-3 pa-3 rounded">
          <div class="d-flex align-center gap-3">
            <VAvatar
              color="primary"
              variant="tonal"
              size="38"
              rounded
            >
              <VIcon icon="tabler-clipboard-plus" />
            </VAvatar>
            <div>
              <div class="text-body-2 font-weight-medium">
                Bấm <kbd class="px-1 rounded border">Ctrl + V</kbd> hoặc kéo thả ảnh để lưu thẳng vào ngăn
                <b class="text-primary">{{ filters.ingredient_category === 'all' ? 'Họa tiết trang trí' : activeCategoryMeta.label }}</b>
              </div>
              <div class="text-caption text-medium-emphasis">
                Tự đo bảng màu CIE Lab &amp; lọc trùng <code>pHash</code> bằng Python với chi phí <b>0đ LLM</b>.
              </div>
            </div>
          </div>

          <div class="d-flex flex-wrap gap-2">
            <input
              ref="fileInputEl"
              type="file"
              accept="image/*"
              multiple
              class="d-none"
              @change="onFileInputChange"
            >
            <VBtn
              type="button"
              size="small"
              variant="tonal"
              color="primary"
              prepend-icon="tabler-upload"
              :loading="uploadingPaste"
              @click="triggerUploadClick"
            >
              Tải lô ảnh lên
            </VBtn>
            <VBtn
              type="button"
              size="small"
              color="success"
              variant="flat"
              prepend-icon="tabler-circle-check"
              @click="emit('openApprovedOrder')"
            >
              Nạp mẫu khách đã chốt
            </VBtn>
          </div>
        </div>

        <VRow dense>
          <VCol
            cols="12"
            md="5"
          >
            <AppTextField
              v-model="filters.search"
              placeholder="Tìm theo tên, mô tả, ghi chú, link nguồn..."
              prepend-inner-icon="tabler-search"
              clearable
              @keyup.enter="emit('applyFilters')"
              @click:clear="emit('applyFilters')"
            />
          </VCol>
          <VCol
            cols="6"
            md="3"
          >
            <AppSelect
              v-model="filters.source_type"
              :items="sourceFilterItems"
              @update:model-value="emit('applyFilters')"
            />
          </VCol>
          <VCol
            cols="6"
            md="2"
          >
            <AppSelect
              v-model="filters.analyzed"
              :items="analyzedFilterItems"
              @update:model-value="emit('applyFilters')"
            />
          </VCol>
          <VCol
            cols="12"
            md="2"
            class="d-flex gap-2"
          >
            <VBtn
              type="button"
              block
              variant="tonal"
              color="secondary"
              prepend-icon="tabler-filter"
              @click="emit('applyFilters')"
            >
              Lọc
            </VBtn>
          </VCol>
        </VRow>

        <div
          v-if="selectedIds.length"
          class="d-flex flex-wrap align-center justify-space-between gap-2 pa-2 px-3 rounded bg-var-theme-background"
        >
          <span class="text-body-2 font-weight-medium">
            Đang chọn <b>{{ selectedIds.length }}</b> chất liệu
          </span>
          <VBtn
            type="button"
            size="small"
            color="primary"
            prepend-icon="tabler-sparkles"
            @click="emit('batchAnalyze')"
          >
            Giải mã DNA cho {{ selectedIds.length }} ảnh đã chọn
          </VBtn>
        </div>
      </VCardText>
    </VCard>

    <!-- Lưới ảnh Kho Chất liệu (Masonry / Responsive Grid) -->
    <VCard
      v-if="!loading && items.length === 0"
      class="pa-8 text-center text-medium-emphasis"
    >
      <VIcon
        icon="tabler-photo-off"
        size="42"
        class="mb-2"
      />
      <div class="text-subtitle-1 font-weight-medium">
        Ngăn này chưa có chất liệu nào
      </div>
      <div class="text-body-2 mt-1">
        Hãy bấm <b>Ctrl + V</b> dán ảnh chụp màn hình, đồng bộ từ tab <b>Pinterest của tôi</b> hoặc tìm ở tab <b>Tìm &amp; Khám phá mới</b>.
      </div>
    </VCard>

    <div
      v-else
      class="ingredient-masonry"
    >
      <VCard
        v-for="item in items"
        :key="item.id"
        class="ingredient-card mb-4 break-inside-avoid"
        border
      >
        <div class="position-relative">
          <VisualReferenceThumb
            :reference="item"
            :alt="item.title || `Chất liệu #${item.id}`"
            fit="natural"
            source="featured"
            class="ingredient-thumb"
          />

          <div class="card-top-badges d-flex align-center justify-space-between pa-2">
            <VCheckboxBtn
              :model-value="selectedIds.includes(item.id)"
              color="primary"
              class="flex-0-0 bg-surface rounded-circle"
              @update:model-value="emit('toggleSelect', item.id)"
            />
            <div class="d-flex flex-wrap justify-end gap-1">
              <VChip
                size="x-small"
                :color="item.source_type === 'legacy' ? 'secondary' : categoryColor(item.ingredient_category)"
                variant="flat"
              >
                {{ item.source_type === 'legacy' ? 'Ảnh từ Visual Style' : categoryLabel(item.ingredient_category) }}
              </VChip>
              <VChip
                size="x-small"
                :color="visualIngredientDnaBadge(item).color"
                :title="visualIngredientDnaBadge(item).title"
                :link="Boolean(item.latest_analysis)"
                variant="flat"
                @click="item.latest_analysis && emit('viewDna', item)"
              >
                {{ visualIngredientDnaBadge(item).label }}
              </VChip>
              <VChip
                v-if="item.has_vector"
                size="x-small"
                color="success"
                variant="flat"
                title="Đã tìm được theo nghĩa"
              >
                Vector ✓
              </VChip>
              <VChip
                v-else-if="item.latest_analysis"
                size="x-small"
                color="warning"
                variant="flat"
                title="Chưa có dữ liệu tìm theo nghĩa"
              >
                Chờ vector
              </VChip>
            </div>
          </div>
        </div>

        <VCardText class="pa-3">
          <div class="d-flex align-center justify-space-between gap-2 mb-1">
            <div class="text-body-1 font-weight-medium text-truncate">
              {{ item.title || item.media?.title || `Chất liệu #${item.id}` }}
            </div>
            <IconBtn
              size="small"
              class="flex-shrink-0"
              aria-label="Thao tác khác với chất liệu"
            >
              <VIcon icon="tabler-dots-vertical" />
              <VMenu activator="parent">
                <VList>
                  <VListItem
                    v-if="item.latest_analysis"
                    prepend-icon="tabler-list-details"
                    title="Xem DNA"
                    @click="emit('viewDna', item)"
                  />
                  <VListItem
                    prepend-icon="tabler-pencil"
                    title="Sửa thông tin"
                    @click="emit('editMeta', item)"
                  />
                  <VListItem
                    v-if="canCreateDraftStyle(item)"
                    prepend-icon="tabler-dna-2"
                    title="Giải mã lại DNA"
                    @click="emit('analyzeOne', item)"
                  />
                  <VDivider class="my-1" />
                  <VListItem
                    prepend-icon="tabler-trash"
                    title="Gỡ khỏi kho"
                    base-color="error"
                    @click="emit('revokeOne', item)"
                  />
                </VList>
              </VMenu>
            </IconBtn>
          </div>

          <div class="d-flex align-center justify-space-between text-caption text-medium-emphasis mb-2">
            <span>#{{ item.id }} · {{ item.source_type }}</span>
            <a
              v-if="item.source_url"
              :href="item.source_url"
              target="_blank"
              rel="noopener noreferrer"
              class="text-primary text-decoration-none"
            >
              Nguồn ↗
            </a>
          </div>

          <p
            v-if="item.search_description"
            class="description-clamp text-body-2 text-medium-emphasis mb-2"
            :title="item.search_description"
          >
            {{ item.search_description }}
          </p>

          <!-- Dải màu CIE Lab từ Python -->
          <div
            v-if="item.python_metrics_json?.palette?.length"
            class="d-flex gap-1 mb-3"
          >
            <span
              v-for="sw in item.python_metrics_json.palette.slice(0, 6)"
              :key="sw.hex"
              :title="`${sw.hex} (${Math.round((sw.ratio || 0) * 100)}%)`"
              class="palette-dot flex-grow-1 rounded-sm border"
              :style="{ backgroundColor: sw.hex }"
            />
          </div>

          <div class="d-flex gap-2 mb-2">
            <VBtn
              type="button"
              size="small"
              variant="tonal"
              color="secondary"
              class="flex-1-1-0"
              prepend-icon="tabler-crop"
              @click="emit('openCrop', item)"
            >
              Cắt ảnh
            </VBtn>
            <VBtn
              type="button"
              size="small"
              variant="tonal"
              color="secondary"
              class="flex-1-1-0"
              prepend-icon="tabler-photo-search"
              @click="emit('findSimilar', item)"
            >
              Tương tự
            </VBtn>
          </div>
          <VBtn
            v-if="canCreateDraftStyle(item)"
            type="button"
            size="small"
            block
            prepend-icon="tabler-wand"
            :loading="busyId === `draft-${item.id}` || busyId === item.id"
            @click="emit('createDraftStyle', item)"
          >
            Tạo Style nháp
          </VBtn>
          <VBtn
            v-else
            type="button"
            size="small"
            block
            :variant="item.latest_analysis && !item.needs_reanalysis ? 'tonal' : 'flat'"
            prepend-icon="tabler-dna-2"
            :loading="busyId === item.id"
            @click="emit('analyzeOne', item)"
          >
            {{ item.latest_analysis || item.needs_reanalysis ? 'Giải mã lại' : 'Giải mã DNA' }}
          </VBtn>
        </VCardText>
      </VCard>
    </div>

    <div
      v-if="pagination.last_page > 1"
      class="d-flex justify-center pt-2"
    >
      <VPagination
        :model-value="pagination.current_page"
        :length="pagination.last_page"
        :total-visible="7"
        @update:model-value="emit('changePage', $event)"
      />
    </div>
  </div>
</template>

<style scoped>
.paste-dropzone {
  border: 1.5px dashed rgba(var(--v-theme-primary), 0.45);
  background-color: rgba(var(--v-theme-primary), 0.04);
}

.ingredient-masonry {
  column-count: 1;
  column-gap: 16px;
}

@media (min-width: 600px) {
  .ingredient-masonry { column-count: 2; }
}
@media (min-width: 960px) {
  .ingredient-masonry { column-count: 3; }
}
@media (min-width: 1280px) {
  .ingredient-masonry { column-count: 4; }
}
@media (min-width: 1600px) {
  .ingredient-masonry { column-count: 5; }
}

.break-inside-avoid {
  break-inside: avoid;
}

.ingredient-thumb {
  max-block-size: 480px;
}

.card-top-badges {
  position: absolute;
  inset-block-start: 0;
  inset-inline: 0;
}

.palette-dot {
  display: inline-block;
  block-size: 12px;
}

.description-clamp {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}
</style>
