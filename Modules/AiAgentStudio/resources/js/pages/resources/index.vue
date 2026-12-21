<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Danh mục Nguồn dữ liệu AI Agent (Composition Surface).
  =====================================================================

  Ánh xạ route `/admin/ai-agent-studio/resources` (tên route tự động:
  `admin-ai-agent-studio-resources`) cho mục menu `Nguồn dữ liệu` dưới `AI AGENT`.
  Toàn bộ giao diện & logic tách sang `views/AiResourceList.vue`.
  =====================================================================
-->
<script setup>
import AiResourceList from '../../views/AiResourceList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiResourceList />
</template>
