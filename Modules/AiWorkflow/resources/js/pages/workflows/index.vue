<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách Quy trình Workflow
  (`/admin/ai-workflow/workflows` -> `admin-ai-workflow-workflows`).
  =====================================================================
-->
<script setup>
import AiWorkflowList from '../../views/AiWorkflowList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiWorkflowList />
</template>
