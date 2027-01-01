<!--
  =====================================================================
  CHỨC NĂNG FILE: Tab 1 "Tổng quan" bên trong Cài đặt AI & Mô hình.
  =====================================================================

  Gồm 3 khối chính:
  1. Hàng 4 thẻ KPI tổng quan.
  2. Cụm 2 panel Nhà cung cấp & Kết nối (`AiModelsProvidersPanel`).
  3. Hàng 3 card dưới: Cài đặt mặc định (nối API `AiSettings`),
  Giới hạn & Kiểm soát, và Công cụ nhanh điều hướng tab.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - updateDefaultField(key, val): phát `updateDefault` khi người dùng đổi model/ngôn ngữ mặc định.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `useAiConfigStore` (`loadingProviders`, `loadingAiSettings`, `modelsReady`) +
  props `syncingAll`, `defaults`, `defaultsSaving`, `defaultsConflict`,
  `textModelOptions`, `fastModelOptions`, `imageModelOptions`, `videoModelOptions`, `staleDefaultLabels`.
  - OUTPUT: emits `openAddProvider`, `configureProvider`, `testPing`, `syncProviderModels`,
  `syncAllProviders`, `openCapabilities`, `testModelPing`, `saveDefaults`,
  `updateDefault`, `dismissConflict`, `goToTab`.
  =====================================================================
-->
<script setup>
import { reactive } from 'vue'
import { useAiConfigStore } from '@modules/CoreAi/resources/js/stores/aiConfig'
import {
  AI_LANGUAGE_OPTIONS,
  AI_OVERVIEW_KPIS,
  AI_QUICK_TOOLS,
  createDefaultAiLimits,
} from '../../data/aiModelsStaticData'
import AiModelsProvidersPanel from '../AiModelsProvidersPanel.vue'

defineProps({
  syncingAll: {
    type: Boolean,
    default: false,
  },
  defaults: {
    type: Object,
    required: true,
  },
  defaultsSaving: {
    type: Boolean,
    default: false,
  },
  defaultsConflict: {
    type: Boolean,
    default: false,
  },
  textModelOptions: {
    type: Array,
    default: () => [],
  },
  fastModelOptions: {
    type: Array,
    default: () => [],
  },
  imageModelOptions: {
    type: Array,
    default: () => [],
  },
  videoModelOptions: {
    type: Array,
    default: () => [],
  },
  staleDefaultLabels: {
    type: Array,
    default: () => [],
  },
})

const emit = defineEmits([
  'openAddProvider',
  'configureProvider',
  'testPing',
  'syncProviderModels',
  'syncAllProviders',
  'openCapabilities',
  'testModelPing',
  'saveDefaults',
  'updateDefault',
  'dismissConflict',
  'goToTab',
])

const ai = useAiConfigStore()
const limits = reactive(createDefaultAiLimits())

/**
 * CHỨC NĂNG: Phát cập nhật 1 trường trong form Cài đặt mặc định lên composable điều phối.
 * INPUT: key (string), value (any). OUTPUT: void.
 */
function updateDefaultField(key, value) {
  emit('updateDefault', { key, value })
}
</script>

<template>
  <div class="d-flex flex-column gap-4">
    <!-- Hàng 4 thẻ KPI -->
    <VRow dense>
      <VCol
        v-for="kpi in AI_OVERVIEW_KPIS"
        :key="kpi.title"
        cols="12"
        sm="6"
        lg="3"
      >
        <VCard border>
          <VCardText class="d-flex align-center justify-space-between pa-4">
            <div>
              <div class="text-body-2 text-medium-emphasis mb-1">
                {{ kpi.title }}
              </div>
              <div class="d-flex align-baseline gap-2 mb-1">
                <span class="text-h5 font-weight-medium">{{ kpi.value }}</span>
                <span
                  v-if="kpi.trend"
                  class="text-caption font-weight-medium"
                  :class="kpi.trendColor"
                >
                  {{ kpi.trend }}
                </span>
              </div>
              <div class="text-caption text-disabled">
                {{ kpi.subtext }}
              </div>
            </div>
            <VAvatar
              :color="kpi.color"
              variant="tonal"
              rounded="lg"
              size="40"
            >
              <VIcon
                :color="kpi.color"
                size="20"
                :icon="kpi.icon"
              />
            </VAvatar>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Cụm 2 panel: Nhà cung cấp & Kết nối (nối API thật) -->
    <AiModelsProvidersPanel
      :syncing-all="syncingAll"
      @open-add-provider="emit('openAddProvider')"
      @configure-provider="p => emit('configureProvider', p)"
      @test-ping="p => emit('testPing', p)"
      @sync-provider-models="p => emit('syncProviderModels', p)"
      @sync-all-providers="emit('syncAllProviders')"
      @open-capabilities="m => emit('openCapabilities', m)"
      @test-model-ping="m => emit('testModelPing', m)"
    />

    <!-- Hàng 3 card dưới -->
    <VRow dense>
      <!-- Card 1: Cài đặt mặc định (API thật AiSettings) -->
      <VCol
        cols="12"
        lg="4"
      >
        <VCard
          title="Cài đặt mặc định"
          subtitle="Cấu hình mặc định cho các tác vụ tạo nội dung."
          border
        >
          <VCardText>
            <VAlert
              v-if="defaultsConflict"
              type="warning"
              variant="tonal"
              density="compact"
              class="mb-4"
              closable
              @click:close="emit('dismissConflict')"
            >
              Cấu hình vừa được cập nhật từ phiên bản mới nhất trên hệ thống.
            </VAlert>

            <VAlert
              v-if="staleDefaultLabels.length"
              type="error"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              Mô hình mặc định {{ staleDefaultLabels.join(', ') }} không còn tồn tại — vui lòng chọn lại rồi lưu.
            </VAlert>

            <VAlert
              v-if="ai.modelsReady && !textModelOptions.length && !imageModelOptions.length"
              type="info"
              variant="tonal"
              density="compact"
              class="mb-4"
            >
              Chưa có mô hình nào được gán capability. Vào tab
              <strong>Mô hình AI</strong> để gán capability (Sinh văn bản,
              Sinh ảnh…) cho từng mô hình trước khi chọn mặc định.
            </VAlert>

            <div class="mb-4">
              <div class="text-body-2 font-weight-medium mb-2">
                Mô hình mặc định (Văn bản)
              </div>
              <AppSelect
                :model-value="defaults.textModel"
                :items="textModelOptions"
                item-title="title"
                item-value="value"
                clearable
                placeholder="Chọn mô hình văn bản mặc định"
                :loading="ai.loadingProviders || ai.loadingAiSettings"
                prepend-inner-icon="tabler-sparkles"
                hide-details
                @update:model-value="v => updateDefaultField('textModel', v)"
              />
            </div>

            <div class="mb-4">
              <div class="text-body-2 font-weight-medium mb-2">
                Mô hình nhanh / nhẹ (Fast)
              </div>
              <AppSelect
                :model-value="defaults.fastModel"
                :items="fastModelOptions"
                item-title="title"
                item-value="value"
                clearable
                placeholder="Chọn mô hình nhanh (bỏ trống = dùng Văn bản mặc định)"
                :loading="ai.loadingProviders || ai.loadingAiSettings"
                prepend-inner-icon="tabler-bolt"
                hide-details
                @update:model-value="v => updateDefaultField('fastModel', v)"
              />
              <div class="text-caption text-medium-emphasis mt-1">
                Dùng cho các tác vụ LLM nhỏ (phân loại ý định, rẽ nhánh, đọc màu, khớp sản phẩm).
              </div>
            </div>

            <div class="mb-4">
              <div class="text-body-2 font-weight-medium mb-2">
                Mô hình mặc định (Hình ảnh)
              </div>
              <AppSelect
                :model-value="defaults.imageModel"
                :items="imageModelOptions"
                item-title="title"
                item-value="value"
                clearable
                placeholder="Chọn mô hình hình ảnh mặc định"
                :loading="ai.loadingProviders || ai.loadingAiSettings"
                prepend-inner-icon="tabler-photo"
                hide-details
                @update:model-value="v => updateDefaultField('imageModel', v)"
              />
            </div>

            <div class="mb-4">
              <div class="text-body-2 font-weight-medium mb-2">
                Mô hình mặc định (Video)
              </div>
              <AppSelect
                :model-value="defaults.videoModel"
                :items="videoModelOptions"
                item-title="title"
                item-value="value"
                clearable
                placeholder="Chọn mô hình video mặc định"
                :loading="ai.loadingProviders || ai.loadingAiSettings"
                prepend-inner-icon="tabler-video"
                hide-details
                @update:model-value="v => updateDefaultField('videoModel', v)"
              />
            </div>

            <div>
              <div class="text-body-2 font-weight-medium mb-2">
                Ngôn ngữ mặc định
              </div>
              <AppSelect
                :model-value="defaults.language"
                :items="AI_LANGUAGE_OPTIONS"
                item-title="title"
                item-value="value"
                prepend-inner-icon="tabler-language"
                hide-details
                @update:model-value="v => updateDefaultField('language', v)"
              />
            </div>
          </VCardText>
          <VCardActions class="px-4 pb-4 pt-0 justify-end">
            <VBtn
              size="small"
              prepend-icon="tabler-device-floppy"
              :loading="defaultsSaving"
              @click="emit('saveDefaults')"
            >
              Lưu mặc định
            </VBtn>
          </VCardActions>
        </VCard>
      </VCol>

      <!-- Card 2: Giới hạn và kiểm soát -->
      <VCol
        cols="12"
        lg="4"
      >
        <VCard
          title="Giới hạn và kiểm soát"
          subtitle="Thiết lập giới hạn sử dụng và kiểm soát chi phí."
          border
        >
          <VCardText>
            <VRow
              dense
              class="mb-4"
            >
              <VCol cols="6">
                <div class="text-body-2 font-weight-medium mb-2">
                  Giới hạn chi phí/ngày (USD)
                </div>
                <AppTextField
                  v-model="limits.dailyCostUsd"
                  hide-details
                />
              </VCol>
              <VCol cols="6">
                <div class="text-body-2 font-weight-medium mb-2">
                  Giới hạn yêu cầu/phút
                </div>
                <AppTextField
                  v-model="limits.rpm"
                  hide-details
                />
              </VCol>
            </VRow>

            <div class="d-flex flex-column gap-4">
              <div class="d-flex align-center justify-space-between">
                <div class="d-flex align-center text-body-2">
                  <VIcon
                    size="18"
                    color="primary"
                    class="me-2"
                    icon="tabler-cash"
                  />
                  <span>Bật kiểm soát chi phí</span>
                </div>
                <VSwitch
                  v-model="limits.costControl"
                  color="primary"
                  hide-details
                  inset
                />
              </div>

              <div class="d-flex align-center justify-space-between">
                <div class="d-flex align-center text-body-2">
                  <VIcon
                    size="18"
                    color="primary"
                    class="me-2"
                    icon="tabler-bell-ringing"
                  />
                  <span>Cảnh báo khi vượt 80%</span>
                </div>
                <VSwitch
                  v-model="limits.alert80"
                  color="primary"
                  hide-details
                  inset
                />
              </div>

              <div class="d-flex align-center justify-space-between">
                <div class="d-flex align-center text-body-2">
                  <VIcon
                    size="18"
                    class="me-2"
                    icon="tabler-pause-circle"
                  />
                  <span>Tự động tạm dừng khi vượt giới hạn</span>
                </div>
                <VSwitch
                  v-model="limits.autoPause"
                  color="primary"
                  hide-details
                  inset
                />
              </div>

              <div class="d-flex align-center justify-space-between">
                <div class="d-flex align-center text-body-2">
                  <VIcon
                    size="18"
                    color="primary"
                    class="me-2"
                    icon="tabler-file-analytics"
                  />
                  <span>Ghi nhật ký chi tiết</span>
                </div>
                <VSwitch
                  v-model="limits.detailedLogs"
                  color="primary"
                  hide-details
                  inset
                />
              </div>
            </div>
          </VCardText>
        </VCard>
      </VCol>

      <!-- Card 3: Công cụ nhanh -->
      <VCol
        cols="12"
        lg="4"
      >
        <VCard
          title="Công cụ nhanh"
          subtitle="Các công cụ hỗ trợ quản lý AI."
          border
        >
          <VCardText>
            <div class="d-flex flex-column gap-1">
              <div
                v-for="tool in AI_QUICK_TOOLS"
                :key="tool.title"
                class="quick-tool-row pa-3 rounded-lg d-flex align-center justify-space-between cursor-pointer"
                @click="emit('goToTab', tool.targetTab)"
              >
                <div class="d-flex align-center">
                  <VAvatar
                    :color="tool.color"
                    variant="tonal"
                    size="32"
                    rounded="lg"
                    class="me-3"
                  >
                    <VIcon
                      :color="tool.color"
                      size="16"
                      :icon="tool.icon"
                    />
                  </VAvatar>
                  <div>
                    <div class="text-body-2 font-weight-medium">
                      {{ tool.title }}
                    </div>
                    <div class="text-caption text-medium-emphasis">
                      {{ tool.desc }}
                    </div>
                  </div>
                </div>
                <VIcon
                  size="16"
                  color="secondary"
                  icon="tabler-chevron-right"
                />
              </div>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>
  </div>
</template>

<style scoped>
.quick-tool-row {
  transition: background-color 0.15s ease;
}

.quick-tool-row:hover {
  background-color: rgba(var(--v-theme-primary), 0.06);
}
</style>
