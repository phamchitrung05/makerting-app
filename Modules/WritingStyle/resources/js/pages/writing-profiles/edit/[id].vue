<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang chỉnh sửa Writing Profile (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/writing-style/writing-profiles/edit/:id`
  (tên route tự động: `admin-writing-style-writing-profiles-edit-id`). Giữ highlight
  mục menu cha `Writing Profile` trong nhóm `MODULE` qua `meta.navActiveLink` và
  tách giao diện chi tiết sang `views/WritingProfileEdit.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render WritingProfileEdit).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` từ `/admin/writing-style/writing-profiles/edit/:id`.
  - OUTPUT: Render view `WritingProfileEdit` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import WritingProfileEdit from '../../../views/WritingProfileEdit.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-writing-style-writing-profiles-list',
  },
})
</script>

<template>
  <WritingProfileEdit />
</template>
