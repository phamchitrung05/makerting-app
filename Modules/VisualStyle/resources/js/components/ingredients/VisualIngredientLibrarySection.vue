<!--
  =====================================================================
  CHỨC NĂNG FILE: Lọc kho, nạp ảnh, tạo bảng màu và điều phối lưới thẻ chất liệu.
  =====================================================================
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - activeCategoryMeta: ngăn hiện tại. triggerUploadClick, onFileInputChange, onDropFiles: nhận ảnh.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: danh sách, bộ lọc, phân trang, mục đã chọn và trạng thái tải.
  - OUTPUT: sự kiện lọc, nạp, tạo bảng màu, giải mã hàng loạt và thao tác trên từng thẻ.
  =====================================================================
-->
<script setup>
import { computed, useTemplateRef } from 'vue'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'
import VisualIngredientLibraryCard from './VisualIngredientLibraryCard.vue'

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
  'createPalette',
  'extractPalette',
  'editPalette',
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

/** CHỨC NĂNG: Mở trình chọn ảnh. INPUT: Không có. OUTPUT: Hộp chọn tệp. */
function triggerUploadClick() {
  fileInputEl.value?.click?.()
}

/** CHỨC NĂNG: Nhận ảnh đã chọn. INPUT: Sự kiện chọn tệp. OUTPUT: Phát uploadFiles và xóa lựa chọn. */
function onFileInputChange(event) {
  const files = event.target?.files
  if (files?.length)
    emit('uploadFiles', files)
  if (event.target)
    event.target.value = ''
}

/** CHỨC NĂNG: Nhận ảnh kéo thả. INPUT: Sự kiện thả. OUTPUT: Phát uploadFiles nếu có tệp. */
function onDropFiles(event) {
  const files = event.dataTransfer?.files
  if (files?.length)
    emit('uploadFiles', files)
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <!-- Thanh chọn ngăn chất liệu -->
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
            <VBtn
              v-if="['all', 'color_palette'].includes(filters.ingredient_category)"
              type="button"
              size="small"
              prepend-icon="tabler-palette"
              @click="emit('createPalette')"
            >
              Tạo bảng màu
            </VBtn>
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
      <VisualIngredientLibraryCard
        v-for="item in items"
        :key="item.id"
        :item="item"
        :selected="selectedIds.includes(item.id)"
        :busy-id="busyId"
        @toggle-select="emit('toggleSelect', $event)"
        @open-crop="emit('openCrop', $event)"
        @analyze-one="emit('analyzeOne', $event)"
        @find-similar="emit('findSimilar', $event)"
        @create-draft-style="emit('createDraftStyle', $event)"
        @view-dna="emit('viewDna', $event)"
        @edit-meta="emit('editMeta', $event)"
        @revoke-one="emit('revokeOne', $event)"
        @edit-palette="emit('editPalette', $event)"
        @extract-palette="emit('extractPalette', $event)"
      />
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
</style>
