<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route Bảng vẽ Visual Canvas Quy trình Workflow
  (`/admin/ai-workflow/workflows/:id/canvas` -> `admin-ai-workflow-workflows-id-canvas`).
  =====================================================================
-->
<script setup>
import AiWorkflowCanvasWorkspace from '../../../views/AiWorkflowCanvasWorkspace.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiWorkflowCanvasWorkspace />
</template>
