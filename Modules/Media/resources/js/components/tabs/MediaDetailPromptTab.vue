<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab Prompt AI (chỉ đọc) trong MediaDetailSidebar.
  =====================================================================
  Hiển thị thông tin sinh ảnh thực tế từ `asset.ai_generation` kèm nút
  sao chép Prompt và nút mở trình tạo lại ảnh bằng AI.
  =====================================================================
-->
<script setup>
defineProps({
  promptForm: { type: Object, required: true },
  copiedKey: { type: String, default: '' },
  trashed: { type: Boolean, default: false },
})

const emit = defineEmits(['copyPrompt', 'generateFromPrompt'])
</script>

<template>
  <div>
    <!-- Nhãn nguồn dữ liệu AI -->
    <div class="mb-4">
      <VChip
        size="x-small"
        color="primary"
        variant="tonal"
        prepend-icon="tabler-sparkles"
        label
      >
        Dữ liệu AI từ hệ thống
      </VChip>
    </div>

    <!-- Hành động nhanh cho Prompt -->
    <div class="d-flex align-center gap-2 mb-5">
      <VBtn
        color="primary"
        size="small"
        :prepend-icon="copiedKey === 'prompt' ? 'tabler-check' : 'tabler-copy'"
        class="flex-grow-1"
        :disabled="!promptForm.prompt"
        @click="emit('copyPrompt')"
      >
        {{ copiedKey === 'prompt' ? 'Đã chép' : 'Chép Prompt' }}
      </VBtn>

      <VBtn
        variant="tonal"
        color="primary"
        size="small"
        icon
        aria-label="Tạo lại ảnh bằng AI từ prompt này"
        :disabled="trashed || !promptForm.prompt"
        @click="emit('generateFromPrompt')"
      >
        <VIcon icon="tabler-wand" />
        <VTooltip
          activator="parent"
          location="top"
        >
          Tạo lại bằng AI
        </VTooltip>
      </VBtn>
    </div>

    <!-- Thông số Prompt AI (chỉ đọc) -->
    <div class="d-flex flex-column gap-4 mb-5">
      <AppTextField
        :model-value="promptForm.aiModel || 'Mặc định hệ thống'"
        label="Mô hình AI"
        readonly
      />

      <AppTextField
        :model-value="promptForm.stylePreset || 'Không xác định'"
        label="Phong cách"
        readonly
      />

      <AppTextarea
        :model-value="promptForm.prompt || '—'"
        label="Prompt tạo ảnh"
        rows="4"
        auto-grow
        readonly
      />

      <AppTextarea
        v-if="promptForm.negativePrompt"
        :model-value="promptForm.negativePrompt"
        label="Negative Prompt"
        rows="2"
        auto-grow
        readonly
      />

      <AppTextField
        :model-value="promptForm.aspectRatio || '—'"
        label="Tỷ lệ khung"
        readonly
      />

      <!-- Từ khóa bổ sung (chỉ hiện nếu dữ liệu thật có) -->
      <div v-if="promptForm.qualityTags.length">
        <VLabel class="mb-2 text-body-2 font-weight-medium text-high-emphasis">
          Từ khóa chất lượng
        </VLabel>
        <div class="d-flex flex-wrap gap-2">
          <VChip
            v-for="keyword in promptForm.qualityTags"
            :key="keyword"
            size="small"
            color="primary"
            variant="tonal"
          >
            {{ keyword }}
          </VChip>
        </div>
      </div>
    </div>
  </div>
</template>
