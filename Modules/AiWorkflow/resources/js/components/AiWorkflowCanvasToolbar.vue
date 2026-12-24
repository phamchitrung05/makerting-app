<!--
  =====================================================================
  CHỨC NĂNG FILE: Thanh công cụ phía trên của Bảng vẽ Visual Canvas
  (`AiWorkflowCanvasToolbar.vue`).
  =====================================================================
  Gồm:
  - Nút quay lại danh sách, tên quy trình, chip trạng thái (`Bản nháp` / `Đã xuất bản vN`) & cờ `Chưa lưu`.
  - Cụm nút thao tác: Cài đặt chung, Căn chỉnh tự động (`Dagre`), Kiểm tra lỗi,
  Chạy thử Sandbox (W8), Lịch sử phiên bản, Lưu nháp và Xuất bản.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { getWorkflowStatusMeta } from '../utils/aiWorkflowMeta'

const props = defineProps({
  workflow: { type: Object, default: null },
  isDirty: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  validating: { type: Boolean, default: false },
  errorCount: { type: Number, default: 0 },
  paletteOpen: { type: Boolean, default: true },
})

const emit = defineEmits([
  'back',
  'togglePalette',
  'openSettings',
  'autoLayout',
  'validate',
  'openRuns',
  'openSandbox',
  'openVersions',
  'saveDraft',
  'publish',
])

defineOptions({ name: 'AiWorkflowCanvasToolbar' })

const statusMeta = computed(() => getWorkflowStatusMeta(props.workflow?.status))
</script>

<template>
  <div class="wf-canvas-toolbar d-flex flex-wrap align-center justify-space-between gap-3 px-4 py-2">
    <!-- Trái: Điều hướng + Tên quy trình + Trạng thái -->
    <div class="d-flex align-center gap-2 min-w-0">
      <VBtn
        icon="tabler-arrow-left"
        variant="tonal"
        color="secondary"
        size="small"
        title="Quay lại danh sách quy trình"
        @click="emit('back')"
      />

      <VBtn
        :icon="props.paletteOpen ? 'tabler-chevron-left' : 'tabler-chevron-right'"
        variant="text"
        color="secondary"
        size="small"
        :title="props.paletteOpen ? 'Thu gọn bảng Node' : 'Mở bảng Node'"
        @click="emit('togglePalette')"
      />

      <div class="min-w-0">
        <div class="d-flex align-center gap-2 flex-wrap">
          <span class="text-subtitle-1 font-weight-semibold text-high-emphasis text-truncate wf-toolbar-title">
            {{ props.workflow?.name || 'Đang tải quy trình...' }}
          </span>

          <VChip
            v-if="props.workflow"
            size="x-small"
            :color="statusMeta.color"
            variant="tonal"
          >
            <VIcon
              :icon="statusMeta.icon"
              size="13"
              start
            />
            {{ props.workflow.status_label || statusMeta.label }}
          </VChip>

          <VChip
            v-if="props.workflow?.published_version"
            size="x-small"
            color="primary"
            variant="outlined"
            class="cursor-pointer"
            @click="emit('openVersions')"
          >
            v{{ props.workflow.published_version }}
          </VChip>

          <VChip
            v-if="props.isDirty"
            size="x-small"
            color="warning"
            variant="flat"
          >
            Chưa lưu thay đổi
          </VChip>
        </div>

        <div
          v-if="props.workflow?.code"
          class="text-caption text-medium-emphasis line-height-1"
        >
          <code>{{ props.workflow.code }}</code>
        </div>
      </div>
    </div>

    <!-- Phải: Các nút chức năng Canvas -->
    <div class="d-flex flex-wrap align-center gap-2">
      <VBtn
        variant="tonal"
        color="secondary"
        size="small"
        prepend-icon="tabler-settings"
        @click="emit('openSettings')"
      >
        Cài đặt
      </VBtn>

      <VBtn
        variant="tonal"
        color="secondary"
        size="small"
        prepend-icon="tabler-wand"
        title="Căn chỉnh tọa độ các ô tự động (Dagre)"
        @click="emit('autoLayout')"
      >
        Căn chỉnh tự động
      </VBtn>

      <VBadge
        :model-value="props.errorCount > 0"
        :content="props.errorCount"
        color="error"
        location="top end"
      >
        <VBtn
          variant="tonal"
          :color="props.errorCount > 0 ? 'error' : 'info'"
          size="small"
          prepend-icon="tabler-shield-check"
          :loading="props.validating"
          @click="emit('validate')"
        >
          Kiểm tra lỗi
        </VBtn>
      </VBadge>

      <VBtn
        variant="tonal"
        color="secondary"
        size="small"
        prepend-icon="tabler-player-play"
        @click="emit('openRuns')"
      >
        Phiên chạy
      </VBtn>

      <VBtn
        variant="tonal"
        color="secondary"
        size="small"
        prepend-icon="tabler-flask"
        @click="emit('openSandbox')"
      >
        Test Sandbox
      </VBtn>

      <VBtn
        variant="tonal"
        color="secondary"
        size="small"
        prepend-icon="tabler-history"
        @click="emit('openVersions')"
      >
        Phiên bản
      </VBtn>

      <VBtn
        variant="tonal"
        color="primary"
        size="small"
        prepend-icon="tabler-device-floppy"
        :loading="props.saving"
        @click="emit('saveDraft')"
      >
        Lưu nháp
      </VBtn>

      <VBtn
        variant="flat"
        color="primary"
        size="small"
        prepend-icon="tabler-rocket"
        :loading="props.saving"
        @click="emit('publish')"
      >
        Xuất bản
      </VBtn>
    </div>
  </div>
</template>

<style scoped>
.wf-canvas-toolbar {
  border-block-end: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background-color: rgb(var(--v-theme-surface));
}

.wf-toolbar-title {
  max-inline-size: 320px;
}

.min-w-0 {
  min-inline-size: 0;
}

.line-height-1 {
  line-height: 1.2;
}
</style>
