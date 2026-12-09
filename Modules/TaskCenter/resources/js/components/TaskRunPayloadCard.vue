<!--
  =====================================================================
  CHỨC NĂNG FILE: Thẻ thông tin kỹ thuật AI Agent & Meta JSON viewer
  trong `TaskRunDetailDialog.vue`.
  =====================================================================

  Hiển thị mã tiến trình, tên Agent, model/provider, số token tiêu thụ
  (nếu là tác vụ AI) và chuỗi JSON ngữ cảnh `meta` đã định dạng.

  CÁC HÀM/COMPUTED TRONG FILE:
  - Component trình bày thuần (read-only).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : `taskId`, `aiExecution` (Object|null), `metaJsonText` (String).
  - OUTPUT: Hiển thị thuần (read-only).
  =====================================================================
-->
<script setup>
defineProps({
  taskId: {
    type: [String, Number],
    default: '',
  },
  aiExecution: {
    type: Object,
    default: null,
  },
  metaJsonText: {
    type: String,
    default: '',
  },
})
</script>

<template>
  <VSheet
    v-if="aiExecution || metaJsonText"
    border
    rounded
    class="pa-4"
  >
    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
      <div class="d-flex align-center gap-2">
        <VIcon
          icon="tabler-braces"
          color="secondary"
          size="18"
        />
        <span class="text-subtitle-1 font-weight-medium">
          Thông tin kỹ thuật &amp; Ngữ cảnh
        </span>
      </div>
      <span class="text-caption text-medium-emphasis">
        ID: <code>{{ taskId }}</code>
      </span>
    </div>

    <div
      v-if="aiExecution"
      class="d-flex flex-wrap gap-4 text-body-2 mb-3"
    >
      <div>
        Agent:
        <span class="font-weight-medium">
          {{ aiExecution.agent_name || aiExecution.agent_code || '—' }}
        </span>
      </div>
      <div v-if="aiExecution.usage">
        Model:
        <code>{{ aiExecution.usage.provider }} / {{ aiExecution.usage.model }}</code>
      </div>
      <div v-if="aiExecution.usage">
        Token:
        <span class="tabular-nums">
          in {{ aiExecution.usage.input_units }} / out {{ aiExecution.usage.output_units }}
        </span>
      </div>
    </div>

    <pre
      v-if="metaJsonText"
      class="task-json-pre text-caption"
    >{{ metaJsonText }}</pre>
  </VSheet>
</template>

<style scoped>
.task-json-pre {
  margin: 0;
  padding: 12px;
  border-radius: 6px;
  background-color: rgba(var(--v-theme-on-surface), 0.04);
  overflow: auto;
  max-block-size: 180px;
  white-space: pre-wrap;
  word-break: break-word;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
}

.tabular-nums {
  font-variant-numeric: tabular-nums;
}
</style>
