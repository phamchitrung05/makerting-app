<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang điểm vào Route `/admin/omni-inbox/chat` (data tĩnh).
  =====================================================================

  Tuân thủ chuẩn Page Surface của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - Khai báo `layout: 'default'` và `layoutWrapperClasses: 'layout-content-height-fixed'`.
  - Chỉ ghép nối View `OmniChatWorkspace` mà không chứa logic hay state nghiệp vụ.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/omni-inbox/chat`.
  - OUTPUT: Render giao diện `<OmniChatWorkspace />`.
  =====================================================================
-->
<script setup>
import OmniChatWorkspace from '../../views/OmniChatWorkspace.vue'

definePage({
  meta: {
    layout: 'default',
    layoutWrapperClasses: 'layout-content-height-fixed',
    contentWidth: 'fluid',
  },
})
</script>

<template>
  <OmniChatWorkspace />
</template>
