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
/* eslint-disable camelcase */
import { computed, ref } from 'vue'
import MediaPickerDialog from '@modules/Media/resources/js/components/dialogs/MediaPickerDialog.vue'
import {
  SEO_SAMPLE_OG_IMAGE_URL,
  SEO_TWITTER_CARD_OPTIONS,
} from '../../data/seoStaticData'
import { SEO_OG_DESC_MAX, SEO_OG_TITLE_MAX } from '../../utils/seoAudit'
import SeoSerpPreview from '../SeoSerpPreview.vue'

const props = defineProps({
  bound: { type: Boolean, default: false },
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const seoForm = defineModel('seoForm', { type: Object, required: true })

defineOptions({ name: 'SeoSocialTab' })

const ogPickerRef = ref(null)

const displayOgImageUrl = computed(() => (
  seoForm.value?.ogImageUrl || seoForm.value?.fallbackOgImageUrl || ''
))

const usingFallbackOgImage = computed(() => (
  props.bound && !seoForm.value?.ogImageId && Boolean(seoForm.value?.fallbackOgImageUrl)
))

/**
 * CHỨC NĂNG: Mở dialog chọn ảnh OG từ thư viện Media (khi nối dữ liệu thật) hoặc nạp ảnh mẫu (chế độ demo).
 * INPUT: không. OUTPUT: void.
 */
function pickOrRestoreOgImage() {
  if (props.disabled)
    return

  if (props.bound) {
    ogPickerRef.value?.open()

    return
  }

  seoForm.value.ogImageUrl = SEO_SAMPLE_OG_IMAGE_URL
}

/**
 * CHỨC NĂNG: Nhận asset ảnh OG được chọn từ `MediaPickerDialog`.
 * INPUT: assets (Array<Object>). OUTPUT: void.
 */
function onSelectOgImage(assets) {
  const asset = assets?.[0]
  if (!asset)
    return

  seoForm.value.ogImageId = asset.id ? Number(asset.id) : null
  seoForm.value.ogImageUrl = asset.conversions?.og || asset.conversions?.thumb || asset.url || ''
}

/**
 * CHỨC NĂNG: Gỡ ảnh OG tùy chỉnh (khi nối dữ liệu thật sẽ quay về dùng fallback ảnh đại diện sản phẩm nếu có).
 * INPUT: không. OUTPUT: void.
 */
function clearOgImage() {
  if (props.disabled)
    return

  seoForm.value.ogImageId = null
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
                  v-if="displayOgImageUrl"
                  :src="displayOgImageUrl"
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
                    :disabled="disabled"
                    @click="pickOrRestoreOgImage"
                  />
                  <VBtn
                    v-if="seoForm.ogImageId || (!bound && seoForm.ogImageUrl)"
                    icon="tabler-trash"
                    size="x-small"
                    color="error"
                    variant="tonal"
                    :disabled="disabled"
                    @click="clearOgImage"
                  />
                </div>
              </div>

              <div class="text-caption text-medium-emphasis">
                <VChip
                  v-if="usingFallbackOgImage"
                  size="x-small"
                  color="info"
                  variant="tonal"
                  label
                  class="mb-1"
                >
                  Đang dùng ảnh đại diện
                </VChip>
                <div>Kích thước khuyến nghị:<br><strong>1200 × 630 px</strong></div>
                <div class="mt-1">
                  Định dạng: <strong>JPG, PNG, WebP</strong>
                </div>
                <div>Dung lượng: <strong>≤ 2MB</strong></div>
              </div>
            </div>

            <div
              v-if="errors.og_image_id"
              class="text-caption text-error mb-3"
            >
              {{ errors.og_image_id }}
            </div>

            <AppSelect
              v-model="seoForm.twitterCardType"
              label="Kiểu hiển thị trên X (Twitter Card)"
              :items="SEO_TWITTER_CARD_OPTIONS"
              prepend-inner-icon="tabler-layout-cards"
              :disabled="disabled"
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
                  :placeholder="seoForm.seoTitle || seoForm.fallbackTitle || 'Để trống sẽ dùng theo Tiêu đề SEO'"
                  counter
                  :maxlength="SEO_OG_TITLE_MAX"
                  :disabled="disabled"
                  :error-messages="errors.og_title"
                />
              </VCol>

              <VCol cols="12">
                <AppTextarea
                  v-model="seoForm.ogDescription"
                  label="Mô tả chia sẻ (OG Description)"
                  :placeholder="seoForm.metaDescription || seoForm.fallbackDescription || 'Để trống sẽ dùng theo Mô tả SEO'"
                  rows="3"
                  counter
                  :maxlength="SEO_OG_DESC_MAX"
                  :disabled="disabled"
                  :error-messages="errors.og_description"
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

    <MediaPickerDialog
      v-if="bound"
      ref="ogPickerRef"
      slot-prop="seo.og_image"
      :model-value="seoForm.ogImageId"
      :allowed-kinds="['image']"
      :multiple="false"
      title="Chọn ảnh đại diện chia sẻ (OG Image)"
      @update:model-value="id => { if (!id) clearOgImage() }"
      @select="onSelectOgImage"
    />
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
