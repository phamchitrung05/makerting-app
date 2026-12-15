<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route chi tiết lô ký gửi (`/admin/customer-stock/stocks/detail/:id`).
  =====================================================================

  Đọc tham số `route.params.id` và truyền prop `stock-id` xuống Smart View `CustomerStockDetail`.

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - stockId: computed trích xuất `route.params.id`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id`.
  - OUTPUT: Render `<CustomerStockDetail :stock-id="stockId" />`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import CustomerStockDetail from '../../../views/CustomerStockDetail.vue'

definePage({ meta: { layout: 'default' } })

const route = useRoute()
const stockId = computed(() => route.params.id)
</script>

<template>
  <CustomerStockDetail :stock-id="stockId" />
</template>
