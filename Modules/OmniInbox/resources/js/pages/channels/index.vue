<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang điểm vào Route `/admin/omni-inbox/channels`.
  =====================================================================

  Chỉ đóng vai trò page surface ghép nối `InboxChannelList` với layout
  mặc định của Admin SPA, không chứa logic nghiệp vụ.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/omni-inbox/channels`.
  - OUTPUT: Render giao diện `<InboxChannelList />`.
  =====================================================================
-->
<script setup>
import InboxChannelList from '../../views/InboxChannelList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <InboxChannelList />
</template>
