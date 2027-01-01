<!--
  =====================================================================
  CHỨC NĂNG FILE: Khung vỏ điều phối Tab "AI & Mô hình" trong trang Cài đặt
  hệ thống (ghép 8 tab ngang, 3 dialog con và expose `saveSettings` lên page header).
  =====================================================================

  Tuân thủ `docs/architecture/FRONTEND_FOLDER_NAMING_STANDARD.md`:
  - Dữ liệu domain AI đọc/ghi qua `useAiConfigStore` (`Modules/CoreAi`).
  - Trạng thái UI cục bộ nằm trong `composables/useAiModelsTab.js`.
  - Dữ liệu tĩnh nằm trong `data/aiModelsStaticData.js`.
  - Mọi dialog nằm trong `components/dialogs/` (`AddAiModelDialog`,
  `AiProviderEditorDialog`, `AiModelCapabilitiesDialog`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - onUpdateDefault({ key, value }): cập nhật 1 trường trong form `defaults`, gồm model Fast.
  - saveSettings()                 : expose cho `pages/general/index.vue` gọi khi bấm Lưu trên header.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `useAiModelsTab()` + `useAiConfigStore()`.
  - OUTPUT: UI 8 tab ngang AI & Mô hình + 3 dialogs + snackbar + `defineExpose({ saveSettings, saving })`.
  =====================================================================
-->
<script setup>
import { onMounted } from 'vue'
import { useAiModelsTab } from '../../composables/useAiModelsTab'
import { AI_MODELS_HORIZONTAL_TABS } from '../../data/aiModelsStaticData'
import AddAiModelDialog from '../dialogs/AddAiModelDialog.vue'
import AiModelCapabilitiesDialog from '../dialogs/AiModelCapabilitiesDialog.vue'
import AiProviderEditorDialog from '../dialogs/AiProviderEditorDialog.vue'
import AiModelsCatalogTab from './AiModelsCatalogTab.vue'
import AiModelsContentAdvancedTab from './AiModelsContentAdvancedTab.vue'
import AiModelsOverviewTab from './AiModelsOverviewTab.vue'
import AiModelsPromptsTab from './AiModelsPromptsTab.vue'
import AiModelsProvidersTab from './AiModelsProvidersTab.vue'
import AiModelsStyleDefaultsTab from './AiModelsStyleDefaultsTab.vue'

const {
  activeTab,
  syncingAll,
  defaults,
  defaultsSaving,
  defaultsConflict,
  textModelOptions,
  fastModelOptions,
  imageModelOptions,
  videoModelOptions,
  staleDefaultLabels,
  snack,
  providerDialogOpen,
  providerEditing,
  capDialogOpen,
  capEditing,
  modelDialogOpen,
  aiModelCatalog,
  goToTab,
  saveDefaults,
  testPing,
  syncProviderModels,
  testModelPing,
  syncAllProviders,
  openCreateProviderDialog,
  openEditProviderDialog,
  openCapabilitiesDialog,
  openModelDialog,
  addDemoModel,
  initAiModelsTab,
} = useAiModelsTab()

/**
 * CHỨC NĂNG: Cập nhật 1 trường của form Cài đặt mặc định từ `AiModelsOverviewTab`.
 * INPUT: { key: string, value: any }. OUTPUT: void.
 */
function onUpdateDefault({ key, value }) {
  if (key in defaults)
    defaults[key] = value
}

/**
 * CHỨC NĂNG: Hàm lưu được expose để nút "Lưu thay đổi" trên header `pages/general/index.vue` gọi vào.
 * INPUT: không. OUTPUT: Promise<boolean>.
 */
async function saveSettings() {
  return await saveDefaults()
}

onMounted(initAiModelsTab)

defineExpose({
  saveSettings,
  saving: defaultsSaving,
})
</script>

<template>
  <div class="d-flex flex-column gap-6">
    <!-- Thanh 8 tabs ngang nội bộ -->
    <VCard border>
      <VTabs
        v-model="activeTab"
        color="primary"
        density="comfortable"
        show-arrows
        class="border-b"
      >
        <VTab
          v-for="tab in AI_MODELS_HORIZONTAL_TABS"
          :key="tab.value"
          :value="tab.value"
        >
          <VIcon
            size="18"
            class="me-2"
            :icon="tab.icon"
          />
          <span>{{ tab.label }}</span>
        </VTab>
      </VTabs>
    </VCard>

    <!-- Nội dung từng tab -->
    <VWindow v-model="activeTab">
      <VWindowItem value="overview">
        <AiModelsOverviewTab
          :syncing-all="syncingAll"
          :defaults="defaults"
          :defaults-saving="defaultsSaving"
          :defaults-conflict="defaultsConflict"
          :text-model-options="textModelOptions"
          :fast-model-options="fastModelOptions"
          :image-model-options="imageModelOptions"
          :video-model-options="videoModelOptions"
          :stale-default-labels="staleDefaultLabels"
          @open-add-provider="openCreateProviderDialog"
          @configure-provider="openEditProviderDialog"
          @test-ping="testPing"
          @sync-provider-models="syncProviderModels"
          @sync-all-providers="syncAllProviders"
          @open-capabilities="openCapabilitiesDialog"
          @test-model-ping="testModelPing"
          @save-defaults="saveDefaults"
          @update-default="onUpdateDefault"
          @dismiss-conflict="defaultsConflict = false"
          @go-to-tab="goToTab"
        />
      </VWindowItem>

      <VWindowItem value="providers">
        <AiModelsProvidersTab @open-add-provider="openCreateProviderDialog" />
      </VWindowItem>

      <VWindowItem value="models">
        <AiModelsCatalogTab
          :models="aiModelCatalog"
          @open-add-model="openModelDialog"
        />
      </VWindowItem>

      <VWindowItem value="prompts">
        <AiModelsPromptsTab />
      </VWindowItem>

      <VWindowItem value="writing-styles">
        <AiModelsStyleDefaultsTab mode="writing" />
      </VWindowItem>

      <VWindowItem value="image-styles">
        <AiModelsStyleDefaultsTab mode="image" />
      </VWindowItem>

      <VWindowItem value="content-gen">
        <AiModelsContentAdvancedTab mode="content" />
      </VWindowItem>

      <VWindowItem value="advanced">
        <AiModelsContentAdvancedTab mode="advanced" />
      </VWindowItem>
    </VWindow>

    <!-- 3 Dialog trong components/dialogs/ -->
    <AiProviderEditorDialog
      v-model="providerDialogOpen"
      :editing-provider="providerEditing"
    />

    <AddAiModelDialog
      v-model="modelDialogOpen"
      @saved="addDemoModel"
    />

    <AiModelCapabilitiesDialog
      v-model="capDialogOpen"
      :model="capEditing"
    />

    <!-- Snackbar thông báo kết quả thao tác -->
    <VSnackbar
      v-model="snack.show"
      :color="snack.color"
      location="bottom right"
      :timeout="4000"
    >
      {{ snack.text }}
    </VSnackbar>
  </div>
</template>
