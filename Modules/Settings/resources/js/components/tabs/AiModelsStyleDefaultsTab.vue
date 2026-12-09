<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 5 "Phong cách viết" và Tab 6 "Phong cách hình ảnh"
  bên trong Cài đặt AI & Mô hình (phân nhánh theo prop `mode`).
  =====================================================================

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (khởi tạo dữ liệu demo cục bộ từ `aiModelsStaticData`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : prop `mode` ('writing' | 'image').
  - OUTPUT: UI cấu hình phong cách viết hoặc phong cách hình ảnh mặc định.
  =====================================================================
-->
<script setup>
import { reactive } from 'vue'
import {
  AI_WRITING_VOICES,
  createDefaultImagePresetConfig,
} from '../../data/aiModelsStaticData'

defineProps({
  mode: {
    type: String,
    default: 'writing',
  },
})

const imagePresetConfig = reactive(createDefaultImagePresetConfig())
</script>

<template>
  <!-- TAB 5: PHONG CÁCH VIẾT -->
  <VCard
    v-if="mode === 'writing'"
    title="Cấu hình Phong cách viết (Brand Voice)"
    subtitle="Thiết lập giọng điệu thương hiệu, mật độ sử dụng Emoji và từ khóa cấm khi AI viết bài."
    border
  >
    <template #append>
      <VBtn
        prepend-icon="tabler-plus"
        size="small"
      >
        Thêm giọng văn
      </VBtn>
    </template>

    <VCardText>
      <VRow>
        <VCol
          v-for="voice in AI_WRITING_VOICES"
          :key="voice.name"
          cols="12"
          md="4"
        >
          <VCard
            border
            class="pa-4 h-100"
          >
            <div class="d-flex justify-space-between align-center mb-3">
              <VAvatar
                :color="voice.bg"
                variant="tonal"
                size="40"
                rounded="lg"
              >
                <VIcon
                  :color="voice.color"
                  size="20"
                  :icon="voice.icon"
                />
              </VAvatar>
              <VChip
                v-if="voice.isDefault"
                size="small"
                color="success"
                variant="tonal"
              >
                Mặc định
              </VChip>
            </div>
            <div class="text-body-1 font-weight-medium mb-1">
              {{ voice.name }}
            </div>
            <div class="text-caption text-medium-emphasis mb-3">
              {{ voice.desc }}
            </div>
            <div class="d-flex flex-wrap gap-1">
              <VChip
                v-for="t in voice.traits"
                :key="t"
                size="x-small"
                color="primary"
                variant="tonal"
              >
                {{ t }}
              </VChip>
            </div>
          </VCard>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>

  <!-- TAB 6: PHONG CÁCH HÌNH ẢNH -->
  <VCard
    v-else
    title="Cấu hình Phong cách Hình ảnh Mặc định"
    subtitle="Thiết lập hậu tố mỹ thuật (Style Suffix), Negative Prompt và đóng dấu Watermark tự động."
    border
  >
    <VCardText>
      <VRow>
        <VCol
          cols="12"
          md="7"
        >
          <div class="mb-4">
            <div class="text-body-2 font-weight-medium mb-2">
              Hậu tố phong cách mặc định (Global Style Suffix)
            </div>
            <AppTextarea
              v-model="imagePresetConfig.styleSuffix"
              rows="2"
              hide-details
            />
          </div>
          <div>
            <div class="text-body-2 font-weight-medium mb-2">
              Negative Prompt mặc định (Chi tiết cần loại bỏ)
            </div>
            <AppTextarea
              v-model="imagePresetConfig.negativePrompt"
              rows="2"
              hide-details
            />
          </div>
        </VCol>

        <VCol
          cols="12"
          md="5"
        >
          <VCard
            border
            class="pa-4 bg-grey-lighten-5 h-100"
          >
            <div class="text-body-2 font-weight-medium mb-3">
              Tùy chọn hậu kỳ ảnh AI
            </div>
            <div class="d-flex flex-column gap-3">
              <div class="d-flex align-center justify-space-between">
                <span class="text-body-2">Tự động Upscale 2x độ nét cao</span>
                <VSwitch
                  v-model="imagePresetConfig.autoUpscale"
                  color="primary"
                  hide-details
                  inset
                />
              </div>
              <div class="d-flex align-center justify-space-between">
                <span class="text-body-2">Tự động chèn Logo Watermark góc ảnh</span>
                <VSwitch
                  v-model="imagePresetConfig.autoWatermark"
                  color="primary"
                  hide-details
                  inset
                />
              </div>
              <div class="d-flex align-center justify-space-between">
                <span class="text-body-2">Chuyển đổi định dạng sang WebP tối ưu</span>
                <VSwitch
                  v-model="imagePresetConfig.convertWebp"
                  color="primary"
                  hide-details
                  inset
                />
              </div>
            </div>
          </VCard>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
