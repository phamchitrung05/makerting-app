<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route Kho mẫu & Tạo mới Quy trình Workflow
  (`/admin/ai-workflow/workflows/create` -> `admin-ai-workflow-workflows-create`).
  =====================================================================
-->
<script setup>
import AiWorkflowCreateView from '../../../views/AiWorkflowCreateView.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiWorkflowCreateView />
</template>
