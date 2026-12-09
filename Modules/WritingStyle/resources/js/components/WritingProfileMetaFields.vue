<!--
  =====================================================================
  CHỨC NĂNG FILE: Cụm trường thông tin cơ bản (Metadata) của Writing Profile
  trong cột trái `WritingProfileEditor.vue`.
  =====================================================================

  Gồm: Tên Writing Profile, Loại nội dung, `SlugField` chuẩn hóa (tự động
  nhận prefix `/writing-style/` từ `Modules/Core`), Ngôn ngữ, Model AI giải mã,
  Mô tả ngắn, Danh mục & Thẻ kèm chip gợi ý AI, công tắc Bật/Mặc định.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Component trình bày thuần (one-way data flow, phát `updateForm`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `form`, `contentTypeOptions`, `textModelOptions`, `slugSuggesting`,
  `slugAvailable`, `slugTakenBy`.
  - OUTPUT: Emit `updateForm(field, value)`, `nameBlur`, `slugInput`, `slugBlur`,
  `toggleSuggestedTaxonomy(bucketKey, itemName)`.
  =====================================================================
-->
<script setup>
import SlugField from '@modules/Core/resources/js/components/SlugField.vue'
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'
import { WRITING_LANGUAGE_OPTIONS } from '../data/writingStyleStaticData'

defineProps({
  form: {
    type: Object,
    required: true,
  },
  contentTypeOptions: {
    type: Array,
    default: () => [],
  },
  textModelOptions: {
    type: Array,
    default: () => [],
  },
  slugSuggesting: {
    type: Boolean,
    default: false,
  },
  slugAvailable: {
    type: [Boolean, null],
    default: null,
  },
  slugTakenBy: {
    type: [String, null],
    default: null,
  },
})

const emit = defineEmits([
  'updateForm',
  'nameBlur',
  'slugInput',
  'slugBlur',
  'toggleSuggestedTaxonomy',
])
</script>

<template>
  <VRow class="mb-4">
    <VCol
      cols="12"
      sm="6"
    >
      <AppTextField
        :model-value="form.name"
        label="Tên Writing Profile *"
        placeholder="Nhập tên hồ sơ văn phong..."
        @update:model-value="emit('updateForm', 'name', $event)"
        @blur="emit('nameBlur')"
      />
    </VCol>

    <VCol
      cols="12"
      sm="6"
    >
      <AppSelect
        :model-value="form.contentType"
        label="Loại nội dung *"
        :items="contentTypeOptions"
        prepend-inner-icon="tabler-file-text"
        @update:model-value="emit('updateForm', 'contentType', $event)"
      />
    </VCol>

    <VCol cols="12">
      <SlugField
        :model-value="form.slug"
        sluggable-type="writing_profile"
        label="Slug URL"
        placeholder="tu-dong-tao-tu-ten"
        :suggesting="slugSuggesting"
        :available="slugAvailable"
        :taken-by="slugTakenBy"
        @update:model-value="emit('slugInput', $event)"
        @request-suggest="emit('slugBlur')"
      />
    </VCol>

    <VCol
      cols="12"
      :sm="textModelOptions.length ? 6 : 12"
    >
      <AppSelect
        :model-value="form.language"
        label="Ngôn ngữ"
        :items="WRITING_LANGUAGE_OPTIONS"
        @update:model-value="emit('updateForm', 'language', $event)"
      />
    </VCol>

    <VCol
      v-if="textModelOptions.length"
      cols="12"
      sm="6"
    >
      <AppSelect
        :model-value="form.aiModelId"
        label="Model AI giải mã"
        :items="textModelOptions"
        clearable
        placeholder="Mặc định Agent"
        @update:model-value="emit('updateForm', 'aiModelId', $event)"
      />
    </VCol>

    <VCol cols="12">
      <AppTextarea
        :model-value="form.description"
        label="Mô tả ngắn"
        placeholder="Mục đích hoặc ghi chú sử dụng hồ sơ..."
        rows="2"
        @update:model-value="emit('updateForm', 'description', $event)"
      />
    </VCol>

    <VCol
      cols="12"
      sm="6"
    >
      <TaxonomyField
        :model-value="form.categoryIds"
        type="category"
        scope="writing_profile"
        label="Danh mục"
        class="writing-wrap-select-chips"
        @update:model-value="emit('updateForm', 'categoryIds', $event)"
      />

      <div
        v-if="form.dna?.category_suggestions?.length"
        class="mt-3"
      >
        <div class="text-caption text-medium-emphasis mb-1">
          Gợi ý danh mục từ AI (bấm để gắn kèm khi lưu):
        </div>
        <div class="d-flex flex-wrap gap-2">
          <VChip
            v-for="cat in form.dna.category_suggestions"
            :key="cat"
            size="small"
            :color="form.newCategories.includes(cat) ? 'primary' : 'info'"
            :variant="form.newCategories.includes(cat) ? 'flat' : 'tonal'"
            class="cursor-pointer writing-wrap-chip"
            @click="emit('toggleSuggestedTaxonomy', 'newCategories', cat)"
          >
            <VIcon
              :icon="form.newCategories.includes(cat) ? 'tabler-check' : 'tabler-sparkles'"
              size="14"
              class="me-1 flex-shrink-0"
            />
            {{ cat }}
          </VChip>
        </div>
      </div>
    </VCol>

    <VCol
      cols="12"
      sm="6"
    >
      <TaxonomyField
        :model-value="form.tagIds"
        type="tag"
        scope="writing_profile"
        label="Thẻ (Tags — gõ tên mới + Enter để tạo nhanh)"
        allow-create
        class="writing-wrap-select-chips"
        @update:model-value="emit('updateForm', 'tagIds', $event)"
      />

      <div
        v-if="form.dna?.tag_suggestions?.length"
        class="mt-3"
      >
        <div class="text-caption text-medium-emphasis mb-1">
          Gợi ý thẻ từ AI (bấm để gắn kèm khi lưu):
        </div>
        <div class="d-flex flex-wrap gap-2">
          <VChip
            v-for="tag in form.dna.tag_suggestions"
            :key="tag"
            size="small"
            :color="form.newTags.includes(tag) ? 'primary' : 'info'"
            :variant="form.newTags.includes(tag) ? 'flat' : 'tonal'"
            class="cursor-pointer writing-wrap-chip"
            @click="emit('toggleSuggestedTaxonomy', 'newTags', tag)"
          >
            <VIcon
              :icon="form.newTags.includes(tag) ? 'tabler-check' : 'tabler-sparkles'"
              size="14"
              class="me-1 flex-shrink-0"
            />
            {{ tag }}
          </VChip>
        </div>
      </div>
    </VCol>

    <VCol cols="12">
      <div class="d-flex flex-wrap gap-4">
        <VSwitch
          :model-value="form.isActive"
          label="Bật sử dụng"
          color="primary"
          hide-details
          @update:model-value="emit('updateForm', 'isActive', $event)"
        />
        <VSwitch
          :model-value="form.isDefault"
          label="Mặc định"
          color="primary"
          hide-details
          @update:model-value="emit('updateForm', 'isDefault', $event)"
        />
      </div>
    </VCol>
  </VRow>
</template>
