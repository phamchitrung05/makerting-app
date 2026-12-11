<!--
  =====================================================================
  CHỨC NĂNG FILE: Bộ trường nhập cấu hình SEO / OpenGraph / Robots (SeoMetaFields).
  =====================================================================
  Tách phần giao diện form meta dùng chung để `SeoMetaCard` hiển thị
  ở cả 2 chế độ: card độc lập (`embedded = false`) hoặc nhúng vào tab
  bên trong card khác như `ProductInfoCard` (`embedded = true`).

  PROPS:
  - modelValue (Object)  : các trường seo_* hiện tại (chỉ phần ghi đè).
  - resolved   (Object)  : meta đã fallback trả từ GET /meta (preview).
  - loading    (Boolean) : khóa input khi đang lưu.
  - errors     (Object)  : map lỗi validation backend (vd: `seo.canonical_url`).

  EMIT: update:modelValue (object).
  CÁC HÀM/METHOD TRONG FILE: update(field, val), fieldError(field), normalizeOgImageId(val).
  =====================================================================
-->
<script setup>
import { reactive, watch } from 'vue'

const props = defineProps({
  modelValue: { type: Object, default: () => ({}) },
  resolved: { type: Object, default: () => ({}) },
  loading: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['update:modelValue'])

defineOptions({ name: 'SeoMetaFields' })

const blank = () => ({
  'focus_keyword': '', // eslint-disable-line camelcase
  'seo_title': '', // eslint-disable-line camelcase
  'seo_description': '', // eslint-disable-line camelcase
  'canonical_url': '', // eslint-disable-line camelcase
  'robots_index': true, // eslint-disable-line camelcase
  'robots_follow': true, // eslint-disable-line camelcase
  'og_title': '', // eslint-disable-line camelcase
  'og_description': '', // eslint-disable-line camelcase
  'og_image_id': null, // eslint-disable-line camelcase
  'schema_org_json': null, // eslint-disable-line camelcase
})

const form = reactive({ ...blank(), ...props.modelValue })

watch(
  () => props.modelValue,
  v => Object.assign(form, { ...blank(), ...v }),
  { deep: true },
)

/**
 * CHỨC NĂNG: Cập nhật một trường meta và phát `update:modelValue` hai chiều.
 * INPUT: field (string), val (any). OUTPUT: void.
 */
function update(field, val) {
  form[field] = val
  emit('update:modelValue', { ...form })
}

/**
 * CHỨC NĂNG: Đọc lỗi validation tương ứng từ cả key `seo.<field>` lẫn `<field>`.
 * INPUT: field (string). OUTPUT: string|string[]|undefined.
 */
function fieldError(field) {
  return props.errors?.[`seo.${field}`] || props.errors?.[field]
}

/* Chuẩn hóa og_image_id: chuỗi rỗng -> null (xóa trắng = bỏ ảnh),
   chuỗi số -> int; giá trị khác giữ nguyên (đã là int/null). */
function normalizeOgImageId(val) {
  if (val === '' || val === undefined || val === null) { return null }

  const n = Number(val)

  return Number.isInteger(n) && n > 0 ? n : val
}
</script>

<template>
  <div class="seo-meta-fields">
    <!-- Preview meta đã fallback -->
    <div
      v-if="resolved && (resolved.title || resolved.description)"
      class="seo-preview pa-3 rounded-lg border mb-4 bg-grey-lighten-5"
    >
      <div class="text-caption text-disabled mb-1">
        Xem trước kết quả (đã áp dụng fallback)
      </div>
      <div class="text-body-1 font-weight-medium text-primary">
        {{ resolved.title }}
      </div>
      <div
        v-if="resolved.canonical"
        class="text-caption text-success font-mono"
      >
        {{ resolved.canonical }}
      </div>
      <div class="text-caption text-medium-emphasis">
        {{ resolved.description }}
      </div>
      <VChip
        size="x-small"
        variant="tonal"
        color="secondary"
        class="mt-1"
      >
        {{ resolved.robots }}
      </VChip>
    </div>

    <VRow dense>
      <VCol cols="12">
        <AppTextField
          :model-value="form.focus_keyword"
          label="Từ khóa chính (Focus Keyword)"
          placeholder="VD: review iphone 16"
          prepend-inner-icon="tabler-key"
          :disabled="loading"
          :error-messages="fieldError('focus_keyword')"
          @update:model-value="update('focus_keyword', $event)"
        />
      </VCol>
      <VCol cols="12">
        <AppTextField
          :model-value="form.seo_title"
          label="SEO Title (ghi đè)"
          placeholder="Để trống = tiêu đề + mẫu mặc định"
          prepend-inner-icon="tabler-heading"
          counter
          maxlength="255"
          :disabled="loading"
          :error-messages="fieldError('seo_title')"
          @update:model-value="update('seo_title', $event)"
        />
      </VCol>
      <VCol cols="12">
        <AppTextarea
          :model-value="form.seo_description"
          label="Meta Description"
          placeholder="Mô tả ngắn hiển thị trên Google (khuyên 150–160 ký tự)"
          rows="3"
          counter
          maxlength="500"
          :disabled="loading"
          :error-messages="fieldError('seo_description')"
          @update:model-value="update('seo_description', $event)"
        />
      </VCol>
      <VCol cols="12">
        <AppTextField
          :model-value="form.canonical_url"
          label="Canonical URL (ghi đè)"
          placeholder="Để trống = slug tự động"
          prepend-inner-icon="tabler-link"
          :disabled="loading"
          :error-messages="fieldError('canonical_url')"
          @update:model-value="update('canonical_url', $event)"
        />
      </VCol>
      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          :model-value="form.og_title"
          label="OG Title (chia sẻ MXH)"
          placeholder="Để trống = SEO title"
          :disabled="loading"
          :error-messages="fieldError('og_title')"
          @update:model-value="update('og_title', $event)"
        />
      </VCol>
      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          :model-value="form.og_image_id"
          label="OG Image ID (Media)"
          placeholder="Chọn từ Media Library"
          prepend-inner-icon="tabler-photo"
          type="number"
          :disabled="loading"
          :error-messages="fieldError('og_image_id')"
          @update:model-value="update('og_image_id', normalizeOgImageId($event))"
        />
      </VCol>
      <VCol cols="12">
        <AppTextarea
          :model-value="form.og_description"
          label="OG Description"
          rows="2"
          maxlength="500"
          :disabled="loading"
          :error-messages="fieldError('og_description')"
          @update:model-value="update('og_description', $event)"
        />
      </VCol>
      <VCol
        cols="12"
        md="6"
      >
        <VSwitch
          :model-value="form.robots_index"
          label="Cho phép lập chỉ mục (index)"
          color="primary"
          hide-details
          inset
          :disabled="loading"
          @update:model-value="update('robots_index', $event)"
        />
      </VCol>
      <VCol
        cols="12"
        md="6"
      >
        <VSwitch
          :model-value="form.robots_follow"
          label="Cho phép theo liên kết (follow)"
          color="primary"
          hide-details
          inset
          :disabled="loading"
          @update:model-value="update('robots_follow', $event)"
        />
      </VCol>
    </VRow>
  </div>
</template>

<style scoped>
.seo-preview {
  border-inline-start: 3px solid rgb(var(--v-theme-primary));
}
</style>
