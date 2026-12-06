<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang Tạo mới Writing Profile (Create Mode).
  =====================================================================

  - Tách biệt hoàn toàn khỏi trang Chỉnh sửa (`/writing-profiles/edit/:id`),
  chỉ phục vụ luồng tạo mới Writing Profile và không đọc `?id=` trên URL.
  - Ủy quyền phần form, nạp mẫu, chạy AI Agent & giải mã 7 trục DNA cho
  component dùng chung `WritingProfileEditor`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/writing-style/writing-profiles/create`.
  - OUTPUT: Tạo mới Writing Profile và điều hướng về danh sách.
  =====================================================================
-->
<script setup>
import WritingProfileEditor from '../components/WritingProfileEditor.vue'
</script>

<template>
  <WritingProfileEditor />
</template>
