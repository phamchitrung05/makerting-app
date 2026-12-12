<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab `Schema (Dữ liệu có cấu trúc)` nằm chung trong
  `SeoMetaCard` chuẩn Vuexy (dữ liệu tĩnh).
  =====================================================================

  Gom toàn bộ cấu hình Schema.org tại một nơi duy nhất: công tắc bật/tắt,
  chọn Loại Schema, giải thích Rich Results và bản xem trước JSON-LD tĩnh.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - schemaPreviewJson: Chuỗi JSON-LD định dạng đẹp từ dữ liệu tĩnh.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `seoForm` model (Object dữ liệu tĩnh).
  - OUTPUT: Cập nhật cấu hình Schema trên state tĩnh.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { SEO_SCHEMA_TYPES } from '../../data/seoStaticData'
import { buildLiveSchemaPreview } from '../../utils/seoAudit'

const props = defineProps({
  bound: { type: Boolean, default: false },
  entityContext: { type: Object, default: null },
  disabled: { type: Boolean, default: false },
})

const seoForm = defineModel('seoForm', { type: Object, required: true })

defineOptions({ name: 'SeoSchemaTab' })

const schemaPreviewJson = computed(() => buildLiveSchemaPreview(seoForm.value, props.entityContext))
</script>

<template>
  <div class="pa-4 rounded border bg-surface">
    <div class="d-flex flex-wrap align-center justify-space-between gap-2 mb-4">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-code"
          color="primary"
          size="20"
        />
        <span class="text-subtitle-1 font-weight-medium">
          Cấu hình Schema.org (JSON-LD)
        </span>
      </div>

      <VSwitch
        v-model="seoForm.schemaEnabled"
        label="Tự động xuất JSON-LD"
        color="primary"
        :disabled="disabled"
        hide-details
        inset
      />
    </div>

    <VRow
      align="end"
      class="mb-4"
    >
      <VCol
        cols="12"
        md="5"
      >
        <AppSelect
          v-model="seoForm.schemaType"
          label="Loại Schema áp dụng"
          :items="SEO_SCHEMA_TYPES"
          prepend-inner-icon="tabler-shopping-cart"
          :disabled="disabled || !seoForm.schemaEnabled"
        />
      </VCol>

      <VCol
        cols="12"
        md="7"
      >
        <VAlert
          color="primary"
          variant="tonal"
          icon="tabler-info-circle"
        >
          <div class="text-caption">
            {{ bound
              ? 'Khi chọn Schema mặc định của sản phẩm, hệ thống tự động đồng bộ giá bán, SKU và tình trạng kho theo dữ liệu thực tế.'
              : 'Giúp Google hiểu rõ hơn về nội dung trang và có thể hiển thị kết quả nổi bật (Rich Results).' }}
          </div>
        </VAlert>
      </VCol>
    </VRow>

    <div>
      <div class="text-body-2 font-weight-medium mb-2">
        {{ bound ? 'Bản xem trước JSON-LD (tự động từ dữ liệu sản phẩm)' : 'Bản xem trước JSON-LD mẫu (từ dữ liệu tĩnh hiện tại)' }}
      </div>
      <pre class="text-caption pa-4 rounded border bg-var-theme-background overflow-x-auto">{{ schemaPreviewJson }}</pre>
    </div>
  </div>
</template>
