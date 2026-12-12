<!--
  =====================================================================
  CHỨC NĂNG FILE: Khối Hình ảnh sản phẩm 2 tab (`Ảnh đại diện` và `Gallery`).
  =====================================================================

  Hiển thị ở cột phải (`md="4"`) bên dưới khối `Trạng thái & Hiển thị`:
  - Tab 1 (`thumbnail`): chọn `Ảnh đại diện sản phẩm` thu gọn kích thước nhỏ.
  - Tab 2 (`gallery`): hiển thị 1 dòng tối đa 5 ảnh/video; khi có nhiều hơn
  5 mục (7-8+ ảnh) tự động bật thanh cuộn ngang (`overflow-x: auto`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - galleryCount (computed): tổng số tệp hiện có trong Gallery để hiển thị trên tab.
  - watch(() => props.errors): chuyển sang tab có lỗi validation nếu có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `form` model, `errors`, `disabled`.
  - OUTPUT: cập nhật `thumbnail_media_id` và `gallery_media_ids`.
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import { computed, ref, watch } from 'vue'
import MediaGalleryField from '@modules/Media/resources/js/components/MediaGalleryField.vue'
import MediaSlotField from '@modules/Media/resources/js/components/MediaSlotField.vue'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['thumbnailChange'])

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'ProductMediaCard' })

const mediaTab = ref('thumbnail')

const galleryCount = computed(() => (
  Array.isArray(form.value.gallery_media_ids) ? form.value.gallery_media_ids.length : 0
))

watch(
  () => props.errors,
  err => {
    if (err?.thumbnail_media_id)
      mediaTab.value = 'thumbnail'
    else if (err?.gallery_media_ids)
      mediaTab.value = 'gallery'
  },
  { deep: true },
)
</script>

<template>
  <VCard
    title="Hình ảnh sản phẩm"
    class="mb-6"
  >
    <VTabs
      v-model="mediaTab"
      grow
    >
      <VTab value="thumbnail">
        <VIcon
          icon="tabler-photo"
          size="18"
          class="me-2"
        />
        <span>Ảnh đại diện</span>
      </VTab>

      <VTab value="gallery">
        <VIcon
          icon="tabler-photos"
          size="18"
          class="me-2"
        />
        <span>Gallery</span>
        <VChip
          v-if="galleryCount > 0"
          size="x-small"
          color="primary"
          variant="tonal"
          label
          class="ms-2"
        >
          {{ galleryCount }}
        </VChip>
      </VTab>
    </VTabs>

    <VDivider />

    <VWindow
      v-model="mediaTab"
      class="disable-tab-transition"
    >
      <VWindowItem
        value="thumbnail"
        eager
      >
        <VCardText>
          <div class="product-media-thumb-compact">
            <MediaSlotField
              v-model="form.thumbnail_media_id"
              slot-name="product.thumbnail"
              label="Ảnh đại diện sản phẩm"
              :allowed-kinds="['image']"
              :disabled="disabled"
              @select="asset => emit('thumbnailChange', asset?.conversions?.thumb || asset?.url || '')"
              @update:model-value="id => { if (!id) emit('thumbnailChange', '') }"
            />
          </div>
          <div
            v-if="errors.thumbnail_media_id"
            class="text-caption text-error mt-2"
          >
            {{ errors.thumbnail_media_id }}
          </div>
        </VCardText>
      </VWindowItem>

      <VWindowItem
        value="gallery"
        eager
      >
        <VCardText>
          <div class="product-media-gallery-strip">
            <!-- eslint-disable vue/no-deprecated-slot-attribute, vue/attributes-order -->
            <MediaGalleryField
              v-model="form.gallery_media_ids"
              slot="product.gallery"
              label="Thư viện ảnh / video (1 dòng 5 ảnh, kéo thả sắp xếp)"
              :allowed-kinds="['image', 'video']"
              :max-items="12"
              :disabled="disabled"
            />
            <!-- eslint-enable vue/no-deprecated-slot-attribute, vue/attributes-order -->
          </div>
          <div
            v-if="errors.gallery_media_ids"
            class="text-caption text-error mt-2"
          >
            {{ errors.gallery_media_ids }}
          </div>
        </VCardText>
      </VWindowItem>
    </VWindow>
  </VCard>
</template>

<style scoped lang="scss">
.product-media-thumb-compact {
  display: flex;
  flex-direction: column;
  align-items: flex-start;

  :deep(.media-slot-field) {
    inline-size: 100%;
    max-inline-size: 156px;
  }

  :deep(.media-slot-field__box) {
    min-block-size: 120px;
  }

  :deep(.media-slot-field__preview) {
    aspect-ratio: 1;
  }

  :deep(.media-slot-field__empty) {
    padding: 16px 10px !important;
  }
}

.product-media-gallery-strip {
  :deep(.media-gallery-field__grid) {
    display: grid;
    grid-auto-columns: calc((100% - 32px) / 5);
    grid-auto-flow: column;
    grid-template-columns: none;
    gap: 8px;
    overflow-x: auto;
    overflow-y: hidden;
    padding-block-end: 6px;
    scroll-snap-type: x proximity;
  }

  :deep(.media-gallery-field__item),
  :deep(.media-gallery-field__add) {
    scroll-snap-align: start;
  }

  :deep(.media-gallery-field__item > .text-caption) {
    display: none;
  }

  :deep(.media-gallery-field__add) {
    padding: 4px;
    text-align: center;
  }

  :deep(.media-gallery-field__add .text-caption) {
    display: none;
  }
}
</style>
