<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Cài đặt Hệ thống — khung chính gồm sidebar
  16 mục (SettingsShell) + vùng nội dung render động theo tab.
  =====================================================================
  - Bấm mục trên sidebar -> emit('select') -> activeTab đổi ->
  <component :is="tabComponent"> render tab tương ứng.
  - Các tab nằm trong components/tabs/*Tab.vue (component, KHÔNG route).
  - Tab 'general' là nội dung mặc định.
  =====================================================================
-->
<script setup>
import { computed, ref } from 'vue'

// Tab components (auto-import global từ components/tabs)
import GeneralTab from '../../components/tabs/GeneralTab.vue'
import SeoTab from '@modules/Seo/resources/js/components/tabs/SeoSettingsTab.vue'
import AppearanceTab from '../../components/tabs/AppearanceTab.vue'
import AiModelsTab from '../../components/tabs/AiModelsTab.vue'
import ImpositionSettingsTab from '@modules/Imposition/resources/js/components/tabs/ImpositionSettingsTab.vue'
import OrderNoticeSettingsTab from '@modules/Order/resources/js/components/tabs/OrderNoticeSettingsTab.vue'
import PinterestSettingsTab from '@modules/VisualStyle/resources/js/components/tabs/PinterestSettingsTab.vue'
import SocialTab from '../../components/tabs/SocialTab.vue'
import EmailNotifyTab from '../../components/tabs/EmailNotifyTab.vue'
import StorageTab from '../../components/tabs/StorageTab.vue'
import ApiTab from '../../components/tabs/ApiTab.vue'
import AutomationTab from '../../components/tabs/AutomationTab.vue'
import SecurityTab from '../../components/tabs/SecurityTab.vue'
import UsersRolesTab from '../../components/tabs/UsersRolesTab.vue'
import BackupTab from '../../components/tabs/BackupTab.vue'
import OtherTab from '../../components/tabs/OtherTab.vue'
import SettingsShell from '../../components/SettingsShell.vue'

definePage({
  meta: {
    layout: 'default',
    contentWidth: 'fluid',
  },
})

const route = useRoute()

// Ánh xạ id tab -> component. Mặc định 'general'.
const tabMap = {
  'general': GeneralTab,
  'seo': SeoTab,
  'appearance': AppearanceTab,
  'ai-models': AiModelsTab,
  'imposition': ImpositionSettingsTab,
  'order-notices': OrderNoticeSettingsTab,
  'pinterest': PinterestSettingsTab,
  'social': SocialTab,
  'email-notify': EmailNotifyTab,
  'storage': StorageTab,
  'api': ApiTab,
  'automation': AutomationTab,
  'security': SecurityTab,
  'users-roles': UsersRolesTab,
  'backup': BackupTab,
  'other': OtherTab,
}

const initialTab = typeof route.query.tab === 'string' && tabMap[route.query.tab]
  ? route.query.tab
  : 'general'
const activeTab = ref(initialTab)

const tabComponent = computed(() => tabMap[activeTab.value] ?? GeneralTab)
const tabRef = ref(null)

function onSelect(id) {
  activeTab.value = id
}

// Hai action của tab "Thông tin chung" đưa lên page header (chỉ hiển thị
// khi đang ở tab general); gọi vào defineExpose của GeneralTab.
const isSaving = ref(false)

const canSave = computed(() => {
  return ['general', 'ai-models'].includes(activeTab.value) || typeof tabRef.value?.saveSettings === 'function'
})

const canReset = computed(() => {
  return activeTab.value === 'general' && typeof tabRef.value?.resetDefaults === 'function'
})

async function onSave() {
  if (tabRef.value?.saveSettings) {
    isSaving.value = true
    try {
      await tabRef.value.saveSettings()
    } finally {
      isSaving.value = false
    }
  }
}

function onReset() {
  tabRef.value?.resetDefaults?.()
}
</script>

<template>
  <div>
    <!-- Page header (chuẩn product/add §3.1) -->
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-6">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium">
          Cài đặt hệ thống
        </h4>
        <div class="text-body-1">
          Quản lý các thiết lập, tùy chỉnh và cấu hình cho toàn bộ hệ thống
        </div>
      </div>
      <!-- Nút hành động của tab "Thông tin chung" trên page header. -->
      <div
        v-if="canSave"
        class="d-flex gap-3 align-center"
      >
        <VBtn
          variant="tonal"
          color="secondary"
          v-if="canReset"
          prepend-icon="tabler-refresh"
          @click="onReset"
        >
          Khôi phục mặc định
        </VBtn>
        <VBtn
          :loading="isSaving"
          prepend-icon="tabler-device-floppy"
          @click="onSave"
        >
          Lưu thay đổi
        </VBtn>
      </div>
    </div>

    <VRow>
      <!-- Cột trái: menu cài đặt (dùng chung) -->
      <VCol
        cols="12"
        md="4"
        lg="3"
      >
        <SettingsShell
          :active-tab="activeTab"
          @select="onSelect"
        />
      </VCol>

      <!-- Cột phải: nội dung tab động -->
      <VCol
        cols="12"
        md="8"
        lg="9"
      >
        <component
          :is="tabComponent"
          ref="tabRef"
        />
      </VCol>
    </VRow>
  </div>
</template>
