<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route chỉnh sửa đơn hàng (`/admin/order/orders/edit/:id`).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import OrderEdit from '../../../views/OrderEdit.vue'

definePage({ meta: { layout: 'default' } })

const route = useRoute()
const orderId = computed(() => route.params.id)
</script>

<template>
  <OrderEdit :order-id="orderId" />
</template>
