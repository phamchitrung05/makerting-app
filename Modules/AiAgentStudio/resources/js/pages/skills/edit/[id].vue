<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang chi tiết / chỉnh sửa AI Agent Skill (Composition Surface).
  =====================================================================

  Ánh xạ route `/admin/ai-agent-studio/skills/edit/:id` (tên route tự động:
  `admin-ai-agent-studio-skills-edit-id`). Giữ highlight mục menu cha `Skill`
  qua `meta.navActiveLink` và tách giao diện chi tiết sang `views/AiSkillEdit.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render AiSkillEdit).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` từ `/admin/ai-agent-studio/skills/edit/:id`.
  - OUTPUT: Render view `AiSkillEdit` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import AiSkillEdit from '../../../views/AiSkillEdit.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-ai-agent-studio-skills',
  },
})
</script>

<template>
  <AiSkillEdit />
</template>
