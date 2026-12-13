<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Quản lý Skill AI Agent (Composition Surface).
  =====================================================================

  Ánh xạ route `/admin/ai-agent-studio/skills` (tên route tự động:
  `admin-ai-agent-studio-skills`) cho mục menu `Skill` dưới header `AI AGENT`.
  Toàn bộ giao diện & logic tách sang `views/AiSkillList.vue`.
  =====================================================================
-->
<script setup>
import AiSkillList from '../../views/AiSkillList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiSkillList />
</template>
