<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang chỉnh sửa hồ sơ Visual Style (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/visual-style/visual-styles/edit/:id`
  (tên route tự động: `admin-visual-style-visual-styles-edit-id`). Giữ highlight
  menu cha `Visual Styles` trên sidebar qua `meta.navActiveLink` và tách phần
  giao diện chỉnh sửa chi tiết sang `views/VisualStyleEdit.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render VisualStyleEdit).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` từ `/admin/visual-style/visual-styles/edit/:id`.
  - OUTPUT: Render view `VisualStyleEdit` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import VisualStyleEdit from '../../../views/VisualStyleEdit.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-visual-style-visual-styles-list',
  },
})
</script>

<template>
  <VisualStyleEdit />
</template>
