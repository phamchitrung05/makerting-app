<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route tạo mới đơn hàng (`/admin/order/orders/create`).
  =====================================================================
-->
<script setup>
import OrderCreate from '../../../views/OrderCreate.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <OrderCreate />
</template>
