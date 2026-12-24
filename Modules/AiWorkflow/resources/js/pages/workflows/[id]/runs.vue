<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route Giám sát & Replay Phiên chạy Quy trình Workflow
  (`/admin/ai-workflow/workflows/:id/runs` -> `admin-ai-workflow-workflows-id-runs`).
  =====================================================================
-->
<script setup>
import AiWorkflowRunsWorkspace from '../../../views/AiWorkflowRunsWorkspace.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiWorkflowRunsWorkspace />
</template>
