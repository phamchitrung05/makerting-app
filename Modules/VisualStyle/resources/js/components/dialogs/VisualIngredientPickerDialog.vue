<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn nhanh Chất liệu Thiết kế từ Kho 6 Ngăn để
  gắn vào Visual Style (tab Ảnh tham chiếu & Crop) hoặc phối động 3 lớp
  (`dna_sources`) trong Playground 0đ (`VisualIngredientPickerDialog`).
  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: paletteOnly, categoryLabelMap, loadItems, chooseItem, theo dõi mở hộp.
  INPUT/OUTPUT CỦA COMPONENT (tổng thể): Ngăn, yêu cầu phân tích → select và update:modelValue.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, shallowRef, watch } from 'vue'
import { firstErrorMessage } from '@/utils/api'
import { useSnackbar } from '@/composables/useSnackbar'
import { visualIngredientApi } from '../../services/visualIngredientApi'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'
import { visualIngredientDnaBadge } from '../../utils/visualIngredientStatus'
import VisualReferenceThumb from '../VisualReferenceThumb.vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  initialCategory: {
    type: String,
    default: 'all',
  },
  requireAnalyzed: {
    type: Boolean,
    default: false,
  },
  title: {
    type: String,
    default: 'Chọn chất liệu từ Kho Chất liệu Thiết kế',
  },
})

const emit = defineEmits(['update:modelValue', 'select'])

const paletteOnly = computed(() => props.requireAnalyzed && props.initialCategory === 'color_palette')
let requestId = 0
const snackbar = useSnackbar()
const loading = shallowRef(false)
const activeCategory = shallowRef('all')
const onlyAnalyzed = shallowRef(false)
const searchText = shallowRef('')
const items = ref([])
const chosenRole = shallowRef('overall')

const roleOptions = [
  { title: 'Tự động theo ngăn chất liệu', value: 'auto' },
  { title: 'Học tổng thể (overall)', value: 'overall' },
  { title: 'Chỉ học kiểu chữ (typography_only)', value: 'typography_only' },
  { title: 'Chỉ học bố cục (layout_only)', value: 'layout_only' },
  { title: 'Chỉ học chất liệu nền & khung (background_only)', value: 'background_only' },
  { title: 'Chỉ học họa tiết trang trí / hoa lá (decoration_only)', value: 'decoration_only' },
  { title: 'Chỉ học bảng màu (color_only)', value: 'color_only' },
  { title: 'Chỉ học minh họa / nét vẽ (illustration_only)', value: 'illustration_only' },
]

const categoryLabelMap = computed(() => {
  const m = {}

  INGREDIENT_CATEGORIES.forEach(c => { m[c.value] = c.label })

  return m
})

/** INPUT: Bộ lọc hiện hành. OUTPUT: Chất liệu hợp lệ của lượt mới nhất. SIDE EFFECT: Gọi API kho. */
async function loadItems() {
  const current = ++requestId

  items.value = []
  loading.value = true
  try {
    const params = { per_page: 36, include_style_images: 1 }
    if (activeCategory.value && activeCategory.value !== 'all')
      params.ingredient_category = activeCategory.value
    if (onlyAnalyzed.value)
      params.analyzed = 1
    if (searchText.value.trim())
      params.search = searchText.value.trim()

    const res = await visualIngredientApi.list(params)

    if (current !== requestId)
      return
    const rows = Array.isArray(res?.items) ? res.items : []

    items.value = paletteOnly.value
      ? rows.filter(item => item.ingredient_category === 'color_palette' && item.usage_scope === 'library_shared' && !item.needs_reanalysis)
      : rows
  }
  catch (e) {
    snackbar.error(firstErrorMessage(e))
  }
  finally {
    if (current === requestId)
      loading.value = false
  }
}

/** INPUT: Chất liệu. OUTPUT: Phát mẫu và vai trò đã chọn, đóng hộp. */
function chooseItem(item) {
  const role = chosenRole.value === 'auto'
    ? (item.default_role || 'overall')
    : chosenRole.value

  emit('select', { reference: item, role })
  emit('update:modelValue', false)
}

watch(() => props.modelValue, isOpen => {
  if (isOpen) {
    activeCategory.value = props.initialCategory || 'all'
    onlyAnalyzed.value = props.requireAnalyzed
    chosenRole.value = 'auto'
    loadItems()
  }
})
</script>

<template>
  <VDialog
    :model-value="props.modelValue"
    max-width="960"
    scrollable
    @update:model-value="emit('update:modelValue', $event)"
  >
    <AppDialogLayout
      :title="props.title"
      @close="emit('update:modelValue', false)"
    >
      <VCardText class="d-flex flex-column gap-4 pt-3">
        <div
          v-if="!paletteOnly"
          class="d-flex flex-wrap gap-2"
        >
          <VBtn
            v-for="cat in INGREDIENT_CATEGORIES"
            :key="cat.value"
            type="button"
            size="x-small"
            :color="activeCategory === cat.value ? cat.color : 'secondary'"
            :variant="activeCategory === cat.value ? 'flat' : 'tonal'"
            :prepend-icon="cat.icon"
            @click="activeCategory = cat.value; loadItems()"
          >
            {{ cat.label }}
          </VBtn>
        </div>

        <VRow dense>
          <VCol
            cols="12"
            :md="paletteOnly ? 12 : 5"
          >
            <AppTextField
              v-model="searchText"
              placeholder="Tìm tên chất liệu..."
              prepend-inner-icon="tabler-search"
              @keyup.enter="loadItems"
            />
          </VCol>
          <VCol
            v-if="!paletteOnly"
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="chosenRole"
              :items="roleOptions"
              placeholder="Vai trò học DNA"
            />
          </VCol>
          <VCol
            v-if="!paletteOnly"
            cols="12"
            md="3"
            class="d-flex align-center"
          >
            <VSwitch
              v-model="onlyAnalyzed"
              color="primary"
              inset
              hide-details
              label="Chỉ ảnh đã có 8 DNA"
              @update:model-value="loadItems"
            />
          </VCol>
        </VRow>

        <div
          v-if="loading"
          class="text-center py-8 text-medium-emphasis"
        >
          Đang tải danh sách chất liệu...
        </div>

        <div
          v-else-if="items.length === 0"
          class="text-center py-8 text-medium-emphasis"
        >
          Không có chất liệu phù hợp. Hãy lưu hoặc giải mã chất liệu tại trang <b>Kho Chất liệu &amp; Pinterest</b> trước.
        </div>

        <VRow
          v-else
          dense
        >
          <VCol
            v-for="item in items"
            :key="item.id"
            cols="6"
            sm="4"
            md="3"
          >
            <VCard
              variant="outlined"
              class="h-100 cursor-pointer picker-card"
              role="button"
              tabindex="0"
              @keydown.enter.prevent="chooseItem(item)"
              @keydown.space.prevent="chooseItem(item)"
              @click="chooseItem(item)"
            >
              <div class="picker-thumb overflow-hidden">
                <VisualReferenceThumb
                  :reference="item"
                  :alt="item.title || `Ref #${item.id}`"
                  fit="cover"
                  source="thumb"
                />
              </div>
              <div class="pa-2">
                <div class="text-caption font-weight-semibold text-truncate">
                  {{ item.title || item.media?.title || `Chất liệu #${item.id}` }}
                </div>
                <div class="d-flex flex-wrap gap-1 mt-1">
                  <VChip
                    size="x-small"
                    color="primary"
                    variant="tonal"
                  >
                    {{ item.source_type === 'legacy' ? 'Ảnh từ Visual Style' : (categoryLabelMap[item.ingredient_category] || item.ingredient_category) }}
                  </VChip>
                  <VChip
                    size="x-small"
                    :color="visualIngredientDnaBadge(item).color"
                    :title="visualIngredientDnaBadge(item).title"
                    variant="tonal"
                  >
                    {{ visualIngredientDnaBadge(item).label }}
                  </VChip>
                </div>
              </div>
            </VCard>
          </VCol>
        </VRow>
      </VCardText>
    </AppDialogLayout>
  </VDialog>
</template>

<style scoped>
.picker-thumb {
  block-size: 132px;
  inline-size: 100%;
}
.picker-card:hover {
  border-color: rgb(var(--v-theme-primary)) !important;
}
</style>
