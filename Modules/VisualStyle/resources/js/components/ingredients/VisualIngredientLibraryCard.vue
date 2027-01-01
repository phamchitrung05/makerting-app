<!--
  =====================================================================
  CHỨC NĂNG FILE: Hiển thị một thẻ trong kho với thao tác theo ngăn và nguồn ảnh.
  =====================================================================
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - category, badge, isPalette, hasImage, hasPreviewImage, canCreateDraftStyle: chọn nhãn, ảnh và nút.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT: item, selected, busyId. OUTPUT: chọn, cắt, đo, tìm, tạo nháp, xem, sửa và gỡ chất liệu.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'
import { visualIngredientDnaBadge } from '../../utils/visualIngredientStatus'
import VisualReferenceThumb from '../VisualReferenceThumb.vue'

const props = defineProps({
  item: { type: Object, required: true },
  selected: Boolean,
  busyId: { type: [Number, String], default: null },
})

const emit = defineEmits([
  'toggleSelect',
  'openCrop',
  'analyzeOne',
  'findSimilar',
  'createDraftStyle',
  'viewDna',
  'editMeta',
  'revokeOne',
  'editPalette',
  'extractPalette',
])

const category = computed(() => INGREDIENT_CATEGORIES.find(c => c.value === props.item.ingredient_category))
const badge = computed(() => visualIngredientDnaBadge(props.item))
const isPalette = computed(() => props.item.ingredient_category === 'color_palette')
const hasImage = computed(() => Boolean(props.item.media_asset_id || props.item.media?.id))

const hasPreviewImage = computed(() => {
  const media = props.item.media

  return Boolean(media?.featured_url || media?.url || media?.thumb_url)
})

const canCreateDraftStyle = computed(() => props.item.ingredient_category === 'full_design' && Boolean(props.item.latest_analysis))
</script>

<template>
  <VCard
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
          v-if="!isPalette || hasImage"
          :model-value="selected"
          :aria-label="`Chọn chất liệu #${item.id}`"
          color="primary"
          class="flex-0-0 bg-surface rounded-circle"
          @update:model-value="emit('toggleSelect', item.id)"
        />
        <div class="d-flex flex-wrap justify-end gap-1">
          <VChip
            size="x-small"
            :color="item.source_type === 'legacy' ? 'secondary' : category?.color || 'primary'"
            variant="flat"
          >
            {{ item.source_type === 'legacy' ? 'Ảnh từ Visual Style' : category?.label || item.ingredient_category }}
          </VChip>
          <VChip
            size="x-small"
            :color="badge.color"
            :title="badge.title"
            :link="Boolean(item.latest_analysis)"
            variant="flat"
            @click="item.latest_analysis && emit('viewDna', item)"
          >
            {{ badge.label }}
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
                v-if="isPalette || hasImage"
                prepend-icon="tabler-palette"
                :title="isPalette ? 'Sửa bảng màu' : 'Lấy bảng màu'"
                @click="isPalette ? emit('editPalette', item) : emit('extractPalette', item)"
              />
              <VListItem
                v-if="canCreateDraftStyle"
                prepend-icon="tabler-dna-2"
                title="Giải mã lại DNA"
                @click="emit('analyzeOne', item)"
              />
              <VListItem
                v-if="isPalette && hasImage"
                prepend-icon="tabler-photo-search"
                title="Tương tự"
                @click="emit('findSimilar', item)"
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
        v-if="hasPreviewImage && item.python_metrics_json?.palette?.length"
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

      <div
        v-if="!isPalette || hasImage"
        class="d-flex flex-wrap gap-2 mb-2"
      >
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
          :prepend-icon="isPalette ? 'tabler-refresh' : 'tabler-photo-search'"
          :loading="isPalette && busyId === item.id"
          @click="isPalette ? emit('analyzeOne', item) : emit('findSimilar', item)"
        >
          {{ isPalette ? 'Đo lại màu' : 'Tương tự' }}
        </VBtn>
      </div>
      <VBtn
        v-if="isPalette"
        type="button"
        size="small"
        block
        prepend-icon="tabler-palette"
        :disabled="busyId === item.id"
        @click="emit('editPalette', item)"
      >
        Sửa bảng màu
      </VBtn>
      <VBtn
        v-else-if="canCreateDraftStyle"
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
</template>

<style scoped>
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
