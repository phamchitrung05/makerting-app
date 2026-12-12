<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối Xem trước kết quả hiển thị đa nền tảng
  (Google, Facebook, X / Twitter, Zalo, LinkedIn) nằm chung trong `SeoMetaCard`.
  =====================================================================

  Render dạng phân vùng con `div.rounded.border` bên trong `VCardText` của
  `SeoMetaCard` (không tạo `VCard` lồng nhau) theo đúng chuẩn Vuexy.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - currentPlatformMeta: Thông tin nền tảng xem trước đang chọn.
  - displayUrl / displayHost: Đường dẫn và domain hiển thị trên thẻ preview.
  - displayTitle / displayDescription: Tiêu đề và mô tả Google SERP.
  - displaySocialTitle / displaySocialDescription: Tiêu đề và mô tả chia sẻ MXH.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : props `seoForm` (Object dữ liệu tĩnh).
  - OUTPUT: Phân vùng xem trước đa nền tảng chuẩn Vuexy (Light/Dark mode).
  =====================================================================
-->
<script setup>
import { computed, shallowRef } from 'vue'
import { SEO_PREVIEW_PLATFORMS } from '../data/seoStaticData'

const props = defineProps({
  seoForm: { type: Object, required: true },
  defaultPlatform: { type: String, default: 'google' },
})

defineOptions({ name: 'SeoSerpPreview' })

const activePreviewPlatform = shallowRef(props.defaultPlatform || 'google')
const previewDevice = shallowRef('desktop')

const currentPlatformMeta = computed(() => (
  SEO_PREVIEW_PLATFORMS.find(item => item.value === activePreviewPlatform.value)
  || SEO_PREVIEW_PLATFORMS[0]
))

const displayUrl = computed(() => {
  const base = String(props.seoForm?.baseDomain || 'https://tiemnhame.vn/')
  const slug = String(props.seoForm?.slug || '').replace(/^\/+/, '')

  return props.seoForm?.canonicalUrl || (slug ? `${base}${slug}` : base)
})

const displayHost = computed(() => {
  const match = displayUrl.value.match(/^https?:\/\/([^/]+)/i)
  if (match)
    return match[1]

  return typeof window !== 'undefined' && window.location?.hostname
    ? window.location.hostname
    : 'tiemnhame.vn'
})

const displayTitle = computed(() => props.seoForm?.seoTitle || props.seoForm?.fallbackTitle || 'Tiêu đề SEO trang | Thương hiệu')
const displayDescription = computed(() => props.seoForm?.metaDescription || props.seoForm?.fallbackDescription || 'Mô tả SEO sẽ hiển thị tại đây trên kết quả tìm kiếm Google.')
const displaySocialTitle = computed(() => props.seoForm?.ogTitle || props.seoForm?.seoTitle || props.seoForm?.fallbackTitle || displayTitle.value)
const displaySocialDescription = computed(() => props.seoForm?.ogDescription || props.seoForm?.metaDescription || props.seoForm?.fallbackDescription || displayDescription.value)
const displayOgImage = computed(() => props.seoForm?.ogImageUrl || props.seoForm?.fallbackOgImageUrl || '')
</script>

<template>
  <div class="pa-4 rounded border bg-surface">
    <div class="d-flex align-center gap-2 mb-4">
      <VIcon
        icon="tabler-eye"
        color="primary"
        size="20"
      />
      <span class="text-subtitle-1 font-weight-medium">
        Xem trước kết quả hiển thị
      </span>
    </div>

    <!-- 5 Nút chọn nền tảng xem trước -->
    <div class="d-flex flex-wrap gap-2 mb-4">
      <VBtn
        v-for="plat in SEO_PREVIEW_PLATFORMS"
        :key="plat.value"
        size="small"
        :variant="activePreviewPlatform === plat.value ? 'flat' : 'tonal'"
        :color="activePreviewPlatform === plat.value ? 'primary' : 'secondary'"
        :prepend-icon="plat.icon"
        @click="activePreviewPlatform = plat.value"
      >
        {{ plat.label }}
      </VBtn>
    </div>

    <!-- Tiêu đề nền tảng & Segmented Button Máy tính / Di động -->
    <div class="d-flex flex-wrap justify-space-between align-center gap-2 mb-4">
      <div class="d-flex align-center gap-2">
        <VIcon
          :icon="currentPlatformMeta.icon"
          :color="currentPlatformMeta.iconColor"
          size="18"
        />
        <span class="text-body-2 font-weight-medium">
          {{ currentPlatformMeta.headerText }}
        </span>
      </div>

      <div class="d-inline-flex align-center border rounded pa-1 gap-1">
        <VBtn
          size="small"
          :variant="previewDevice === 'desktop' ? 'flat' : 'text'"
          :color="previewDevice === 'desktop' ? 'primary' : 'secondary'"
          prepend-icon="tabler-device-desktop"
          @click="previewDevice = 'desktop'"
        >
          Máy tính
        </VBtn>
        <VBtn
          size="small"
          :variant="previewDevice === 'mobile' ? 'flat' : 'text'"
          :color="previewDevice === 'mobile' ? 'primary' : 'secondary'"
          prepend-icon="tabler-device-mobile"
          @click="previewDevice = 'mobile'"
        >
          Di động
        </VBtn>
      </div>
    </div>

    <!-- Khung xem trước Google SERP -->
    <div
      v-if="activePreviewPlatform === 'google'"
      class="pa-4 rounded border bg-var-theme-background"
      :class="{ 'serp-mobile-box': previewDevice === 'mobile' }"
    >
      <div class="d-flex align-center gap-2 mb-1">
        <VAvatar
          size="18"
          color="primary"
          variant="tonal"
        >
          <VIcon
            icon="tabler-world"
            size="12"
          />
        </VAvatar>
        <span class="text-caption text-success text-truncate">
          {{ displayUrl }}
        </span>
      </div>
      <div class="text-body-1 font-weight-medium text-primary mb-1 seo-clamp-1">
        {{ displayTitle }}
      </div>
      <div class="text-body-2 text-medium-emphasis seo-clamp-2">
        {{ displayDescription }}
      </div>
    </div>

    <!-- Khung xem trước Mạng xã hội (Facebook / X / Zalo / LinkedIn) -->
    <div
      v-else
      class="rounded border overflow-hidden bg-var-theme-background"
      :class="{ 'serp-mobile-box': previewDevice === 'mobile' }"
    >
      <div class="social-preview-cover border-b d-flex align-center justify-center">
        <VImg
          v-if="displayOgImage"
          :src="displayOgImage"
          height="168"
          cover
        />
        <div
          v-else
          class="d-flex flex-column align-center text-medium-emphasis py-6"
        >
          <VIcon
            icon="tabler-photo-off"
            size="28"
            class="mb-1"
          />
          <span class="text-caption">Chưa có ảnh OG</span>
        </div>
      </div>

      <div class="pa-3">
        <div class="text-caption text-medium-emphasis text-uppercase mb-1">
          {{ displayHost }}
        </div>
        <div class="text-body-1 font-weight-medium text-high-emphasis mb-1 seo-clamp-1">
          {{ displaySocialTitle }}
        </div>
        <div class="text-body-2 text-medium-emphasis seo-clamp-2">
          {{ displaySocialDescription }}
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.serp-mobile-box {
  max-inline-size: 360px;
}

.social-preview-cover {
  min-block-size: 132px;
  background-color: rgba(var(--v-theme-on-surface), 0.04);
}

.seo-clamp-1 {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 1;
}

.seo-clamp-2 {
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}
</style>
