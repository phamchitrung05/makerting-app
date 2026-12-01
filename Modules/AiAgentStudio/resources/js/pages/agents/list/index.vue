<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang danh sách AI Agent (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/ai-agent-studio/agents/list`
  (tên route tự động: `admin-ai-agent-studio-agents-list`, khớp với
  `StudioAgentTaskCenterAdapter::detailRoute()`) cho mục menu `Agent` dưới header
  `AI AGENT`. Phần giao diện chi tiết tách sang `views/AiAgentList.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render AiAgentList).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/ai-agent-studio/agents/list`.
  - OUTPUT: Render view `AiAgentList` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import AiAgentList from '../../../views/AiAgentList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <AiAgentList />
</template>
