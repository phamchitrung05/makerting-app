<!--
  =====================================================================
  CHỨC NĂNG FILE: Khu vực 3 — Tìm & Khám phá Chất liệu Mới qua CoreAi
  Serper Image Search & Google Lens (`VisualIngredientDiscoverSection`).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'

const props = defineProps({
  form: { type: Object, required: true },
  items: { type: Array, default: () => [] },
  meta: { type: Object, default: null },
  selectedUrls: { type: Array, default: () => [] },
  webSearchConfigured: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  importing: { type: Boolean, default: false },
})

const emit = defineEmits([
  'search',
  'toggleSelectUrl',
  'selectAllUnsaved',
  'importSelected',
  'findSimilarUrl',
  'goSettings',
])

const categoryItems = computed(() =>
  INGREDIENT_CATEGORIES.filter(c => c.value !== 'all').map(c => ({
    title: c.label,
    value: c.value,
  })),
)

const siteItems = [
  { title: 'Pinterest (pinterest.com)', value: 'pinterest.com' },
  { title: 'Behance (behance.net)', value: 'behance.net' },
  { title: 'Dribbble (dribbble.com)', value: 'dribbble.com' },
  { title: 'Toàn bộ Web thiết kế', value: '' },
]

const quickPrompts = [
  { label: 'Hoa lá màu nước dễ thương', cat: 'decoration_motif' },
  { label: 'Chữ viết tay Việt Nam vintage', cat: 'typography' },
  { label: 'Khung viền huy hiệu tem tròn', cat: 'layout_frame' },
  { label: 'Nền giấy kraft mộc mạc', cat: 'background_texture' },
  { label: 'Họa tiết Tết hoa mai đào', cat: 'decoration_motif' },
]

function applyQuickPrompt(qp) {
  props.form.query = qp.label
  props.form.ingredient_category = qp.cat
  emit('search')
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <VAlert
      v-if="!webSearchConfigured"
      type="warning"
      variant="tonal"
    >
      <div class="d-flex flex-wrap align-center justify-space-between gap-2">
        <span>Chưa cấu hình <b>Serper.dev API Key</b>. Hãy nhập khóa miễn phí (2.500 lượt tìm) để kích hoạt Tìm chủ đề &amp; Google Lens.</span>
        <VBtn
          type="button"
          size="small"
          color="warning"
          variant="flat"
          @click="emit('goSettings')"
        >
          Nhập Serper Key ngay
        </VBtn>
      </div>
    </VAlert>

    <VCard :loading="loading">
      <VCardText class="d-flex flex-column gap-3">
        <form
          @submit.prevent="emit('search')"
        >
          <VRow dense>
            <VCol
              cols="12"
              md="3"
            >
              <AppSelect
                v-model="form.ingredient_category"
                :items="categoryItems"
                label="Ngăn chất liệu cần tìm"
              />
            </VCol>
            <VCol
              cols="12"
              md="5"
            >
              <AppTextField
                v-model="form.query"
                label="Chủ đề chất liệu (tiếng Việt hoặc tiếng Anh)"
                placeholder="VD: hoa lá dễ thương, chữ thư pháp, khung cổ điển..."
                prepend-inner-icon="tabler-search"
              />
            </VCol>
            <VCol
              cols="8"
              md="2"
            >
              <AppSelect
                v-model="form.site_filter"
                :items="siteItems"
                label="Nguồn ưu tiên"
              />
            </VCol>
            <VCol
              cols="4"
              md="2"
              class="d-flex align-end"
            >
              <VBtn
                type="submit"
                block
                color="primary"
                prepend-icon="tabler-photo-search"
                :loading="loading"
              >
                Tìm ảnh
              </VBtn>
            </VCol>
          </VRow>
        </form>

        <div class="d-flex flex-wrap align-center gap-2">
          <span class="text-caption text-medium-emphasis">Gợi ý nhanh:</span>
          <VChip
            v-for="qp in quickPrompts"
            :key="qp.label"
            size="small"
            variant="tonal"
            color="secondary"
            class="cursor-pointer"
            @click="applyQuickPrompt(qp)"
          >
            {{ qp.label }}
          </VChip>
        </div>

        <div
          v-if="meta"
          class="d-flex flex-wrap align-center justify-space-between gap-2 pt-1 text-caption text-medium-emphasis"
        >
          <div>
            Chế độ: <b>{{ meta.mode === 'visual_lens' ? '✨ Google Lens (Ảnh tương tự)' : 'Tìm theo chủ đề phẳng 2D' }}</b>
            <span v-if="meta.effective_query"> · Truy vấn thực thi: <code>{{ meta.effective_query }}</code></span>
          </div>
          <div class="d-flex gap-2">
            <VBtn
              v-if="items.length"
              type="button"
              size="x-small"
              variant="tonal"
              color="secondary"
              @click="emit('selectAllUnsaved')"
            >
              Chọn tất cả ảnh mới
            </VBtn>
            <VBtn
              v-if="selectedUrls.length"
              type="button"
              size="small"
              color="success"
              prepend-icon="tabler-download"
              :loading="importing"
              @click="emit('importSelected')"
            >
              Lưu {{ selectedUrls.length }} ảnh vào ngăn đã chọn (0đ LLM)
            </VBtn>
          </div>
        </div>
      </VCardText>
    </VCard>

    <div
      v-if="items.length"
      class="discover-masonry"
    >
      <VCard
        v-for="item in items"
        :key="item.image_url"
        class="mb-4 break-inside-avoid"
        border
      >
        <div class="position-relative">
          <img
            :src="item.thumbnail_url || item.image_url"
            :alt="item.title"
            loading="lazy"
            class="w-100 d-block discover-img cursor-pointer"
            @click="!item.already_saved && emit('toggleSelectUrl', item.image_url)"
          >
          <div class="discover-top-bar d-flex align-center justify-space-between pa-2">
            <VCheckboxBtn
              :model-value="item.already_saved || selectedUrls.includes(item.image_url)"
              :disabled="item.already_saved"
              color="success"
              class="bg-surface rounded-circle"
              @update:model-value="emit('toggleSelectUrl', item.image_url)"
            />
            <VChip
              v-if="item.already_saved"
              size="x-small"
              color="success"
              variant="flat"
            >
              Đã lưu kho
            </VChip>
            <VChip
              v-else-if="item.domain"
              size="x-small"
              color="secondary"
              variant="flat"
            >
              {{ item.domain }}
            </VChip>
          </div>
        </div>

        <VCardText class="pa-3">
          <div class="text-body-2 font-weight-medium text-truncate mb-2">
            {{ item.title || 'Chất liệu thiết kế' }}
          </div>
          <div class="d-flex flex-wrap gap-1">
            <VBtn
              type="button"
              size="x-small"
              color="warning"
              variant="tonal"
              prepend-icon="tabler-sparkles"
              @click="emit('findSimilarUrl', item)"
            >
              Tìm tương tự
            </VBtn>
            <VBtn
              v-if="item.source_link"
              type="button"
              size="x-small"
              color="secondary"
              variant="text"
              :href="item.source_link"
              target="_blank"
              rel="noopener noreferrer"
              append-icon="tabler-external-link"
            >
              Mở trang gốc
            </VBtn>
          </div>
        </VCardText>
      </VCard>
    </div>
  </div>
</template>

<style scoped>
.discover-masonry {
  column-count: 1;
  column-gap: 16px;
}
@media (min-width: 600px) {
  .discover-masonry { column-count: 2; }
}
@media (min-width: 960px) {
  .discover-masonry { column-count: 3; }
}
@media (min-width: 1280px) {
  .discover-masonry { column-count: 4; }
}
@media (min-width: 1600px) {
  .discover-masonry { column-count: 5; }
}

.break-inside-avoid {
  break-inside: avoid;
}

.discover-img {
  max-block-size: 360px;
  object-fit: cover;
}

.discover-top-bar {
  position: absolute;
  inset-block-start: 0;
  inset-inline: 0;
}
</style>
