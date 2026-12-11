<!--
  =====================================================================
  CHỨC NĂNG FILE: Cột phụ cấu hình Trạng thái, Nổi bật và Phân loại sản phẩm.
  =====================================================================

  Cột phụ (`md="4"`) trong màn hình Tạo mới / Chỉnh sửa sản phẩm:
  - `section === 'status'` (hoặc `'all'`): Trạng thái (`active`, `draft`, `inactive`),
    Nổi bật (`is_featured`), Thứ tự ưu tiên (`sort_order`).
  - `section === 'taxonomy'` (hoặc `'all'`): Danh mục & Thẻ thuộc scope `'product'`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (bind trực tiếp `defineModel('form')` và đọc `statusItems`, `section`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `form` model, `statusItems`, `section`, `errors`, `disabled`.
  - OUTPUT: cập nhật trạng thái, nổi bật, thứ tự và taxonomy sản phẩm.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import TaxonomyField from '@modules/Taxonomy/resources/js/components/TaxonomyField.vue'

defineProps({
  statusItems: { type: Array, default: () => [] },
  section: { type: String, default: 'all' }, // 'all' | 'status' | 'taxonomy'
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'ProductSidebarCard' })
</script>

<template>
  <div>
    <VCard
      v-if="section === 'all' || section === 'status'"
      title="Trạng thái &amp; Hiển thị"
      class="mb-6"
    >
      <VCardText class="d-flex flex-column gap-4">
        <AppSelect
          v-model="form.status"
          label="Trạng thái"
          :items="statusItems"
          item-title="label"
          item-value="value"
          :disabled="disabled"
          :error-messages="errors.status"
        />

        <div class="d-flex align-center justify-space-between">
          <div>
            <div class="text-body-1 font-weight-medium">
              Sản phẩm nổi bật
            </div>
            <div class="text-caption text-medium-emphasis">
              Ưu tiên hiển thị trang chủ và gợi ý tư vấn AI
            </div>
          </div>
          <VSwitch
            v-model="form.is_featured"
            color="primary"
            hide-details
            :disabled="disabled"
          />
        </div>

        <AppTextField
          v-model.number="form.sort_order"
          type="number"
          label="Thứ tự sắp xếp"
          placeholder="0"
          :disabled="disabled"
          :error-messages="errors.sort_order"
        />
      </VCardText>
    </VCard>

    <VCard
      v-if="section === 'all' || section === 'taxonomy'"
      title="Phân loại sản phẩm"
      subtitle="Gắn danh mục và thẻ (Tag) thuộc phạm vi Sản phẩm"
      class="mb-6"
    >
      <VCardText class="d-flex flex-column gap-4">
        <TaxonomyField
          v-model="form.categories"
          type="category"
          scope="product"
          label="Danh mục sản phẩm"
        />

        <TaxonomyField
          v-model="form.tags"
          type="tag"
          scope="product"
          label="Thẻ sản phẩm (gõ tên mới + Enter để thêm)"
        />
      </VCardText>
    </VCard>
  </div>
</template>
