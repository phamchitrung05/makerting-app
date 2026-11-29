<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang danh sách Writing Profile (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/writing-style/writing-profiles/list`
  (tên route tự động: `admin-writing-style-writing-profiles-list`) cho mục menu
  `Writing Profile` trong nhóm header `MODULE`. Phần giao diện chi tiết được
  tách sang `views/WritingProfileList.vue` theo chuẩn kiến trúc Vuexy.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo definePage và render WritingProfileList).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/writing-style/writing-profiles/list`.
  - OUTPUT: Render view `WritingProfileList` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import WritingProfileList from '../../../views/WritingProfileList.vue'

definePage({
  meta: {
    layout: 'default',
  },
})
</script>

<template>
  <WritingProfileList />
</template>
