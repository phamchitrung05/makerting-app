<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang chi tiết / chỉnh sửa AI Agent (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/ai-agent-studio/agents/edit/:id`
  (tên route tự động: `admin-ai-agent-studio-agents-edit-id`). Giữ highlight
  mục menu cha `Agent` dưới header `AI AGENT` qua `meta.navActiveLink` và
  tách giao diện chi tiết sang `views/AiAgentEdit.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render AiAgentEdit).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` từ `/admin/ai-agent-studio/agents/edit/:id`.
  - OUTPUT: Render view `AiAgentEdit` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import AiAgentEdit from '../../../views/AiAgentEdit.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-ai-agent-studio-agents-list',
  },
})
</script>

<template>
  <AiAgentEdit />
</template>
