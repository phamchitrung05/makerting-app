<!--
  =====================================================================
  CHỨC NĂNG FILE: Panel Tệp đính kèm đơn hàng ở cột trái (`order.attachments`).
  =====================================================================
-->
<script setup>
/* eslint-disable camelcase */
import MediaGalleryField from '@modules/Media/resources/js/components/MediaGalleryField.vue'

const props = defineProps({
  errors: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const form = defineModel('form', { type: Object, required: true })

defineOptions({ name: 'OrderAttachmentsCard' })
</script>

<template>
  <VCard
    title="Tệp đính kèm"
    class="mb-6"
  >
    <VCardText>
      <p class="text-body-2 text-medium-emphasis mb-3">
        Đính kèm ảnh mẫu, file thiết kế (PDF, AI, ZIP...) hoặc chứng từ thanh toán của đơn hàng.
      </p>

      <!-- eslint-disable vue/no-deprecated-slot-attribute, vue/attributes-order -->
      <MediaGalleryField
        v-model="form.attachment_media_ids"
        slot="order.attachments"
        label="Tệp đính kèm (tối đa 20 tệp)"
        :allowed-kinds="['image', 'document', 'archive', 'video']"
        :max-items="20"
        :disabled="props.disabled"
      />
      <!-- eslint-enable vue/no-deprecated-slot-attribute, vue/attributes-order -->

      <div
        v-if="props.errors.attachment_media_ids"
        class="text-caption text-error mt-2"
      >
        {{ props.errors.attachment_media_ids }}
      </div>
    </VCardText>
  </VCard>
</template>
