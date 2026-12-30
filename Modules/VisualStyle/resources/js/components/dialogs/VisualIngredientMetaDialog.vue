<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog sửa nhanh thông tin chất liệu trong Kho Chất liệu
  (`VisualIngredientMetaDialog`).
  =====================================================================
  - Cho phép chỉnh sửa 4 trường: tên gợi nhớ, ngăn chất liệu, mô tả để tìm
  kiếm và danh sách thẻ (tags) mà không sửa trực tiếp prop.
  - Chuẩn hóa độ dài, cắt khoảng trắng và loại bỏ thẻ trùng không phân biệt
  hoa thường trước khi phát sự kiện `save` lên workspace.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, reactive, watch } from 'vue'
import { INGREDIENT_CATEGORIES } from '../../stores/visualIngredient'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  ingredient: {
    type: Object,
    default: null,
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'save'])

const categoryOptions = INGREDIENT_CATEGORIES.filter(category => category.value !== 'all')
const validCategoryValues = new Set(categoryOptions.map(category => category.value))

const draft = reactive({
  title: '',
  ingredient_category: '',
  search_description: '',
  tags: [],
})

const hasValidCategory = computed(() => validCategoryValues.has(draft.ingredient_category))

/**
 * Nạp bản nháp cục bộ từ dữ liệu chất liệu hiện tại khi mở dialog.
 */
function syncDraftFromIngredient() {
  const item = props.ingredient

  draft.title = item?.title ?? ''
  draft.ingredient_category = validCategoryValues.has(item?.ingredient_category)
    ? item.ingredient_category
    : ''
  draft.search_description = item?.search_description ?? ''
  draft.tags = Array.isArray(item?.tags_json) ? [...item.tags_json] : []
}

watch(
  () => props.modelValue,
  isOpen => {
    if (isOpen)
      syncDraftFromIngredient()
  },
  { immediate: true },
)

/**
 * Chuẩn hóa chuỗi văn bản: cắt khoảng trắng, giới hạn độ dài và trả null nếu rỗng.
 */
function normalizeText(value, maxLength) {
  const trimmed = String(value ?? '').trim().slice(0, maxLength).trim()
  
  return trimmed.length ? trimmed : null
}

/**
 * Chuẩn hóa danh sách thẻ: cắt khoảng trắng, giới hạn 60 ký tự, bỏ rỗng và bỏ trùng không phân biệt hoa thường.
 */
function normalizeTags(rawTags) {
  if (!Array.isArray(rawTags))
    return []

  const seen = new Set()
  const result = []

  for (const raw of rawTags) {
    const value = String(raw ?? '').trim().slice(0, 60).trim()
    if (!value)
      continue

    const key = value.toLocaleLowerCase()
    if (seen.has(key))
      continue

    seen.add(key)
    result.push(value)
  }

  return result
}

/**
 * Đóng dialog khi không trong trạng thái đang lưu.
 */
function handleClose() {
  if (!props.loading)
    emit('update:modelValue', false)
}

/**
 * Đồng bộ trạng thái đóng mở của VDialog về component cha.
 */
function handleDialogUpdate(value) {
  if (!value && props.loading)
    return
  emit('update:modelValue', value)
}

/**
 * Kiểm tra ngăn hợp lệ và phát payload đã chuẩn hóa lên component cha.
 */
function handleSave() {
  if (!hasValidCategory.value || props.loading)
    return

  emit('save', {
    title: normalizeText(draft.title, 180),
    ingredient_category: draft.ingredient_category,
    search_description: normalizeText(draft.search_description, 1000),
    tags: normalizeTags(draft.tags),
  })
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="560"
    :persistent="loading"
    @update:model-value="handleDialogUpdate"
  >
    <AppDialogLayout
      title="Sửa thông tin chất liệu"
      :subtitle="ingredient?.id ? `#${ingredient.id}` : ''"
      :close-disabled="loading"
      @close="handleClose"
    >
      <VCardText>
        <AppTextField
          v-model="draft.title"
          label="Tên gợi nhớ"
          :placeholder="ingredient?.media?.title || 'Ví dụ: Khung hoa cổ điển'"
          :maxlength="180"
          clearable
          class="mb-4"
        />

        <AppSelect
          v-model="draft.ingredient_category"
          :items="categoryOptions"
          item-title="label"
          item-value="value"
          label="Ngăn chất liệu"
          class="mb-4"
        />

        <AppTextarea
          v-model="draft.search_description"
          label="Mô tả để tìm kiếm"
          :rows="4"
          :counter="1000"
          :maxlength="1000"
          class="mb-3"
        />

        <VAlert
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          Tên thương hiệu và số điện thoại khách cũ sẽ tự bị xóa khỏi mô tả. Lưu xong, dữ liệu tìm kiếm được cập nhật sau vài giây.
        </VAlert>

        <AppCombobox
          v-model="draft.tags"
          label="Thẻ"
          multiple
          chips
          closable-chips
          hide-no-data
        />
      </VCardText>

      <template #footer>
        <VCardActions class="justify-end">
          <VBtn
            type="button"
            variant="tonal"
            color="secondary"
            :disabled="loading"
            @click="handleClose"
          >
            Hủy
          </VBtn>
          <VBtn
            type="button"
            color="primary"
            variant="flat"
            :loading="loading"
            :disabled="!hasValidCategory"
            @click="handleSave"
          >
            Lưu
          </VBtn>
        </VCardActions>
      </template>
    </AppDialogLayout>
  </VDialog>
</template>
