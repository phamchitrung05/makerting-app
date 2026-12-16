<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route Quản lý Thư viện Media (Composition Surface).
  =====================================================================

  Tuân thủ Mục 5 & 5.2 của `VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`:
  - `pages/index.vue` chỉ khai báo `definePage(...)` cố định chiều cao
  (`layout-content-height-fixed`) và gắn kết `<MediaLibraryWorkspace />`.
  - Toàn bộ trạng thái dùng chung đa vùng đi qua Pinia `useMediaAssetStore`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/media` (admin).
  - OUTPUT: Render `MediaLibraryWorkspace`.
  =====================================================================
-->
<script setup>
import MediaLibraryWorkspace from '../views/MediaLibraryWorkspace.vue'

definePage({
  meta: {
    layout: 'default',
    layoutWrapperClasses: 'layout-content-height-fixed',
    contentWidth: 'fluid',
  },
})
</script>

<template>
  <MediaLibraryWorkspace />
</template>
