<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route tạo mới đơn hàng (`/admin/order/create`).
  =====================================================================
-->
<script setup>
import OrderCreate from '../../views/OrderCreate.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <OrderCreate />
</template>
