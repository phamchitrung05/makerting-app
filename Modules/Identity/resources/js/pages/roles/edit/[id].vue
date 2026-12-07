<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang chi tiết & chỉnh sửa Vai trò (Composition Surface).
  =====================================================================

  Đóng vai trò bề mặt ghép nối route `/admin/identity/roles/edit/:id`
  (tên route tự động: `admin-identity-roles-edit-id`). Giữ highlight mục
  menu `Vai trò & Quyền` qua `meta.navActiveLink` và tách phần giao diện
  chi tiết sang `views/RoleEdit.vue`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (chỉ khai báo `definePage` và render `<RoleEdit />`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id` từ `/admin/identity/roles/edit/:id`.
  - OUTPUT: Render view `RoleEdit` trong layout mặc định `default`.
  =====================================================================
-->
<script setup>
import RoleEdit from '../../../views/RoleEdit.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-identity-roles-list',
  },
})
</script>

<template>
  <RoleEdit />
</template>
