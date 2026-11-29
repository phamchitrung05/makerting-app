<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang tạo AI Agent mới (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/ai-agent-studio/agents/create`
  (tên route tự động: `admin-ai-agent-studio-agents-create`). Giữ highlight
  mục menu cha `Agent` dưới header `AI AGENT` qua `meta.navActiveLink` và
  tách giao diện chi tiết sang `views/AiAgentCreate.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render AiAgentCreate).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/ai-agent-studio/agents/create`.
  - OUTPUT: Render view `AiAgentCreate` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import AiAgentCreate from '../../../views/AiAgentCreate.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-ai-agent-studio-agents-list',
  },
})
</script>

<template>
  <AiAgentCreate />
</template>
