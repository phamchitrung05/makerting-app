<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Quản lý Kho Tri thức chung (Composition Surface).
  =====================================================================

  Ánh xạ route `/admin/ai-agent-studio/knowledge` (tên route tự động:
  `admin-ai-agent-studio-knowledge`) cho mục menu `Kho Tri thức` dưới header
  `AI AGENT`. Toàn bộ giao diện & xử lý nằm tại `views/AiKnowledgeList.vue`.
  =====================================================================
-->
<script setup>
import AiKnowledgeList from '../../views/AiKnowledgeList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiKnowledgeList />
</template>
