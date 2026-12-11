<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối thông tin sản phẩm 4 tab (`Thông tin sản phẩm`,
  `Mô tả sản phẩm`, `Giá bán`, `Cấu hình SEO`).
  =====================================================================

  Hiển thị ở cột chính (`md="8"`) trong màn hình Tạo mới / Chỉnh sửa sản phẩm:
  - Tab 1 (`general`): Tên sản phẩm, Mã SKU, Slug, Mô tả ngắn.
  - Tab 2 (`description`): Giới thiệu chi tiết sản phẩm & Lưu ý tư vấn cho AI/Sales.
  - Tab 3 (`pricing`): Giá bán, Giá gốc so sánh, Đơn vị tính, MOQ, Tồn kho.
  - Tab 4 (`seo`): Cấu hình SEO & Meta (`SeoMetaCard` chế độ `embedded`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - hasGeneralError / hasDescriptionError / hasPricingError / hasSeoError (computed): phát hiện tab đang có lỗi validation backend để hiển thị cảnh báo.
  - watch(() => props.errors): tự động chuyển sang tab đầu tiên có lỗi.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `form` model, `errors` (lỗi validate backend), `disabled`.
  - OUTPUT: cập nhật trực tiếp thuộc tính sản phẩm trên form hai chiều.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, shallowRef, watch } from 'vue'
import SeoMetaCard from '@modules/Seo/resources/js/components/SeoMetaCard.vue'
import { PRODUCT_UNIT_SUGGESTIONS } from '../data/productStaticData'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'ProductInfoCard' })

const activeTab = shallowRef('general')

const hasGeneralError = computed(() => Boolean(
  props.errors?.name || props.errors?.sku || props.errors?.slug || props.errors?.short_description,
))

const hasDescriptionError = computed(() => Boolean(
  props.errors?.description || props.errors?.consultation_notes,
))

const hasPricingError = computed(() => Boolean(
  props.errors?.price
  || props.errors?.compare_at_price
  || props.errors?.unit
  || props.errors?.min_order_qty
  || props.errors?.stock_qty,
))

const hasSeoError = computed(() => Boolean(
  props.errors?.seo
  || Object.keys(props.errors || {}).some(key => key.startsWith('seo.')),
))

watch(
  () => props.errors,
  () => {
    if (hasGeneralError.value)
      activeTab.value = 'general'
    else if (hasDescriptionError.value)
      activeTab.value = 'description'
    else if (hasPricingError.value)
      activeTab.value = 'pricing'
    else if (hasSeoError.value)
      activeTab.value = 'seo'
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

      <VTab value="pricing">
        <VIcon
          icon="tabler-currency-dong"
          size="18"
          class="me-2"
        />
        <span>Giá bán</span>
        <VIcon
          v-if="hasPricingError"
          icon="tabler-alert-circle"
          size="16"
          color="error"
          class="ms-2"
        />
      </VTab>

      <VTab value="seo">
        <VIcon
          icon="tabler-seo"
          size="18"
          class="me-2"
        />
        <span>Cấu hình SEO</span>
        <VIcon
          v-if="hasSeoError"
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
              />
            </VCol>

            <VCol
              cols="12"
              md="4"
            >
              <AppTextField
                v-model="form.sku"
                label="Mã sản phẩm (SKU)"
                placeholder="VD: HG-IVR-01"
                maxlength="80"
                :disabled="disabled"
                :error-messages="errors.sku"
              />
            </VCol>

            <VCol cols="12">
              <AppTextField
                v-model="form.slug"
                label="Đường dẫn tĩnh (Slug)"
                placeholder="Để trống để hệ thống tự tạo từ tên sản phẩm"
                prepend-inner-icon="tabler-link"
                maxlength="191"
                :disabled="disabled"
                :error-messages="errors.slug"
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
              sm="6"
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
              sm="6"
            >
              <AppTextField
                v-model="form.compare_at_price"
                type="number"
                min="0"
                step="100"
                label="Giá gốc so sánh (tùy chọn)"
                placeholder="Để trống nếu không áp dụng"
                prepend-inner-icon="tabler-tag"
                :disabled="disabled"
                :error-messages="errors.compare_at_price"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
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

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="form.min_order_qty"
                type="number"
                min="1"
                label="Đặt tối thiểu (MOQ)"
                placeholder="1"
                :disabled="disabled"
                :error-messages="errors.min_order_qty"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model="form.stock_qty"
                type="number"
                min="0"
                label="Tồn kho (tùy chọn)"
                placeholder="Trống = làm theo đơn"
                :disabled="disabled"
                :error-messages="errors.stock_qty"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VWindowItem>

      <!-- Tab 4: Cấu hình SEO -->
      <VWindowItem
        value="seo"
        eager
      >
        <VCardText>
          <SeoMetaCard
            v-model="form.seo"
            :loading="disabled"
            :errors="errors"
            embedded
          />
        </VCardText>
      </VWindowItem>
    </VWindow>
  </VCard>
</template>
