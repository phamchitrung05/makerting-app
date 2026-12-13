<!--
  =====================================================================
  CHỨC NĂNG FILE: Màn hình Sandbox Test & Train AI Agent độc lập
  (`AiAgentSandbox.vue`).
  =====================================================================
-->
<script setup>
import AiAgentSandboxPanel from '../components/AiAgentSandboxPanel.vue'
</script>

<template>
  <div>
    <div class="d-flex flex-wrap justify-start justify-sm-space-between gap-y-4 gap-x-6 mb-5">
      <div class="d-flex flex-column justify-center">
        <h4 class="text-h4 font-weight-medium mb-1">
          Sandbox Test &amp; Train
        </h4>
        <div class="text-body-1 text-medium-emphasis">
          Chọn bất kỳ AI Agent nào để chat thử, kiểm tra Tool Trace và lưu nhanh câu sửa vào Kho Tri thức chung
        </div>
      </div>
    </div>

    <AiAgentSandboxPanel />
  </div>
</template>
