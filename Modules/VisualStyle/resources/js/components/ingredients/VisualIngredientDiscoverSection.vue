<!--
  =====================================================================
  CHỨC NĂNG FILE: Khu vực 3 — Tìm & Khám phá Chất liệu Mới qua CoreAi
  Serper Image Search (có phân trang 1–10 + Tải thêm + Góc mở rộng)
  và Google Lens thuần thị giác (`VisualIngredientDiscoverSection`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase -- tên trường theo API backend */
import { computed } from 'vue'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'

const props = defineProps({
  items: { type: Array, default: () => [] },
  meta: { type: Object, default: null },
  selectedUrls: { type: Array, default: () => [] },
  webSearchConfigured: { type: Boolean, default: false },
  loading: { type: Boolean, default: false },
  loadingMore: { type: Boolean, default: false },
  importing: { type: Boolean, default: false },
  currentPage: { type: Number, default: 1 },
  hasMore: { type: Boolean, default: false },
  canGoBack: { type: Boolean, default: false },
})

const emit = defineEmits([
  'search',
  'loadMore',
  'changePage',
  'refineSearch',
  'restorePrevious',
  'toggleSelectUrl',
  'selectAllUnsaved',
  'importSelected',
  'findSimilarUrl',
  'goSettings',
])

// Form của component cha, sửa trực tiếp từng trường (liên kết 2 chiều)
const form = defineModel('form', { type: Object, required: true })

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

const limitItems = [
  { title: '24 ảnh / trang', value: 24 },
  { title: '40 ảnh / trang', value: 40 },
]

const quickPrompts = [
  { label: 'Hoa lá màu nước dễ thương', cat: 'decoration_motif' },
  { label: 'Chữ Tết hoài cổ', cat: 'typography' },
  { label: 'Chữ viết tay Việt Nam vintage', cat: 'typography' },
  { label: 'Khung viền huy hiệu tem tròn', cat: 'layout_frame' },
  { label: 'Nền giấy kraft mộc mạc', cat: 'background_texture' },
  { label: 'Bảng màu pastel nhẹ nhàng', cat: 'color_palette' },
  { label: 'Họa tiết Tết hoa mai đào', cat: 'decoration_motif' },
]

const CATEGORY_REFINEMENT_ANGLES = {
  typography: [
    { label: '+ Thư pháp / Cọ vẽ', keyword: 'thư pháp' },
    { label: '+ Viết tay', keyword: 'viết tay' },
    { label: '+ Retro / Hoài cổ', keyword: 'hoài cổ' },
    { label: '+ Tối giản hiện đại', keyword: 'tối giản' },
    { label: '+ Chữ bo tròn dễ thương', keyword: 'dễ thương' },
  ],
  layout_frame: [
    { label: '+ Khung tem tròn', keyword: 'tem tròn' },
    { label: '+ Viền đôi cổ điển', keyword: 'cổ điển' },
    { label: '+ Huy hiệu Vintage', keyword: 'hoài cổ' },
    { label: '+ Tối giản hiện đại', keyword: 'tối giản' },
  ],
  background_texture: [
    { label: '+ Giấy Kraft', keyword: 'giấy kraft' },
    { label: '+ Màu nước loang', keyword: 'màu nước' },
    { label: '+ Mộc mạc', keyword: 'mộc mạc' },
    { label: '+ Sang trọng', keyword: 'sang trọng' },
  ],
  color_palette: [
    { label: '+ Pastel', keyword: 'pastel' },
    { label: '+ Hoài cổ', keyword: 'hoài cổ' },
    { label: '+ Tối giản', keyword: 'tối giản' },
    { label: '+ Sang trọng', keyword: 'sang trọng' },
    { label: '+ Rực rỡ', keyword: 'rực rỡ' },
  ],
  decoration_motif: [
    { label: '+ Màu nước', keyword: 'màu nước' },
    { label: '+ Nét mảnh', keyword: 'nét mảnh' },
    { label: '+ Dễ thương pastel', keyword: 'dễ thương' },
    { label: '+ Hoa lá cổ điển', keyword: 'cổ điển' },
  ],
  full_design: [
    { label: '+ Hoài cổ Retro', keyword: 'hoài cổ' },
    { label: '+ Tối giản hiện đại', keyword: 'tối giản' },
    { label: '+ Dễ thương pastel', keyword: 'dễ thương' },
    { label: '+ Sang trọng', keyword: 'sang trọng' },
  ],
}

const refinementAngles = computed(() =>
  CATEGORY_REFINEMENT_ANGLES[form.value.ingredient_category] || CATEGORY_REFINEMENT_ANGLES.decoration_motif,
)

const isTopicMode = computed(() => props.meta?.mode === 'topic_search')
const isLensMode = computed(() => props.meta?.mode === 'visual_lens' || props.meta?.mode === 'topic_fallback')

const pageNumbers = computed(() => {
  const maxVisible = Math.min(10, Math.max(5, props.currentPage + (props.hasMore ? 2 : 0)))

  return Array.from({ length: maxVisible }, (_, i) => i + 1)
})

function applyQuickPrompt(qp) {
  form.value.query = qp.label
  form.value.ingredient_category = qp.cat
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
        <form @submit.prevent="emit('search')">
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
              md="4"
            >
              <AppTextField
                v-model="form.query"
                label="Chủ đề chất liệu (tiếng Việt hoặc tiếng Anh)"
                placeholder="VD: tết hoài cổ, hoa lá dễ thương, chữ thư pháp..."
                prepend-inner-icon="tabler-search"
              />
            </VCol>
            <VCol
              cols="6"
              md="2"
            >
              <AppSelect
                v-model="form.site_filter"
                :items="siteItems"
                label="Nguồn ưu tiên"
              />
            </VCol>
            <VCol
              cols="6"
              md="1"
            >
              <AppSelect
                v-model="form.limit"
                :items="limitItems"
                label="SL"
              />
            </VCol>
            <VCol
              cols="12"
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

        <!-- Banner đối chiếu khi đang ở chế độ Google Lens / Tìm tương tự -->
        <div
          v-if="isLensMode && meta?.lens_image_url"
          class="d-flex flex-wrap align-center justify-space-between gap-3 pa-3 rounded border bg-var-theme-background"
        >
          <div class="d-flex align-center gap-3">
            <img
              :src="meta.lens_image_url"
              alt="Ảnh gốc tìm tương tự"
              class="lens-source-thumb rounded border"
            >
            <div>
              <div class="d-flex flex-wrap align-center gap-2">
                <VChip
                  size="x-small"
                  :color="meta.mode === 'visual_lens' ? 'warning' : 'info'"
                  variant="flat"
                >
                  {{ meta.mode === 'visual_lens' ? '✨ Google Lens (Thuần thị giác)' : '🔎 Dự phòng theo chủ đề tương tự' }}
                </VChip>
                <span class="text-body-2 font-weight-medium">
                  Tìm thấy {{ items.length }} ảnh tương tự
                </span>
              </div>
              <div
                v-if="meta.query_hint"
                class="text-caption text-medium-emphasis text-truncate mt-1"
                style="max-inline-size: 520px;"
              >
                Mẫu tham chiếu: {{ meta.query_hint }}
              </div>
            </div>
          </div>

          <VBtn
            v-if="canGoBack"
            type="button"
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-arrow-left"
            @click="emit('restorePrevious')"
          >
            Quay lại kết quả trước
          </VBtn>
        </div>

        <!-- Thanh trạng thái & Nút mở rộng góc tìm kiếm (0đ LLM) -->
        <div
          v-if="meta"
          class="d-flex flex-column gap-2 pt-1"
        >
          <div class="d-flex flex-wrap align-center justify-space-between gap-2 text-caption text-medium-emphasis">
            <div>
              <span v-if="isTopicMode">
                Đang hiển thị <b>{{ items.length }} ảnh</b> (Trang <b>{{ currentPage }}</b>)
              </span>
              <span v-if="meta.effective_query">
                <span v-if="isTopicMode"> · </span>Truy vấn thực thi: <code>{{ meta.effective_query }}</code>
              </span>
            </div>
            <div class="d-flex flex-wrap gap-2">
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

          <div
            v-if="isTopicMode"
            class="d-flex flex-wrap align-center gap-2"
          >
            <span class="text-caption text-medium-emphasis">Mở rộng góc tìm kiếm:</span>
            <VChip
              v-for="ang in refinementAngles"
              :key="ang.label"
              size="x-small"
              variant="outlined"
              color="primary"
              class="cursor-pointer"
              @click="emit('refineSearch', { appendKeyword: ang.keyword })"
            >
              {{ ang.label }}
            </VChip>
            <VChip
              v-if="form.site_filter !== ''"
              size="x-small"
              variant="tonal"
              color="info"
              class="cursor-pointer"
              prepend-icon="tabler-world"
              @click="emit('refineSearch', { siteFilter: '' })"
            >
              Mở rộng toàn Web
            </VChip>
            <VChip
              v-if="form.site_filter !== 'behance.net'"
              size="x-small"
              variant="tonal"
              color="secondary"
              class="cursor-pointer"
              @click="emit('refineSearch', { siteFilter: 'behance.net' })"
            >
              Thử nguồn Behance
            </VChip>
          </div>
        </div>
      </VCardText>
    </VCard>

    <!-- Trạng thái rỗng rõ ràng khi tìm xong nhưng 0 kết quả -->
    <VCard
      v-if="meta && !loading && items.length === 0"
      class="pa-8 text-center text-medium-emphasis"
    >
      <VIcon
        icon="tabler-photo-search"
        size="42"
        class="mb-2"
      />
      <div class="text-subtitle-1 font-weight-medium">
        Chưa tìm thấy ảnh phù hợp cho lượt tìm này
      </div>
      <div class="text-body-2 mt-1 mb-4">
        Hãy thử rút gọn từ khóa, mở rộng nguồn sang <b>Toàn bộ Web thiết kế</b> hoặc quay lại danh sách trước.
      </div>
      <div class="d-flex flex-wrap justify-center gap-2">
        <VBtn
          v-if="canGoBack"
          type="button"
          size="small"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-arrow-left"
          @click="emit('restorePrevious')"
        >
          Quay lại kết quả trước
        </VBtn>
        <VBtn
          v-if="form.query.trim()"
          type="button"
          size="small"
          color="primary"
          variant="tonal"
          prepend-icon="tabler-world"
          @click="emit('refineSearch', { siteFilter: '' })"
        >
          Tìm lại trên Toàn bộ Web
        </VBtn>
      </div>
    </VCard>

    <div
      v-else-if="items.length"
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
              class="flex-0-0 bg-surface rounded-circle"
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
              :disabled="loading"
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

    <!-- Thanh Tải thêm (kiểu Pinterest) + Phân trang 1-2-3-4-5 + Lưu nhanh ở cuối lưới -->
    <VCard
      v-if="items.length && isTopicMode"
      border
      variant="flat"
    >
      <VCardText class="d-flex flex-wrap align-center justify-space-between gap-3 py-3">
        <div class="d-flex flex-wrap align-center gap-2">
          <VBtn
            v-if="hasMore"
            type="button"
            color="primary"
            variant="flat"
            prepend-icon="tabler-plus"
            :loading="loadingMore"
            :disabled="loading"
            @click="emit('loadMore')"
          >
            Tải thêm ảnh (Trang {{ currentPage + 1 }})
          </VBtn>
          <span
            v-else
            class="text-caption text-medium-emphasis"
          >
            Đã đến cuối kết quả của truy vấn này — hãy thử chip <b>Mở rộng góc tìm kiếm</b> ở trên.
          </span>

          <VBtn
            v-if="selectedUrls.length"
            type="button"
            color="success"
            variant="tonal"
            prepend-icon="tabler-download"
            :loading="importing"
            @click="emit('importSelected')"
          >
            Lưu {{ selectedUrls.length }} ảnh đã chọn
          </VBtn>
        </div>

        <div class="d-flex flex-wrap align-center gap-1">
          <span class="text-caption text-medium-emphasis me-1">Chuyển trang:</span>
          <VBtn
            v-for="p in pageNumbers"
            :key="p"
            type="button"
            size="x-small"
            :color="p === currentPage ? 'primary' : 'secondary'"
            :variant="p === currentPage ? 'flat' : 'tonal'"
            :disabled="loading || loadingMore"
            @click="emit('changePage', p)"
          >
            {{ p }}
          </VBtn>
        </div>
      </VCardText>
    </VCard>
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

.lens-source-thumb {
  inline-size: 56px;
  block-size: 56px;
  object-fit: cover;
}
</style>
