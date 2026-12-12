<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab `Nâng cao` nằm chung trong `SeoMetaCard`
  chuẩn Vuexy (dữ liệu tĩnh).
  =====================================================================

  Gom toàn bộ thiết lập kỹ thuật SEO tại một nơi duy nhất: URL chuẩn tắc
  (Canonical URL), chỉ thị Robots, độ dài đoạn trích, xem trước hình ảnh,
  Sitemap, Breadcrumb và chuyển hướng 301 bằng dữ liệu tĩnh.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE: Không có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `seoForm` model (Object dữ liệu tĩnh).
  - OUTPUT: Cập nhật hai chiều trường kỹ thuật nâng cao trên state tĩnh.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed } from 'vue'
import {
  SEO_MAX_IMAGE_PREVIEW_OPTIONS,
  SEO_MAX_SNIPPET_OPTIONS,
  SEO_ROBOTS_OPTIONS,
  SEO_SITEMAP_FREQ_OPTIONS,
} from '../../data/seoStaticData'

const props = defineProps({
  bound: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const seoForm = defineModel('seoForm', { type: Object, required: true })

defineOptions({ name: 'SeoAdvancedTab' })

const canonicalPlaceholder = computed(() => {
  const base = String(seoForm.value?.baseDomain || 'https://tiemnhame.vn/').replace(/\/?$/, '/')
  const slug = String(seoForm.value?.slug || 'duong-dan-san-pham').replace(/^\/+/, '')

  return `${base}${slug}`
})
</script>

<template>
  <div class="pa-4 rounded border bg-surface">
    <div class="d-flex align-center gap-2 mb-4">
      <VIcon
        icon="tabler-settings"
        color="primary"
        size="20"
      />
      <span class="text-subtitle-1 font-weight-medium">
        Cấu hình lập chỉ mục &amp; Chuyển hướng nâng cao
      </span>
    </div>

    <VRow>
      <VCol cols="12">
        <AppTextField
          v-model="seoForm.canonicalUrl"
          label="URL chuẩn tắc (Canonical URL)"
          :placeholder="canonicalPlaceholder"
          :hint="bound ? 'Để trống hệ thống tự sinh theo tên miền + đường dẫn (Slug).' : undefined"
          persistent-hint
          prepend-inner-icon="tabler-world-www"
          :disabled="disabled"
          :error-messages="errors.canonical_url"
        />
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <AppSelect
          v-model="seoForm.robots"
          label="Chỉ thị Robots"
          :items="SEO_ROBOTS_OPTIONS"
          :disabled="disabled"
        />
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <AppSelect
          v-model="seoForm.maxSnippet"
          label="Độ dài đoạn trích (Max snippet)"
          :items="SEO_MAX_SNIPPET_OPTIONS"
          :disabled="disabled"
        />
      </VCol>

      <VCol
        cols="12"
        md="4"
      >
        <AppSelect
          v-model="seoForm.maxImagePreview"
          label="Xem trước hình ảnh (Max image preview)"
          :items="SEO_MAX_IMAGE_PREVIEW_OPTIONS"
          :disabled="disabled"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppSelect
          v-model="seoForm.sitemapFrequency"
          label="Tần suất cập nhật Sitemap"
          :items="SEO_SITEMAP_FREQ_OPTIONS"
          :disabled="disabled"
        />
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <AppTextField
          v-model="seoForm.breadcrumbTitle"
          label="Tiêu đề Breadcrumb"
          placeholder="Nhập tên hiển thị breadcrumb"
          :disabled="disabled"
        />
      </VCol>

      <VCol cols="12">
        <VSwitch
          v-model="seoForm.redirectEnabled"
          label="Bật chuyển hướng 301 khi thay đổi URL"
          color="primary"
          :disabled="disabled"
          hide-details
          inset
        />
      </VCol>

      <VCol
        v-if="seoForm.redirectEnabled"
        cols="12"
      >
        <AppTextField
          v-model="seoForm.redirectTarget"
          label="URL đích chuyển hướng 301"
          :placeholder="canonicalPlaceholder"
          prepend-inner-icon="tabler-arrow-forward-up"
          :disabled="disabled"
        />
      </VCol>
    </VRow>
  </div>
</template>
