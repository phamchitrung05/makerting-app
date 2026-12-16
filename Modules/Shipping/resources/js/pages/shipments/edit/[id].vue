<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route chỉnh sửa phiếu giao hàng (`/admin/shipping/shipments/edit/:id`).
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import ShippingEdit from '../../../views/ShippingEdit.vue'

definePage({ meta: { layout: 'default' } })

const route = useRoute()
const shipmentId = computed(() => route.params.id)
</script>

<template>
  <ShippingEdit :shipment-id="shipmentId" />
</template>
