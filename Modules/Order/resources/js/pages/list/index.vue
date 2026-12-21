<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách đơn hàng (`/admin/order/list`).
  =====================================================================
-->
<script setup>
import OrderList from '../../views/OrderList.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <OrderList />
</template>
