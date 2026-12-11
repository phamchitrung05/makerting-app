<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối cấu hình SEO dùng chung (SeoMetaCard).
  =====================================================================
  Card gắn vào trang Add/Edit của domain (Post, Category, Landing, Product...)
  để người dùng ghi đè meta SEO/OG/Canonical của bản ghi đang mở. Hỗ trợ
  cả 2 chế độ: card độc lập (`embedded = false`) và nhúng vào tab bên
  trong card khác (`embedded = true`).

  PROPS:
  - modelValue (Object)  : các trường seo_* hiện tại (chỉ phần ghi đè).
  - resolved   (Object)  : meta đã fallback trả từ GET /meta (preview).
  - loading    (Boolean) : khóa input khi đang lưu.
  - errors     (Object)  : map lỗi validation backend.
  - embedded   (Boolean) : ẩn khung VCard & nút lưu riêng khi nhúng vào tab.

  EMIT: update:modelValue (object), save (object payload).
  CÁC HÀM/METHOD TRONG FILE: onModelUpdate(val), emitSave().
  =====================================================================
-->
<script setup>
import SeoMetaFields from './SeoMetaFields.vue'

const props = defineProps({
  modelValue: { type: Object, default: () => ({}) },
  resolved: { type: Object, default: () => ({}) },
  loading: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  embedded: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue', 'save'])

defineOptions({ name: 'SeoMetaCard' })

/**
 * CHỨC NĂNG: Chuyển tiếp giá trị SEO đã cập nhật lên component cha.
 * INPUT: val (Object). OUTPUT: void.
 */
function onModelUpdate(val) {
  emit('update:modelValue', val)
}

/**
 * CHỨC NĂNG: Phát sự kiện `save` khi dùng ở chế độ card độc lập.
 * INPUT: không. OUTPUT: void.
 */
function emitSave() {
  emit('save', { ...props.modelValue })
}
</script>

<template>
  <div v-if="embedded">
    <p class="text-body-2 text-medium-emphasis mb-4">
      Ghi đè thẻ meta, OpenGraph và Canonical. Để trống sẽ tự lấy theo tên và ảnh đại diện.
    </p>

    <SeoMetaFields
      :model-value="modelValue"
      :resolved="resolved"
      :loading="loading"
      :errors="errors"
      @update:model-value="onModelUpdate"
    />
  </div>

  <VCard
    v-else
    title="Cấu hình SEO &amp; Meta"
    subtitle="Ghi đè thẻ meta, OpenGraph và Canonical. Để trống sẽ tự lấy theo tiêu đề/ảnh đại diện."
    border
  >
    <VCardText>
      <SeoMetaFields
        :model-value="modelValue"
        :resolved="resolved"
        :loading="loading"
        :errors="errors"
        @update:model-value="onModelUpdate"
      />
    </VCardText>
    <VCardActions class="justify-end px-6 pb-4">
      <VBtn
        variant="flat"
        color="primary"
        prepend-icon="tabler-device-floppy"
        :loading="loading"
        @click="emitSave"
      >
        Lưu cấu hình SEO
      </VBtn>
    </VCardActions>
  </VCard>
</template>
