<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Danh mục Tool AI Agent (Composition Surface).
  =====================================================================

  Ánh xạ route `/admin/ai-agent-studio/tools` (tên route tự động:
  `admin-ai-agent-studio-tools`) cho mục menu `Tool` dưới header `AI AGENT`.
  Toàn bộ giao diện & logic tách sang `views/AiToolList.vue`.
  =====================================================================
-->
<script setup>
import AiToolList from '../../views/AiToolList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiToolList />
</template>
