<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối thông tin sản phẩm 3 tab (`Thông tin sản phẩm`,
  `Mô tả sản phẩm`, `Giá bán`).
  =====================================================================

  Hiển thị ở cột chính (`md="8"`) trong màn hình Tạo mới / Chỉnh sửa sản phẩm:
  - Tab 1 (`general`): Tên sản phẩm, Mã SKU, Slug, Đơn vị tính, Mô tả ngắn.
  - Tab 2 (`description`): Giới thiệu chi tiết sản phẩm & Lưu ý tư vấn cho AI/Sales.
  - Tab 3 (`pricing`): Giá bán, MOQ, Tồn kho.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - hasGeneralError / hasDescriptionError / hasPricingError (computed): phát hiện tab đang có lỗi validation backend để hiển thị cảnh báo.
  - watch(() => props.errors): tự động chuyển sang tab đầu tiên có lỗi.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `form` model, `errors` (lỗi validate backend), `disabled`.
  - OUTPUT: cập nhật trực tiếp thuộc tính sản phẩm trên form hai chiều.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, shallowRef, watch } from 'vue'
import SlugField from '@modules/Core/resources/js/components/SlugField.vue'
import { PRODUCT_UNIT_SUGGESTIONS } from '../data/productStaticData'
import ProductPriceTiersEditor from './ProductPriceTiersEditor.vue'

const props = defineProps({
  mode: { type: String, default: 'create' },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
  slugSuggesting: { type: Boolean, default: false },
  slugAvailable: { type: [Boolean, null], default: null },
  slugTakenBy: { type: [String, null], default: null },
})

const emit = defineEmits(['nameBlur', 'slugInput', 'slugBlur'])

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'ProductInfoCard' })

const activeTab = shallowRef('general')

const hasGeneralError = computed(() => Boolean(
  props.errors?.name
  || props.errors?.sku
  || props.errors?.slug
  || props.errors?.unit
  || props.errors?.short_description,
))

const hasDescriptionError = computed(() => Boolean(
  props.errors?.description || props.errors?.consultation_notes,
))

const hasPricingError = computed(() => Boolean(
  props.errors?.price
  || props.errors?.min_order_qty
  || props.errors?.stock_qty
  || Object.keys(props.errors || {}).some(k => k.startsWith('price_tiers')),
))

const productMinTierQty = computed(() => {
  const tiers = Array.isArray(form.value?.price_tiers) ? form.value.price_tiers : []
  const valid = tiers.map(t => Number(t?.min_qty || 0)).filter(n => Number.isFinite(n) && n >= 1)

  return valid.length ? Math.min(...valid) : null
})

watch(
  productMinTierQty,
  minQty => {
    if (!form.value?.has_variants && minQty !== null)
      form.value.min_order_qty = minQty
  },
  { immediate: true },
)

watch(
  () => form.value.has_variants,
  hasVariants => {
    if (hasVariants && activeTab.value === 'pricing')
      activeTab.value = 'general'
  },
)

watch(
  () => props.errors,
  () => {
    if (hasGeneralError.value)
      activeTab.value = 'general'
    else if (hasDescriptionError.value)
      activeTab.value = 'description'
    else if (hasPricingError.value && !form.value.has_variants)
      activeTab.value = 'pricing'
  },
  { deep: true },
)
</script>

<template>
  <VCard class="mb-6">
    <VTabs
      v-model="activeTab"
      grow
    >
      <VTab value="general">
        <VIcon
          icon="tabler-info-circle"
          size="18"
          class="me-2"
        />
        <span>Thông tin sản phẩm</span>
        <VIcon
          v-if="hasGeneralError"
          icon="tabler-alert-circle"
          size="16"
          color="error"
          class="ms-2"
        />
      </VTab>

      <VTab value="description">
        <VIcon
          icon="tabler-file-description"
          size="18"
          class="me-2"
        />
        <span>Mô tả sản phẩm</span>
        <VIcon
          v-if="hasDescriptionError"
          icon="tabler-alert-circle"
          size="16"
          color="error"
          class="ms-2"
        />
      </VTab>

      <VTab
        value="pricing"
        :disabled="Boolean(form.has_variants)"
      >
        <VIcon
          icon="tabler-currency-dong"
          size="18"
          class="me-2"
        />
        <span>Giá bán</span>
        <VIcon
          v-if="hasPricingError && !form.has_variants"
          icon="tabler-alert-circle"
          size="16"
          color="error"
          class="ms-2"
        />
      </VTab>
    </VTabs>

    <VDivider />

    <VWindow
      v-model="activeTab"
      class="disable-tab-transition"
    >
      <!-- Tab 1: Thông tin sản phẩm -->
      <VWindowItem
        value="general"
        eager
      >
        <VCardText>
          <VRow>
            <VCol
              cols="12"
              md="8"
            >
              <AppTextField
                v-model="form.name"
                label="Tên sản phẩm *"
                placeholder="Ví dụ: Hộp giấy Ivory đựng mỹ phẩm cao cấp"
                maxlength="191"
                :disabled="disabled"
                :rules="[v => !!(v && v.trim()) || 'Vui lòng nhập tên sản phẩm']"
                :error-messages="errors.name"
                @blur="emit('nameBlur')"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <AppTextField
                v-model="form.sku"
                :label="form.has_variants ? 'Mã sản phẩm (SKU theo biến thể)' : 'Mã sản phẩm (SKU mặc định) *'"
                placeholder="VD: HG-IVR-01"
                maxlength="80"
                :disabled="disabled || Boolean(form.has_variants)"
                :rules="[v => Boolean(form.has_variants) || !!(v && String(v).trim()) || 'Vui lòng nhập mã SKU mặc định']"
                :error-messages="errors.sku"
              />
            </VCol>

            <VCol
              cols="12"
              md="8"
            >
              <SlugField
                v-model="form.slug"
                label="Đường dẫn tĩnh (Slug)"
                placeholder="hop-giay-ivory-dung-my-pham"
                :hint="mode === 'edit'
                  ? 'Giữ nguyên slug hiện tại để không gãy liên kết; chỉnh trực tiếp nếu muốn đổi.'
                  : 'Bỏ trống hoặc nhập tên xong rời ô để tự gợi ý; chỉnh trực tiếp sẽ giữ nguyên slug bạn nhập.'"
                persistent-hint
                sluggable-type="product"
                :suggesting="slugSuggesting"
                :available="slugAvailable"
                :taken-by="slugTakenBy"
                maxlength="191"
                :disabled="disabled"
                :error-messages="errors.slug"
                @update:model-value="v => emit('slugInput', v)"
                @request-suggest="emit('slugBlur')"
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <AppCombobox
                v-model="form.unit"
                label="Đơn vị tính"
                placeholder="cái, hộp, túi..."
                :items="PRODUCT_UNIT_SUGGESTIONS"
                :disabled="disabled"
                :error-messages="errors.unit"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.short_description"
                label="Mô tả ngắn"
                placeholder="Tóm tắt nổi bật trong 1–2 câu để hiển thị trên thẻ sản phẩm hoặc kết quả tìm kiếm..."
                persistent-placeholder
                rows="3"
                auto-grow
                :disabled="disabled"
                :error-messages="errors.short_description"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>

      <!-- Tab 2: Mô tả sản phẩm -->
      <VWindowItem
        value="description"
        eager
      >
        <VCardText>
          <VRow>
            <VCol cols="12">
              <AppTextarea
                v-model="form.description"
                label="Giới thiệu chi tiết sản phẩm"
                placeholder="Mô tả đầy đủ công dụng, chất liệu, ưu điểm nổi bật, tùy chọn in ấn/gia công... AI Agent sẽ đọc phần này để trả lời khách hàng."
                persistent-placeholder
                rows="6"
                auto-grow
                :disabled="disabled"
                :error-messages="errors.description"
              />
            </VCol>

            <VCol cols="12">
              <AppTextarea
                v-model="form.consultation_notes"
                label="Lưu ý tư vấn &amp; báo giá cho AI / Nhân viên"
                placeholder="Ví dụ: Hỗ trợ thiết kế miễn phí với đơn từ 500 hộp; báo giá thay đổi theo kích thước và số lượng..."
                persistent-placeholder
                rows="3"
                auto-grow
                :disabled="disabled"
                :error-messages="errors.consultation_notes"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>

      <!-- Tab 3: Giá bán -->
      <VWindowItem
        value="pricing"
        eager
      >
        <VCardText>
          <VRow>
            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="form.price"
                type="number"
                min="0"
                step="100"
                label="Giá bán / Tham khảo (VNĐ) *"
                placeholder="0"
                prepend-inner-icon="tabler-currency-dong"
                :disabled="disabled"
                :error-messages="errors.price"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="form.min_order_qty"
                type="number"
                min="1"
                step="1"
                label="MOQ (Số lượng tối thiểu)"
                placeholder="1"
                :hint="productMinTierQty !== null ? 'Tự lấy theo mốc số lượng nhỏ nhất' : undefined"
                :persistent-hint="productMinTierQty !== null"
                :disabled="disabled || productMinTierQty !== null"
                :rules="[v => v === '' || v === null || v === undefined || Number(v) >= 1 || 'MOQ tối thiểu là 1']"
                :error-messages="errors.min_order_qty"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="form.stock_qty"
                type="number"
                min="0"
                :label="mode === 'edit' ? 'Tồn kho (chỉ sửa ở Tồn Kho)' : 'Tồn kho ban đầu'"
                placeholder="0"
                :hint="mode === 'edit' ? 'Đã khóa — chỉ cập nhật ở module Tồn Kho' : 'Mặc định 0, khóa ngay sau khi tạo mới'"
                persistent-hint
                :disabled="disabled || mode === 'edit'"
                :error-messages="errors.stock_qty"
              />
            </VCol>
          </VRow>

          <ProductPriceTiersEditor
            v-if="!form.has_variants"
            v-model="form.price_tiers"
            error-prefix="price_tiers"
            :errors="errors"
            :disabled="disabled"
          />
        </VCardText>
      </VWindowItem>
    </VWindow>
  </VCard>
</template>
