<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang điểm vào Route `/admin/omni-inbox/conversations`.
  =====================================================================

  Chỉ đóng vai trò page surface ghép nối `InboxLiveChat` với layout mặc
  định của Admin SPA, không chứa logic hay state nghiệp vụ.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/omni-inbox/conversations`.
  - OUTPUT: Render giao diện `<InboxLiveChat />`.
  =====================================================================
-->
<script setup>
import InboxLiveChat from '../../views/InboxLiveChat.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <InboxLiveChat />
</template>
