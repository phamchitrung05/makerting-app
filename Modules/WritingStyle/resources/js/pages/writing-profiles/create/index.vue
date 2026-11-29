<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang tạo Writing Profile (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/writing-style/writing-profiles/create`
  (tên route tự động: `admin-writing-style-writing-profiles-create`). Giữ highlight
  mục menu cha `Writing Profile` trong nhóm `MODULE` qua `meta.navActiveLink` và
  tách giao diện chi tiết sang `views/WritingProfileCreate.vue` theo §1 kiến trúc.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render WritingProfileCreate).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/writing-style/writing-profiles/create`.
  - OUTPUT: Render view `WritingProfileCreate` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import WritingProfileCreate from '../../../views/WritingProfileCreate.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-writing-style-writing-profiles-list',
  },
})
</script>

<template>
  <WritingProfileCreate />
</template>
