<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab `Mạng xã hội` nằm chung trong `SeoMetaCard`
  chuẩn Vuexy (dữ liệu tĩnh).
  =====================================================================

  Gom toàn bộ cấu hình Hình ảnh & Mạng xã hội tại một nơi duy nhất:
  Ảnh đại diện OG Image (104×104 mẫu tĩnh + thông số khuyến nghị),
  Kiểu hiển thị X (Twitter Card), OG Title, OG Description và khối xem
  trước đa nền tảng `SeoSerpPreview` (mặc định mở Facebook).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - restoreSampleOgImage() / clearSampleOgImage(): Khôi phục/gỡ ảnh OG mẫu tĩnh.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `seoForm` model (Object dữ liệu tĩnh).
  - OUTPUT: Cập nhật hai chiều trường mạng xã hội trên state tĩnh.
  =====================================================================
-->
<script setup>
import {
  SEO_SAMPLE_OG_IMAGE_URL,
  SEO_TWITTER_CARD_OPTIONS,
} from '../../data/seoStaticData'
import { SEO_OG_DESC_MAX, SEO_OG_TITLE_MAX } from '../../utils/seoAudit'
import SeoSerpPreview from '../SeoSerpPreview.vue'

const seoForm = defineModel('seoForm', { type: Object, required: true })

defineOptions({ name: 'SeoSocialTab' })

/**
 * CHỨC NĂNG: Khôi phục ảnh OG mẫu tĩnh (chưa nối API Media).
 * INPUT: không.
 * OUTPUT: void.
 */
function restoreSampleOgImage() {
  seoForm.value.ogImageUrl = SEO_SAMPLE_OG_IMAGE_URL
}

/**
 * CHỨC NĂNG: Gỡ ảnh OG mẫu tĩnh khỏi khung xem trước.
 * INPUT: không.
 * OUTPUT: void.
 */
function clearSampleOgImage() {
  seoForm.value.ogImageUrl = ''
}
</script>

<template>
  <VRow>
    <VCol
      cols="12"
      lg="7"
    >
      <div class="pa-4 rounded border bg-surface">
        <div class="d-flex align-center gap-2 mb-4">
          <VIcon
            icon="tabler-photo"
            color="primary"
            size="20"
          />
          <span class="text-subtitle-1 font-weight-medium">
            Hình ảnh &amp; Mạng xã hội (OpenGraph / X)
          </span>
        </div>

        <VRow>
          <VCol
            cols="12"
            sm="5"
          >
            <VLabel class="text-body-2 mb-2 d-block">
              Ảnh đại diện (OG Image) *
            </VLabel>

            <div class="d-flex align-center gap-3 mb-4">
              <div class="og-image-box position-relative rounded overflow-hidden border flex-shrink-0">
                <VImg
                  v-if="seoForm.ogImageUrl"
                  :src="seoForm.ogImageUrl"
                  width="104"
                  height="104"
                  cover
                />
                <div
                  v-else
                  class="og-image-empty d-flex align-center justify-center text-medium-emphasis"
                >
                  <VIcon
                    icon="tabler-photo-off"
                    size="28"
                  />
                </div>
                <div class="og-image-actions d-flex gap-1">
                  <VBtn
                    icon="tabler-pencil"
                    size="x-small"
                    color="surface"
                    @click="restoreSampleOgImage"
                  />
                  <VBtn
                    icon="tabler-trash"
                    size="x-small"
                    color="error"
                    variant="tonal"
                    @click="clearSampleOgImage"
                  />
                </div>
              </div>

              <div class="text-caption text-medium-emphasis">
                <div>Kích thước khuyến nghị:<br><strong>1200 × 630 px</strong></div>
                <div class="mt-1">
                  Định dạng: <strong>JPG, PNG, WebP</strong>
                </div>
                <div>Dung lượng: <strong>≤ 2MB</strong></div>
              </div>
            </div>

            <AppSelect
              v-model="seoForm.twitterCardType"
              label="Kiểu hiển thị trên X (Twitter Card)"
              :items="SEO_TWITTER_CARD_OPTIONS"
              prepend-inner-icon="tabler-layout-cards"
            />
          </VCol>

          <VCol
            cols="12"
            sm="7"
          >
            <VRow>
              <VCol cols="12">
                <AppTextField
                  v-model="seoForm.ogTitle"
                  label="Tiêu đề chia sẻ (OG Title)"
                  placeholder="Để trống sẽ dùng theo Tiêu đề SEO"
                  counter
                  :maxlength="SEO_OG_TITLE_MAX"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="seoForm.ogDescription"
                  label="Mô tả chia sẻ (OG Description)"
                  placeholder="Để trống sẽ dùng theo Mô tả SEO"
                  rows="3"
                  counter
                  :maxlength="SEO_OG_DESC_MAX"
                />
              </VCol>
            </VRow>
          </VCol>
        </VRow>
      </div>
    </VCol>

    <VCol
      cols="12"
      lg="5"
    >
      <SeoSerpPreview
        :seo-form="seoForm"
        default-platform="facebook"
      />
    </VCol>
  </VRow>
</template>

<style scoped>
.og-image-box {
  inline-size: 104px;
  block-size: 104px;
}

.og-image-empty {
  inline-size: 104px;
  block-size: 104px;
  background-color: rgba(var(--v-theme-on-surface), 0.04);
}

.og-image-actions {
  position: absolute;
  inset-block-start: 4px;
  inset-inline-end: 4px;
}
</style>
