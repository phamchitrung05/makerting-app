<!--
  =====================================================================
  CHỨC NĂNG FILE: Page surface mỏng cho route `/admin/identity/users/edit/:id`.
  =====================================================================

  Tuân thủ phân tầng chuẩn của project (`VUEXY_LARAVEL_ARCHITECTURE_GUIDE.md`):
  - Chỉ khai báo `definePage` metadata và render View điều phối `UserEdit`.
  - Mọi bố cục, dữ liệu tĩnh và thành phần giao diện nằm ở `views/` và `components/users/`.
  =====================================================================
-->
<script setup>
import UserEdit from '../../../views/UserEdit.vue'

definePage({
  meta: {
    layout: 'default',
    navActiveLink: 'admin-identity-users-list',
  },
})
</script>

<template>
  <UserEdit />
</template>
