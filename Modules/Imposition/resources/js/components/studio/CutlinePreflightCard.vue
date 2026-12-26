<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ hiển thị kết quả Preflight đường bế cho mẫu tem
  đang chọn (`blocking_errors`, `warnings`, số vòng cắt, Hausdorff) và
  nút phóng thẳng tới tọa độ lỗi `(x_mm, y_mm)` trên Artboard.
  =====================================================================
  PROPS : item.
  EMITS : focus-issue.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'

const props = defineProps({
  item: { type: Object, default: null },
})

const emit = defineEmits(['focusIssue'])

const validation = computed(() => props.item?.validation ?? null)
const blockingErrors = computed(() => validation.value?.blocking_errors ?? [])
const warnings = computed(() => validation.value?.warnings ?? [])
const hasIssues = computed(() => blockingErrors.value.length > 0 || warnings.value.length > 0)

const summaryColor = computed(() => {
  if (blockingErrors.value.length > 0)
    return 'error'
  if (warnings.value.length > 0)
    return 'warning'

  return 'success'
})

const summaryLabel = computed(() => {
  if (blockingErrors.value.length > 0)
    return `Chặn xuất (${blockingErrors.value.length})`
  if (warnings.value.length > 0)
    return `${warnings.value.length} cảnh báo`

  return 'Preflight đạt'
})

function hasCoords(issue) {
  return Number.isFinite(Number(issue?.x_mm)) && Number.isFinite(Number(issue?.y_mm))
}

function handleFocus(issue) {
  if (!hasCoords(issue))
    return

  emit('focusIssue', {
    x_mm: Number(issue.x_mm),
    y_mm: Number(issue.y_mm),
    severity: issue.severity || 'warning',
    code: issue.code || '',
    message: issue.message || '',
  })
}
</script>

<template>
  <div
    v-if="validation"
    class="preflight-box rounded pa-2 mt-2"
  >
    <div class="d-flex flex-wrap align-center justify-space-between gap-1 min-w-0">
      <div class="d-flex flex-wrap align-center gap-1 min-w-0">
        <VChip
          size="x-small"
          :color="summaryColor"
          variant="tonal"
          class="preflight-chip"
          :prepend-icon="blockingErrors.length ? 'tabler-alert-octagon' : (warnings.length ? 'tabler-alert-triangle' : 'tabler-shield-check')"
        >
          {{ summaryLabel }}
        </VChip>
        <VChip
          v-if="item?.used_cached_mask"
          size="x-small"
          color="info"
          variant="tonal"
          class="preflight-chip"
          prepend-icon="tabler-bolt"
        >
          Cache Mask
        </VChip>
      </div>

      <span class="text-caption text-medium-emphasis flex-shrink-0">
        {{ validation.outer_path_count ?? item?.outer_path_count ?? 0 }} vòng
        <template v-if="validation.hole_path_count">
          · {{ validation.hole_path_count }} lỗ
        </template>
      </span>
    </div>

    <div
      v-if="hasIssues"
      class="d-flex flex-column gap-1 mt-2 min-w-0"
    >
      <div
        v-for="(err, idx) in blockingErrors"
        :key="`err-${idx}`"
        class="preflight-row preflight-row--error rounded px-2 py-1 d-flex align-start justify-space-between gap-1 min-w-0"
      >
        <span class="text-caption preflight-msg flex-grow-1 min-w-0">{{ err.message }}</span>
        <VBtn
          v-if="hasCoords(err)"
          icon="tabler-focus-2"
          size="x-small"
          variant="text"
          color="error"
          class="flex-shrink-0"
          title="Phóng tới tọa độ lỗi trên Artboard"
          @click="handleFocus(err)"
        />
      </div>

      <div
        v-for="(warn, idx) in warnings"
        :key="`warn-${idx}`"
        class="preflight-row preflight-row--warning rounded px-2 py-1 d-flex align-start justify-space-between gap-1 min-w-0"
      >
        <span class="text-caption preflight-msg flex-grow-1 min-w-0">{{ warn.message }}</span>
        <VBtn
          v-if="hasCoords(warn)"
          icon="tabler-focus-2"
          size="x-small"
          variant="text"
          color="warning"
          class="flex-shrink-0"
          title="Phóng tới vị trí cảnh báo trên Artboard"
          @click="handleFocus(warn)"
        />
      </div>
    </div>
  </div>
</template>

<style scoped>
.preflight-box {
  max-inline-size: 100%;
  overflow: hidden;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  background: rgba(var(--v-theme-on-surface), 0.02);
}

.preflight-chip {
  max-inline-size: 100%;
}

.preflight-chip :deep(.v-chip__content) {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.preflight-msg {
  overflow-wrap: anywhere;
  word-break: break-word;
  white-space: normal;
  line-height: 1.35;
}

.preflight-row--error {
  background: rgba(var(--v-theme-error), 0.1);
  color: rgb(var(--v-theme-error));
}

.preflight-row--warning {
  background: rgba(var(--v-theme-warning), 0.12);
  color: rgb(var(--v-theme-on-surface));
}
</style>
