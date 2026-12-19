<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang tạo AI Agent Skill mới (Composition Surface).
  =====================================================================

  Ánh xạ route `/admin/ai-agent-studio/skills/create` (tên route tự động:
  `admin-ai-agent-studio-skills-create`). Giữ highlight mục menu cha `Skill`
  qua `meta.navActiveLink` và tách giao diện chi tiết sang `views/AiSkillCreate.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render AiSkillCreate).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/ai-agent-studio/skills/create`.
  - OUTPUT: Render view `AiSkillCreate` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import AiSkillCreate from '../../../views/AiSkillCreate.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-ai-agent-studio-skills',
  },
})
</script>

<template>
  <AiSkillCreate />
</template>
