<!--
  =====================================================================
  CHỨC NĂNG FILE: Dialog chọn vùng thiết kế (Crop theo tỷ lệ chuẩn 0..1)
  kèm khung preview overlay trực tiếp cho ảnh tham chiếu Visual Style V2.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false,
  },
  reference: {
    type: Object,
    default: null,
  },
  form: {
    type: Object,
    required: true,
  },
  loading: {
    type: Boolean,
    default: false,
  },
})

const emit = defineEmits(['update:modelValue', 'save'])

const cropOverlayStyle = computed(() => ({
  left: `${Math.max(0, Math.min(100, Number(props.form.x) * 100))}%`,
  top: `${Math.max(0, Math.min(100, Number(props.form.y) * 100))}%`,
  width: `${Math.max(1, Math.min(100, Number(props.form.width) * 100))}%`,
  height: `${Math.max(1, Math.min(100, Number(props.form.height) * 100))}%`,
}))
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="560"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <VCard title="Chọn vùng thiết kế (Crop theo tỷ lệ 0..1)">
      <VCardText>
        <div
          v-if="reference?.media?.url"
          class="crop-preview-box position-relative mb-4 rounded overflow-hidden"
        >
          <img
            :src="reference.media.url"
            alt="Crop preview"
            class="w-100 d-block"
          >
          <div
            class="crop-overlay position-absolute"
            :style="cropOverlayStyle"
          />
        </div>
        <VRow dense>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.x"
              type="number"
              step="0.05"
              min="0"
              max="1"
              label="Bắt đầu X (0–1)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.y"
              type="number"
              step="0.05"
              min="0"
              max="1"
              label="Bắt đầu Y (0–1)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.width"
              type="number"
              step="0.05"
              min="0.05"
              max="1"
              label="Chiều rộng (0–1)"
            />
          </VCol>
          <VCol cols="6">
            <AppTextField
              v-model.number="form.height"
              type="number"
              step="0.05"
              min="0.05"
              max="1"
              label="Chiều cao (0–1)"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions class="justify-end pa-4 pt-0">
        <VBtn
          variant="tonal"
          color="secondary"
          @click="emit('update:modelValue', false)"
        >
          Đóng
        </VBtn>
        <VBtn
          variant="tonal"
          color="info"
          :loading="loading"
          @click="emit('save', false)"
        >
          Chỉ lưu crop
        </VBtn>
        <VBtn
          color="primary"
          :loading="loading"
          @click="emit('save', true)"
        >
          Lưu &amp; Phân tích lại
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.crop-overlay {
  border: 2px solid rgb(var(--v-theme-primary));
  background-color: rgba(var(--v-theme-primary), 0.16);
  pointer-events: none;
}
</style>
