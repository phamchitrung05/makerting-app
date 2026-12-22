<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình biến thể sản phẩm sử dụng `AppRepeaterField`.
  =====================================================================

  Hiển thị ở cột chính (`md="8"`) trong màn hình Tạo mới & Chỉnh sửa sản phẩm:
  - Công tắc bật/tắt `has_variants` ("Sản phẩm có biến thể").
  - Khi bật, hiển thị danh sách biến thể lặp động bằng `<AppRepeaterField>` (thêm biến thể, đổi thứ tự lên/xuống, xóa biến thể).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - createEmptyVariant(): tạo dữ liệu mặc định cho 1 biến thể mới.
  - onToggleHasVariants(enabled): tự thêm biến thể đầu tiên khi vừa bật.
  - variantError(index, field): lấy thông báo lỗi validate từ Backend theo chỉ số.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `form` model (`has_variants`, `variants`), `errors`, `disabled`.
  - OUTPUT: cập nhật danh sách biến thể hai chiều trên form.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { watch } from 'vue'
import { createDefaultProductVariant } from '../data/productStaticData'
import ProductPriceTiersEditor from './ProductPriceTiersEditor.vue'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'ProductVariantsCard' })

/**
 * CHỨC NĂNG: Trả về mẫu biến thể mới cho `AppRepeaterField`, kế thừa giá/MOQ sản phẩm cha nếu có.
 * INPUT: không. OUTPUT: Object.
 */
function createEmptyVariant() {
  const base = createDefaultProductVariant(!form.value.variants?.length)

  base.price = Number(form.value.price || 0)
  base.unit = String(form.value.unit || '').trim() || 'cái'
  base.min_order_qty = Math.max(1, Number(form.value.min_order_qty || 1))

  return base
}

/**
 * CHỨC NĂNG: Tự khởi tạo biến thể đầu tiên khi bật chế độ sản phẩm có biến thể.
 * INPUT: enabled (boolean). OUTPUT: void.
 */
function onToggleHasVariants(enabled) {
  if (enabled && (!Array.isArray(form.value.variants) || !form.value.variants.length))
    form.value.variants = [createEmptyVariant()]
}

/**
 * CHỨC NĂNG: Trả mốc số lượng nhỏ nhất trong bảng giá của 1 biến thể (`null` nếu chưa có mốc giá).
 */
function minTierQtyOf(variant) {
  const tiers = Array.isArray(variant?.price_tiers) ? variant.price_tiers : []
  const valid = tiers.map(t => Number(t?.min_qty || 0)).filter(n => Number.isFinite(n) && n >= 1)

  return valid.length ? Math.min(...valid) : null
}

watch(
  () => (form.value?.variants || []).map(v => minTierQtyOf(v)).join(','),
  () => {
    for (const variant of (form.value?.variants || [])) {
      const minQty = minTierQtyOf(variant)
      if (minQty !== null)
        variant.min_order_qty = minQty
    }
  },
  { immediate: true },
)

/**
 * CHỨC NĂNG: Lấy thông báo lỗi validation backend của 1 trường trong biến thể theo `index`.
 * INPUT: index (number), field (string). OUTPUT: string|Array.
 */
function variantError(index, field) {
  return props.errors?.[`variants.${index}.${field}`] || ''
}
</script>

<template>
  <VCard class="mb-6">
    <VCardItem>
      <template #title>
        Biến thể sản phẩm
      </template>
      <template #subtitle>
        Tạo nhiều phiên bản theo kích thước, chất liệu, màu sắc hoặc gói số lượng bằng Repeater
      </template>
      <template #append>
        <VSwitch
          v-model="form.has_variants"
          label="Có biến thể"
          color="primary"
          hide-details
          :disabled="disabled"
          @update:model-value="onToggleHasVariants"
        />
      </template>
    </VCardItem>

    <VCardText v-if="!form.has_variants">
      <div class="text-body-2 text-medium-emphasis">
        Sản phẩm hiện đang áp dụng 1 mức giá và quy cách duy nhất. Bật công tắc <strong>Có biến thể</strong> để thêm nhiều biến thể với giá và mã SKU riêng.
      </div>
    </VCardText>

    <VCardText v-else>
      <AppRepeaterField
        v-model="form.variants"
        :default-item="createEmptyVariant"
        :min-items="1"
        :max-items="50"
        add-label="Thêm biến thể"
        empty-text="Chưa có biến thể nào. Nhấn 'Thêm biến thể' để tạo phiên bản đầu tiên."
        show-index
        :disabled="disabled"
        :error-messages="errors.variants"
      >
        <template #default="{ item, index }">
          <VRow>
            <VCol
              cols="12"
              sm="7"
            >
              <AppTextField
                v-model="item.name"
                label="Tên biến thể *"
                placeholder="VD: Size 20x15x8cm • Ivory 350gsm"
                maxlength="191"
                :disabled="disabled"
                :rules="[v => !form.has_variants || !!(v && v.trim()) || 'Vui lòng nhập tên biến thể']"
                :error-messages="variantError(index, 'name')"
              />
            </VCol>

            <VCol
              cols="12"
              sm="5"
            >
              <AppTextField
                v-model="item.sku"
                label="Mã SKU *"
                placeholder="VD: HG-IVR-2015"
                maxlength="80"
                :disabled="disabled"
                :rules="[v => !form.has_variants || !!(v && String(v).trim()) || 'Vui lòng nhập mã SKU']"
                :error-messages="variantError(index, 'sku')"
              />
            </VCol>

            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model.number="item.price"
                type="number"
                min="0"
                step="100"
                label="Giá bán (VNĐ) *"
                placeholder="0"
                :disabled="disabled"
                :error-messages="variantError(index, 'price')"
              />
            </VCol>

            <VCol
              cols="6"
              sm="4"
            >
              <AppTextField
                v-model.number="item.min_order_qty"
                type="number"
                min="1"
                label="MOQ"
                placeholder="1"
                :hint="minTierQtyOf(item) !== null ? 'Tự lấy theo mốc số lượng nhỏ nhất' : undefined"
                :persistent-hint="minTierQtyOf(item) !== null"
                :disabled="disabled || minTierQtyOf(item) !== null"
                :error-messages="variantError(index, 'min_order_qty')"
              />
            </VCol>

            <VCol
              cols="6"
              sm="4"
            >
              <AppTextField
                v-model.number="item.stock_qty"
                type="number"
                min="0"
                :label="item.id ? 'Tồn kho (chỉ sửa ở Tồn Kho)' : 'Tồn kho ban đầu'"
                placeholder="0"
                :hint="item.id ? 'Đã khóa — cập nhật ở module Tồn Kho' : 'Nhập tồn ban đầu cho SKU mới (mặc định 0)'"
                persistent-hint
                :disabled="disabled || Boolean(item.id)"
                :error-messages="variantError(index, 'stock_qty')"
              />
            </VCol>

            <VCol
              cols="12"
              class="d-flex flex-wrap align-center gap-6 pt-1"
            >
              <VSwitch
                v-model="item.is_active"
                label="Đang mở bán"
                color="success"
                hide-details
                :disabled="disabled"
              />
            </VCol>

            <VCol
              cols="12"
              class="pt-0"
            >
              <ProductPriceTiersEditor
                v-model="item.price_tiers"
                :error-prefix="`variants.${index}.price_tiers`"
                :errors="errors"
                :disabled="disabled"
                compact
              />
            </VCol>
          </VRow>
        </template>
      </AppRepeaterField>
    </VCardText>
  </VCard>
</template>
