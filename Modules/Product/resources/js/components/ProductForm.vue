<!--
  =====================================================================
  CHỨC NĂNG FILE: Form dùng chung cho trang Tạo mới và Chỉnh sửa sản phẩm.
  =====================================================================

  Tuân thủ bố cục chuẩn Vuexy 2 cột (`md="8"` / `md="4"`):
  - Cột chính (`md="8"`): `ProductInfoCard` (3 tab: Thông tin sản phẩm, Mô tả sản phẩm, Giá bán), `ProductVariantsCard` (Biến thể), `SeoMetaCard` (Tối ưu SEO — panel riêng nằm dưới Biến thể).
  - Cột phụ (`md="4"`): `ProductSidebarCard` (`section="status"` — Trạng thái & Hiển thị ở trên đầu), `ProductMediaCard` (2 tab: Ảnh đại diện & Gallery), `ProductSidebarCard` (`section="taxonomy"` — Phân loại sản phẩm).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - hydrateFromInitial(data): nạp dữ liệu bản ghi sản phẩm hiện có vào `form`.
  - watch(() => props.initialData): tự đồng bộ khi `initialData` thay đổi.
  - buildPayload(): chuẩn hóa dữ liệu `form` thành payload API snake_case.
  - handleSubmit(): kiểm tra validation VForm và emit `submit(payload)`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `mode` ('create'|'edit'), `initialData`, `statusItems`, `saving`, `errors`.
  - OUTPUT: emit `submit(payload)` và expose hàm `submit()`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { reactive, ref, watch } from 'vue'
import { useSlugField } from '@modules/Core/resources/js/composables/useSlugField'
// eslint-disable-next-line case-police/string-check
import SeoMetaCard from '@modules/Seo/resources/js/components/SeoMetaCard.vue'
import { createDefaultProductForm } from '../data/productStaticData'
import ProductInfoCard from './ProductInfoCard.vue'
import ProductMediaCard from './ProductMediaCard.vue'
import ProductSidebarCard from './ProductSidebarCard.vue'
import ProductVariantsCard from './ProductVariantsCard.vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  initialData: { type: Object, default: null },
  statusItems: { type: Array, default: () => [] },
  saving: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
})

const emit = defineEmits(['submit'])

defineOptions({ name: 'ProductForm' })

const formRef = ref(null)
const form = reactive(createDefaultProductForm())

const {
  slugSuggesting,
  slugAvailable,
  slugTakenBy,
  onSlugInput,
  onSourceBlur: onNameBlur,
  onSlugBlur,
  syncInitialSlug,
  resetSlugState,
  ensureValidSlug,
} = useSlugField({
  sluggableType: 'product',
  sluggableId: () => (props.mode === 'edit' ? (props.initialData?.id ?? null) : null),
  slug: {
    get: () => form.slug,
    set: value => {
      form.slug = value
    },
  },
  source: () => form.name,
})

/**
 * CHỨC NĂNG: Nạp dữ liệu chi tiết sản phẩm từ API vào `form` cục bộ.
 * INPUT: data (Object|null). OUTPUT: void.
 */
function hydrateFromInitial(data) {
  if (!data) {
    resetSlugState()

    return
  }

  const defaults = createDefaultProductForm()

  form.name = data.name || ''
  form.slug = data.slug || ''
  form.sku = data.sku || ''
  form.short_description = data.short_description || ''
  form.description = data.description || ''
  form.consultation_notes = data.consultation_notes || ''
  form.price = data.price ?? 0
  form.compare_at_price = data.compare_at_price ?? null
  form.unit = data.unit || 'cái'
  form.min_order_qty = data.min_order_qty ?? 1
  form.stock_qty = data.stock_qty ?? null
  form.status = data.status || 'active'
  form.has_variants = Boolean(data.has_variants)
  form.variants = Array.isArray(data.variants)
    ? data.variants.map(v => ({
      id: v?.id ?? null,
      name: v?.name || '',
      sku: v?.sku || '',
      price: v?.price ?? 0,
      compare_at_price: v?.compare_at_price ?? null,
      min_order_qty: v?.min_order_qty ?? 1,
      stock_qty: v?.stock_qty ?? null,
      is_default: Boolean(v?.is_default),
      is_active: v?.is_active === undefined ? true : Boolean(v.is_active),
    }))
    : []
  form.is_featured = Boolean(data.is_featured)
  form.sort_order = Number(data.sort_order ?? 0)
  form.categories = Array.isArray(data.category_ids) ? [...data.category_ids] : []
  form.tags = Array.isArray(data.tag_ids) ? [...data.tag_ids] : []
  form.thumbnail_media_id = data.thumbnail_media_id ?? null
  form.gallery_media_ids = Array.isArray(data.gallery_media_ids) ? [...data.gallery_media_ids] : []
  form.seo = {
    ...defaults.seo,
    ...(data.seo && typeof data.seo === 'object' ? data.seo : {}),
  }

  syncInitialSlug({ slugValue: form.slug, sourceValue: form.name })
}

watch(
  () => props.initialData,
  val => hydrateFromInitial(val),
  { immediate: true },
)

/**
 * CHỨC NĂNG: Chuẩn hóa dữ liệu `form` thành payload gửi lên API Laravel.
 * INPUT: không. OUTPUT: Object.
 */
function buildPayload() {
  const catIds = []
  const newCategories = []
  for (const c of form.categories || []) {
    if (typeof c === 'number' || (typeof c === 'string' && /^\d+$/.test(c)))
      catIds.push(Number(c))
    else if (typeof c === 'string' && c.trim())
      newCategories.push(c.trim())
  }

  const tagIds = []
  const newTags = []
  for (const t of form.tags || []) {
    if (typeof t === 'number' || (typeof t === 'string' && /^\d+$/.test(t)))
      tagIds.push(Number(t))
    else if (typeof t === 'string' && t.trim())
      newTags.push(t.trim())
  }

  const rawCompare = form.compare_at_price
  const rawStock = form.stock_qty

  const normalizedVariants = form.has_variants && Array.isArray(form.variants)
    ? form.variants.map(v => ({
      id: v?.id ? Number(v.id) : null,
      name: String(v?.name || '').trim(),
      sku: String(v?.sku || '').trim() || null,
      price: Number(v?.price || 0),
      compare_at_price: v?.compare_at_price !== null && v?.compare_at_price !== '' ? Number(v.compare_at_price) : null,
      min_order_qty: Math.max(1, Number(v?.min_order_qty || 1)),
      stock_qty: v?.stock_qty !== null && v?.stock_qty !== '' ? Math.max(0, Number(v.stock_qty)) : null,
      is_default: Boolean(v?.is_default),
      is_active: v?.is_active === undefined ? true : Boolean(v.is_active),
    }))
    : []

  return {
    name: String(form.name || '').trim(),
    slug: String(form.slug || '').trim() || null,
    sku: String(form.sku || '').trim() || null,
    short_description: String(form.short_description || '').trim() || null,
    description: String(form.description || '').trim() || null,
    consultation_notes: String(form.consultation_notes || '').trim() || null,
    price: Number(form.price || 0),
    compare_at_price: rawCompare !== null && rawCompare !== '' ? Number(rawCompare) : null,
    unit: String(form.unit || '').trim() || 'cái',
    min_order_qty: Math.max(1, Number(form.min_order_qty || 1)),
    stock_qty: rawStock !== null && rawStock !== '' ? Math.max(0, Number(rawStock)) : null,
    status: form.status || 'active',
    has_variants: Boolean(form.has_variants),
    variants: normalizedVariants,
    is_featured: Boolean(form.is_featured),
    sort_order: Number(form.sort_order || 0),
    categories: catIds,
    new_categories: newCategories,
    tags: tagIds,
    new_tags: newTags,
    thumbnail_media_id: form.thumbnail_media_id ? Number(form.thumbnail_media_id) : null,
    gallery_media_ids: (form.gallery_media_ids || []).map(Number).filter(id => id > 0),
    seo: { ...form.seo },
  }
}

/**
 * CHỨC NĂNG: Validate VForm phía client và emit `submit(payload)` lên View cha.
 * INPUT: không. OUTPUT: Promise<void>.
 */
async function handleSubmit() {
  const result = await formRef.value?.validate()
  if (result && !result.valid)
    return

  await ensureValidSlug(form.name)

  emit('submit', buildPayload())
}

defineExpose({ submit: handleSubmit })
</script>

<template>
  <VForm
    ref="formRef"
    @submit.prevent="handleSubmit"
  >
    <VRow>
      <VCol
        cols="12"
        md="8"
      >
        <ProductInfoCard
          v-model:form="form"
          :mode="props.mode"
          :errors="props.errors"
          :disabled="props.saving"
          :slug-suggesting="slugSuggesting"
          :slug-available="slugAvailable"
          :slug-taken-by="slugTakenBy"
          @name-blur="onNameBlur"
          @slug-input="onSlugInput"
          @slug-blur="onSlugBlur"
        />

        <ProductVariantsCard
          v-model:form="form"
          :errors="props.errors"
          :disabled="props.saving"
        />

        <SeoMetaCard />

        <slot name="extra-left" />
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <ProductSidebarCard
          v-model:form="form"
          section="status"
          :status-items="props.statusItems"
          :errors="props.errors"
          :disabled="props.saving"
        />

        <ProductMediaCard
          v-model:form="form"
          :errors="props.errors"
          :disabled="props.saving"
        />

        <ProductSidebarCard
          v-model:form="form"
          section="taxonomy"
          :status-items="props.statusItems"
          :errors="props.errors"
          :disabled="props.saving"
        />

        <slot name="extra-right" />
      </VCol>
    </VRow>
  </VForm>
</template>
