<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route danh sách thanh toán (`/admin/payment/payments/list`).
  =====================================================================
-->
<script setup>
import PaymentList from '../../../views/PaymentList.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <PaymentList />
</template>
