<!--
  =====================================================================
  CHỨC NĂNG FILE: Trang route tạo mới khách hàng CRM.
  =====================================================================

  Trang shell ghép nối `CustomerCreate` tại route
  `/admin/customer/customers/create` (`admin-customer-customers-create`).

  CÁC HÀM/COMPUTED/WATCHER TRONG FILE:
  - Không có (ủy quyền toàn bộ logic cho `CustomerCreate`).

  INPUT/OUTPUT CỦA COMPONENT (tổng thể):
  - INPUT : Route `/admin/customer/customers/create`.
  - OUTPUT: Render `CustomerCreate`.
  =====================================================================
-->
<script setup>
import CustomerCreate from '../../../views/CustomerCreate.vue'

definePage({ meta: { layout: 'default' } })
</script>

<template>
  <CustomerCreate />
</template>
