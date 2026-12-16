<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách phiếu giao hàng (`/admin/shipping/shipments/list`).
  =====================================================================
-->
<script setup>
import ShippingList from '../../../views/ShippingList.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <ShippingList />
</template>
