<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route chỉnh sửa hồ sơ khách hàng CRM.
  =====================================================================

  Đọc `route.params.id` và truyền sang `CustomerEdit` tại route
  `/admin/customer/customers/edit/:id` (`admin-customer-customers-edit-id`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - customerId: computed từ `route.params.id`.

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route param `id`.
  - OUTPUT: Render `CustomerEdit`.
  =====================================================================
-->
<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import CustomerEdit from '../../../views/CustomerEdit.vue'

definePage({ meta: { layout: 'default' } })

const route = useRoute()
const customerId = computed(() => route.params.id)
</script>

<template>
  <CustomerEdit :customer-id="customerId" />
</template>
